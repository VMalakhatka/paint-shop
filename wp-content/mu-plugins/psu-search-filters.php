<?php
/*
Plugin Name: PSU Search & Filters
Description: Базовые фильтры для витрин Woo (location / in_stock). Поиск — Relevanssi.
Version: 1.6.4
Author: PaintCore
Text Domain: psu-search-filters
Domain Path: /languages
*/
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/psu-catalog-suppliers.php';

// An empty search parameter makes WordPress discard the archive route.
add_filter('request', function (array $vars): array {
    if (is_admin()) return $vars;
    if (isset($_GET['psu_filters'])) {
        foreach (['min_price', 'max_price'] as $price_key) {
            if (isset($_GET[$price_key]) && $_GET[$price_key] === '') {
                unset($_GET[$price_key], $vars[$price_key]);
            }
        }
        $search = isset($_GET['catalog_search']) && is_string($_GET['catalog_search'])
            ? trim(sanitize_text_field(wp_unslash($_GET['catalog_search']))) : '';
        if ($search !== '') {
            $vars['s'] = $search;
        } else {
            unset($vars['s']);
        }
        if (isset($_GET['product_cat']) && is_string($_GET['product_cat'])) {
            $vars['product_cat'] = sanitize_title(wp_unslash($_GET['product_cat']));
        }
    }
    if (!empty($vars['product_cat']) && is_string($vars['product_cat'])) {
        // Otherwise Woo's is_shop() takes precedence over the category template.
        unset($vars['post_type']);
    }
    return $vars;
});

add_action('pre_get_posts', function (WP_Query $query): void {
    if (is_admin() || !$query->is_main_query()) return;
    $slug = $query->get('product_cat');
    if (!is_string($slug) || $slug === '') return;
    $term = get_term_by('slug', basename($slug), 'product_cat');
    if ($term instanceof WP_Term) {
        $query->queried_object = $term;
        $query->queried_object_id = $term->term_id;
    }
}, 5);

function psu_catalog_search_text(): string {
    $raw = $_GET['catalog_search'] ?? $_GET['s'] ?? '';
    return is_string($raw) ? trim(sanitize_text_field(wp_unslash($raw))) : '';
}

function psu_catalog_unit_selection(): string {
    $value = $_GET['unit'] ?? '';
    return is_string($value) ? trim(sanitize_text_field(wp_unslash($value))) : '';
}

/** Presentation aliases only: no volume conversion or writes to Folio/Woo. */
function psu_catalog_unit_label(string $value): string {
    $clean = trim(preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $value));
    if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(мл|л|мг|г|гр|кг|шт)\.?$/ui', $clean, $parts)) {
        return $parts[1] . ' ' . mb_strtolower($parts[2]);
    }
    if (preg_match('/^шт\.?$/ui', $clean)) return 'шт';
    return trim($value);
}

function psu_catalog_unit_options(array $values): array {
    $labels = array_values(array_unique(array_map('psu_catalog_unit_label', $values)));
    usort($labels, static fn($a, $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));
    return $labels;
}

function psu_catalog_unit_aliases(string $unit): array {
    global $wpdb;
    static $groups = null;
    if ($groups === null) {
        // One request-local dictionary, including search-only products and both sync paths.
        $values = $wpdb->get_col("SELECT DISTINCT BINARY TRIM(meta_value) FROM {$wpdb->postmeta}
            WHERE meta_key = '_edin_izmer' AND TRIM(meta_value) <> ''
            UNION SELECT DISTINCT BINARY TRIM(t.name) FROM {$wpdb->terms} t
            INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
            WHERE tt.taxonomy = 'pa_edin_izmer'");
        $groups = [];
        foreach ($values as $value) $groups[psu_catalog_unit_label($value)][] = $value;
    }
    return $groups[psu_catalog_unit_label($unit)] ?? [$unit];
}

/** Column is internal; values are always prepared, never interpolated. */
function psu_catalog_unit_match_sql(string $column, string $unit): string {
    global $wpdb;
    $aliases = psu_catalog_unit_aliases($unit);
    return $wpdb->prepare('BINARY TRIM(' . $column . ') IN (' . implode(',', array_fill(0, count($aliases), '%s')) . ')', ...$aliases);
}

/** $product_id_sql is an internal column expression, never request input. */
function psu_catalog_unit_meta_sql(string $product_id_sql, ?string $unit = null): string {
    global $wpdb;
    $value_sql = $unit === null ? "TRIM(psu_um.meta_value) <> ''"
        : psu_catalog_unit_match_sql('psu_um.meta_value', $unit);
    return "EXISTS (SELECT 1 FROM {$wpdb->postmeta} psu_um
        WHERE psu_um.post_id = {$product_id_sql} AND psu_um.meta_key = '_edin_izmer' AND {$value_sql})";
}

/** Java writes meta; the PHP importer writes the attribute. Prefer nonempty Java meta. */
function psu_catalog_unit_where(string $product_id_sql, string $unit): string {
    global $wpdb;
    $meta = psu_catalog_unit_meta_sql($product_id_sql, $unit);
    $has_meta = psu_catalog_unit_meta_sql($product_id_sql);
    $term_match = psu_catalog_unit_match_sql('psu_un.name', $unit);
    $term =
        "EXISTS (SELECT 1 FROM {$wpdb->term_relationships} psu_ur
         INNER JOIN {$wpdb->term_taxonomy} psu_ut ON psu_ut.term_taxonomy_id = psu_ur.term_taxonomy_id
         INNER JOIN {$wpdb->terms} psu_un ON psu_un.term_id = psu_ut.term_id
         WHERE psu_ur.object_id = {$product_id_sql} AND psu_ut.taxonomy = 'pa_edin_izmer'
         AND {$term_match})";
    return " AND ({$meta} OR (NOT {$has_meta} AND {$term}))";
}

