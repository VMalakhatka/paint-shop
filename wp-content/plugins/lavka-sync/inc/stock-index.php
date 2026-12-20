<?php
defined('ABSPATH') || exit;

/**
 * Check the persisted projection of a successful import page. No storefront hooks,
 * stock writes, new scheduler or independent lock. Do not save an entire WC_Product.
 */
final class Lavka_Stock_Index {
    private const SIZE = 200;

    /** Read actual storage, including stale index rows. An empty scope is not a clean audit. */
    private static function scope(): ?array {
        if (!is_callable(['PSU_Archive_Sitemap', 'stock_scope']) || !function_exists('pc_stock_sku_held')) return null;
        $where = PSU_Archive_Sitemap::stock_scope("p.post_type='product' AND p.post_status='publish' AND p.post_password=''");
        $out = get_term_by('slug', 'outofstock', 'product_visibility');
        $simple = get_term_by('slug', 'simple', 'product_type');
        if (!$where || empty($out->term_taxonomy_id) || empty($simple->term_taxonomy_id)) return null;
        return [$where, (int) $out->term_taxonomy_id, (int) $simple->term_taxonomy_id, (int) $out->term_id];
    }

    /** At most two bounded reads per page. Duplicated metadata is never resolved arbitrarily. */
    private static function read(array $scope, array $ids, array $locations = []): ?array {
        global $wpdb;
        [$where, $out, $simple] = $scope;
        $in = implode(',', array_map('intval', $ids));
        if (!$in) return [];
        $rows = $wpdb->get_results("SELECT p.ID, l.sku, l.product_id, l.stock_status, l.stock_quantity,
            (v.object_id IS NOT NULL) AS hidden_stock
            FROM {$wpdb->posts} p
            JOIN {$wpdb->term_relationships} t ON t.object_id=p.ID AND t.term_taxonomy_id=$simple
            LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id=p.ID
            LEFT JOIN {$wpdb->term_relationships} v ON v.object_id=p.ID AND v.term_taxonomy_id=$out
            WHERE p.ID IN ($in) AND $where", OBJECT_K);
        if ($wpdb->last_error || !is_array($rows)) return null;
        if (!$rows) return [];
        $in = implode(',', array_map('intval', array_keys($rows)));
        $keys = ['_stock', '_stock_status', '_sku', '_manage_stock', '_backorders'];
        foreach ($locations as $term) $keys[] = '_stock_at_' . (int) $term;
        $list = implode("','", $keys);
        $meta = $wpdb->get_results("SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
            WHERE post_id IN ($in) AND meta_key IN ('$list')");
        if ($wpdb->last_error || !is_array($meta)) return null;
        foreach ($meta as $m) {
            $r = $rows[$m->post_id];
            if (isset($r->meta[$m->meta_key])) $r->duplicate = true;
            $r->meta[$m->meta_key] = $m->meta_value;
        }
        return $rows;
    }

    /** Never repair from guessed quantities. The warehouse writer owns all stock metadata. */
    public static function plan(object $row, ?array $import, bool $status): array {
        $m = $row->meta ?? [];
        if (empty($row->product_id)) return ['skip'=>'missing_row'];
        if (!empty($row->duplicate) || ($m['_sku'] ?? '') === '' || $row->sku !== $m['_sku']
            || !is_numeric($m['_stock'] ?? null)) return ['skip'=>'ambiguous'];
        $qty = (float) $m['_stock'];
        $state = $m['_stock_status'] ?? '';
        if (($m['_backorders'] ?? 'no') !== 'no' || !in_array($state, ['instock','outofstock'], true)) {
            return ['skip'=>'special_status'];
        }
        if ($import !== null && pc_stock_sku_held($row->sku) && ($qty !== 0.0 || $state !== 'outofstock')) return ['skip'=>'changed'];
        if ($import !== null && ($m['_sku'] !== (string) $import['sku'] || $qty !== (float) $import['total']
            || ($status && $state !== ($qty > 0 ? 'instock' : 'outofstock')))) return ['skip'=>'changed'];
        $fields = [];
        $lookupQty = (float) wc_stock_amount($qty);
        if (($m['_manage_stock'] ?? '') === 'yes' && (!is_numeric($row->stock_quantity) || (float) $row->stock_quantity !== $lookupQty)) {
            $fields['stock_quantity'] = $lookupQty;
        }
        if ($status && $row->stock_status !== $state) $fields['stock_status'] = $state;
        return ['fields'=>$fields, 'term'=>$status && (bool) $row->hidden_stock !== ($state === 'outofstock')];
    }

    private static function apply(array $scope, object $row, array $import, bool $status): bool {
        global $wpdb;
        $id = (int) $row->ID;
        // Refresh only mismatches: another checkout may have updated the product
        // since this page was read. Never reconcile a newly hidden product.
        $term = $scope[3];
        $fresh = self::read($scope, [$id]);
        if (!isset($fresh[$id])) return false;
        $row = $fresh[$id];
        $plan = self::plan($row, $import, $status);
        if (isset($plan['skip'])) return false;
        if ($plan['fields']) {
            // Compare and swap. A later Woo update wins, even if it is for the same SKU.
            $count = $wpdb->update($wpdb->wc_product_meta_lookup, $plan['fields'], [
                'product_id'=>$id, 'sku'=>$row->sku, 'stock_quantity'=>$row->stock_quantity, 'stock_status'=>$row->stock_status,
            ]);
            if ($count !== 1) return false;
            wp_cache_delete('lookup_table', 'object_' . $id);
        }
        $ok = true;
        if ($plan['term']) {
            if ($plan['fields']) {
                $fresh = self::read($scope, [$id]);
                if (!isset($fresh[$id])) return false;
                $row = $fresh[$id];
                $plan = self::plan($row, $import, $status);
                if (isset($plan['skip']) || $plan['fields']) return false;
                if (!$plan['term']) return true;
            }
            $result = $row->hidden_stock ? wp_remove_object_terms($id, $term, 'product_visibility')
                : wp_add_object_terms($id, $term, 'product_visibility');
            $ok = !is_wp_error($result) && $result !== false;
            WC_Cache_Helper::invalidate_cache_group('product_' . $id);
            if ($ok) wc_recount_after_stock_change($id);
        }
        return $ok;
    }

    /** Context only contains successfully imported product IDs, SKU and final stock. */
    public static function reconcile(array $items, bool $status, ?callable $guard = null): array {
        $counts = ['checked'=>0, 'fixed'=>0, 'pending'=>0, 'special'=>0];
        if (!$items || !apply_filters('lavka_reconcile_stock_index', true)) return $counts;
        $scope = self::scope();
        if (!$scope) return ['pending'=>count($items), 'scope_unavailable'=>1] + $counts;
        foreach (array_chunk($items, self::SIZE, true) as $page) {
            if ($guard && !$guard()) throw new RuntimeException('STOCK_LEASE_LOST');
            $rows = self::read($scope, array_keys($page));
            if ($rows === null) {
                $counts['pending'] += count($page);
                continue;
            }
            $deferred = wp_defer_term_counting();
            $verify = [];
            $dirty = false;
            $next = time() + 1;
            try {
                foreach ($rows as $id=>$row) {
                    $counts['checked']++;
                    $plan = self::plan($row, $page[$id], $status);
                    if (isset($plan['skip'])) {
                        $counts[$plan['skip'] === 'special_status' ? 'special' : 'pending']++;
                        continue;
                    }
                    if (!$plan['fields'] && !$plan['term']) continue;
                    if ($guard && time() >= $next) {
                        if (!$guard()) throw new RuntimeException('STOCK_LEASE_LOST');
                        $next = time() + 1;
                    }
                    if ($plan['term'] && !$deferred && !wp_defer_term_counting()) wp_defer_term_counting(true);
                    $dirty = true;
                    if (self::apply($scope, $row, $page[$id], $status)) $verify[] = $id;
                    else $counts['pending']++;
                }
            } finally {
                if (!$deferred && wp_defer_term_counting()) wp_defer_term_counting(false);
                // Only the stock projection changed. Invalidate shared counts once
                // without loading a WC_Product for each row in the page.
                if ($dirty) wc_delete_product_transients();
            }
            if (!$verify) continue;
            $after = self::read($scope, $verify);
            foreach ($verify as $id) {
                $new = isset($after[$id]) ? self::plan($after[$id], $page[$id], $status) : null;
                $counts[$new && !isset($new['skip']) && !$new['fields'] && !$new['term'] ? 'fixed' : 'pending']++;
            }
        }
        return $counts;
    }

    public static function record(array $counts): void {
        if (empty($counts['fixed']) && empty($counts['pending'])) return;
        lavka_log_write(['action'=>'stock_index', 'updated'=>$counts['fixed'], 'user_id'=>0,
            'status'=>$counts['pending'] ? 'WARN' : 'OK', 'message'=>wp_json_encode($counts)]);
    }

    /** Read-only CLI verification. Deliberately separate comparison to the current warehouse balances. */
    public static function audit(array $locations): array {
        global $wpdb;
        $scope = self::scope();
        $locations = array_unique(array_filter(array_map('absint', $locations)));
        if (!$scope || !$locations) throw new RuntimeException('STOCK_SCOPE_UNAVAILABLE');
        $totals = ['eligible'=>0, 'products'=>0, 'not_simple'=>0, 'index_qty'=>0, 'index_status'=>0, 'stock_term'=>0,
            'aggregate_qty'=>0, 'aggregate_status'=>0, 'different'=>0];
        $cursor = 0;
        do {
            $ids = $wpdb->get_col("SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID>$cursor AND {$scope[0]}
                ORDER BY p.ID LIMIT " . self::SIZE);
            if ($wpdb->last_error) throw new RuntimeException('STOCK_ID_READ_FAILED');
            if (!$ids) break;
            $cursor = (int) end($ids);
            $rows = self::read($scope, $ids, $locations);
            if ($rows === null) throw new RuntimeException('STOCK_INDEX_READ_FAILED');
            $totals['eligible'] += count($ids);
            $totals['not_simple'] += count($ids) - count($rows);
            foreach ($rows as $id=>$row) {
                $totals['products']++;
                $plan = self::plan($row, null, true);
                if (isset($plan['skip'])) {
                    $key = $plan['skip'];
                    $totals[$key] = ($totals[$key] ?? 0) + 1;
                    continue;
                }
                $balances = [];
                foreach ($locations as $term) {
                    $value = $row->meta['_stock_at_' . $term] ?? null;
                    if (is_numeric($value)) $balances[] = (float) $value;
                }
                $diff = ['index_qty'=>isset($plan['fields']['stock_quantity']),
                    'index_status'=>isset($plan['fields']['stock_status']), 'stock_term'=>$plan['term']];
                if (count($balances) === count($locations)) {
                    $held = pc_stock_sku_held($row->sku);
                    $expected = $held ? 0.0 : pc_stock_positive_total($balances);
                    $diff['aggregate_qty'] = $expected !== (float) $row->meta['_stock'];
                    $diff['aggregate_status'] = $row->meta['_stock_status'] !== ($expected > 0 ? 'instock' : 'outofstock');
                } else $totals['incomplete'] = ($totals['incomplete'] ?? 0) + 1;
                foreach ($diff as $key=>$v) $totals[$key] += (int) $v;
                if (in_array(true, $diff, true)) $totals['different']++;
            }
            usleep(30000);
        } while (count($ids) === self::SIZE);
        return $totals;
    }
}
