<?php
/*
Plugin Name: Stock Locations UI
Description: Helpers and UI for per-location stock display/allocation. Reads _pc_alloc_plan and renders compact stock panels.
Version: 1.2.0
Author: PaintCore
Text Domain: stock-locations-ui
Domain Path: /languages
*/
if (!defined('ABSPATH')) exit;

/**
 * Read allocation plan from order item meta.
 * Returns array like [term_id => qty] with positive integers.
 */
if (!function_exists('pc_get_order_item_plan')) {
    function pc_get_order_item_plan(\WC_Order_Item_Product $item): array {
        $plan = $item->get_meta('_pc_alloc_plan', true);

        $out = [];
        foreach ((array) $plan as $tid => $q) {
            $tid = (int)$tid;
            $q   = (int)$q;
            if ($tid > 0 && $q > 0) {
                $out[$tid] = $q;
            }
        }
        return $out;
    }
}

/**
 * Turn plan [term_id => qty] into "Kyiv — 2, Odesa — 1".
 * Uses taxonomy `location` term names. Sorts by qty desc.
 */
if (!function_exists('pc_humanize_alloc_plan')) {
    function pc_humanize_alloc_plan(array $plan): string {
        if (empty($plan)) return '';

        // term_id => name dictionary
        $dict = [];
        $terms = get_terms([
            'taxonomy'   => 'location',
            'hide_empty' => false,
        ]);
        if (!is_wp_error($terms) && $terms) {
            foreach ($terms as $t) {
                $dict[(int)$t->term_id] = (string)$t->name;
            }
        }

        arsort($plan, SORT_NUMERIC);

        $parts = [];
        foreach ($plan as $tid => $q) {
            $name = $dict[(int)$tid] ?? ('#' . (int)$tid);
            $parts[] = $name . ' — ' . (int)$q;
        }

        return implode(', ', $parts);
    }
}

/** ========================= UI LABELS =========================
 *  Can be overridden in wp-config.php via constants:
 *    SLU_LBL_FROM, SLU_LBL_OTHERS, SLU_LBL_TOTAL, SLU_LBL_ALLOCATION, SLU_LBL_IN_CART
 *  or via filter: add_filter('slu_ui_labels', fn($L)=>...)
 */
function slu_labels(): array {
    $L = [
        'from'       => defined('SLU_LBL_FROM')       ? SLU_LBL_FROM       : __('From stock', 'stock-locations-ui'),
        'others'     => defined('SLU_LBL_OTHERS')     ? SLU_LBL_OTHERS     : __('Other loc.', 'stock-locations-ui'),
        'total'      => defined('SLU_LBL_TOTAL')      ? SLU_LBL_TOTAL      : __('Total', 'stock-locations-ui'),
        'allocation' => defined('SLU_LBL_ALLOCATION') ? SLU_LBL_ALLOCATION : __('Allocation', 'stock-locations-ui'),
        'in_cart'    => defined('SLU_LBL_IN_CART')    ? SLU_LBL_IN_CART    : __('In cart', 'stock-locations-ui'),
    ];
    return apply_filters('slu_ui_labels', $L);
}

/** ========================= HELPERS ========================= */

if (!function_exists('slu_get_primary_location_term_id')) {
    function slu_get_primary_location_term_id($product_id){
        // Product-specific warehouse priority is intentionally disabled.
        // Every product follows the shared `slw_location_priority` order.
        return 0;
    }
}

if (!function_exists('slu_total_available_qty')) {
    /** Woo's corrected total, or valid locations when the aggregate is missing. */
    function slu_total_available_qty(WC_Product $product): int {
        $id = (int) $product->get_id();
        if (pc_stock_sale_blocked($id)) return 0;
        $qty = pc_stock_corrected_total($product) ?? get_post_meta($id, '_stock', true);
        if (is_numeric($qty)) return max(0, (int) round((float) $qty));
        $balances = pc_stock_location_quantities($id);
        if (!$balances && $product->is_type('variation') && $product->get_manage_stock() === 'parent') {
            $balances = pc_stock_location_quantities((int) $product->get_parent_id());
        }
        return (int) round(pc_stock_positive_total($balances));
    }
}

