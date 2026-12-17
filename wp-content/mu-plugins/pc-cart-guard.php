<?php
/*
  Plugin Name: PC Cart Guard (debug)
  Description: Trim/remove cart items based on stock availability. Shows "Write-off…" + mini stock panel in cart. Clamps qty in real time. Extended logging.
  Author: Volodymyr Malakhatka
  Text Domain: pc-cart-guard
  Domain Path: /languages
*/

if (!defined('ABSPATH')) exit;

/* ================== DEBUG ================== */

// нужен калькулятор / планировщик
if (!function_exists('pc_calc_plan_for')) {
    // файл, где у тебя калькулятор текущего плана
    require_once WP_PLUGIN_DIR . '/paint-core/inc/header-allocation-switcher.php';
}
// на всякий случай — отключаем легаси-вывод мест списания
add_filter('pc_disable_legacy_cart_locations', '__return_true');

if (!defined('PC_CART_GUARD_DEBUG')) {
    // Вкл/выкл детальное логирование
    define('PC_CART_GUARD_DEBUG', false);
}

// Тумблеры отображения (можно переопределить фильтрами)
// if (!has_filter('pc_cart_show_plan'))        add_filter('pc_cart_show_plan',        '__return_true');  // "Write-off: Odesa — 3, ..."
if (!has_filter('pc_cart_show_stock_panel')) add_filter('pc_cart_show_stock_panel', '__return_true');  // зелёная мини-панель
add_filter('pc_cart_show_plan', '__return_false'); // скрыть строку плана над зелёной

function pc_cg_log($msg){
    if (!PC_CART_GUARD_DEBUG) return;
    $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    if (is_array($msg) || is_object($msg)) $msg = print_r($msg, true);
    error_log('pc(cart): ' . $msg . ' | url=' . $uri);
}

/**
 * Рендер строки «Write-off: …»
 */
function pc_cartguard_render_plan_html(WC_Product $product, int $qty, array $item = []): string {
    // пробуем реальный план
    if (function_exists('pc_calc_plan_for')) {
        // ожидается массив вида [term_id => qty] под текущие настройки списания
        $plan = $item ? pc_cart_item_alloc_plan($item, $qty) : pc_calc_plan_for($product, $qty);
        if (is_array($plan) && $plan) {
            $parts = [];

            foreach ($plan as $term_id => $q) {
                $q = (int) $q;
                if ($q <= 0) continue;

                // название склада
                $name = '';
                if (function_exists('pc_term_name')) {
                    $name = (string) pc_term_name((int) $term_id);
                } else {
                    // фолбек: берём имя терма напрямую
                    $t = get_term((int) $term_id);
                    $name = ($t && !is_wp_error($t)) ? $t->name : ('#'.$term_id);
                }

                $parts[] = esc_html($name) . ' — ' . $q;
            }

            if (!empty($parts)) {
                return '<div class="pc-cart-plan" style="margin:.25rem 0 .15rem;color:#333">'
                     . esc_html__('Write-off:', 'pc-cart-guard') . ' '
                     . '<strong>' . implode(', ', $parts) . '</strong>'
                     . '</div>';
            }
        }
    }

    if (pc_cartguard_single_warehouse()) return '';

    // === ФОЛБЕК: если калькулятора нет/вернул пусто — оставляем прежнее поведение ===
    $loc_title = '';
    if (function_exists('pc_build_stock_view')) {
        $view = pc_build_stock_view($product);
        if (!empty($view['preferred_name'])) {
            $loc_title = (string) $view['preferred_name'];
        }
    } elseif (function_exists('slu_current_location_title')) {
        $loc_title = (string) slu_current_location_title();
    }

    return '<div class="pc-cart-plan" style="margin:.25rem 0 .15rem;color:#333">'
         . esc_html__('Write-off:', 'pc-cart-guard') . ' '
         . '<strong>' . esc_html($loc_title ?: '—') . ' — ' . intval($qty) . '</strong>'
         . '</div>';
}

/* ================== CORE LIMITS ================== */

/** Retail also uses single mode but pins each line to its original store. */
function pc_cartguard_single_warehouse(): ?array {
    if (!function_exists('pc_alloc_allows_multiple_locations') || !pc_alloc_allows_multiple_locations()) return null;
    $pref = pc_get_alloc_pref();
    return $pref['mode'] === 'single' ? $pref : null;
}

function pc_cartguard_single_stock(WC_Product $product, array $pref): int {
    $plan = pc_build_alloc_plan($product, PHP_INT_MAX, $pref);
    return max(0, (int) ($plan[$pref['term_id']] ?? 0));
}

function pc_cartguard_get_allowed_qty_for_cart(WC_Product $product, int $current_cart_qty, array $item = [], string $item_key = ''): int {
    if (function_exists('pc_alloc_allows_multiple_locations') && !pc_alloc_allows_multiple_locations()) {
        // Zero at the pinned store is final; never fall back to another warehouse.
        return pc_retail_available_qty($product, pc_retail_cart_location($item), $item_key);
    }
    // An empty plan is authoritative in wholesale single mode, including a missing store.
    $pref = pc_cartguard_single_warehouse();
    if ($pref) {
        $stock = pc_cartguard_single_stock($product, $pref);
        $limit = (int) $product->get_max_purchase_quantity();
        return $limit > 0 ? min($stock, $limit) : $stock;
    }
    $maxQty = 0;
    $src    = 'none';

    // 1) Пытаемся взять лимит через калькулятор плана (учтёт режим single/auto)
    if (function_exists('pc_calc_plan_for')) {
        // Просим «как максимум можно списать сейчас» — даём большой запрос
        $plan = pc_calc_plan_for($product, 999999, 'cart-cap'); // вернёт [term_id => qty]
        if (is_array($plan)) {
            $maxQty = array_sum(array_map('intval', $plan));
            $src    = 'pc_calc_plan_for(sum_plan='. $maxQty .')';
        }
    }

    // 2) Если калькулятора нет/вернул 0 — пробуем preferred из stock_view
    if ($maxQty <= 0 && function_exists('pc_build_stock_view')) {
        $view = pc_build_stock_view($product); // ожидаем preferred_qty, sum и т.д.
        if (isset($view['preferred_qty'])) {
            $maxQty = max(0, (int)$view['preferred_qty']);
            $src    = 'pc_build_stock_view(preferred_qty='.$maxQty.')';
        } else {
            $sum    = isset($view['sum']) ? (int)$view['sum'] : 0;
            $maxQty = max(0, $sum);
            $src    = 'pc_build_stock_view(sum='.$sum.')';
        }
    }

    // 3) Легаси-резервные способы
    if ($maxQty <= 0 && function_exists('slu_available_for_add')) {
        $addable = (int) slu_available_for_add($product);
        $maxQty  = max(0, $current_cart_qty + $addable);
        $src     = 'slu_available_for_add(addable='.$addable.'; cur='.$current_cart_qty.')';
    }
    if ($maxQty <= 0) {
        $stock  = (int) wc_stock_amount(get_post_meta($product->get_id(), '_stock', true));
        $maxQty = max(0, $stock);
        $src    = 'fallback_stock('.$stock.')';
    }

    // 4) Персональные лимиты товара
    $product_max = (int) $product->get_max_purchase_quantity();
    if ($product_max > 0) {
        $maxQty = min($maxQty, $product_max);
        $src .= '; cap_by_product_max='.$product_max;
    }

    pc_cg_log('allowed_qty pid='.$product->get_id().' result='.$maxQty.' via '.$src);
    return max(0, (int) $maxQty);
}

