<?php
/** Bound the cost of Rank Math's taxonomy lookups on a cold sitemap index. */
defined('ABSPATH') || exit;

final class PSU_Sitemap_Index {
    private static ?array $counts = null;

    public static function begin($type) {
        self::end('');
        if ($type === '1') {
            self::$counts = [];
            add_filter('get_terms_args', [self::class, 'taxonomy_pages'], 20, 2);
            add_action('pre_get_posts', [self::class, 'last_modified'], 20);
        }
        return $type;
    }

    public static function end($xml) {
        self::$counts = null;
        remove_filter('get_terms_args', [self::class, 'taxonomy_pages'], 20);
        remove_action('pre_get_posts', [self::class, 'last_modified'], 20);
        return $xml;
    }

    public static function term_count(array $args): ?int {
        global $wpdb;
        $key = self::$counts === null ? '' : get_current_blog_id() . ':' . serialize($args);
        if (isset(self::$counts[$key])) return self::$counts[$key];
        $terms = get_terms($args);
        if (!is_array($terms) || !empty($wpdb->last_error)) return null;
        $count = count($terms);
        if (self::$counts !== null) self::$counts[$key] = $count;
        return $count;
    }

    /** Match the flat paging used by Taxonomy::get_terms() for the XML itself.
     * Ordering the hierarchical set by non-unique names was both expensive and
     * unrelated to the terms in each file. Leave the robots meta query intact.
     */
    public static function taxonomy_pages($args, $taxonomies) {
        if ($taxonomies !== ['product_cat'] || ($args['fields'] ?? '') !== 'ids'
            || ($args['orderby'] ?? '') !== 'name' || !empty($args['include'])
            || !empty($args['exclude']) || !empty($args['exclude_tree'])
            || !empty($args['number']) || !empty($args['offset']) || !empty($args['object_ids'])
            || ($args['meta_query'] ?? null) !== [
                'relation'=>'OR',
                ['key'=>'rank_math_robots', 'value'=>'noindex', 'compare'=>'NOT LIKE'],
                ['key'=>'rank_math_robots', 'compare'=>'NOT EXISTS'],
            ] || !self::index_lookup()) return $args;

        $args['orderby'] = 'term_order';
        $args['hierarchical'] = false;
        $args['hide_empty'] = !\RankMath\Helper::get_settings('sitemap.tax_product_cat_include_empty');
        $args['exclude'] = wp_parse_id_list(\RankMath\Helper::get_settings('sitemap.exclude_terms'));
        $args['update_term_meta_cache'] = false;
        return $args;
    }

    /** This one-row lookup reads only posts[0]. Do not alter sorting or eligibility. */
    public static function last_modified($query): void {
        if ($query->is_main_query() || $query->get('post_type') !== ['product']
            || $query->get('posts_per_page') !== 1 || $query->get('orderby') !== 'modified'
            || $query->get('order') !== 'DESC') return;
        $tax = $query->get('tax_query');
        if (!is_array($tax) || count($tax) !== 1 || empty($tax[0]['terms'])
            || !in_array($tax[0]['taxonomy'] ?? '', ['product_brand', 'product_cat'], true)) return;
        if (self::index_lookup()) $query->set('no_found_rows', true);
    }

    private static function index_lookup(): bool {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 14) as $frame) {
            if (($frame['class'] ?? '') === \RankMath\Sitemap\Providers\Taxonomy::class
                && $frame['function'] === 'get_index_links') return true;
        }
        return false;
    }
}
add_filter('rank_math/sitemap/build_type', [PSU_Sitemap_Index::class, 'begin'], PHP_INT_MAX, 1);
add_filter('rank_math/sitemap/index', [PSU_Sitemap_Index::class, 'end'], 1, 1);