// available to add = total stock minus quantity already in cart
if (!function_exists('slu_available_for_add')) {
    function slu_available_for_add(WC_Product $product): int {
        if (function_exists('pc_alloc_allows_multiple_locations') && !pc_alloc_allows_multiple_locations()) {
            return pc_retail_available_qty($product, (int) pc_get_alloc_pref()['term_id']);
        }
        $pref = function_exists('pc_get_alloc_pref') ? pc_get_alloc_pref() : [];
        $total = ($pref['mode'] ?? '') === 'single' && function_exists('pc_build_alloc_plan')
            ? array_sum(pc_build_alloc_plan($product, PHP_INT_MAX, $pref))
            : slu_total_available_qty($product);
        $in_cart = slu_cart_qty_for_product($product);
        return max(0, (int)$total - (int)$in_cart);
    }
}

if (!function_exists('slu_cart_qty_for_product')) {
    /** how many of this product/variation are already in the cart */
    function slu_cart_qty_for_product(WC_Product $product): int{
        $pid = (int)$product->get_id();
        $vid = $product->is_type('variation') ? $pid : 0;
        $sum = 0;
        if (WC()->cart) {
            foreach (WC()->cart->get_cart() as $item) {
                $p = (int)($item['product_id'] ?? 0);
                $v = (int)($item['variation_id'] ?? 0);
                if ($p === $pid && $v === $vid) $sum += (int)($item['quantity'] ?? 0);
            }
        }
        return $sum;
    }
}

if (!function_exists('slu_collect_location_stocks_for_product')) {
    /** collect “name — qty” across all locations attached to the product */
    function slu_collect_location_stocks_for_product(WC_Product $product): array{
        $cache_key = (int) $product->get_id();
        if (pc_stock_sale_blocked($cache_key)) return [];
        if (isset($GLOBALS['slu_location_stock_request_cache'][$cache_key])) {
            return $GLOBALS['slu_location_stock_request_cache'][$cache_key];
        }

        $result   = [];
        $term_ids = wp_get_object_terms($product->get_id(), 'location', ['fields'=>'ids','hide_empty'=>false]);
        if (is_wp_error($term_ids)) $term_ids = [];

        if (empty($term_ids)) {
            $term_ids = get_terms(['taxonomy'=>'location','fields'=>'ids','hide_empty'=>false]);
            if (is_wp_error($term_ids)) $term_ids = [];
        }
        if (empty($term_ids)) {
            $GLOBALS['slu_location_stock_request_cache'][$cache_key] = $result;
            return $result;
        }

        $is_var    = $product->is_type('variation');
        $parent_id = $is_var ? (int)$product->get_parent_id() : 0;

        foreach ($term_ids as $tid) {
            $tid = (int)$tid;
            $meta_key = '_stock_at_'.$tid;
            $qty = get_post_meta($product->get_id(), $meta_key, true);
            if (($qty === '' || $qty === null) && $is_var && $parent_id) {
                $qty = get_post_meta($parent_id, $meta_key, true);
            }
            $qty = ($qty === '' || $qty === null) ? null : (int)$qty;
            if ($qty === null) continue;

            $term = get_term($tid, 'location');
            if (!$term || is_wp_error($term)) continue;

            $result[$tid] = ['name'=>$term->name, 'qty'=>$qty];
        }
        $GLOBALS['slu_location_stock_request_cache'][$cache_key] = $result;
        return $result;
    }
}

if (!function_exists('slu_prime_location_stock_caches_for_cart')) {
    /** Prime product meta and taxonomy caches in batches before cart validation. */
    function slu_prime_location_stock_caches_for_cart($cart): void {
        static $primed = false;
        if ($primed || !($cart instanceof WC_Cart) || $cart->is_empty()) return;

        $product_ids = [];
        foreach ($cart->get_cart() as $item) {
            $product_id = (int) ($item['product_id'] ?? 0);
            $variation_id = (int) ($item['variation_id'] ?? 0);
            if ($product_id > 0) $product_ids[$product_id] = $product_id;
            if ($variation_id > 0) $product_ids[$variation_id] = $variation_id;
        }
        if (!$product_ids) return;

        $ids = array_values($product_ids);
        update_meta_cache('post', $ids);
        update_object_term_cache($ids, 'product');

        $location_ids = get_terms([
            'taxonomy'   => 'location',
            'fields'     => 'ids',
            'hide_empty' => false,
        ]);
        if (!is_wp_error($location_ids) && $location_ids) {
            _prime_term_caches(array_map('intval', $location_ids), true);
        }

        $primed = true;
    }
}
add_action('woocommerce_cart_loaded_from_session', 'slu_prime_location_stock_caches_for_cart', 5);