/* ================== ENFORCE LIMITS ================== */

function pc_cartguard_enforce_limits() {
    static $running = false;
    if ($running) return;
    if (!function_exists('WC')) return;
    $cart = WC()->cart;
    if (!$cart || empty($cart->get_cart())) { pc_cg_log('enforce: no cart or empty'); return; }

    // A missing retail store must not empty an existing cart.
    if (!pc_alloc_allows_multiple_locations() && pc_get_alloc_pref()['term_id'] <= 0) return;
    $running = true;
    $single = pc_cartguard_single_warehouse();

    $changed_any = false;
    foreach ($cart->get_cart() as $key => $item) {
        if (empty($item['product_id'])) continue;
        if (!pc_alloc_allows_multiple_locations() && !empty($item['pc_retail_location_review'])) continue;

        $product = $item['data'] ?? wc_get_product($item['product_id']);
        if (!$product || !$product->is_purchasable()) { pc_cg_log('enforce: skip non-purch pid='.(int)$item['product_id']); continue; }

        $current_qty = (int) $item['quantity'];
        $allowed_max = pc_cartguard_get_allowed_qty_for_cart($product, $current_qty, $item, (string) $key);

        if ($allowed_max <= 0) {
            if ($single) {
                // Preserve the saved quantity, but discard a previous multi-store plan.
                $cart->cart_contents[$key]['pc_alloc_plan'] = [];
                continue;
            }
            // удаляем позицию ТИХО, а сообщение — как notice (не error)
            $cart->remove_cart_item($key);
            wc_add_notice(
                sprintf(__('“%s” is temporarily unavailable at the selected write-off location.', 'pc-cart-guard'), $product->get_name()),
                'notice'
            );
            $changed_any = true;
            continue;
        }

        if ($current_qty > $allowed_max) {
            $cart->set_quantity($key, $allowed_max, false);
            wc_add_notice(
                sprintf(__('Quantity for “%1$s” adjusted to %2$d per stock availability.', 'pc-cart-guard'), $product->get_name(), $allowed_max),
                'notice'
            );
            $changed_any = true;
        }
    }

    if ($changed_any) {
        if (current_filter() !== 'woocommerce_before_calculate_totals') {
            $cart->calculate_totals();
            pc_cg_log('enforce: totals recalculated');
        }
    } else {
        pc_cg_log('enforce: nothing changed');
    }

    $running = false;
}
add_action('woocommerce_cart_loaded_from_session', 'pc_cartguard_enforce_limits', 10);
add_action('woocommerce_before_calculate_totals', 'pc_cartguard_enforce_limits', 20);

/* ================== WHOLESALE SINGLE WAREHOUSE ================== */

function pc_cartguard_unavailable(array $item, ?array $pref = null): bool {
    $pref ??= pc_cartguard_single_warehouse();
    $product = $item['data'] ?? null;
    return $pref && $product instanceof WC_Product && pc_cartguard_single_stock($product, $pref) === 0;
}

function pc_cartguard_blocked_keys(): array {
    $pref = pc_cartguard_single_warehouse();
    if (!$pref || !WC()->cart) return [];
    return array_keys(array_filter(WC()->cart->get_cart(), static fn ($item) => pc_cartguard_unavailable($item, $pref)));
}

function pc_cartguard_stock_message(): string {
    return __('Unavailable at this warehouse. Quantity saved. Choose another warehouse or remove the item with ×.', 'pc-cart-guard');
}

function pc_cartguard_stock_notice(array $item, string $key): void {
    if (!pc_cartguard_unavailable($item)) return;
    echo '<span class="pc-cart-stock-warning" id="pc-stock-' . esc_attr($key) . '" tabindex="-1">'
        . esc_html(pc_cartguard_stock_message()) . '</span>';
}
add_action('woocommerce_after_cart_item_name', 'pc_cartguard_stock_notice', 10, 2);

function pc_cartguard_stock_summary(): void {
    $keys = pc_cartguard_blocked_keys();
    if (!$keys) return;
    remove_action('woocommerce_proceed_to_checkout', 'woocommerce_button_proceed_to_checkout', 20);
    remove_action('woocommerce_proceed_to_checkout', 'wc_get_pay_buttons', 10);
    echo '<div class="pc-cart-stock-summary" role="status" data-pc-blocked="' . esc_attr(implode(' ', $keys)) . '">'
        . esc_html(sprintf(__('Unavailable items included in the total: %d. Choose another warehouse or remove these items before checkout.', 'pc-cart-guard'), count($keys)))
        . '<a href="#pc-stock-' . esc_attr($keys[0]) . '">' . esc_html(__('Show first unavailable item', 'pc-cart-guard')) . '</a>'
        . '<a href="#pc-slu-location">' . esc_html(__('Change warehouse', 'pc-cart-guard')) . '</a>';
    if (function_exists('pc_wholesale_help_url')) {
        echo '<a href="' . esc_url(pc_wholesale_help_url('cart-warehouse')) . '">' . esc_html(__('How to resolve this', 'pc-cart-guard')) . '</a>';
    }
    echo '</div>';
}
add_action('woocommerce_proceed_to_checkout', 'pc_cartguard_stock_summary', 5);

// Protect native form posts too. A deliberate removal is always possible.
add_filter('woocommerce_update_cart_validation', function ($valid, $key, $item, $qty) {
    return $valid && !($qty > 0 && pc_cartguard_unavailable($item));
}, 30, 4);