/** Only shared filter dictionaries. Never cache the form, selection, prices or product results. */
final class PSU_Catalog_Filter_Cache {
    private const GROUP = 'psu_catalog_filters';
    private const TAXONOMIES = ['product_cat', 'product_visibility', 'product_brand', 'location', 'pa_edin_izmer'];
    private static bool $dirty = false;

    public static function column(string $sql): array {
        global $wpdb;
        if (self::$dirty) return (array) $wpdb->get_col($sql);
        // Prepared SQL includes category descendants and Woo visibility exclusions.
        $key = md5(implode('|', [get_current_blog_id(), get_locale(), (int) is_search(),
            wp_cache_get_last_changed(self::GROUP), $sql]));
        $values = wp_cache_get($key, self::GROUP);
        if (is_array($values)) return $values;
        $values = $wpdb->get_col($sql);
        if (!$wpdb->last_error && is_array($values) && !self::$dirty) {
            wp_cache_set($key, $values, self::GROUP, 300);
        }
        return (array) $values;
    }

    public static function invalidate(): void {
        // Invalidate once at the start and once after a batch, including any concurrent refills.
        if (self::$dirty) return;
        self::$dirty = true;
        wp_cache_set_last_changed(self::GROUP);
        add_action('shutdown', static function (): void {
            wp_cache_set_last_changed(self::GROUP);
        }, PHP_INT_MAX);
    }

    public static function terms_changed($ids, $taxonomy): void {
        if ($taxonomy === '' || in_array($taxonomy, self::TAXONOMIES, true)) self::invalidate();
    }
}

foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $psu_meta_hook) {
    add_action($psu_meta_hook, static function ($meta_id, $post_id, $key): void {
        if ($key === '_edin_izmer') PSU_Catalog_Filter_Cache::invalidate();
    }, 10, 3);
}
foreach (['added_term_relationship', 'deleted_term_relationships'] as $psu_rel_hook) {
    add_action($psu_rel_hook, static function ($object_id, $ids, $taxonomy): void {
        PSU_Catalog_Filter_Cache::terms_changed($ids, $taxonomy);
    }, 10, 3);
}
add_action('clean_term_cache', [PSU_Catalog_Filter_Cache::class, 'terms_changed'], 10, 2);
add_action('transition_post_status', static function ($new, $old, $post): void {
    if ($post->post_type === 'product' && ($new === 'publish') !== ($old === 'publish')) {
        PSU_Catalog_Filter_Cache::invalidate();
    }
}, 10, 3);
add_action('deleted_post', static function ($id, $post): void {
    if ($post->post_type === 'product') PSU_Catalog_Filter_Cache::invalidate();
}, 10, 2);

/** Read distinct values from both sync paths, without loading products or calling Java. */
function psu_catalog_unit_values(?WP_Term $category = null): array {
    global $wpdb;
    $tax_sql = psu_catalog_filter_scope($category);
    // Materialize the nonempty meta IDs once on the full catalog. Keep indexed
    // per-product probes for narrow branches instead of scanning all unit meta.
    $unit_join = '';
    $missing_meta = 'NOT ' . psu_catalog_unit_meta_sql("{$wpdb->posts}.ID");
    if ($category === null) {
        $unit_join = "LEFT JOIN (SELECT DISTINCT post_id FROM {$wpdb->postmeta}
            WHERE meta_key = '_edin_izmer' AND TRIM(meta_value) <> '') unit_set
            ON unit_set.post_id = {$wpdb->posts}.ID";
        $missing_meta = 'unit_set.post_id IS NULL';
    }
    $scope = "{$wpdb->posts}.post_type = 'product' AND {$wpdb->posts}.post_status = 'publish' {$tax_sql['where']}";
    $values = PSU_Catalog_Filter_Cache::column(
        "SELECT DISTINCT BINARY TRIM(psu_unit.meta_value) AS unit FROM {$wpdb->postmeta} psu_unit
         INNER JOIN {$wpdb->posts} ON {$wpdb->posts}.ID = psu_unit.post_id
         {$tax_sql['join']}
         WHERE psu_unit.meta_key = '_edin_izmer' AND TRIM(psu_unit.meta_value) <> '' AND {$scope}
         UNION
         SELECT DISTINCT BINARY TRIM(psu_un.name) AS unit FROM {$wpdb->term_relationships} psu_ur
         INNER JOIN {$wpdb->term_taxonomy} psu_ut ON psu_ut.term_taxonomy_id = psu_ur.term_taxonomy_id
         INNER JOIN {$wpdb->terms} psu_un ON psu_un.term_id = psu_ut.term_id
         INNER JOIN {$wpdb->posts} ON {$wpdb->posts}.ID = psu_ur.object_id
         {$tax_sql['join']}
         {$unit_join}
         WHERE psu_ut.taxonomy = 'pa_edin_izmer' AND TRIM(psu_un.name) <> '' AND {$missing_meta} AND {$scope}"
    );
    usort($values, static fn($a, $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));
    return $values;
}

function psu_catalog_filter_scope(?WP_Term $category): array {
    global $wpdb;
    $tax_query = [];
    if ($category && $category->taxonomy === 'product_cat') {
        $tax_query[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$category->term_id]];
    }
    $visibility = wc_get_product_visibility_term_ids();
    $excluded = array_filter([$visibility[is_search() ? 'exclude-from-search' : 'exclude-from-catalog'] ?? 0]);
    if (get_option('woocommerce_hide_out_of_stock_items') === 'yes') $excluded[] = $visibility['outofstock'] ?? 0;
    if ($excluded) {
        $tax_query[] = ['taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => $excluded, 'operator' => 'NOT IN'];
    }
    return (new WP_Tax_Query($tax_query))->get_sql($wpdb->posts, 'ID');
}