if (!function_exists('slu_clear_location_stock_request_cache')) {
    function slu_clear_location_stock_request_cache(int $object_id): void {
        unset($GLOBALS['slu_location_stock_request_cache'][$object_id]);

        $parent_id = (int) wp_get_post_parent_id($object_id);
        if ($parent_id > 0) {
            unset($GLOBALS['slu_location_stock_request_cache'][$parent_id]);
        }
    }
}

add_action('added_post_meta', function ($meta_id, $object_id, $meta_key): void {
    if (strpos((string) $meta_key, '_stock_at_') === 0) {
        slu_clear_location_stock_request_cache((int) $object_id);
    }
}, 10, 3);
add_action('updated_post_meta', function ($meta_id, $object_id, $meta_key): void {
    if (strpos((string) $meta_key, '_stock_at_') === 0) {
        slu_clear_location_stock_request_cache((int) $object_id);
    }
}, 10, 3);
add_action('deleted_post_meta', function ($meta_ids, $object_id, $meta_key): void {
    if (strpos((string) $meta_key, '_stock_at_') === 0) {
        slu_clear_location_stock_request_cache((int) $object_id);
    }
}, 10, 3);

if (!function_exists('slu_order_location_stocks_by_global_priority')) {
    /**
     * Apply the one global warehouse order shared by every product.
     * Lower `slw_location_priority` values are processed first.
     */
    function slu_order_location_stocks_by_global_priority(array $stocks): array {
        static $priorities = [];

        uksort($stocks, static function($left_id, $right_id) use (&$priorities): int {
            $left_id  = (int) $left_id;
            $right_id = (int) $right_id;

            foreach ([$left_id, $right_id] as $term_id) {
                if (!array_key_exists($term_id, $priorities)) {
                    $raw = get_term_meta($term_id, 'slw_location_priority', true);
                    $priorities[$term_id] = ($raw !== '' && is_numeric($raw))
                        ? (int) $raw
                        : PHP_INT_MAX;
                }
            }

            $by_priority = $priorities[$left_id] <=> $priorities[$right_id];
            return $by_priority !== 0 ? $by_priority : ($left_id <=> $right_id);
        });

        return $stocks;
    }
}

if (!function_exists('slu_render_other_locations_line')) {
    function slu_render_other_locations_line(WC_Product $product): string{
        $primary = slu_get_primary_location_term_id($product->get_id());
        $all     = slu_collect_location_stocks_for_product($product);
        if (empty($all)) return '';
        $parts = [];
        foreach ($all as $tid=>$row) {
            if ($primary && (int)$tid === (int)$primary) continue;
            if ((int)$row['qty'] <= 0) continue;
            $parts[] = esc_html($row['name']).' — '.(int)$row['qty'];
        }
        return $parts ? implode(', ', $parts) : '';
    }
}

if (!function_exists('slu_render_primary_location_line')) {
    function slu_render_primary_location_line(WC_Product $product): string{
        $primary = slu_get_primary_location_term_id($product->get_id());
        if (!$primary) return '';
        $meta_key = '_stock_at_'.(int)$primary;
        $qty = get_post_meta($product->get_id(), $meta_key, true);
        if (($qty === '' || $qty === null) && $product->is_type('variation')) {
            $parent_id = $product->get_parent_id();
            if ($parent_id) $qty = get_post_meta($parent_id, $meta_key, true);
        }
        $qty  = ($qty === '' || $qty === null) ? null : (int)$qty;
        $term = get_term($primary, 'location');
        if (!$term || is_wp_error($term)) return '';
        return esc_html($term->name).( $qty !== null ? ' — '.(int)$qty : '' );
    }
}