function pc_cartguard_check_warehouse(): void {
    // The cart itself has live, per-row feedback. Avoid a stale session notice there.
    if (is_cart() && !is_checkout() && !defined('WOOCOMMERCE_CHECKOUT')) return;
    if (!pc_cartguard_blocked_keys()) return;
    $message = __('Some items are unavailable at the selected warehouse. Go back to your cart and choose another warehouse or remove the highlighted items.', 'pc-cart-guard');
    if (!wc_has_notice($message, 'error')) wc_add_notice($message, 'error');
}
add_action('woocommerce_check_cart_items', 'pc_cartguard_check_warehouse', 20);

/* ================== AJAX ADJUST (optional) ================== */

add_action('wp_ajax_pc_cart_item_extras',        'pc_cart_item_extras');
add_action('wp_ajax_nopriv_pc_cart_item_extras', 'pc_cart_item_extras');

function pc_cart_item_extras(){
    if (!function_exists('WC')) wp_send_json_error(['msg'=>'no wc']);
    $cart = WC()->cart; if (!$cart) wp_send_json_error(['msg'=>'no cart']);

    $out = [];
    foreach ($cart->get_cart() as $item_key => $item){
        $product = $item['data'] ?? null; if (!$product instanceof WC_Product) continue;
        $qty     = (int) ($item['quantity'] ?? 0);

        $plan_html   = apply_filters('pc_cart_show_plan', true)        ? pc_cartguard_render_plan_html($product, $qty, $item) : '';
        $stocks_html = '';

        if (apply_filters('pc_cart_show_stock_panel', true) && function_exists('slu_render_stock_panel')) {
            $panel = (string) slu_render_stock_panel($product, [
                'wrap_class'       => 'slu-stock-mini',
                'retail_location_id' => pc_retail_cart_location($item),
                'show_primary'     => true,
                'show_others'      => true,
                'show_total'       => true,
                'hide_when_zero'   => false,
                'show_incart'      => true,
                'show_incart_plan' => false,
            ]);
            $stocks_html = '<div class="pc-cart-stocks" style="margin:.15rem 0 0">'.$panel.'</div>';
        }

        $allowed = pc_cartguard_get_allowed_qty_for_cart($product, $qty, $item, (string) $item_key);

        $out[] = [
            'cart_item_key' => $item_key,
            'product_id'   => $product->get_id(),
            'name'         => $product->get_name(),
            'permalink'    => $product->get_permalink(),
            'sku'          => $product->get_sku(),
            'plan_html'    => $plan_html,
            'stocks_html'  => $stocks_html,
            'allowed_max'  => (int) $allowed,
        ];
    }
    wp_send_json_success(['items'=>$out]);
}

add_action('wp_ajax_pc_cart_adjust',        'pc_cart_adjust_qty');
add_action('wp_ajax_nopriv_pc_cart_adjust', 'pc_cart_adjust_qty');

add_action('wp_ajax_pc_cart_update_item',        'pc_cartguard_update_item');
add_action('wp_ajax_nopriv_pc_cart_update_item', 'pc_cartguard_update_item');

// A rejected nonce never reaches the quantity mutation. Only renew the token
// for the same browser origin and the line the shopper last saw confirmed.
add_action('wp_ajax_pc_cart_refresh_nonce', 'pc_cartguard_refresh_nonce');
add_action('wp_ajax_nopriv_pc_cart_refresh_nonce', 'pc_cartguard_refresh_nonce');

function pc_cartguard_refresh_nonce(): void {
    $origin = get_http_origin();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'
        || !$origin || !str_starts_with(admin_url('admin-ajax.php'), $origin . '/')) {
        wp_send_json_error([], 403);
    }
    $key = is_string($_POST['cart_item_key'] ?? null) ? wp_unslash($_POST['cart_item_key']) : '';
    $confirmed = $_POST['confirmed_quantity'] ?? null;
    $cart = function_exists('WC') ? WC()->cart : null;
    $item = $cart && $key !== '' ? $cart->get_cart_item($key) : [];
    if (!isset($item['quantity']) || !is_string($confirmed) || (string) $item['quantity'] !== $confirmed) {
        wp_send_json_error(['code' => 'cart_changed'], 409);
    }
    nocache_headers();
    wp_send_json_success(['nonce' => wp_create_nonce('pc_cart_update_item')]);
}

/** Render the same item metadata as the cart page, including its allocation row. */
function pc_cartguard_item_data_html(array $item): string {
    if (empty($item['quantity'])) return '';
    $cart_context = static function () { return true; };
    add_filter('woocommerce_is_cart', $cart_context);
    try {
        return wc_get_formatted_cart_item_data($item);
    } finally {
        remove_filter('woocommerce_is_cart', $cart_context);
    }
}

/** Update one classic-cart row and return changed metadata, subtotal and totals. */
function pc_cartguard_update_item() {
    check_ajax_referer('pc_cart_update_item', 'nonce');

    if (!function_exists('WC') || !WC()->cart) {
        wp_send_json_error(['message' => __('Cart is unavailable.', 'pc-cart-guard')], 503);
    }

    $cart = WC()->cart;
    $cart_item_key = isset($_POST['cart_item_key'])
        ? sanitize_text_field(wp_unslash($_POST['cart_item_key']))
        : '';
    // A blank, negative or malformed edit is not consent to remove the item.
    $raw_qty = $_POST['quantity'] ?? null;
    $requested_qty = is_scalar($raw_qty) && ctype_digit((string) $raw_qty) ? (int) $raw_qty : -1;
    $cart_item = $cart_item_key !== '' ? $cart->get_cart_item($cart_item_key) : [];
    $product = $cart_item['data'] ?? null;

    if ($requested_qty < 0 || !$product instanceof WC_Product) {
        wp_send_json_error(['message' => __('Cart item was not found.', 'pc-cart-guard')], 404);
    }

    $old_qty = (int) ($cart_item['quantity'] ?? 0);
    $target_qty = $requested_qty;
    $allowed_max = pc_cartguard_get_allowed_qty_for_cart($product, $old_qty, $cart_item, $cart_item_key);

    $blocked = $target_qty > 0 && $allowed_max === 0 && pc_cartguard_single_warehouse();
    if (!$blocked && $target_qty > $allowed_max) {
        $target_qty = $allowed_max;
        wc_add_notice(
            sprintf(__('Quantity for “%1$s” adjusted to %2$d per stock availability.', 'pc-cart-guard'), $product->get_name(), $allowed_max),
            'notice'
        );
    }

    if ($blocked) {
        // The last confirmed quantity survives a stale positive edit.
        $cart->calculate_totals();
    } elseif ($target_qty > 0) {
        $valid = apply_filters('woocommerce_update_cart_validation', true, $cart_item_key, $cart_item, $target_qty);
        if (!$valid) {
            ob_start();
            wc_print_notices();
            $notices = ob_get_clean();
            wp_send_json_error([
                'message' => __('The quantity could not be updated.', 'pc-cart-guard'),
                'notices' => $notices,
            ], 409);
        }

        $cart->set_quantity($cart_item_key, $target_qty, false);
        $cart->calculate_totals();
    } else {
        $cart->remove_cart_item($cart_item_key);
    }

    $cart->set_session();

    $updated_item = $cart->get_cart_item($cart_item_key);
    // Allocation hooks may have lowered the quantity again during calculate_totals().
    $target_qty = (int) ($updated_item['quantity'] ?? 0);
    $item_data_html = $updated_item ? pc_cartguard_item_data_html($updated_item) : '';

    ob_start();
    woocommerce_cart_totals();
    $totals_html = ob_get_clean();

    ob_start();
    wc_print_notices();
    $notices_html = ob_get_clean();

    $subtotal_html = $target_qty > 0
        ? $cart->get_product_subtotal($product, $target_qty)
        : '';

    wp_send_json_success([
        'cart_item_key' => $cart_item_key,
        'quantity'      => $target_qty,
        'warehouse_unavailable' => $blocked,
        'allowed_max'   => $allowed_max,
        'subtotal_html' => $subtotal_html,
        'item_data_html' => $item_data_html,
        'totals_html'   => $totals_html,
        'notices_html'  => $notices_html,
        'cart_count'    => $cart->get_cart_contents_count(),
        'cart_empty'    => $cart->is_empty(),
        'cart_hash'     => $cart->get_cart_hash(),
    ]);
}