function psu_catalog_scoped_terms(array $terms, string $taxonomy, ?WP_Term $category, array $selected = []): array {
    global $wpdb;
    $sql = psu_catalog_filter_scope($category);
    $ids = array_map('intval', PSU_Catalog_Filter_Cache::column($wpdb->prepare(
        "SELECT DISTINCT psu_ft.term_id FROM {$wpdb->term_taxonomy} psu_ft
         INNER JOIN {$wpdb->term_relationships} psu_fr ON psu_fr.term_taxonomy_id = psu_ft.term_taxonomy_id
         INNER JOIN {$wpdb->posts} ON {$wpdb->posts}.ID = psu_fr.object_id {$sql['join']}
         WHERE psu_ft.taxonomy = %s AND {$wpdb->posts}.post_type = 'product'
         AND {$wpdb->posts}.post_status = 'publish' {$sql['where']}", $taxonomy)));
    return array_values(array_filter($terms, static fn($term) => in_array((int)$term->term_id, $ids, true) || in_array($term->slug, $selected, true)));
}

add_filter('posts_where', function (string $where, WP_Query $query): string {
    $unit = $query->get('_psu_unit_filter');
    if ((!$query->get('_psu_suggest') && (is_admin() || !$query->is_main_query())) || !is_string($unit) || $unit === '') return $where;
    global $wpdb;
    return $where . psu_catalog_unit_where("{$wpdb->posts}.ID", $unit);
}, 20, 2);

// Carry the selection with this search, not globals: secondary searches must stay unfiltered.
add_filter('relevanssi_search_params', function (array $params, WP_Query $query): array {
    $unit = $query->get('_psu_unit_filter');
    if (($query->get('_psu_suggest') || (!is_admin() && $query->is_main_query())) && is_string($unit) && $unit !== '') {
        if (!is_array($params['post_query'] ?? null)) $params['post_query'] = [];
        $params['post_query']['_psu_unit_filter'] = $unit;
    }
    return $params;
}, 20, 2);
add_filter('relevanssi_post_query_filter', function (string $where, array $post_query): string {
    $unit = $post_query['_psu_unit_filter'] ?? '';
    return is_string($unit) && $unit !== '' ? $where . psu_catalog_unit_where('relevanssi.doc', $unit) : $where;
}, 20, 2);

add_filter('woocommerce_is_filtered', function (bool $filtered): bool {
    return $filtered || !empty($_GET['brand']) || !empty($_GET['location'])
        || !empty($_GET['in_stock']) || psu_catalog_search_text() !== '' || psu_catalog_unit_selection() !== '';
});

function psu_searchable_identifier_meta_keys(): array {
    return [
        '_sku',
        '_gtin',
        '_wc_gtin_code',
        '_global_unique_id',
        '_wpm_gtin_code',
        '_alg_ean',
        '_ean',
        '_sku_gtin',
    ];
}

/** Keep identifier fields indexed regardless of the Relevanssi custom-field mode. */
function psu_add_relevanssi_identifier_meta_keys($fields): array {
    $current = is_array($fields) ? $fields : [];
    return array_values(array_unique(array_merge($current, psu_searchable_identifier_meta_keys())));
}
add_filter('relevanssi_index_custom_fields', 'psu_add_relevanssi_identifier_meta_keys', 20, 2);

function psu_normalize_display_barcode($value): string {
    $barcode = trim((string) $value);
    $length = strlen($barcode);

    if (!preg_match('/^\d+$/', $barcode) || !in_array($length, [8, 12, 13, 14], true)) {
        return '';
    }

    $sum = 0;
    $weight = 3;
    for ($index = $length - 2; $index >= 0; $index--) {
        $sum += ((int) $barcode[$index]) * $weight;
        $weight = $weight === 3 ? 1 : 3;
    }

    $expected_check_digit = (10 - ($sum % 10)) % 10;
    return $expected_check_digit === (int) $barcode[$length - 1] ? $barcode : '';
}

function psu_product_display_barcode(WC_Product $product): string {
    $keys = apply_filters('psu_product_barcode_meta_keys', [
        '_wc_gtin_code',
        '_gtin',
        '_wpm_gtin_code',
        '_alg_ean',
        '_ean',
        '_sku_gtin',
    ]);
    $product_ids = [$product->get_id()];
    if ($product->is_type('variation') && $product->get_parent_id()) {
        $product_ids[] = $product->get_parent_id();
    }

    foreach (array_unique(array_map('intval', $product_ids)) as $product_id) {
        foreach ((array) $keys as $key) {
            $barcode = psu_normalize_display_barcode(get_post_meta($product_id, (string) $key, true));
            if ($barcode !== '') return $barcode;
        }
    }

    return '';
}

add_action('woocommerce_single_product_summary', function () {
    global $product;
    if (!($product instanceof WC_Product)) return;

    $barcode = psu_product_display_barcode($product);
    if ($barcode === '') return;

    echo '<div class="psu-product-barcode">'
        . '<span class="psu-product-barcode__label">Штрихкод:</span>'
        . '<span class="psu-product-barcode__value">' . esc_html($barcode) . '</span>'
        . '</div>';
}, 41);

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('is_product') || !is_product()) return;

    wp_register_style('psu-product-barcode-inline', false);
    wp_enqueue_style('psu-product-barcode-inline');
    wp_add_inline_style('psu-product-barcode-inline', '
        .psu-product-barcode{display:flex;flex-wrap:wrap;align-items:baseline;gap:6px;margin:10px 0 0;font-size:15px;line-height:1.45;color:#333}
        .psu-product-barcode__label{font-weight:600}
        .psu-product-barcode__value{font-variant-numeric:tabular-nums;overflow-wrap:anywhere;user-select:all}
        @media(max-width:480px){
            .single-product .product_title,.single-product .woocommerce-breadcrumb{overflow-wrap:anywhere}
            .psu-product-barcode{width:100%;margin-top:8px;font-size:14px}
        }
    ');
});

/**
 * Cache only the raw equality probes shared by a suggestion and its following GET.
 * Re-resolve parents and all storefront constraints on every request. Never persist
 * customer input, even as a Redis key, or create a transient per search in options.
 */
final class PSU_Identifier_Lookup {
    private const GROUP = 'psu_identifier_candidates';

    public static function changed($meta_id, $post_id, $key): void {
        if (in_array(strtolower((string) $key), psu_searchable_identifier_meta_keys(), true)) {
            wp_cache_set_last_changed(self::GROUP);
        }
    }

    public static function matches(string $needle): array {
        global $wpdb;
        $version = wp_cache_get_last_changed(self::GROUP);
        $key = hash_hmac('sha256', $wpdb->postmeta . '|' . $version . '|' . $needle, wp_salt('nonce'));
        $ids = wp_cache_get($key, self::GROUP);
        if (is_array($ids)) return $ids;
        $ids = self::query($needle);
        if (!$wpdb->last_error) wp_cache_set($key, $ids, self::GROUP, 120);
        return $ids;
    }

    private static function query(string $needle): array {
        global $wpdb;
        // Separate equality probes let MySQL use the meta_key index for each code family.
        $probes = [];
        foreach (psu_searchable_identifier_meta_keys() as $key) {
            $probes[] = $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
                $key, $needle
            );
        }
        $sql = 'SELECT DISTINCT post_id FROM (' . implode(' UNION ALL ', $probes)
            . ') AS identifier_matches LIMIT 50';
        return array_map('intval', (array) $wpdb->get_col($sql));
    }
}
foreach (['added_post_meta','updated_post_meta','deleted_post_meta'] as $psu_identifier_hook) {
    add_action($psu_identifier_hook, [PSU_Identifier_Lookup::class, 'changed'], 10, 3);
}

// Single-site Relevanssi free reads numeric post IDs but its batch loader uses
// "blog|id". Reuse those rows for the current search instead of up to 500 get_post
// round trips. Leave the plugin's own keys, visibility checks and ranking intact.
function psu_catalog_reuse_search_post($post) {
    global $relevanssi_post_array;
    if (($post->post_type ?? '') === 'product' && !isset($relevanssi_post_array[$post->ID])) {
        $relevanssi_post_array[$post->ID] = new WP_Post(sanitize_post(clone $post, 'raw'));
    }
    return $post;
}
add_filter('relevanssi_search_params', static function ($params, WP_Query $query) {
    if (!is_multisite() && !function_exists('relevanssi_premium_get_post')
        && ($query->get('_psu_suggest') || ($query->is_main_query() && $query->get('_psu_catalog_query')))) {
        add_filter('relevanssi_cached_post_object', 'psu_catalog_reuse_search_post', PHP_INT_MAX);
    }
    return $params;
}, 30, 2);
add_filter('relevanssi_hits_filter', static function ($data) {
    remove_filter('relevanssi_cached_post_object', 'psu_catalog_reuse_search_post', PHP_INT_MAX);
    return $data;
}, 1);

function psu_find_exact_identifier_product_ids(string $needle): array {
    $needle = trim($needle);
    if ($needle === '' || strlen($needle) > 128) return [];

    $matched_ids = PSU_Identifier_Lookup::matches($needle);
    $product_ids = [];

    foreach ($matched_ids as $matched_id) {
        $post_type = get_post_type($matched_id);
        if ($post_type === 'product_variation') {
            $matched_id = (int) wp_get_post_parent_id($matched_id);
        }
        if ($matched_id > 0 && get_post_type($matched_id) === 'product') {
            $product_ids[$matched_id] = $matched_id;
        }
    }

    return array_values($product_ids);
}

/**
 * Фильтры для витрин:
 * - ?location=slug1,slug2  (таксономия 'location')
 * - ?in_stock=1            (только в наличии)
 * Unit selection reads both synced storage formats, including in Relevanssi.
 * Woo handles price (?min_price/&max_price) and its native attribute filters.
 */
add_action('pre_get_posts', function(WP_Query $q){
    if (is_admin() || !$q->is_main_query()) return;

    // Витринные контексты Woo
    if (!function_exists('is_woocommerce') ||
        !(is_shop() || is_product_taxonomy() || is_product_category() || is_product_tag() || is_search())) {
        return;
    }

    $q->set('_psu_catalog_query', true);
    $unit = psu_catalog_unit_selection();
    $q->set('_psu_unit_filter', $unit);
    $search = psu_catalog_search_text();
    if ($search !== '') {
        $exact_ids = psu_find_exact_identifier_product_ids($search);
        if ($exact_ids) {
            $q->set('post__in', $exact_ids);
            $q->set('orderby', 'post__in');
            $q->set('_psu_original_search', $search);
            $q->set('s', '');
        }
    }

    // Фильтр по складам: ?location[]=odesa&location[]=kiev1
    if (!apply_filters('pcoe_catalog_draft_mode', false) && !empty($_GET['location'])) {
        $raw_locations = is_array($_GET['location'])
            ? wp_unslash($_GET['location'])
            : explode(',', (string) wp_unslash($_GET['location']));
        $slugs = array_filter(array_map('sanitize_title', $raw_locations));
        if ($slugs) {
            $tax_query = (array) $q->get('tax_query');
            $tax_query[] = [
                'taxonomy' => 'location',
                'field'    => 'slug',
                'terms'    => $slugs,
                'operator' => 'IN',
            ];
            $q->set('tax_query', $tax_query);
        }
    }

    if (!empty($_GET['brand'])) {
        $brand = sanitize_title(wp_unslash($_GET['brand']));
        if ($brand !== '') {
            $tax_query = (array) $q->get('tax_query');
            $tax_query[] = [
                'taxonomy' => 'product_brand',
                'field'    => 'slug',
                'terms'    => [$brand],
            ];
            $q->set('tax_query', $tax_query);
        }
    }

    // Только в наличии: ?in_stock=1
    if (!apply_filters('pcoe_catalog_draft_mode', false) && !empty($_GET['in_stock'])) {
        $meta_query = (array) $q->get('meta_query');
        $meta_query[] = [
            'key'     => '_stock_status',
            'value'   => 'instock',
            'compare' => '=',
        ];
        $q->set('meta_query', $meta_query);
    }

    // На витринах и в поиске — товары
    $q->set('post_type', ['product']);
}, 30);

add_filter('get_search_query', function ($search) {
    global $wp_query;
    if ($wp_query instanceof WP_Query) {
        $original = (string) $wp_query->get('_psu_original_search');
        if ($original !== '') return $original;
    }
    return $search;
});

function psu_catalog_filter_url(): string {
    $category = psu_catalog_category();
    if ($category) {
        $url = get_term_link($category);
        if (!is_wp_error($url)) return $url;
    }
    if (function_exists('is_product_taxonomy') && is_product_taxonomy()) {
        $term = get_queried_object();
        $url = $term instanceof WP_Term ? get_term_link($term) : new WP_Error();
        if (!is_wp_error($url)) return $url;
    }
    if (function_exists('is_shop') && is_shop()) return wc_get_page_permalink('shop');
    return home_url('/');
}

function psu_catalog_category(): ?WP_Term {
    $term = get_queried_object();
    if ($term instanceof WP_Term && $term->taxonomy === 'product_cat') return $term;
    $slug = get_query_var('product_cat');
    if (!is_string($slug) || $slug === '') return null;
    $term = get_term_by('slug', basename($slug), 'product_cat');
    return $term instanceof WP_Term ? $term : null;
}

function psu_render_catalog_filters(): void {
    if (!function_exists('is_woocommerce') || !(is_shop() || is_product_taxonomy() || is_search())) return;

    $selected_locations = [];
    if (!empty($_GET['location'])) {
        $selected_locations = is_array($_GET['location'])
            ? array_map('sanitize_title', wp_unslash($_GET['location']))
            : array_map('sanitize_title', explode(',', (string) wp_unslash($_GET['location'])));
    }

    $locations = get_terms([
        'taxonomy'   => 'location',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ]);
    $brands = psu_catalog_supplier_terms(true);
    if (is_wp_error($locations)) $locations = [];
    if (is_wp_error($brands)) $brands = [];

    $search = psu_catalog_search_text();
    $category = psu_catalog_category();
    $units = psu_catalog_unit_options(psu_catalog_unit_values($category));
    $unit = psu_catalog_unit_label(psu_catalog_unit_selection());
    $brand = isset($_GET['brand']) ? sanitize_title(wp_unslash($_GET['brand'])) : '';
    $locations = psu_catalog_scoped_terms($locations, 'location', $category, $selected_locations);
    $brands = psu_catalog_scoped_terms($brands, 'product_brand', $category, [$brand]);
    if ($brand !== '' && !in_array($brand, wp_list_pluck($brands, 'slug'), true)) {
        $selected_brand = get_term_by('slug', $brand, 'product_brand');
        if ($selected_brand) $brands[] = $selected_brand;
    }
    $min_price = isset($_GET['min_price']) ? wc_format_decimal(wp_unslash($_GET['min_price'])) : '';
    $max_price = isset($_GET['max_price']) ? wc_format_decimal(wp_unslash($_GET['max_price'])) : '';
    $active_filters = (int) ($brand !== '') + (int) ($unit !== '')
        + (apply_filters('pcoe_catalog_draft_mode', false) ? 0 : (int) !empty($selected_locations) + (int) !empty($_GET['in_stock']))
        + (int) ($min_price !== '' || $max_price !== '');
    ?>
    <form class="psu-catalog-filters" method="get" action="<?php echo esc_url(psu_catalog_filter_url()); ?>">
        <input type="hidden" name="psu_filters" value="1">
        <?php if ($category): ?>
            <input type="hidden" name="product_cat" value="<?php echo esc_attr($category->slug); ?>">
            <div class="psu-catalog-filters__category"><?php echo esc_html__('Category', 'psu-search-filters') . ': '; ?><strong><?php echo esc_html($category->name); ?></strong></div>
        <?php endif; ?>
        <div class="psu-catalog-filters__search">
            <label for="psu-catalog-search"><?php esc_html_e('Search products', 'psu-search-filters'); ?></label>
            <input id="psu-catalog-search" type="search" name="catalog_search" value="<?php echo esc_attr($search); ?>" placeholder="<?php echo esc_attr__('Name, SKU or barcode', 'psu-search-filters'); ?>">
            <?php if (!$category): ?><input type="hidden" name="post_type" value="product"><?php endif; ?>
        </div>

        <details class="psu-catalog-filters__advanced">
            <summary><?php esc_html_e('Additional filters', 'psu-search-filters'); ?><?php if ($active_filters): ?> <span class="psu-catalog-filters__count"><?php echo esc_html(sprintf(__('%d active', 'psu-search-filters'), $active_filters)); ?></span><?php endif; ?></summary>
            <div class="psu-catalog-filters__advanced-fields">
        <label class="psu-catalog-filters__field">
            <span><?php esc_html_e('Supplier', 'psu-search-filters'); ?></span>
            <select name="brand">
                <option value=""><?php esc_html_e('All suppliers', 'psu-search-filters'); ?></option>
                <?php foreach ($brands as $brand_term): ?>
                    <option value="<?php echo esc_attr($brand_term->slug); ?>" <?php selected($brand, $brand_term->slug); ?>><?php echo esc_html($brand_term->name); ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <label class="psu-catalog-filters__field">
            <span><?php esc_html_e('Unit of measure', 'psu-search-filters'); ?></span>
            <select name="unit">
                <option value=""><?php esc_html_e('All units', 'psu-search-filters'); ?></option>
                <?php if ($unit !== '' && !in_array($unit, $units, true)): ?>
                    <option value="<?php echo esc_attr($unit); ?>" selected><?php echo esc_html($unit); ?></option>
                <?php endif; ?>
                <?php foreach ($units as $unit_value): ?>
                    <option value="<?php echo esc_attr($unit_value); ?>" <?php selected($unit, $unit_value); ?>><?php echo esc_html($unit_value); ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <fieldset class="psu-catalog-filters__locations">
            <legend><?php esc_html_e('Warehouses', 'psu-search-filters'); ?></legend>
            <?php foreach ($locations as $location): ?>
                <label><input type="checkbox" name="location[]" value="<?php echo esc_attr($location->slug); ?>" <?php checked(in_array($location->slug, $selected_locations, true)); ?>> <span><?php echo esc_html($location->name); ?></span></label>
            <?php endforeach; ?>
        </fieldset>

        <label class="psu-catalog-filters__stock"><input type="checkbox" name="in_stock" value="1" <?php checked(!empty($_GET['in_stock'])); ?>> <span><?php esc_html_e('In stock only', 'psu-search-filters'); ?></span></label>

        <div class="psu-catalog-filters__price">
            <span><?php esc_html_e('Price', 'psu-search-filters'); ?></span>
            <input type="number" min="0" step="0.01" name="min_price" value="<?php echo esc_attr($min_price); ?>" placeholder="<?php echo esc_attr__('From', 'psu-search-filters'); ?>">
            <input type="number" min="0" step="0.01" name="max_price" value="<?php echo esc_attr($max_price); ?>" placeholder="<?php echo esc_attr__('To', 'psu-search-filters'); ?>">
        </div>

            </div>
        </details>
        <?php $page_size = function_exists('psufp_explicit_per_page') ? psufp_explicit_per_page() : []; ?>
        <?php if ($page_size): ?><input type="hidden" name="<?php echo esc_attr($page_size[0]); ?>" value="<?php echo esc_attr($page_size[1]); ?>"><?php endif; ?>
        <?php if (isset($_GET['orderby'])): ?><input type="hidden" name="orderby" value="<?php echo esc_attr(sanitize_key(wp_unslash($_GET['orderby']))); ?>"><?php endif; ?>
        <div class="psu-catalog-filters__actions">
            <button type="submit"><?php esc_html_e('Apply filters', 'psu-search-filters'); ?></button>
            <a href="<?php echo esc_url(psu_catalog_clear_filters_url()); ?>"><?php esc_html_e('Reset', 'psu-search-filters'); ?></a>
        </div>
    </form>
    <script>
    (function () {
        const form = document.currentScript.previousElementSibling;
        const panel = form.querySelector('.psu-catalog-filters__advanced');
        form.addEventListener('invalid', function (event) {
            if (panel.contains(event.target)) panel.open = true;
        }, true);
    })();
    </script>
    <?php psu_render_active_filters();
}

/** Applied URL state, not unsaved form edits. Never carry page numbers or action parameters. */
function psu_catalog_filter_state(): array {
    $state = ['psu_filters'=>'1'];
    foreach (['brand','unit','min_price','max_price','orderby','pp','per_page'] as $key) {
        if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
            $value = trim(sanitize_text_field(wp_unslash((string)$_GET[$key])));
            if ($value !== '') $state[$key] = $value;
        }
    }
    $search = psu_catalog_search_text();
    if ($search !== '') $state['catalog_search'] = $search;
    if (!apply_filters('pcoe_catalog_draft_mode', false) && !empty($_GET['in_stock'])) $state['in_stock'] = '1';
    $locations = apply_filters('pcoe_catalog_draft_mode', false) ? [] : ($_GET['location'] ?? []);
    if (is_string($locations)) $locations = explode(',', $locations);
    if (is_array($locations)) {
        $locations = array_values(array_unique(array_filter(array_map('sanitize_title', wp_unslash(array_filter($locations, 'is_scalar'))))));
        if ($locations) $state['location'] = $locations;
    }
    $category = psu_catalog_category();
    if ($category) $state['product_cat'] = $category->slug;
    else $state['post_type'] = 'product';
    return $state;
}