// Build and order locations for preferred mode
function pc_build_stock_view(WC_Product $product): array {
    if (!function_exists('slu_collect_location_stocks_for_product')) {
        return ['mode'=>'auto','preferred'=>null,'primary'=>null,'ordered'=>[], 'sum'=>0];
    }
    $all = (array) slu_collect_location_stocks_for_product($product);

    // hide zero-qty locations
    $all = array_filter($all, static function($row){
        return (int)($row['qty'] ?? 0) > 0;
    });

    $sum = 0; foreach ($all as $row) $sum += (int)($row['qty'] ?? 0);

    $pref = function_exists('pc_get_alloc_pref') ? pc_get_alloc_pref() : ['mode'=>'auto','term_id'=>0];
    $mode = $pref['mode'];
    $sel  = (int)($pref['term_id'] ?? 0);

    // single: only the chosen location
    if ($mode === 'single') {
        $only = [];
        if ($sel && isset($all[$sel])) {
            $only[$sel] = $all[$sel];
        }
        return [
            'mode'      => 'single',
            'preferred' => $sel ?: null,
            'primary'   => null,
            'ordered'   => $only,
            'sum'       => isset($only[$sel]['qty']) ? (int)$only[$sel]['qty'] : 0
        ];
    }

    // auto/manual
    $ordered = [];
    if ($mode === 'manual' && $sel && isset($all[$sel])) {
        $ordered[$sel] = $all[$sel]; unset($all[$sel]);
    }
    $all = slu_order_location_stocks_by_global_priority($all);
    $ordered += $all;

    return ['mode'=>$mode,'preferred'=>$sel?:null,'primary'=>null,'ordered'=>$ordered,'sum'=>(int)$sum];
}

function pc_fmt_loc_line(array $row): string {
    $name = isset($row['name']) ? (string)$row['name'] : '';
    $qty  = max(0, (int) ($row['qty'] ?? 0));
    return esc_html($name).' — '.esc_html($qty);
}

/** =================== ALLOCATION PLAN =================== */

if (!function_exists('slu_get_allocation_plan')) {
    function slu_get_allocation_plan(WC_Product $product, int $need, string $strategy='primary_first'): array{
        $need = max(0,(int)$need);
        if ($need === 0) return [];
        $custom = apply_filters('slu_allocation_plan', null, $product, $need, $strategy);
        if (is_array($custom)) return $custom;

        $all = slu_collect_location_stocks_for_product($product);
        if (empty($all)) return [];

        $ordered = slu_order_location_stocks_by_global_priority($all);

        $plan = []; $left = $need;
        foreach ($ordered as $tid=>$row) {
            if ($left <= 0) break;
            $take = min($left, max(0,(int)$row['qty']));
            if ($take > 0) { $plan[(int)$tid] = $take; $left -= $take; }
        }
        return $plan;
    }
}

if (!function_exists('slu_render_allocation_line')) {
    function slu_render_allocation_line(WC_Product $product, int $need, ?array $plan = null): string{
        $plan = $plan ?? slu_get_allocation_plan($product, $need);
        if (empty($plan)) return '';
        $parts = [];
        foreach ($plan as $tid=>$qty) {
            $t = get_term((int)$tid, 'location');
            if ($t && !is_wp_error($t)) $parts[] = esc_html($t->name).' — '.(int)$qty;
        }
        return implode(', ', $parts);
    }
}

/** =================== STOCK PANEL (UI) =================== */

