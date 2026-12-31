<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/search-intent.php';
require_once __DIR__ . '/search-relevance.php';

/** Read-only indexed suggestions. No shared response cache: prices are customer-specific. */
final class PSU_Catalog_Search {
    const LIMIT = 6;

    public static function context() {
        return !is_admin() && function_exists('is_shop') && (is_shop() || is_product_taxonomy() || is_search());
    }

    public static function widget($instance, $widget) {
        if (!self::context() || $instance === false) return $instance;
        if (in_array($widget->id_base, ['search', 'woocommerce_product_search'], true)) return false;
        if ($widget->id_base === 'block') {
            $blocks = array_values(array_filter(parse_blocks($instance['content'] ?? ''), static function ($block) {
                return $block['blockName'] !== null || trim($block['innerHTML']) !== '';
            }));
            if (count($blocks) === 1 && $blocks[0]['blockName'] === 'core/search') return false;
        }
        return $instance;
    }

    public static function assets() {
        if (!self::context()) return;
        wp_enqueue_style('psu-catalog-search', plugins_url('../assets/catalog-search.css', __FILE__), [], '1.2.0');
        wp_enqueue_script('psu-catalog-search', plugins_url('../assets/catalog-search.js', __FILE__), [], '1.2.1', true);
        wp_localize_script('psu-catalog-search', 'psuCatalogSearch', [
            'url'=>admin_url('admin-ajax.php'),
            'loading'=>__('Searching...', 'paint-shop-ux'),
            'submitting'=>__('Searching for products…', 'paint-shop-ux'),
            'empty'=>__('No matches. Try a shorter name or the SKU without dashes.', 'paint-shop-ux'),
            'related'=>__('No exact matches. Similar products are shown below.', 'paint-shop-ux'),
            'error'=>__('Suggestions are unavailable. You can still submit your search.', 'paint-shop-ux'),
            'results'=>__('Product suggestions', 'paint-shop-ux'),
        ]);
    }

    private static function text($input, $key) {
        return isset($input[$key]) && is_scalar($input[$key]) ? trim(sanitize_text_field((string) $input[$key])) : '';
    }

    /** One indexed lookup for likely SKU shapes, only after an exact miss.
     * Verify the live SKU too in case a stale Woo lookup survived a sync. */
    private static function compact_sku(string $needle): array {
        global $wpdb;
        $variants = PSU_Search_Intent::sku_candidates($needle);
        if (!$variants) return [];
        $placeholders = implode(',', array_fill(0, count($variants), '%s'));
        $sql = "SELECT DISTINCT l.product_id FROM {$wpdb->prefix}wc_product_meta_lookup l
            JOIN {$wpdb->postmeta} m ON m.post_id=l.product_id AND m.meta_key='_sku' AND m.meta_value=l.sku
            WHERE l.sku IN ($placeholders) ORDER BY l.product_id LIMIT 20";
        $ids = (array) $wpdb->get_col($wpdb->prepare($sql, $variants));
        $parents = [];
        foreach ($ids as $id) {
            $id = (int) (wp_get_post_parent_id($id) ?: $id);
            if ($id > 0) $parents[$id] = $id;
        }
        return array_values($parents);
    }

    /** Resolve relationship IDs in one batch. Otherwise Relevanssi resolves each
     * archive category separately on both the initial and the fallback query.
     * null means the branch exists but could not be resolved safely. */
    private static function archive(): ?array {
        static $cache = [];
        $site = get_current_blog_id();
        if (array_key_exists($site,$cache)) return $cache[$site];
        $root = get_term_by('slug','a-neisp','product_cat');
        if (!$root) return $cache[$site] = [];
        $children = get_term_children($root->term_id, 'product_cat');
        if (is_wp_error($children)) return $cache[$site] = null;
        $relationships = [];
        if ($children) {
            $relationships = get_terms(['taxonomy'=>'product_cat', 'include'=>$children, 'fields'=>'tt_ids',
                'hide_empty'=>false, 'hierarchical'=>false, 'update_term_meta_cache'=>false]);
            if (is_wp_error($relationships) || count($relationships)!==count($children)) return $cache[$site] = null;
        }
        return $cache[$site] = [
            'ids'=>array_merge([(int)$root->term_id],array_map('intval',$children)),
            'relationships'=>array_merge([(int)$root->term_taxonomy_id],array_map('intval',$relationships)),
        ];
    }

