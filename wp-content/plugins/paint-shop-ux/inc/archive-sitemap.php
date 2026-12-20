<?php
/** Keep the Я_НЕИСП branch out of sitemaps and search results, independent of stock/visibility. */
defined('ABSPATH') || exit;

final class PSU_Archive_Sitemap {
    private const VERSION_KEY = 'psu_archive_sitemap_version';
    private const PAGE_MARKER = '/* psu_product_sitemap_page */';

    /** WordPress term IDs and relationship IDs can differ. Cache only for this request. */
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

    /** Narrow maintenance to visible catalogue items. Missing exclusions mean no writes. */
    public static function stock_scope(string $where): ?string {
        global $wpdb;
        $flags = PSU_Hidden_Products::flags();
        if (!self::branch() || !$flags) return null;
        $archive = implode(',', self::branch()['relations']);
        $catalog = (int) $flags[0];
        return $where . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} exclusions
            WHERE exclusions.object_id = p.ID AND exclusions.term_taxonomy_id IN ($archive,$catalog))";
    }

    /** The count and paged query must exclude the same rows before LIMIT/OFFSET. */
    public static function products($where, $type) {
        if ($type !== 'product') return $where;
        global $wpdb;
        $branch = self::branch();
        if ($branch) {
            $ids = implode(',', $branch['relations']);
            $where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS psu_archive
                WHERE psu_archive.object_id = p.ID AND psu_archive.term_taxonomy_id IN ($ids))";
        }
        $flags = PSU_Hidden_Products::flags();
        if ($flags) {
            // Require both relations on the same product. Keep search-only and catalog-only products.
            [$catalog, $search] = $flags;
            $where .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} AS psu_catalog
                JOIN {$wpdb->term_relationships} AS psu_search ON psu_search.object_id = psu_catalog.object_id
                WHERE psu_catalog.object_id = p.ID AND psu_catalog.term_taxonomy_id = $catalog
                AND psu_search.term_taxonomy_id = $search)";
        }
        return $where;
    }

    /**
     * Rank Math 1.0.276 and 1.0.284 have a WHERE hook but no ORDER BY hook here.
     * Mark only its paged product SELECT and listen only while it is being built.
     */
    public static function mark_product_page($where, $type) {
        if ($type !== 'product') return $where;
        add_filter('query', [self::class, 'order_product_page'], 20);
        return $where . ' ' . self::PAGE_MARKER;
    }

    public static function order_product_page($sql) {
        if (!is_string($sql) || !str_contains($sql, self::PAGE_MARKER)) return $sql;
        remove_filter('query', [self::class, 'order_product_page'], 20);
        global $wpdb;
        if (!str_contains($sql, "SELECT DISTINCT p.ID FROM {$wpdb->posts} as p")
            || !str_contains($sql, "p.post_type = 'product'")) return $sql;
        // A bulk update often gives several products the same modified second.
        return preg_replace('/\bORDER\s+BY\s+p\.post_modified\s+DESC(?=\s+LIMIT\b)/i',
            'ORDER BY p.post_modified DESC, p.ID DESC', $sql, 1) ?? $sql;
    }

    /** Use the main object, never the loop product on a related-product card. */
    private static function archive_page(): bool {
        if (PSU_Hidden_Products::blocked()) return true;
        if (is_admin() || is_404() || (!is_singular('product') && !is_tax('product_cat'))) return false;
        $id = (int) get_queried_object_id();
        if (!$id) return false;
        $branch = self::branch();
        if (!$branch) return false;
        return is_tax('product_cat') ? in_array($id, $branch['ids'], true)
            : has_term($branch['ids'], 'product_cat', $id);
    }

    public static function rank_math_robots($robots) {
        if (!is_array($robots) || !self::archive_page()) return $robots;
        // Rank Math uses values for directives. Retain any stricter nofollow policy.
        $nofollow = in_array('nofollow', $robots, true) || in_array('none', $robots, true);
        $robots = array_diff($robots, ['all', 'none', 'index', 'noindex', 'follow', 'nofollow']);
        $robots['index'] = 'noindex';
        $robots['follow'] = $nofollow ? 'nofollow' : 'follow';
        return $robots;
    }

    /** WP core uses directive names as keys when Rank Math is not rendering robots. */
    public static function core_robots($robots) {
        if (!is_array($robots) || !self::archive_page()) return $robots;
        if (!empty($robots['none'])) $robots['nofollow'] = true;
        unset($robots['index'], $robots['all'], $robots['none']);
        $robots['noindex'] = true;
        if (empty($robots['nofollow'])) $robots['follow'] = true;
        else unset($robots['follow']);
        return $robots;
    }

    /** Run before Rank Math's XML router at priority 1, including on a cache hit. */
    public static function prepare($query): void {
        if (!$query->is_main_query() || !in_array($query->get('sitemap'), ['1', 1, 'product', 'product_cat'], true)
            || !function_exists('rank_math') || !\RankMath\Helper::is_module_active('sitemap')) return;
        $branch = self::branch();
        $flags = PSU_Hidden_Products::flags();
        if (!$branch && !$flags) return;
        if ($branch) {
            // Scope category exclusions to this XML request and preserve manual settings.
            $excluded = wp_parse_id_list(\RankMath\Helper::get_settings('sitemap.exclude_terms'));
            $ids = array_unique(array_merge($excluded, $branch['ids']));
            rank_math()->settings->set('sitemap', 'exclude_terms', implode(',', $ids));
        }

        $version = '3-' . md5(wp_json_encode([$branch, $flags]));
        if (get_option(self::VERSION_KEY) === $version || !\RankMath\Sitemap\Sitemap::is_cache_enabled()) return;

        // Rank Math may lose the index entry from its registry while the XML file survives.
        // Restore only this site's exact index key so targeted invalidation can remove it.
        $index = 'rank_math_' . md5('1_1_' . home_url()) . '.xml';
        $cache = \RankMath\Sitemap\Cache::class;
        if (($cache::cached_files()[$index] ?? null) !== '1' && is_file($cache::get_cache_directory() . $index)) {
            $cache::cached_files($index, '1');
        }
        foreach (['product', 'product_cat', '1'] as $type) {
            \RankMath\Sitemap\Cache::invalidate_storage($type);
        }
        update_option(self::VERSION_KEY, $version, false);
    }

    /** A relationship-only edit need not update the product's modified time. */
    public static function membership($object_id, $tt_ids, $taxonomy): void {
        if ($taxonomy === 'product_visibility') {
            $relevant = PSU_Hidden_Products::flags();
        } elseif ($taxonomy === 'product_cat') {
            $relevant = self::branch()['relations'] ?? [];
        } else {
            return;
        }
        if (array_intersect((array) $tt_ids, $relevant)) {
            // wp_remove_object_terms() skips set_object_terms on a legacy visibility restore.
            if ($taxonomy === 'product_visibility' && class_exists('PSU_Category_Menu')) {
                PSU_Category_Menu::invalidate([], 'product_cat');
            }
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
add_filter('rank_math/sitemap/get_posts/where', ['PSU_Archive_Sitemap', 'mark_product_page'], 30, 2);
add_filter('rank_math/frontend/robots', ['PSU_Archive_Sitemap', 'rank_math_robots'], 99);
add_filter('wp_robots', ['PSU_Archive_Sitemap', 'core_robots'], 99);
add_action('parse_query', ['PSU_Archive_Sitemap', 'prepare'], 0);
add_action('added_term_relationship', ['PSU_Archive_Sitemap', 'membership'], 10, 3);
add_action('deleted_term_relationships', ['PSU_Archive_Sitemap', 'membership'], 10, 3);