/** Catalogue-only presentation: one unbroken name/quantity per warehouse. */
function slu_render_catalog_stock(WC_Product $product, array $view, array $opts): string {
    $all = slu_collect_location_stocks_for_product($product);
    $selected_only = function_exists('pc_alloc_allows_multiple_locations') && !pc_alloc_allows_multiple_locations();
    $selected = $selected_only
        ? (int) ($opts['retail_location_id'] ?? pc_get_alloc_pref()['term_id'])
        : ($view['mode'] === 'single' ? (int) $view['preferred'] : (int) array_key_first($view['ordered']));
    if ($selected && !isset($all[$selected])) {
        $term = get_term($selected, 'location');
        if ($term && !is_wp_error($term)) $all[$selected] = ['name' => $term->name, 'qty' => 0];
    }
    $total = array_sum(array_map(static function ($row) { return max(0, (int) $row['qty']); }, $all));
    if ($opts['hide_when_zero'] && $total === 0) return '';
    $ordered = $selected && isset($all[$selected]) ? [$selected => $all[$selected]] : [];
    $ordered += slu_order_location_stocks_by_global_priority($all);
    $labels = slu_labels();
    $html = '<div class="slu-stock-box slu-stock-mini slu-stock-catalog">';
    foreach ($ordered as $tid => $row) {
        $preferred = (int) $tid === $selected;
        if (($preferred && !$opts['show_primary']) || (!$preferred && !$opts['show_others'])) continue;
        $quantity = max(0, (int) $row['qty']);
        $line = esc_html($row['name']) . '–' . $quantity;
        $html .= '<span class="slu-stock-location' . ($preferred ? ' is-preferred' : '') . '"'
            . ' aria-label="' . esc_attr(($preferred ? $labels['from'] : $labels['others']) . ': ' . $row['name'] . ' — ' . $quantity) . '">' . $line . '</span>';
    }
    return $html . '</div>';
}

if (!function_exists('slu_render_stock_panel')) {
    function slu_render_stock_panel( WC_Product $product, array $opts = [] ): string {
        $o = array_merge([
            'wrap_class'       => '',
            'show_primary'     => true,
            'show_others'      => true,
            'show_total'       => true,
            'show_incart'      => false,
            'show_incart_plan' => false,
            'hide_when_zero'   => false,
        ], $opts);

        $v = pc_build_stock_view($product);
        $L = slu_labels();

        if (strpos($o['wrap_class'], 'slu-stock-mini') !== false) {
            return apply_filters('slu_stock_panel_html', slu_render_catalog_stock($product, $v, $o), $product, $v, $o);
        }

        if (function_exists('pc_alloc_allows_multiple_locations') && !pc_alloc_allows_multiple_locations()) {
            $selected = (int) ($opts['retail_location_id'] ?? pc_get_alloc_pref()['term_id']);
            $all = slu_collect_location_stocks_for_product($product);
            $term = get_term($selected, 'location');
            $row = $all[$selected] ?? ['name' => ($term && !is_wp_error($term)) ? $term->name : '', 'qty' => 0];
            $others = [];
            $total = 0;
            foreach ($all as $tid => $stock) {
                $total += max(0, (int) $stock['qty']);
                if ((int) $tid !== $selected && (int) $stock['qty'] > 0) $others[] = pc_fmt_loc_line($stock);
            }
            if ($o['hide_when_zero'] && $total <= 0) return '';
            $html = '<div class="slu-stock-box ' . esc_attr($o['wrap_class']) . '">';
            if ($o['show_primary']) $html .= '<div><strong>' . esc_html($L['from']) . ':</strong> <span class="is-preferred">' . pc_fmt_loc_line($row) . '</span></div>';
            if ($o['show_others'] && $others) $html .= '<div><strong>' . esc_html($L['others']) . ':</strong> ' . implode(', ', $others) . '</div>';
            if ($o['show_total']) $html .= '<div><strong>' . esc_html($L['total']) . ':</strong> <span class="slu-stock-total">' . $total . '</span></div>';
            $html .= '</div>';
            return apply_filters('slu_stock_panel_html', $html, $product, $v, $o);
        }

        // "single" mode: only chosen location
        if ($v['mode'] === 'single') {
            if (empty($v['ordered'])) return '';
            $row = reset($v['ordered']);
            $onlyLine = pc_fmt_loc_line($row);

            ob_start(); ?>
            <div class="slu-stock-box <?= esc_attr($o['wrap_class']) ?>">
                <div>
                    <strong><?= esc_html($L['from']) ?>:</strong>
                    <?= $onlyLine ?>
                </div>
            </div>
            <?php
            $html = (string) ob_get_clean();
            return apply_filters('slu_stock_panel_html', $html, $product, $v, $o);
        }

        // auto/manual
        $firstHtml = '';
        $others    = [];
        foreach ($v['ordered'] as $tid => $row) {
            $q = (int)($row['qty'] ?? 0);
            if ($q <= 0) continue;
            $line = pc_fmt_loc_line($row);
            if ($firstHtml === '') $firstHtml = '<span class="is-preferred">'.$line.'</span>';
            else $others[] = $line;
        }

        if ($o['hide_when_zero'] && $firstHtml === '' && empty($others)) {
            return '';
        }

        ob_start(); ?>
        <div class="slu-stock-box <?= esc_attr($o['wrap_class']) ?>">
            <?php if ($firstHtml !== ''): ?>
                <div><strong><?= esc_html($L['from']) ?>:</strong> <?= $firstHtml ?></div>
            <?php endif; ?>

            <?php if (!empty($others)): ?>
                <div><strong><?= esc_html($L['others']) ?>:</strong> <?= implode(', ', $others) ?></div>
            <?php endif; ?>

            <?php if ( !empty($o['show_incart']) ) : ?>
                <div class="slu-in-cart-row">
                    <strong><?= esc_html($L['in_cart']) ?></strong>:
                    <span class="slu-in-cart-qty"><?= (int) slu_cart_qty_for_product($product) ?></span>
                </div>
            <?php endif; ?>
            <div>
                <span class="slu-nb">
                    <strong><?= esc_html($L['total']) ?>:</strong>
                    <span class="slu-stock-total"><?= (int)$v['sum'] ?></span>
                </span>
            </div>
        </div>
        <?php
        $html = (string) ob_get_clean();
        return apply_filters('slu_stock_panel_html', $html, $product, $v, $o);
    }
}