function psu_catalog_clear_filters_url(): string {
    return add_query_arg(array_intersect_key(psu_catalog_filter_state(), array_flip(['orderby','pp','per_page'])), psu_catalog_filter_url());
}

function psu_catalog_active_filters(): array {
    $state = psu_catalog_filter_state();
    $chips = [];
    foreach (['catalog_search','unit','brand','in_stock','min_price','max_price'] as $key) {
        if (!isset($state[$key])) continue;
        $value = $state[$key];
        if ($key === 'unit') $label = psu_catalog_unit_label($value);
        elseif ($key === 'in_stock') $label = __('In stock only', 'psu-search-filters');
        elseif ($key === 'brand') {
            $term = get_term_by('slug', $value, 'product_brand');
            $label = sprintf(__('Supplier: %s', 'psu-search-filters'), $term ? $term->name : $value);
        } elseif ($key === 'catalog_search') $label = sprintf(__('Search: %s', 'psu-search-filters'), $value);
        else $label = sprintf(__($key === 'min_price' ? 'Price from: %s' : 'Price to: %s', 'psu-search-filters'), $value . ' ' . html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'));
        $remaining = $state; unset($remaining[$key]);
        $chips[] = ['key'=>$key,'label'=>$label,'url'=>add_query_arg($remaining, psu_catalog_filter_url())];
    }
    foreach ($state['location'] ?? [] as $slug) {
        $term = get_term_by('slug', $slug, 'location');
        $remaining = $state;
        $remaining['location'] = array_values(array_diff($remaining['location'], [$slug]));
        if (!$remaining['location']) unset($remaining['location']);
        $chips[] = ['key'=>'location','label'=>sprintf(__('Warehouse: %s', 'psu-search-filters'), $term ? $term->name : $slug),
            'url'=>add_query_arg($remaining, psu_catalog_filter_url())];
    }
    return $chips;
}

function psu_render_active_filters(): void {
    $chips = psu_catalog_active_filters();
    if (!$chips) return;
    echo '<nav class="psu-active-filters" aria-label="' . esc_attr__('Selected filters', 'psu-search-filters') . '">';
    echo '<strong>' . esc_html__('Selected:', 'psu-search-filters') . '</strong><ul>';
    foreach ($chips as $chip) {
        echo '<li><a data-filter="' . esc_attr($chip['key']) . '" href="' . esc_url($chip['url']) . '" aria-label="'
            . esc_attr(sprintf(__('Remove filter: %s', 'psu-search-filters'), $chip['label'])) . '"><span>'
            . esc_html($chip['label']) . '</span><span aria-hidden="true">&times;</span></a></li>';
    }
    echo '</ul><a class="psu-active-filters__clear" href="' . esc_url(psu_catalog_clear_filters_url()) . '">'
        . esc_html__('Clear all', 'psu-search-filters') . '</a></nav>';
}
// The archive header runs even on empty results: one form before title/description.
add_action('woocommerce_shop_loop_header', 'psu_render_catalog_filters', 5);

function psu_render_catalog_pagination(): void {
    if (wc_get_loop_prop('is_shortcode') || !woocommerce_products_will_display()) return;
    $total = max(1, (int) wc_get_loop_prop('total_pages'));
    $current = max(1, (int) wc_get_loop_prop('current_page'));
    echo '<div class="psu-catalog-pagination"><p>' . esc_html(sprintf(
        __('Page %1$d of %2$d', 'psu-search-filters'), $current, $total
    )) . '</p>';
    woocommerce_pagination();
    echo '</div>';
}

add_action('wp', function (): void {
    if (!function_exists('is_shop') || !(is_shop() || is_product_taxonomy() || is_search())) return;
    remove_action('woocommerce_after_shop_loop', 'woocommerce_pagination', 10);
    add_action('woocommerce_before_shop_loop', 'psu_render_catalog_pagination', 35);
    add_action('woocommerce_after_shop_loop', 'psu_render_catalog_pagination', 10);
});

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('is_woocommerce') || !(is_shop() || is_product_taxonomy() || is_search())) return;

    wp_register_style('psu-search-filters-inline', false);
    wp_enqueue_style('psu-search-filters-inline');
    wp_add_inline_style('psu-search-filters-inline', '
        .psu-catalog-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:12px;align-items:end;margin:18px 0 22px;padding:14px;border:1px solid #d8d8d8;background:#fff}
        .psu-catalog-filters label,.psu-catalog-filters fieldset,.psu-catalog-filters__price{margin:0}
        .psu-catalog-filters label>span,.psu-catalog-filters legend,.psu-catalog-filters__price>span{display:block;margin-bottom:5px;font-size:13px;font-weight:600}
        .psu-catalog-filters input[type="search"],.psu-catalog-filters input[type="number"],.psu-catalog-filters select{width:100%;min-height:40px;margin:0}
        .psu-catalog-filters select{font-size:14px;padding:8px 10px}
        .psu-catalog-filters__locations{display:flex;min-width:0;padding:0;border:0;gap:10px;flex-wrap:wrap}
        .psu-catalog-filters__locations legend{width:100%}
        .psu-catalog-filters__locations label,.psu-catalog-filters__stock{display:flex;align-items:center;gap:6px;min-height:40px}
        .psu-catalog-filters__locations label>span,.psu-catalog-filters__stock>span{display:inline;margin:0;font-weight:400}
        .psu-catalog-filters__price{display:grid;grid-template-columns:1fr 1fr;gap:8px}
        .psu-catalog-filters__price>span{grid-column:1/-1}
        .psu-catalog-filters__category{grid-column:1/-1;font-size:13px;color:#555}
        .psu-catalog-filters>*{min-width:0}
        .psu-catalog-filters__advanced{grid-column:1/-1;min-width:0}
        .psu-catalog-filters__advanced>summary{display:list-item;list-style-position:inside;cursor:pointer;min-height:44px;padding:10px 0;font-weight:600;color:#28644c}
        .psu-catalog-filters__advanced>summary:focus-visible{outline:2px solid #28644c;outline-offset:2px}
        .psu-catalog-filters__count{font-size:12px;font-weight:400;margin-left:6px}
        .psu-catalog-filters__advanced-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:12px;align-items:end}
        @media(min-width:769px){.psu-catalog-filters__search{grid-column:1/-1}}
        @media(max-width:768px){
            .psu-catalog-filters{grid-template-columns:1fr;gap:6px;margin:10px 0 14px;padding:10px}
            .psu-catalog-filters__advanced>summary{display:list-item;list-style-position:inside}
            .psu-catalog-filters__advanced-fields{grid-template-columns:1fr;gap:10px;padding:6px 0 12px}
            .psu-catalog-filters input[type="search"],.psu-catalog-filters input[type="number"],.psu-catalog-filters select{font-size:16px;min-height:44px}
        }
        .psu-catalog-filters__actions{grid-column:1/-1;display:flex;justify-content:flex-end;align-items:center;gap:10px;flex-wrap:wrap}
        .psu-catalog-filters__actions button{min-height:36px;margin:0;padding:7px 12px;border:1px solid #28644c;border-radius:4px;background:#28644c;color:#fff;font-size:13px;line-height:20px;font-weight:600;white-space:nowrap;cursor:pointer}
        .psu-catalog-filters__actions button:hover{background:#1d4b39}
        .psu-catalog-filters__actions button:focus-visible{outline:2px solid #28644c;outline-offset:3px}
        .psu-catalog-filters__actions a{font-size:13px}
        .psu-active-filters{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 18px;font-size:13px;min-width:0}
        .psu-active-filters ul{display:contents;list-style:none;margin:0;padding:0}
        .psu-active-filters li{display:flex;max-width:100%;margin:0;min-width:0}
        .psu-active-filters li a{display:flex;align-items:center;gap:10px;min-height:44px;max-width:100%;padding:6px 10px;border:1px solid #b8ccc2;border-radius:4px;background:#edf5f1;color:#224f3d;text-decoration:none}
        .psu-active-filters li a>span:first-child{min-width:0;overflow-wrap:anywhere}
        .psu-active-filters li a>span:last-child{flex:none;font-size:20px;line-height:1}
        .psu-active-filters a:hover{background:#dfeee6}
        .psu-active-filters a:focus-visible{outline:2px solid #28644c;outline-offset:2px}
        .psu-active-filters__clear{padding:10px 4px;min-height:44px}
        .psu-expanded-subcategories{padding-bottom:18px;border-bottom:1px solid #ddd}
        .psu-catalog-pagination{clear:both;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px 16px;margin:16px 0;width:100%}
        .psu-catalog-pagination>p{margin:0;font-size:14px;font-weight:600}
        .woocommerce .psu-catalog-pagination nav.woocommerce-pagination{display:block;margin:0;max-width:100%}
        .woocommerce .psu-catalog-pagination ul.page-numbers{display:flex;flex-wrap:wrap;border:0;margin:0;gap:4px;white-space:normal}
        .woocommerce .psu-catalog-pagination ul.page-numbers li{border:0;float:none}
        .woocommerce .psu-catalog-pagination ul.page-numbers li a,.woocommerce .psu-catalog-pagination ul.page-numbers li span{min-width:36px;min-height:36px;display:flex;align-items:center;justify-content:center;border:1px solid #ddd;border-radius:4px;padding:6px;font-size:14px}
        .woocommerce .psu-catalog-pagination ul.page-numbers li .current{background:#28644c;border-color:#28644c;color:#fff}
        @media(max-width:600px){.psu-catalog-filters{grid-template-columns:1fr}.psu-catalog-filters__actions{justify-content:flex-start}.psu-catalog-filters__actions button{min-height:44px}}
    ');
});

/**
 * Reindex products after searchable identifiers are written after post save.
 *
 * External imports often create the post first and add `_sku` afterwards,
 * which is too late for Relevanssi's wp_after_insert_post index update.
 */
function psu_queue_relevanssi_product_reindex($meta_id, int $object_id, string $meta_key, $meta_value): void {
    if (!in_array($meta_key, array_merge(psu_searchable_identifier_meta_keys(), ['_ms_hash']), true)) {
        return;
    }

    if (!in_array(get_post_type($object_id), ['product', 'product_variation'], true)) {
        return;
    }

    static $post_ids = [];
    static $shutdown_registered = false;

    $post_ids[$object_id] = true;

    if ($shutdown_registered) {
        return;
    }

    $shutdown_registered = true;
    add_action('shutdown', function () use (&$post_ids): void {
        if (!function_exists('relevanssi_insert_edit')) {
            return;
        }

        foreach (array_keys($post_ids) as $post_id) {
            relevanssi_insert_edit((int) $post_id);
        }
    }, 20);
}
add_action('added_post_meta', 'psu_queue_relevanssi_product_reindex', 10, 4);
add_action('updated_post_meta', 'psu_queue_relevanssi_product_reindex', 10, 4);
add_action('deleted_post_meta', 'psu_queue_relevanssi_product_reindex', 10, 4);

// Подсветка поисковых слов в заголовках (клиент-сайд, только на страницах поиска)
add_action('wp_footer', function () {
    if (!is_search()) return;

    $q = isset($_GET['s']) ? (string) $_GET['s'] : '';
    if ($q === '') return;

    // Передадим запрос в JS как JSON (безопасно)
    ?>
    <script>
    (function(){
      try {
        var q = <?php echo wp_json_encode($q); ?>;
        q = (q || '').trim();
        if (!q) return;

        // Разбиваем запрос на слова, длинные — первыми (лучше подсветка)
        var terms = q.split(/\s+/).filter(Boolean).sort(function(a,b){return b.length - a.length;});

        var titles = document.querySelectorAll('.woocommerce-loop-product__title');
        var esc = function(s){ return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); };

        titles.forEach(function(el){
          var html = el.innerHTML; // уже безопасный текст из PHP (esc_html)
          terms.forEach(function(t){
            var rx = new RegExp('(' + esc(t) + ')', 'gi');
            html = html.replace(rx, '<span class="relevanssi-query-term">$1</span>');
          });
          el.innerHTML = html;
        });
      } catch(e) { /* тихо игнорируем */ }
    })();
    </script>
    <?php
});