    private static function exclusions(array $tax): array {
        if (strtoupper($tax['relation'] ?? 'AND')==='OR') $tax = [$tax];
        $archive = self::archive();
        if ($archive) $tax[] = ['taxonomy'=>'product_cat', 'field'=>'term_taxonomy_id', 'terms'=>$archive['relationships'],
            'operator'=>'NOT IN','include_children'=>false];
        $visibility = wc_get_product_visibility_term_ids();
        $blocked = [$visibility['exclude-from-search'] ?? 0];
        if (get_option('woocommerce_hide_out_of_stock_items') === 'yes') $blocked[] = $visibility['outofstock'] ?? 0;
        $tax[] = ['taxonomy'=>'product_visibility','field'=>'term_taxonomy_id','terms'=>array_filter($blocked),'operator'=>'NOT IN','include_children'=>false];
        return $tax;
    }

    /** The MU filter has already resolved exact SKUs/barcodes and the shopper's scope. */
    public static function prepare_search(WP_Query $query): void {
        if (is_admin() || !$query->is_main_query() || !$query->get('_psu_catalog_query')) return;
        $raw = psu_catalog_search_text();
        if ($raw === '') return;
        $query->set('has_password',false);
        $query->set('post_status','publish');
        $tax = $query->get('tax_query');
        $query->set('tax_query',self::exclusions(is_array($tax) ? $tax : []));
        if (self::archive()===null) {
            $query->set('post__in',[0]);
            $query->set('s','');
            return;
        }
        if ($query->get('_psu_original_search')) return;
        $exact = self::compact_sku($raw);
        if ($exact) {
            $scope = $query->get('post__in');
            if ($scope) $exact = array_values(array_intersect($exact,(array)$scope));
            $query->set('post__in',$exact ?: [0]);
            $query->set('orderby','post__in');
            $query->set('_psu_original_search',$raw);
            $query->set('s','');
            return;
        }
        $normalized = PSU_Search_Intent::normalize($raw);
        if ($normalized !== $raw) {
            $query->set('_psu_original_search',$raw);
            $query->set('s',$normalized);
        }
    }

    public static function query_args(array $input) {
        if (apply_filters('pcoe_catalog_draft_mode', false)) unset($input['location'], $input['in_stock']);
        $args = ['post_type'=>'product', 'post_status'=>'publish', 'has_password'=>false,
            'posts_per_page'=>self::LIMIT, 'no_found_rows'=>true, 'ignore_sticky_posts'=>true,
            '_psu_suggest'=>true, '_psu_unit_filter'=>self::text($input, 'unit')];
        $tax = [];
        foreach (['product_cat'=>'product_cat', 'brand'=>'product_brand'] as $key=>$taxonomy) {
            $slug = self::text($input, $key);
            if ($slug !== '') {
                $term = get_term_by('slug', sanitize_title($slug), $taxonomy);
                if (!$term) $args['_psu_invalid_filter'] = true;
                else $tax[] = ['taxonomy'=>$taxonomy, 'field'=>'term_id', 'terms'=>[$term->term_id]];
            }
        }
        $locations = $input['location'] ?? [];
        if (!is_array($locations)) $locations = explode(',', (string) $locations);
        $locations = array_slice(array_filter(array_map('sanitize_title', array_filter($locations, 'is_scalar'))), 0, 20);
        $location_ids = [];
        foreach ($locations as $slug) {
            $term = get_term_by('slug', $slug, 'location');
            if (!$term) $args['_psu_invalid_filter'] = true;
            else $location_ids[] = $term->term_id;
        }
        if ($location_ids) $tax[] = ['taxonomy'=>'location', 'field'=>'term_id', 'terms'=>$location_ids];
        $args['tax_query'] = self::exclusions($tax);
        if (self::archive()===null) $args['_psu_invalid_filter'] = true;
        $meta = [];
        if (!empty($input['in_stock'])) $meta[] = ['key'=>'_stock_status','value'=>'instock'];
        foreach (['min_price'=>'>=', 'max_price'=>'<='] as $key=>$compare) {
            $price = self::text($input, $key);
            if ($price !== '' && is_numeric($price)) $meta[] = ['key'=>'_price','value'=>max(0, (float)$price),'type'=>'DECIMAL(19,4)','compare'=>$compare];
        }
        $args['meta_query'] = $meta;
        return $args;
    }

