<?php
/** Exclusions apply only to Rank Math XML, never to the shop query or robots. */
defined('ABSPATH') || exit;

final class PSU_Catalog_Sitemap {
    public const OPTION = 'psu_catalog_sitemap_v1';
    private const TAX = ['product_cat', 'product_brand'];

    private static function has_content(string $html, string $name, string $prefix, string $suffix): bool {
        if (preg_match('~<(?:img|video|iframe|a)\b[^>]*\b(?:src|href)\s*=\s*["\']?[^"\'\s>]+~i', $html)) return true;
        $plain = static function ($s) {
            $s = html_entity_decode(wp_strip_all_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', ' ', $s) ?? $s);
        };
        $text = $plain($html);
        if ($text === '' || $text === $plain($name) || preg_match('/^[0-9]+$/D', $text)) return false;
        // Total Sync wraps even a single short item label in a styled paragraph.
        // Require its exact wrapper. Keep editorial text, inner markup and longer descriptions.
        $html = trim($html);
        if ($prefix !== '' && $suffix !== '' && str_starts_with($html, $prefix) && str_ends_with($html, $suffix)
            && mb_strlen($text) <= 100) {
            $body = trim(substr($html, strlen($prefix), -strlen($suffix)));
            if (!str_contains($body, '<') && !str_contains($body, "\n")) return false;
        }
        return true;
    }

    /** A relationship points to term_taxonomy_id, whereas parent and exclude use term_id. */
    public static function plan(array $rows, array $relations, array $include_empty, string $prefix = '', string $suffix = ''): array {
        $direct = array_fill_keys($relations, true);
        $terms = $active = $exclude = $kept = [];
        foreach ($rows as $term) $terms[$term->taxonomy][(int) $term->term_id] = $term;
        foreach ($terms as $tax => $group) {
            foreach ($group as $id => $term) {
                if (!isset($direct[$term->term_taxonomy_id])) continue;
                while (isset($group[$id]) && !isset($active[$tax][$id])) {
                    $active[$tax][$id] = true;
                    $id = (int) $group[$id]->parent;
                }
            }
            foreach ($group as $id => $term) {
                // Native hide_empty and robots can further narrow the selection.
                if (!$term->count && empty($include_empty[$tax])) continue;
                if (isset($active[$tax][$id]) || self::has_content($term->description, $term->name, $prefix, $suffix)) {
                    $kept[$tax][] = $id;
                } else {
                    $exclude[] = $id;
                }
            }
        }
        sort($exclude, SORT_NUMERIC);
        return ['exclude'=>$exclude, 'eligible'=>array_map('count', $kept),
            'generation'=>md5(serialize([$kept, $exclude]))];
    }

    /** Two bulk reads, no WC_Product objects or per-term queries. */
    public static function build(): array {
        global $wpdb;
        $where = PSU_Product_Sitemaps::eligible_sql();
        $rows = $wpdb->get_results("SELECT t.term_id, t.term_taxonomy_id, t.taxonomy, t.parent,
                t.count, t.description, n.name FROM {$wpdb->term_taxonomy} t
            JOIN {$wpdb->terms} n ON n.term_id=t.term_id
            WHERE t.taxonomy IN ('product_cat','product_brand') ORDER BY t.taxonomy,t.term_id");
        if (!$rows || $wpdb->last_error) throw new RuntimeException('terms');
        $relations = $wpdb->get_col("SELECT DISTINCT r.term_taxonomy_id FROM {$wpdb->posts} p
            JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID
            JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id=r.term_taxonomy_id
            WHERE t.taxonomy IN ('product_cat','product_brand') AND $where");
        if (!$relations || $wpdb->last_error) throw new RuntimeException('memberships');
        $empty = [];
        foreach (self::TAX as $tax) {
            $empty[$tax] = \RankMath\Helper::get_settings('sitemap.tax_' . $tax . '_include_empty');
        }
        $options = function_exists('lts_get_options') ? lts_get_options() : [];
        return self::plan($rows, $relations, $empty,
            trim((string) ($options['cat_desc_prefix_html'] ?? '')),
            trim((string) ($options['cat_desc_suffix_html'] ?? '')));
    }

    private static function busy(): bool {
        return function_exists('lavka_ecosystem_lock_get') && lavka_ecosystem_lock_get();
    }

    /** Keep the last complete generation across locks, partial imports and query errors. */
    public static function refresh(): array {
        if (!function_exists('rank_math') || !\RankMath\Helper::is_module_active('sitemap')) return [];
        $old = (array) get_option(self::OPTION, []);
        try {
            if (!self::busy()) {
                $next = self::build();
                if (!self::busy()) {
                    if (($old['generation'] ?? '') !== $next['generation']
                        && \RankMath\Sitemap\Sitemap::is_cache_enabled()) {
                        foreach (['product_cat', 'product_brand', '1'] as $type) {
                            \RankMath\Sitemap\Cache::invalidate_storage($type);
                        }
                    }
                    $next['checked_at'] = time();
                    update_option(self::OPTION, $next, false);
                    return $next;
                }
            }
        } catch (Throwable $ignored) {
            error_log('PSU catalog sitemap snapshot unavailable');
        }
        PSU_Product_Sitemaps::schedule();
        return $old;
    }

    /** After the archive guard, before Rank Math reads its file cache at priority 1. */
    public static function prepare($query): void {
        if (!$query->is_main_query() || !in_array($query->get('sitemap'), ['1', 1, 'product_cat', 'product_brand'], true)
            || !function_exists('rank_math') || !\RankMath\Helper::is_module_active('sitemap')) return;
        $snapshot = (array) get_option(self::OPTION, []);
        if (!isset($snapshot['generation'])) $snapshot = self::refresh();
        elseif (($snapshot['checked_at'] ?? 0) < time() - HOUR_IN_SECONDS) PSU_Product_Sitemaps::schedule();
        if (empty($snapshot['exclude'])) return;
        $ids = wp_parse_id_list(\RankMath\Helper::get_settings('sitemap.exclude_terms'));
        $ids = array_unique(array_merge($ids, $snapshot['exclude']));
        rank_math()->settings->set('sitemap', 'exclude_terms', implode(',', $ids));
    }

    public static function changed($id, $related, $taxonomy): void {
        if (!in_array($taxonomy, ['product_cat', 'product_brand', 'product_visibility'], true)) return;
        PSU_Product_Sitemaps::schedule();
    }

    public static function robots($meta, $id, $key): void {
        if ($key === 'rank_math_robots' && get_post_type($id) === 'product') PSU_Product_Sitemaps::schedule();
    }
}

add_action('parse_query', [PSU_Catalog_Sitemap::class, 'prepare'], 0);
add_action(PSU_Product_Sitemaps::EVENT, [PSU_Catalog_Sitemap::class, 'refresh'], 5, 0);
foreach (['created_term', 'edited_term', 'delete_term', 'added_term_relationship', 'deleted_term_relationships'] as $hook) {
    add_action($hook, [PSU_Catalog_Sitemap::class, 'changed'], 10, 3);
}
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
    add_action($hook, [PSU_Catalog_Sitemap::class, 'robots'], 10, 3);
}