function pc_cart_adjust_qty() {
    check_ajax_referer('pc_cart_adj', 'nonce');

    $pid   = isset($_POST['product_id']) ? (int) $_POST['product_id'] : 0;
    $delta = isset($_POST['qty'])        ? (int) $_POST['qty']        : 0;

    pc_cg_log('ajax adjust: pid='.$pid.' delta='.$delta);

    if (!$pid || $delta === 0 || !function_exists('WC')) {
        pc_cg_log('ajax adjust: bad params');
        wp_send_json_error(['msg' => 'bad params']);
    }

    $cart = WC()->cart;
    if (!$cart) {
        pc_cg_log('ajax adjust: no cart');
        wp_send_json_error(['msg' => 'no cart']);
    }

    $product = wc_get_product($pid);
    if (!$product || !$product->is_purchasable()) {
        pc_cg_log('ajax adjust: no product');
        wp_send_json_error(['msg' => 'no product']);
    }

    $current_qty = 0; $item_key = null; $matched_item = [];
    foreach ($cart->get_cart() as $key => $item) {
        if (!pc_alloc_allows_multiple_locations() && pc_retail_cart_location($item) !== (int) pc_get_alloc_pref()['term_id']) continue;
        if ((int) $item['product_id'] === $pid) {
            $current_qty = (int) $item['quantity']; $item_key = $key; $matched_item = $item; break;
        }
    }

    $allowed_max = pc_cartguard_get_allowed_qty_for_cart($product, $current_qty, $matched_item, (string) $item_key);
    $target = $current_qty + $delta;
    if ($target !== 0 && $allowed_max === 0 && pc_cartguard_single_warehouse()) {
        wp_send_json_error(['msg' => pc_cartguard_stock_message()], 409);
    }
    if ($target < 0)              $target = 0;
    if ($target > $allowed_max)   $target = $allowed_max;

    pc_cg_log('ajax adjust: cur='.$current_qty.' -> target='.$target.' (allowed='.$allowed_max.') item_key='.(string)$item_key);

    if ($target <= 0) {
        if ($item_key) $cart->remove_cart_item($item_key);
    } else {
        if ($item_key) $cart->set_quantity($item_key, $target, true);
        else           $cart->add_to_cart($pid, $target);
    }

    $cart->calculate_totals();
    pc_cg_log('ajax adjust: totals recalculated');

    wp_send_json_success([
        'new_qty'     => $target,
        'allowed_max' => $allowed_max,
    ]);
}

/* ================== PAGE CONTEXT & QUEUE ================== */

