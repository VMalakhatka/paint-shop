<?php
defined('ABSPATH') || exit;

/**
 * Confirm a batch before advancing the stock cursor, including unchanged imports.
 * Source of truth: persisted Woo values AFTER warehouse aggregation and quality holds.
 * Never save the product, replace a lookup row, or rebuild unrelated visibility terms.
 * Return a bounded diagnostic on failure. The original batch can safely be replayed.
 */
function lavka_stock_index_error(array $product_ids, bool $sync_status, ?callable $guard = null): ?string {
    global $wpdb;
    $ids = array_unique(array_map('intval', $product_ids));
    if (!$ids) return null;
    if (min($ids) < 1) return 'INVALID_STOCK_PRODUCT';
    $lookup = $wpdb->prefix . 'wc_product_meta_lookup';
    if ($sync_status) {
        $out = get_term_by('slug', 'outofstock', 'product_visibility');
        if (!$out || is_wp_error($out)) return 'STOCK_VISIBILITY_TERM_MISSING';
    }

    foreach (array_chunk($ids, 100) as $batch) {
        if ($guard && !$guard()) return 'STOCK_LEASE_LOST';
        $in = implode(',', $batch);
        $source = "SELECT post_id,
                 MAX(CASE WHEN meta_key = '_stock' THEN meta_value END) AS qty,
                 MAX(CASE WHEN meta_key = '_manage_stock' THEN meta_value END) AS managed,
                 MAX(CASE WHEN meta_key = '_stock_status' THEN meta_value END) AS state
            FROM {$wpdb->postmeta}
           WHERE post_id IN ($in) AND meta_key IN ('_stock','_stock_status','_manage_stock')
           GROUP BY post_id
          HAVING SUM(meta_key='_stock')=1 AND SUM(meta_key='_manage_stock')<=1
             AND (managed IS NULL OR managed IN ('yes','no',''))
             AND qty REGEXP '^-?[0-9]{1,15}([.][0-9]{1,6})?$'";
        if ($sync_status) {
            $source .= " AND SUM(meta_key='_stock_status')=1 AND state IN ('instock','outofstock','onbackorder')";
        }
        $join = "$lookup AS l INNER JOIN ($source) AS s ON s.post_id=l.product_id
                 INNER JOIN {$wpdb->posts} AS p ON p.ID=l.product_id AND p.post_type IN ('product','product_variation')";
        $quantity = "IF(s.managed='yes',CAST(s.qty AS DECIMAL(21,6)),l.stock_quantity)";
        $match = "(l.stock_quantity <=> $quantity)";
        $set = "l.stock_quantity=$quantity";
        $visibility = '';
        $term_drift = '0';
        if ($sync_status) {
            $match .= ' AND (l.stock_status <=> s.state)';
            $set .= ', l.stock_status=s.state';
            $visibility = "LEFT JOIN {$wpdb->term_relationships} AS tr ON tr.object_id=l.product_id
                           AND tr.term_taxonomy_id=" . (int)$out->term_taxonomy_id;
            // A variation does not own its parent's product_visibility.
            $term_drift = "p.post_type='product' AND ((tr.object_id IS NOT NULL) <> (s.state='outofstock'))";
        }
        $read = "SELECT l.product_id, s.state, ($match) AS aligned, ($term_drift) AS fix_term
                   FROM $join $visibility WHERE l.product_id IN ($in)";
        $rows = $wpdb->get_results($read);
        if ($wpdb->last_error || !is_array($rows) || count($rows) !== count($batch)) {
            return 'STOCK_LOOKUP_NOT_CONFIRMED';
        }
        $stale = array_filter($rows, static fn($r) => !$r->aligned);
        $terms = array_filter($rows, static fn($r) => $r->fix_term);
        if (!$stale && !$terms) continue;

        if ($stale) {
            if ($guard && !$guard()) return 'STOCK_LEASE_LOST';
            // Re-read the current source in the write itself, not a stale Java or PHP snapshot.
            $target = implode(',', array_map('intval', array_column($stale, 'product_id')));
            $changed = $wpdb->query("UPDATE $join SET $set WHERE l.product_id IN ($target) AND NOT ($match)");
            if ($changed === false) return 'STOCK_LOOKUP_WRITE_FAILED';
            foreach ($stale as $row) wp_cache_delete('lookup_table', 'object_' . $row->product_id);
            wp_cache_set_posts_last_changed();
            wp_cache_delete('last_modified', 'wc_products');
        }
        foreach ($terms as $row) {
            if ($guard && !$guard()) return 'STOCK_LEASE_LOST';
            $id = (int)$row->product_id;
            $result = $row->state === 'outofstock'
                ? wp_add_object_terms($id, (int)$out->term_id, 'product_visibility')
                : wp_remove_object_terms($id, (int)$out->term_id, 'product_visibility');
            if (is_wp_error($result)) return 'STOCK_VISIBILITY_WRITE_FAILED';
            WC_Cache_Helper::invalidate_cache_group('product_' . $id);
        }
        // A non-error UPDATE or a term hook alone does not guarantee convergence.
        $count = $wpdb->get_var("SELECT COUNT(*) FROM ($read) AS checked WHERE aligned AND NOT fix_term");
        if ($wpdb->last_error || (int)$count !== count($batch)) return 'STOCK_LOOKUP_NOT_CONFIRMED';
    }
    return null;
}
