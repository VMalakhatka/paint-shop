<?php
/** Keep the Я_НЕИСП branch out of Rank Math XML, independent of stock/visibility. */
defined('ABSPATH') || exit;

final class PSU_Archive_Sitemap {
    /** WordPress term IDs and relationship IDs can differ. Cache only for this request. */
    private const VERSION_KEY = 'psu_archive_sitemap_version';
    private static $branches = [];

    private static function branch(): array {
        $site = get_current_blog_id();
        if (isset(self::$branches[$site])) return self::$branches[$site];
        $root = get_term_by('slug', 'a-neisp', 'product_cat');
        if (!$root || (int) $root->parent !== 0 || $root->name !== 'Я_НЕИСП') return [];

        $term = (int) $root->term_id;
        $ids = [$term];
        $relations = [(int) $root->term_taxonomy_id];
        $children = get_term_children($term, 'product_cat');
        if (is_wp_error($children)) return [];
        if ($children) {
            $terms = get_terms([
                'taxonomy' => 'product_cat', 'include' => $children, 'hide_empty' => false,
                'hierarchical' => false, 'update_term_meta_cache' => false,
            ]);
            if (is_wp_error($terms) || count($terms) !== count($children)) return [];
            foreach ($terms as $child) {
                $ids[] = (int) $child->term_id;
                $relations[] = (int) $child->term_taxonomy_id;
            }
        }
        sort($ids, SORT_NUMERIC);
        sort($relations, SORT_NUMERIC);
        return self::$branches[$site] = ['ids' => $ids, 'relations' => $relations];
    }

    /** The count and paged query must exclude the same rows before LIMIT/OFFSET. */
    public static function products($where, $type) {
        if ($type !== 'product') return $where;
        $branch = self::branch();
        if (!$branch) return $where;
        global $wpdb;
        $ids = implode(',', $branch['relations']);
        return $where . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS psu_archive
            WHERE psu_archive.object_id = p.ID AND psu_archive.term_taxonomy_id IN ($ids))";
    }

    /** Run before Rank Math's XML router at priority 1, including on a cache hit. */
    public static function prepare($query): void {
        if (!$query->is_main_query() || !in_array($query->get('sitemap'), ['1', 1, 'product', 'product_cat'], true)
            || !function_exists('rank_math') || !\RankMath\Helper::is_module_active('sitemap')) return;
        $branch = self::branch();
        if (!$branch) return;

        // Only change the in-memory XML request. Keep exclusions configured by the operator.
        $excluded = wp_parse_id_list(\RankMath\Helper::get_settings('sitemap.exclude_terms'));
        $ids = array_unique(array_merge($excluded, $branch['ids']));
        rank_math()->settings->set('sitemap', 'exclude_terms', implode(',', $ids));

        // Cached XML can outlive a deployment. Drop these three caches once per branch change.
        $version = '1-' . md5(wp_json_encode($branch));
        if (get_option(self::VERSION_KEY) === $version || !\RankMath\Sitemap\Sitemap::is_cache_enabled()) return;
        foreach (['product', 'product_cat', '1'] as $type) {
            \RankMath\Sitemap\Cache::invalidate_storage($type);
        }
        update_option(self::VERSION_KEY, $version, false);
    }

    /** A relationship-only edit need not update the product's modified time. */
    public static function membership($object_id, $tt_ids, $taxonomy): void {
        if ($taxonomy !== 'product_cat') return;
        $branch = self::branch();
        if ($branch && array_intersect((array) $tt_ids, $branch['relations'])) {
            // Rank Math's cache watcher is not loaded on CLI/REST imports.
            // Invalidate once per batch. A concurrent reader may rewarm XML mid-import.
            $site = get_current_blog_id();
            static $dirty = [];
            if (isset($dirty[$site])) return;
            $dirty[$site] = true;
            delete_option(self::VERSION_KEY);
            add_action('shutdown', static function () use ($site) {
                if ($site === get_current_blog_id()) delete_option(self::VERSION_KEY);
            });
        }
    }
}

add_filter('rank_math/sitemap/post_count/where', ['PSU_Archive_Sitemap', 'products'], 20, 2);
add_filter('rank_math/sitemap/get_posts/where', ['PSU_Archive_Sitemap', 'products'], 20, 2);
add_action('parse_query', ['PSU_Archive_Sitemap', 'prepare'], 0);
add_action('added_term_relationship', ['PSU_Archive_Sitemap', 'membership'], 10, 3);
add_action('deleted_term_relationships', ['PSU_Archive_Sitemap', 'membership'], 10, 3);