/** =================== THEME INSERTS =================== */

/* Keep Woo's global eligibility while restoring carts. Only suppress the
 * product-page buy form if the units belong to another store. */
function slu_other_store_only(WC_Product $product): bool {
    if (!$product->is_type('simple') || !function_exists('pc_get_alloc_pref')) return false;
    $pref = pc_get_alloc_pref();
    if ($pref['mode'] !== 'single') return false;
    $all = slu_collect_location_stocks_for_product($product);
    if ((int) ($all[$pref['term_id']]['qty'] ?? 0) > 0) return false;
    foreach ($all as $row) {
        if ((int) $row['qty'] > 0) return true;
    }
    return false;
}
add_filter('woocommerce_is_purchasable', static function ($allowed, $product) {
    return $allowed && !(doing_action('woocommerce_simple_add_to_cart')
        && $product instanceof WC_Product && slu_other_store_only($product));
}, 30, 2);

/* PDP */
add_action('woocommerce_single_product_summary', function(){
    global $product;
    if (!($product instanceof WC_Product)) return;
    echo slu_render_stock_panel($product, [
        'show_primary'     => true,
        'show_others'      => true,
        'show_total'       => true,
        'show_incart'      => true,
        'show_incart_plan' => true,
        'hide_when_zero'   => false,
        'wrap_class'       => '',
    ]);
    if (slu_other_store_only($product)) {
        echo '<p class="slu-other-store" role="status">'
            . esc_html__('This location has none left. Choose another location at the top of the page to order this product.', 'stock-locations-ui') . '</p>';
    }
}, 25);

/* Catalog loop */
add_action('woocommerce_after_shop_loop_item_title', function(){
    global $product;
    if (!($product instanceof WC_Product)) return;
    echo slu_render_stock_panel($product, [
        'show_primary'     => true,
        'show_others'      => true,
        'show_total'       => false,
        'show_incart'      => false,
        'show_incart_plan' => false,
        'hide_when_zero'   => true,
        'wrap_class'       => 'slu-stock-mini',
    ]);
}, 11);

/** =================== CART / CHECKOUT =================== */

if (!function_exists('slu_cart_allocation_row')) {
    function slu_cart_allocation_row($item_data, $cart_item){
        if (!is_array($item_data)) $item_data = [];
        $is_ctx = (function_exists('is_cart') && is_cart()) || (function_exists('is_checkout') && is_checkout());
        if (!$is_ctx) return $item_data;

        $product = $cart_item['data'] ?? null;
        if (!($product instanceof WC_Product)) return $item_data;

        $qty = max(0, (int)($cart_item['quantity'] ?? 0));
        if ($qty <= 0) return $item_data;

        $plan = function_exists('pc_cart_item_alloc_plan') && !pc_alloc_allows_multiple_locations()
            ? pc_cart_item_alloc_plan($cart_item) : null;
        $line = slu_render_allocation_line($product, $qty, $plan);
        if ($line !== '') {
            $L = slu_labels();
            $item_data[] = [
                'key'     => esc_html($L['allocation']),
                'value'   => $line,
                'display' => $line,
            ];
        }
        return $item_data;
    }
}
add_filter('woocommerce_get_item_data', 'slu_cart_allocation_row', 30, 2);