    public static function products(array $input, &$related = null) {
        $needle = self::text($input, 'catalog_search');
        if (mb_strlen($needle) < 2 || mb_strlen($needle) > 100) return [];
        $args = self::query_args($input);
        if (!empty($args['_psu_invalid_filter'])) return [];
        $exact = psu_find_exact_identifier_product_ids($needle);
        $sku_id = wc_get_product_id_by_sku($needle);
        if ($sku_id) {
            $sku_id = wp_get_post_parent_id($sku_id) ?: $sku_id;
            $exact = array_values(array_unique(array_merge([$sku_id], $exact)));
        }
        if (!$exact) $exact = self::compact_sku($needle);
        $result = self::matches($args, PSU_Search_Intent::normalize($needle), $exact);
        if (!$result && !$exact && is_array($related)) $related = self::alternatives($args, $needle);
        return $result;
    }

    private static function matches(array $args, string $needle, array $exact = []): array {
        $ids = [];
        if ($exact) {
            $query = new WP_Query(array_merge($args, ['post__in'=>$exact, 'orderby'=>'post__in']));
            $ids = wp_list_pluck($query->posts, 'ID');
        }
        if (count($ids) < self::LIMIT && !($exact && PSU_Search_Intent::code($needle)==='sku')) {
            $search_args = array_merge($args, ['s'=>$needle, 'post__not_in'=>$ids, 'orderby'=>'relevance', 'posts_per_page'=>self::LIMIT-count($ids)]);
            if (function_exists('relevanssi_do_query')) {
                $query = new WP_Query();
                $query->parse_query($search_args);
                // Suggestions never render highlighted excerpts. Ask for IDs so
                // Relevanssi can skip expensive excerpt generation and highlighting.
                $query->set('fields', 'ids');
                relevanssi_do_query($query);
            } else {
                $query = new WP_Query($search_args);
            }
            foreach ($query->posts as $match) {
                $ids[] = (int) (is_object($match) ? $match->ID : $match);
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids) _prime_post_caches($ids, true, true);
        $images = array_filter(array_map(static fn($id) => (int) get_post_thumbnail_id($id), $ids));
        if ($images) _prime_post_caches(array_unique($images), false, true);
        $result = [];
        $archive_ids = self::archive()['ids'] ?? [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!$product || $product->get_status() !== 'publish' || get_post_field('post_password', $id) !== ''
                || ($archive_ids && has_term($archive_ids,'product_cat',$id))
                || in_array($product->get_catalog_visibility(), ['hidden','catalog'], true)) continue;
            $stocks = [];
            if (function_exists('slu_collect_location_stocks_for_product')) {
                foreach (slu_collect_location_stocks_for_product($product) as $row) {
                    if ((float)($row['qty'] ?? 0) > 0) $stocks[] = (string)$row['name'] . ': ' . wc_format_localized_decimal($row['qty']);
                }
            }
            $result[] = ['id'=>$id, 'name'=>$product->get_name(), 'sku'=>$product->get_sku(),
                'url'=>get_permalink($id), 'image'=>wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_thumbnail') ?: wc_placeholder_img_src(),
                'price'=>wp_kses_post($product->get_price_html()),
                'stock'=>apply_filters('pcoe_catalog_draft_mode', false) ? '' : ($stocks ? implode(' · ', $stocks) : ($product->is_in_stock() ? __('In stock', 'paint-shop-ux') : __('Out of stock', 'paint-shop-ux')))];
            if (count($result) === self::LIMIT) break;
        }
        return $result;
    }