add_action('template_redirect', function () {
    pc_cg_log('template_redirect: is_cart='.(function_exists('is_cart') && is_cart() ? '1' : '0'));
});

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('is_cart') || !is_cart()) return;

    // Логи по wc-cart-fragments
    $was_reg = wp_script_is('wc-cart-fragments', 'registered') ? '1' : '0';
    $was_enq = wp_script_is('wc-cart-fragments', 'enqueued')   ? '1' : '0';
    pc_cg_log('enqueue(before): wc-cart-fragments registered='.$was_reg.' enqueued='.$was_enq);

    wp_dequeue_script('wc-cart-fragments');
    wp_deregister_script('wc-cart-fragments');

    $now_reg = wp_script_is('wc-cart-fragments', 'registered') ? '1' : '0';
    $now_enq = wp_script_is('wc-cart-fragments', 'enqueued')   ? '1' : '0';
    pc_cg_log('enqueue(after): wc-cart-fragments registered='.$now_reg.' enqueued='.$now_enq);

    // CSS мини-складов
    $css = '
      .slu-stock-mini{color:#2e7d32;font-size:12px;line-height:1.25;margin:.15rem 0}
      .slu-stock-mini div{margin:0 0 2px}
      .slu-stock-mini strong{font-weight:600;color:#333}
      .slu-stock-mini .is-preferred{font-weight:600}
      .slu-stock-mini .slu-nb{display:inline-flex;gap:.25em;white-space:nowrap}
      .cart_item.pc-cart-item-updating .product-subtotal{opacity:.6}
      .pc-cart-stock-warning,.pc-cart-stock-summary{display:block;color:#852d14;background:#fff2df;border-left:4px solid #c3491a;padding:8px 10px;margin:.45rem 0;font-size:14px;line-height:1.45;text-align:left;overflow-wrap:anywhere;scroll-margin-top:9rem}
      .pc-cart-stock-summary a{display:block;color:inherit;text-decoration:underline;padding:.45rem 0;font-weight:600}
      .woocommerce-cart table.cart input.pc-cart-qty[data-pc-unavailable]{color:#742916;background:#fff2df;opacity:1;-webkit-text-fill-color:currentColor}
      .pc-cart-adjustment{display:block;color:#743410;background:#fff3dc;border-left:3px solid #bc650f;padding:6px 9px;margin:.45rem 0 0;font-size:14px;line-height:1.45;max-width:23em;overflow-wrap:anywhere;text-align:left}
      .pc-cart-problem,.pc-cart-wait{display:block;margin:.5rem 0;color:#83321d;font-size:14px;line-height:1.4;overflow-wrap:anywhere}
      .pc-cart-problem button{display:block;margin-top:.4rem;padding:8px 12px;min-height:44px;max-width:100%;white-space:normal}
      .pc-cart-unsaved .wc-proceed-to-checkout .checkout-button{opacity:.65;cursor:wait}
      .pc-cart-item-status{display:block;margin-top:.25rem;font-size:12px;color:#333}
    ';
    wp_register_style('pc-cart-inline', false);
    wp_enqueue_style('pc-cart-inline');
    wp_add_inline_style('pc-cart-inline', $css);

    // JS
    wp_enqueue_script('jquery');

    wp_add_inline_script(
        'jquery',
        'window.pcCartGuardUpdate = ' . wp_json_encode([
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('pc_cart_update_item'),
            'adjusted' => __('You entered %1$d. Available quantity for this item: %2$d. Please check the new quantity.', 'pc-cart-guard'),
            'review' => __('The quantity changed. Check the highlighted items and the total, then proceed to checkout.', 'pc-cart-guard'),
            'continuing' => __('Updating the cart… Checkout will open automatically.', 'pc-cart-guard'),
            'updating' => __('Updating cart…', 'pc-cart-guard'),
            'failed' => __('We could not confirm the change. Check the quantity and try again. The total may be out of date.', 'pc-cart-guard'),
            'retry' => __('Recalculate cart', 'pc-cart-guard'),
            'changed' => __('Your cart has changed. Reload the page and check the quantities before checking out.', 'pc-cart-guard'),
            'warehouse' => pc_cartguard_stock_message(),
            'unsaved' => __('Check the highlighted item before checking out.', 'pc-cart-guard'),
        ]) . ';',
        'before'
    );

    // (1) Кламп qty — Classic + Blocks
    wp_add_inline_script('jquery', <<<'JS'
jQuery(function($){
  var QTY_SEL = '.pc-cart-qty, .quantity .qty';
  var config = window.pcCartGuardUpdate || {};
  if (!config.ajaxUrl || !config.nonce) return; // Leave the native Woo form intact.
  var pending = Object.create(null);
  var running = null;
  var timers = Object.create(null);
  var failed = null;
  var proceed = null, review = false;
  function diagnose(code, $input, requested, accepted){
    document.dispatchEvent(new CustomEvent('pc_cart_diagnostic', {detail:{
      code:code, product:Number($input.attr('data-product-id')), requested:requested, accepted:accepted
    }}));
  }

  function adjust($input, requested, accepted){
    var $row = $input.closest('.cart_item');
    var $note = $row.find('.pc-cart-adjustment');
    if (!$note.length) {
      var $name = $row.find('.product-name').first();
      $note = $('<span class="pc-cart-adjustment" role="status"></span>')
        .appendTo($name.length ? $name : $input.parent());
    }
    $note.text((config.adjusted || '').replace('%1$d', requested).replace('%2$d', accepted));
    $input.data('pcWanted',requested);
    proceed = null;
    review = true;
  }

  function reportAdjustment($input, accepted){
    var wanted = $input.data('pcWanted');
    if (wanted != null && wanted !== accepted) {
      diagnose('adjusted', $input, wanted, accepted);
      $input.removeData('pcWanted');
    }
  }

  // Only resume a standard link to the current checkout after every write settled.
  function resume(){
    if (!proceed || review || unsettled()) return;
    var target = proceed;
    proceed = null;
    var link = document.querySelector('.wc-proceed-to-checkout a.checkout-button');
    if (!link || link.href !== target || link.origin !== location.origin ||
        link.matches('.disabled,[aria-disabled="true"]') || document.hidden ||
        document.querySelector('.woocommerce-error,.pc-cart-problem,.pc-cart-stock-summary') ||
        !document.querySelector('.woocommerce-cart-form .cart_item')) return;
    if ($('.woocommerce-cart-form').find(QTY_SEL).filter(function(){
      return this.value === '' || Number(this.value) !== confirmedQty($(this));
    }).length) return;
    location.assign(target);
  }
  window.addEventListener('pagehide', function(){ proceed = null; });
  document.addEventListener('visibilitychange', function(){ if (document.hidden) proceed = null; });

  function unsettled(){
    return !!(running || failed || Object.keys(timers).length || Object.keys(pending).length);
  }

  function checkoutState(){
    var busy = unsettled();
    $('body').toggleClass('pc-cart-unsaved', busy);
    var $checkout = $('.wc-proceed-to-checkout');
    var $wait = $checkout.find('.pc-cart-wait');
    if (!busy && !review) {
      $wait.remove();
      resume();
    } else if (failed || proceed || review) {
      if (!$wait.length) $wait = $('<span class="pc-cart-wait" role="status"></span>').prependTo($checkout);
      var text = failed ? config.unsaved : review ? config.review : config.continuing;
      if ($wait.text() !== text) $wait.text(text);
    }
  }

  function confirmedQty($input){
    return parseInt($input.attr('data-current-qty') || $input.prop('defaultValue'), 10);
  }

  function cancelQueued(key){
    clearTimeout(timers[key]);
    delete timers[key];
    delete pending[key];
  }

  // A partial update can discover zero stock even on a different row.
  function syncUnavailable(){
    var summary = document.querySelector('.pc-cart-stock-summary');
    if (!summary) return;
    proceed = null;
    var keys = new Set(summary.dataset.pcBlocked.split(' '));
    $('.woocommerce-cart-form .pc-cart-qty').each(function(){
      var $input = $(this), key = itemKey($input);
      if (!keys.has(key) || this.disabled) return;
      var $row = $input.closest('.cart_item');
      // Keep an explicit removal queued, even if the previous write was in flight.
      if (this.value !== '0') {
        cancelQueued(key);
        $input.val(confirmedQty($input));
      }
      $input.prop('disabled', true).removeData('pcWanted')
        .attr({'max':0, 'data-allowed':0, 'data-pc-unavailable':1, 'aria-describedby':'pc-stock-'+key});
      $row.find('.pc-cart-adjustment').remove();
      $('<span class="pc-cart-stock-warning" tabindex="-1"></span>').attr('id','pc-stock-'+key)
        .text(config.warehouse).appendTo($row.find('.product-name').first());
    });
    review = !!document.querySelector('.pc-cart-adjustment');
  }

  function clamp($inp){
    if ($inp.is('[data-pc-unavailable]')) return $inp.val() === '0' ? 0 : confirmedQty($inp);
    var max  = parseFloat($inp.attr('max'));
    var min  = parseFloat($inp.attr('min'));
    var step = parseFloat($inp.attr('step'));
    if (!isFinite(max)) max = Infinity;
    if (!isFinite(min)) min = 0;
    if (!isFinite(step) || step <= 0) step = 1;
    var n = parseFloat(String($inp.val() || '').trim().replace(',', '.'));
    if (!isFinite(n)) n = min;
    var requested = n;
    n = Math.max(min, Math.min(max, n));
    n = Math.floor(n / step) * step;
    // A positive edit must never turn into a delete because of a pack size.
    if (requested > 0 && n === 0) n = max >= step ? step : confirmedQty($inp);
    if (n !== requested && requested > 0) adjust($inp, requested, n);
    $inp.val(n);
    return n;
  }

  function requestClassicUpdate(){
    if (unsettled()) return;
    var $form = $('form.woocommerce-cart-form');
    var $btn  = $form.find('button[name="update_cart"]');
    if ($btn.length){
      $btn.prop('disabled', false).trigger('click');
    } else if ($form.length) {
      if (!$form.find('input[name="update_cart"]').length){
        $('<input type="hidden" name="update_cart" value="1">').appendTo($form);
      }
      $form.trigger('submit');
    }
  }

  function itemKey($input){
    var direct = String($input.data('cart-item-key') || '');
    if (direct) return direct;
    var match = String($input.attr('name') || '').match(/^cart\[([^\]]+)\]\[qty\]$/);
    return match ? match[1] : '';
  }

  function showNotices(html){
    if (!html) return;
    var $wrap = $('.woocommerce-notices-wrapper:first');
    if ($wrap.length) $wrap.html(html);
  }

  function finishNext(){
    if (running && running.quantity === 0) running.input.prop('readOnly', false);
    $('.pc-cart-item-status').remove();
    $('.cart_item.pc-cart-item-updating').removeClass('pc-cart-item-updating').removeAttr('aria-busy');
    running = null;
    processNext();
    checkoutState();
  }

  // Stop the queue on an unknown result. A full Woo form POST could otherwise
  // replay every edit, including later quantities from other rows.
  function pause(job, changed, notices){
    proceed = null;
    diagnose(changed ? 'changed' : 'cart_failed', job.input, job.input.data('pcWanted') ?? job.quantity, null);
    var $row = job.input.closest('.cart_item');
    if ($row.length && job.input[0].isConnected) {
      failed = job;
      cancelQueued(job.key);
      showNotices(notices);
      var $box = $('<div class="pc-cart-problem" role="alert"></div>')
        .text(changed ? config.changed : config.failed);
      if (!changed) {
        $('<button type="button" class="pc-cart-retry"></button>').text(config.retry)
          .on('click', function(){
            if (failed !== job) return;
            var $input = job.input;
            if ($input.val() === '') { $input.trigger('focus'); return; }
            cancelQueued(job.key);
            $box.remove();
            failed = null;
            job.manual = true;
            job.quantity = clamp($input);
            startUpdate(job);
          }).appendTo($box);
      }
      var $name = $row.find('.product-name').first();
      $box.appendTo($name.length ? $name : job.input.closest('td'));
    }
    finishNext();
  }

  function processNext(){
    if (running || failed) return;
    var keys = Object.keys(pending);
    if (!keys.length) return;

    var key = keys[0];
    var job = pending[key];
    delete pending[key];
    var $input = job.input;
    // A previous response may have clamped the quantity to this queued value.
    if (!$input[0].isConnected || confirmedQty($input) === job.quantity) {
      processNext();
      return;
    }
    startUpdate(job);
  }

  function startUpdate(job){
    running = job;
    checkoutState();
    var $input = job.input;
    var $row = $input.closest('.cart_item');
    $row.addClass('pc-cart-item-updating').attr('aria-busy', 'true');
    $input.siblings('.pc-cart-item-status').remove();
    $('<span class="pc-cart-item-status" role="status"></span>')
      .text(config.updating || '')
      .insertAfter($input);

    sendUpdate(job, false);
  }

  function renew(job){
    $.ajax({
      type: 'POST', url: config.ajaxUrl, dataType: 'json', timeout: 10000,
      data: {action:'pc_cart_refresh_nonce', cart_item_key:job.key, confirmed_quantity:confirmedQty(job.input)}
    }).done(function(response){
      var token = response && response.success && response.data && response.data.nonce;
      if (!token || typeof token !== 'string' || token === config.nonce) {
        pause(job, false);
        return;
      }
      config.nonce = token;
      // The rejected write did not happen. Fold edits made while waiting into
      // the single retry. Never turn a temporarily empty field into a removal.
      var $input = job.input;
      cancelQueued(job.key);
      if (!$input[0].isConnected || $input.val() === '' || clamp($input) === confirmedQty($input)) {
        if ($input[0].isConnected && $input.val() !== '') reportAdjustment($input, confirmedQty($input));
        finishNext();
        return;
      }
      job.quantity = Number($input.val());
      sendUpdate(job, true);
    }).fail(function(xhr){
      pause(job, xhr.status === 409);
    });
  }

  function sendUpdate(job, retried){
    var key = job.key, $input = job.input, $row = $input.closest('.cart_item');
    if (job.quantity === 0) $input.prop('readOnly', true);
    $.ajax({
      type: 'POST',
      url: config.ajaxUrl,
      dataType: 'json',
      timeout: 20000,
      data: {
        action: 'pc_cart_update_item',
        nonce: config.nonce,
        cart_item_key: key,
        quantity: job.quantity
      }
    }).done(function(response){
      var data = response && response.data;
      if (!response || response.success !== true || !data || !Number.isInteger(data.quantity)
          || data.quantity < 0 || data.cart_item_key !== key) {
        pause(job, false, data && data.notices);
        return;
      }
      if (!$input[0].isConnected) { finishNext(); return; }
      showNotices(data.notices_html);
      // A warehouse rule may have changed another row. Keep the buyer on this page.
      if (typeof data.notices_html === 'string' && data.notices_html.trim()) proceed = null;
      if (data.warehouse_unavailable) proceed = null;
      else if (retried || job.manual) diagnose(job.manual ? 'manual' : 'recovered', $input, job.quantity, data.quantity);
      var latest = !pending[key] && !timers[key] && $input.val() !== '';
      if (!data.warehouse_unavailable && data.quantity !== job.quantity) {
        proceed = null;
        review = true;
        if (latest || !data.quantity) adjust($input, $input.data('pcWanted') ?? job.quantity, data.quantity);
        else diagnose('adjusted', $input, job.quantity, data.quantity);
      }
      if (!data.warehouse_unavailable && (latest || !data.quantity)) reportAdjustment($input, data.quantity);
      // A click or a rejected removal is not a completed removal. Emit before a last-row reload.
      if (job.quantity === 0 && data.quantity === 0 && $input.is('[data-pc-unavailable]')) {
        diagnose('stock_removed', $input, confirmedQty($input), 0);
      }
      if (data.cart_empty){
        proceed = null;
        window.location.reload();
        return;
      }

      if (parseInt(data.quantity, 10) <= 0){
        cancelQueued(key);
        $row.remove();
      } else {
        $input.attr('max', data.allowed_max).attr('data-current-qty', data.quantity);
        // Never overwrite the next edit, including an empty field mid-typing.
        if (!pending[key] && !timers[key] && $input.val() !== '') $input.val(data.quantity);
        $row.find('.product-subtotal').html(data.subtotal_html);
        if (typeof data.item_data_html === 'string') {
          var $name = $row.find('.product-name');
          $name.children('dl.variation').remove();
          $name.append(data.item_data_html);
        }
        $row.removeClass('pc-cart-item-updating').removeAttr('aria-busy');
      }

      if (data.totals_html){
        $('.cart_totals').replaceWith(data.totals_html);
      }
      $(document.body).trigger('updated_cart_totals');
      $(document.body).trigger('updated_wc_div');
      finishNext();
    }).fail(function(xhr){
      // WordPress check_ajax_referer stops before the write with exactly -1.
      // Never replay generic denials, validation errors or ambiguous timeouts.
      if (!retried && xhr.status === 403 && String(xhr.responseText).trim() === '-1') {
        renew(job);
        return;
      }
      var data = xhr.responseJSON && xhr.responseJSON.data;
      pause(job, xhr.status === 404, data && data.notices);
    });
  }

  function queueUpdate($input, quantity, delay){
    var key = itemKey($input);
    quantity = Math.max(0, parseInt(quantity, 10) || 0);
    cancelQueued(key);
    var sameRow = running && running.key === key;
    if (quantity === (sameRow ? running.quantity : confirmedQty($input)) || !key || (failed && failed.key === key)) {
      if (!sameRow && !failed && quantity === confirmedQty($input)) reportAdjustment($input, quantity);
      checkoutState();
      return;
    }

    timers[key] = setTimeout(function(){
      delete timers[key];
      pending[key] = {key: key, input: $input, quantity: quantity};
      processNext();
      checkoutState();
    }, delay || 0);
    checkoutState();
  }

  $(document).on('input change', QTY_SEL, function(e){
    var $input = $(this);
    if (e.type === 'input' || (Number($input.val()) !== confirmedQty($input) && !$input.data('pcWanted'))) {
      proceed = null;
      $input.removeData('pcWanted').closest('.cart_item').find('.pc-cart-adjustment').remove();
      review = !!document.querySelector('.pc-cart-adjustment');
    }
    if ($input.val() === '') {
      cancelQueued(itemKey($input));
      checkoutState();
      return;
    }
    queueUpdate($input, clamp($input), 450);
  });
  $(document).on('blur', QTY_SEL, function(){
    var $input = $(this);
    if ($input.val() === '') {
      var key = itemKey($input);
      var last = running && running.key === key ? running.quantity : confirmedQty($input);
      if (isFinite(last)) $input.val(last);
    }
    queueUpdate($input, clamp($input), 0);
  });
  $(document).on('click', '.quantity .plus, .quantity .minus', function(){
    var $input = $(this).closest('.quantity').find('input.qty');
    setTimeout(function(){ queueUpdate($input, clamp($input), 120); }, 0);
  });

  // Woo also submits the entire form on Enter in a numeric input.
  document.addEventListener('keydown', function(event){
    if (event.key !== 'Enter' || event.isComposing || !event.target.matches('.woocommerce-cart-form .pc-cart-qty')) return;
    event.preventDefault();
    event.target.blur();
  }, true);

  document.addEventListener('click', function(event){
    if (!event.target.closest) return;
    if (event.target.closest('.wc-proceed-to-checkout .checkout-button') && document.querySelector('.pc-cart-stock-summary')) {
      proceed = null;
      event.preventDefault();
      event.stopImmediatePropagation();
      document.querySelector('.pc-cart-stock-summary a').focus();
      return;
    }
    if (!unsettled() && event.target.closest('.wc-proceed-to-checkout .checkout-button')) proceed = null;
    if (unsettled() && event.target.closest('.wc-proceed-to-checkout .checkout-button, .woocommerce-cart-form [type="submit"]')) {
      event.preventDefault();
      event.stopImmediatePropagation();
      var linkToCheckout = event.target.closest('.wc-proceed-to-checkout a.checkout-button');
      if (linkToCheckout && !review && !failed && !event.ctrlKey && !event.metaKey && !event.shiftKey &&
          !event.altKey && (!linkToCheckout.target || linkToCheckout.target === '_self') &&
          linkToCheckout.origin === location.origin && !linkToCheckout.matches('.disabled,[aria-disabled="true"]')) {
        proceed = linkToCheckout.href;
      }
      checkoutState();
      if (failed) failed.input.trigger('focus');
      return;
    }
    var link = event.target.closest('.woocommerce-cart-form .product-remove > a');
    if (!link) return;
    var $row = $(link).closest('.cart_item');
    var $input = $row.find(QTY_SEL).first();
    if (!$input.length || !itemKey($input)) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if ($input.prop('readOnly')) return;
    proceed = null;
    $input.val(0);
    queueUpdate($input, 0, 0);
  }, true);

  $(document.body).on('updated_wc_div wc_fragments_refreshed', function(){
    syncUnavailable();
    if (failed && !failed.input[0].isConnected) { failed = null; processNext(); }
    checkoutState();
    $(QTY_SEL).each(function(){ if (this.value !== '') clamp($(this)); });
  });
  $(QTY_SEL).each(function(){ clamp($(this)); });

  $(document).on('change', '#pc-slu-mode,#pc-slu-location', function(){ proceed = null; });

  // === Принудительный апдейт корзины при смене ЛОКАЦИИ/РЕЖИМА списания
  var LOC_SEL = [
    '[name="slu_location"]',
    '[name="slu_mode"]',
    '.pc-location-switcher select',
    '.pc-location-switcher input',
    '.slu-location-switch select',
    '.slu-location-switch input',
    '#pc-slu-switch select',
    '#pc-slu-switch input',
    '.pc-slu-select',
    '.slu-location-switch a'
  ].join(',');

  function pcDebounce(fn, ms){ var t; return function(){ clearTimeout(t); t=setTimeout(fn, ms||120); }; }
  var triggerUpdate = pcDebounce(requestClassicUpdate, 120);

  $(document).on('change click', LOC_SEL, function(){
    proceed = null;
    // чуть подождём, чтобы плагин успел записать куку/сессию локации
    console.log('location/mode change -> update');
    triggerUpdate();
  });
});
JS
);
}, 9999);

/* Додатковий захват — якщо тема пізно підкидає фрагменти */
add_action('wp_print_scripts', function(){
    if (!function_exists('is_cart') || !is_cart()) return;
    if (wp_script_is('wc-cart-fragments', 'enqueued')) {
        pc_cg_log('wp_print_scripts: wc-cart-fragments WAS enqueued — removing late');
        wp_dequeue_script('wc-cart-fragments');
        wp_deregister_script('wc-cart-fragments');
    }
}, 9999);

/* ================== CART UI HOOKS ================== */

/**
 * Вывод под названием позиции: «Write-off…» + мини-склады (один раз, в конце цепочки).
 */
add_filter('woocommerce_cart_item_name', function ($name, $cart_item, $cart_item_key) {
    $product = $cart_item['data'] ?? null;
    if (!$product instanceof WC_Product) return $name;

    $qty = (int) ($cart_item['quantity'] ?? 0);

    // 1) Сносим любые уже добавленные планы (и наши прежние)
    $clean = (string) $name;
    // блоки с классом pc-cart-plan
    $clean = preg_replace('~<div\s+class=(["\']).*?\bpc-cart-plan\b.*?\1[\s\S]*?</div>~iu', '', $clean);
    // подстраховка: “Списан(ня|ие): …” без класса
    $clean = preg_replace('~\s*(Списан(?:ня|ие)\s*:\s*.*?)(<br\s*/?>|</p>|</div>|$)~iu', '$2', $clean);

    // 2) Наш вывод
    $html = '';

    // — строка ПЛАНА
    if (apply_filters('pc_cart_show_plan', true)) {
        $html .= pc_cartguard_render_plan_html($product, $qty, $cart_item);
    }

    // — зелёная мини-панель складов
    if (apply_filters('pc_cart_show_stock_panel', true) && function_exists('slu_render_stock_panel')) {
        $panel = (string) slu_render_stock_panel($product, [
            'wrap_class'       => 'slu-stock-mini',
            'retail_location_id' => pc_retail_cart_location($cart_item),
            'show_primary'     => true,
            'show_others'      => true,
            'show_total'       => true,
            'hide_when_zero'   => false,
            'show_incart'      => true,
            'show_incart_plan' => false, // строку плана рисуем сами
        ]);
        $html .= '<div class="pc-cart-stocks" style="margin:.15rem 0 0">'.$panel.'</div>';
    }

    return $clean . $html;
}, 9999, 3);

/**
 * Рендер qty-инпута с корректными max/step + data-allowed.
 */
add_filter('woocommerce_cart_item_quantity', function ($product_quantity, $cart_item_key, $cart_item) {
    $product = isset($cart_item['data']) ? $cart_item['data'] : null;
    if (!$product instanceof WC_Product) return $product_quantity;

    $current = (int) $cart_item['quantity'];
    $max     = pc_cartguard_get_allowed_qty_for_cart($product, $current, $cart_item, (string) $cart_item_key);
    $step    = max(1, (int) $product->get_min_purchase_quantity());
    $name    = "cart[{$cart_item_key}][qty]";

    pc_cg_log('render qty: pid='.$product->get_id().' cur='.$current.' max='.$max.' step='.$step);

    return '<div class="quantity">'
         . '<input type="number" class="input-text qty text pc-cart-qty" '
         . ($max === 0 && pc_cartguard_single_warehouse()
            ? 'disabled data-pc-unavailable="1" aria-describedby="pc-stock-' . esc_attr($cart_item_key) . '" ' : '')
         . 'name="'.esc_attr($name).'" value="'.esc_attr($current).'" '
         . 'min="0" max="'.esc_attr($max).'" step="'.esc_attr($step).'" '
         . 'data-product-id="'.esc_attr($product->get_id()).'" '
         . 'data-allowed="'.esc_attr($max).'" data-current-qty="'.esc_attr($current).'" '
         . 'data-cart-item-key="'.esc_attr($cart_item_key).'" />'
         . '</div>';
}, 20, 3);

/* Диагностика наличия/управления остатками (оставим как есть) */
add_action('woocommerce_check_cart_items', function () {
    foreach (WC()->cart->get_cart() as $ci) {
        if (empty($ci['data']) || ! $ci['data'] instanceof WC_Product) continue;
        $p     = $ci['data'];
        $want  = (int)$ci['quantity'];
        $stock = $p->get_stock_quantity();
        $ms    = $p->get_manage_stock() ? 'on' : 'off';
        $avail = function_exists('slu_available_for_add') ? (int)slu_available_for_add($p) : (int)$stock;

        pc_cg_log(sprintf('[CHK] %s | want=%d | woo_stock=%s | manage=%s | our_avail=%d',
            $p->get_sku() ?: $p->get_id(), $want, var_export($stock,true), $ms, $avail
        ));
    }
}, 1);

/* ==== Жёсткие запреты автосписаний (как было) ==== */
add_filter('pre_option_woocommerce_hold_stock_minutes', function(){ return ''; });
add_action('init', function () {
    remove_action('woocommerce_checkout_order_processed', 'wc_maybe_reduce_stock_levels', 10);
});
add_filter('pre_option_woocommerce_hold_stock_minutes', '__return_empty_string', 9999);
add_filter('woocommerce_can_reduce_order_stock', '__return_false', 9999);
remove_action('woocommerce_checkout_order_processed', 'wc_maybe_reduce_stock_levels', 10);
remove_action('woocommerce_payment_complete',          'wc_maybe_reduce_stock_levels', 10);
remove_action('woocommerce_order_status_processing',   'wc_maybe_reduce_stock_levels', 10);
remove_action('woocommerce_order_status_completed',    'wc_maybe_reduce_stock_levels', 10);

/* Барьер: на фронте запретить записи _stock/_stock_status/_stock_at_* (кроме «наших окон») */
add_filter('update_post_metadata', function($check,$post_id,$key,$val){
    if ($key!=='_stock' && $key!=='_stock_status' && strpos($key,'_stock_at_')!==0) return $check;
    if (is_admin() || (defined('DOING_CRON') && DOING_CRON)) return $check;
    if (did_action('woocommerce_order_status_processing') || did_action('woocommerce_order_status_completed')) return $check;
    pc_cg_log(sprintf('[STOCK-BARRIER] blocked write: post=%d key=%s new=%s url=%s',
        (int)$post_id,$key,is_scalar($val)?$val:json_encode($val),$_SERVER['REQUEST_URI']??''));
    return false;
}, 9999, 4);