/** =================== SHORTCODE =================== */
// [pc_stock_allocation product_id="43189" qty="3"]
add_shortcode('pc_stock_allocation', function($atts){
    $a = shortcode_atts(['product_id'=>0,'qty'=>0], $atts, 'pc_stock_allocation');
    $prod = wc_get_product((int)$a['product_id']);
    if (!($prod instanceof WC_Product)) return '';
    $qty  = max(0,(int)$a['qty']);
    $line = slu_render_allocation_line($prod, $qty);
    if (!$line) return '';
    $L = slu_labels();
    return '<div class="slu-stock-box slu-stock-mini"><strong>'.esc_html($L['allocation']).':</strong> '.esc_html($line).'</div>';
});

/* Woo stock HTML: show default only when out of stock */
add_filter('woocommerce_get_stock_html', function($html, $product){
    if (!($product instanceof WC_Product)) return $html;
    if ($product->is_in_stock()) return '';
    return $html;
}, 99, 2);

/** =================== CSS =================== */
add_action('wp_head', function(){
    echo '<style>
    .single-product .slu-stock-box{border:1px dashed #e0e0e0;padding:8px 10px;border-radius:6px;background:#fafafa;font-size:14px;color:#333;margin:10px 0 6px}
    .products .slu-stock-mini{border:0;padding:0;margin-top:6px;background:transparent;font-size:12px;line-height:1.25;color:#2e7d32}
    .products .slu-stock-mini div{margin:0 0 2px}
    .products .slu-stock-mini strong{color:#333;font-weight:600}
    @media (max-width:480px){.products .slu-stock-mini{font-size:11px;margin-top:4px}}
    .slu-nb{display:inline-flex;align-items:baseline;gap:.25em;white-space:nowrap}
    .slu-nb strong{display:inline;}
    .slu-nb .slu-stock-total{display:inline !important;}
    .products .slu-stock-mini.slu-stock-catalog{display:flex;flex-wrap:nowrap;gap:6px;min-height:1.25em;margin:2px 0 0;font-size:11px;align-items:baseline}
    .products .slu-stock-catalog .slu-stock-location{display:inline-block;white-space:nowrap;text-transform:uppercase;color:#738378;font-weight:400}
    .products .slu-stock-catalog .slu-stock-location.is-preferred{color:#167332;font-weight:700}
    @supports (container-type:inline-size){
      .products li.product:not(.product-category){container-type:inline-size}
      .products .slu-stock-mini.slu-stock-catalog{font-size:clamp(8px,8.5cqi,12px)}
    }
    </style>';
});

/** =================== MINI PANEL COMPACTOR =================== */
add_filter('slu_stock_panel_html', function($html, $product, $view, $opts){
    if ($html === '' || strpos($html, 'slu-stock-catalog') !== false) return $html;
    if (!isset($opts['wrap_class']) || strpos($opts['wrap_class'],'slu-stock-mini') === false) return $html;

    $L = function_exists('slu_labels') ? slu_labels() : ['others'=>__('Other loc.', 'stock-locations-ui')];
    $needle = $L['others'];

    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $xpath = new DOMXPath($doc);
    foreach ($xpath->query('//div[strong[contains(text(), "'.$needle.'")]]') as $div) {
        $text = trim($div->textContent);
        $parts = explode(':', $text, 2);
        $label = $parts[0].':';
        $list  = isset($parts[1]) ? trim($parts[1]) : '';

        $short = mb_strlen($list) > 40 ? mb_substr($list,0,40).'…' : $list;

        while ($div->firstChild) $div->removeChild($div->firstChild);
        $strong = $doc->createElement('strong', $label.' ');
        $div->appendChild($strong);
        $span = $doc->createElement('span', $short);
        $span->setAttribute('title', $list);
        $div->appendChild($span);
    }
    $body = $doc->getElementsByTagName('body')->item(0);
    return $doc->saveHTML($body->firstChild);
}, 10, 4);