    private static function alternatives(array $args, string $raw): array {
        if (!empty($args['_psu_invalid_filter']) || !function_exists('relevanssi_do_query')) return [];
        $term = PSU_Search_Intent::related($raw);
        return $term === '' ? [] : self::matches($args, $term);
    }

    /** A separate, deliberate search. Never silently drop restrictions or echo arbitrary GET fields. */
    private static function help(string $raw, array $input): void {
        $restricted = is_product_taxonomy() || psu_catalog_category() || !empty($input['product_cat']);
        foreach ($input as $key=>$value) {
            if ($value !== '' && $value !== [] && preg_match('/^(?:brand$|unit$|location$|in_stock$|min_price$|max_price$|filter_|query_type_|rating_filter$|product_tag$)/', (string)$key)) {
                $restricted = true;
                break;
            }
        }
        echo '<p class="psu-search-help">' . esc_html__('Try a shorter name, a barcode or the SKU without dashes.', 'paint-shop-ux');
        if ($restricted && mb_strlen($raw) <= 100) {
            $shop = wc_get_page_permalink('shop');
            if ($shop) {
                $url = add_query_arg(['psu_filters'=>'1', 'post_type'=>'product', 'catalog_search'=>rawurlencode($raw)], $shop);
                echo ' <a rel="nofollow" href="' . esc_url($url) . '">'
                    . esc_html__('Search the whole catalogue without filters', 'paint-shop-ux') . '</a>';
            }
        }
        echo '</p>';
    }

    /** This separate list must not change the main query's zero-result count. */
    public static function empty_results(): void {
        global $wp_query;
        static $shown = false;
        if ($shown || !self::context() || !$wp_query->get('_psu_catalog_query') || $wp_query->found_posts
            || is_paged()) return;
        $raw = psu_catalog_search_text();
        if ($raw === '') return;
        $input = wp_unslash($_GET);
        $shown = true;
        self::help($raw, $input);
        if ($wp_query->get('post__in') || PSU_Search_Intent::related($raw) === '') return;
        // Never drop a taxonomy or attribute restriction we cannot reproduce.
        if (is_product_taxonomy() && !is_product_category()) return;
        foreach (array_keys($input) as $key) {
            if (preg_match('/^(filter_|query_type_|rating_filter|product_tag)/', (string)$key)) return;
        }
        $category = psu_catalog_category();
        if ($category) $input['product_cat'] = $category->slug;
        $items = self::alternatives(self::query_args($input), $raw);
        if (!$items) return;
        echo '<section class="psu-similar" aria-labelledby="psu-similar-label"><h2 id="psu-similar-label">'
            . esc_html__('Similar products','paint-shop-ux') . '</h2><ul>';
        foreach ($items as $item) {
            echo '<li><a href="' . esc_url($item['url']) . '"><img width="80" height="80" loading="lazy" alt="" src="'
                . esc_url($item['image']) . '"><span>' . esc_html($item['name']) . '</span><small>'
                . esc_html($item['sku']) . '</small><strong>' . $item['price'] . '</strong></a></li>';
        }
        echo '</ul></section>';
    }

    public static function respond() {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        $input = wp_unslash($_GET);
        $related = [];
        $items = self::products($input, $related);
        wp_send_json(['items'=>$items,'related'=>$related]);
    }
}
add_filter('widget_display_callback', [PSU_Catalog_Search::class, 'widget'], 30, 2);
add_action('wp_enqueue_scripts', [PSU_Catalog_Search::class, 'assets']);
add_action('pre_get_posts', [PSU_Catalog_Search::class, 'prepare_search'], 31);
add_action('woocommerce_no_products_found', [PSU_Catalog_Search::class, 'empty_results'], 20);
add_action('generate_after_main_content', [PSU_Catalog_Search::class, 'empty_results'], 15);
add_action('wp_ajax_psu_catalog_suggest', [PSU_Catalog_Search::class, 'respond']);
add_action('wp_ajax_nopriv_psu_catalog_suggest', [PSU_Catalog_Search::class, 'respond']);
