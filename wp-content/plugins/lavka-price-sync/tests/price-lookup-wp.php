<?php
// Require after WP, WooCommerce and Lavka have loaded in an empty, disposable CLI fixture.
if (PHP_SAPI !== 'cli' || !defined('KREUL_PRICE_FIXTURE') || KREUL_PRICE_FIXTURE !== true
    || !defined('DB_NAME') || DB_NAME !== 'kreul_price_fixture'
    || !defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON
    || !defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL) {
    throw new RuntimeException('Refusing to run outside the isolated price fixture');
}

(static function () {
    global $wpdb, $wp_the_query;
    $check = static function ($condition, string $label): void {
        if (!$condition) throw new RuntimeException("Price index test failed: $label");
    };
    $check($wpdb->get_var('SELECT DATABASE()') === 'kreul_price_fixture', 'database');
    $check((string)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}
        WHERE post_type IN ('product','product_variation')") === '0', 'empty catalogue');
    $lookup = $wpdb->wc_product_meta_lookup;
    $check((string)$wpdb->get_var("SELECT COUNT(*) FROM $lookup") === '0', 'empty lookup');
    $check(function_exists('lps_apply_prices_multi') && did_action('woocommerce_init')
        && WC()->query instanceof WC_Query && $wp_the_query instanceof WP_Query, 'Woo boot');
    add_filter('pre_http_request', static fn() => new WP_Error('fixture_offline'), PHP_INT_MAX);

    $make = static function (string $sku, string $price): int {
        $product = new WC_Product_Simple();
        $product->set_name($sku);
        $product->set_sku($sku);
        $product->set_status('publish');
        $product->set_regular_price($price);
        $product->set_price($price);
        $product->set_manage_stock(true);
        $product->update_meta_data('_wpc_price_role_partner', '77.25');
        $id = $product->save();
        wc_update_product_stock($product, 7, 'set');
        return $id;
    };
    $id = $make('FIX-PRICE', '99');
    $control = $make('FIX-CONTROL', '870');
    $check($id > 0 && $control > $id, 'simple products created');

    $read = static function (int $pid) use ($wpdb, $lookup, $check): array {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $lookup WHERE product_id=%d", $pid), ARRAY_A);
        $check(is_array($row), 'lookup row exists');
        return $row;
    };
    $initial = $read($id);
    $untouched = $read($control);
    $check($initial['sku'] === 'FIX-PRICE', 'seed SKU');
    $check((float)$initial['stock_quantity'] === 7.0 && (float)get_post_meta($id,'_stock',true) === 7.0, 'seed stock=' . ($initial['stock_quantity'] ?? 'NULL') . ' meta=' . get_post_meta($id,'_stock',true));
    $verify = static function (float $price, float $indexed) use ($id, $control, $read, $initial, $untouched, $check) {
        foreach (['_regular_price', '_price'] as $key) {
            $raw = get_post_meta($id, $key, true);
            $check(is_numeric($raw) && (float)$raw === $price, "metadata $key");
        }
        $check(get_post_meta($id, '_wpc_price_role_partner', true) === '77.25', 'role preserved');
        $row = $read($id);
        foreach (['min_price', 'max_price'] as $key) {
            $check(is_numeric($row[$key]) && (float)$row[$key] === $indexed, "$key expected $indexed");
            unset($row[$key]);
        }
        $check($row === array_intersect_key($initial, $row), 'all other lookup fields preserved');
        $check($read($control) === $untouched, 'control product unchanged');
    };
    $sync = static function (?float $price, bool $dry = false) {
        lps_apply_prices_multi([['sku' => 'FIX-PRICE', 'retail' => $price, 'roles' => []]], $dry);
    };
    // Let Woo itself build the range predicate and sort order.
    $range = static function (int $min, int $max) use ($wpdb, $wp_the_query, $check): array {
        $saved = $_GET;
        try {
            $_GET = ['min_price' => (string)$min, 'max_price' => (string)$max];
            $args = WC()->query->price_filter_post_clauses(['join' => '', 'where' => ''], $wp_the_query);
            $args = WC()->query->order_by_price_asc_post_clauses($args);
            $ids = $wpdb->get_col("SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} {$args['join']}
                WHERE post_type='product' AND post_status='publish' {$args['where']} ORDER BY {$args['orderby']}");
            $check(!$wpdb->last_error && $args['where'] !== '', 'Woo filter query executed');
            return array_map('intval', $ids);
        } finally {
            $_GET = $saved;
        }
    };

    $verify(99, 99);
    $sync(123.45);
    $verify(123.45, 123.45);
    $sync(2051);
    $verify(2051, 2051);
    foreach ([0, 824] as $stale) {
        $check($wpdb->update($lookup, ['min_price' => $stale, 'max_price' => $stale],
            ['product_id' => $id]) === 1, 'seed stale index');
        $check($range(1000, 2500) === [], 'stale row misses expensive range');
        if (!$stale) $check($range(0, 1) === [$id], 'reproduced false low-price hit');
        $sync(55, true);
        $verify(2051, $stale);
        $sync(null);
        $verify(2051, $stale);
        $sync(2051);
        $verify(2051, 2051);
        $check($range(0, 1) === [] && $range(1000, 2500) === [$id], 'repaired ranges');
        $check($range(0, 2500) === [$control, $id], 'ascending price');
    }
    $sync(0);
    $verify(0, 0);
    $check($range(0, 1) === [$id] && $range(0, 2500) === [$id, $control], 'real zero price');
    echo "PASS: retail, decimals, stale replay (0/824), dry, null, zero, stock, SKU, role, ranges, ASC\n";
})();
