<?php
/**
 * Plugin Name: PC Stock Availability
 * Description: Keep signed warehouse balances separate from sellable WooCommerce stock.
 * Version: 1.0.1
 */
defined('ABSPATH') || exit;

/** A quality hold follows the SKU even after re-import. Never change the warehouse ledger. */
function pc_stock_sale_blocked(int $product_id): bool {
    if ($product_id <= 0) return false;
    return pc_stock_sku_held((string) get_post_meta($product_id, '_sku', true));
}

function pc_stock_sku_held(string $sku): bool {
    $sku = strtoupper(trim($sku));
    return $sku !== '' && in_array($sku, (array) apply_filters('pc_stock_held_skus', ['P-050-014']), true);
}

/** One signed balance per valid term. Exclude old slug keys and deleted locations. */
function pc_stock_location_quantities(int $product_id, bool $all_locations = false): array {
    $ids = $all_locations ? [] : get_the_terms($product_id, 'location');
    if (is_wp_error($ids)) return [];
    if ($ids) {
        $ids = wp_list_pluck($ids, 'term_id');
    } else {
        $ids = get_terms(['taxonomy'=>'location', 'hide_empty'=>false, 'fields'=>'ids']);
        if (is_wp_error($ids)) return [];
    }
    $balances = [];
    foreach ($ids as $id) {
        $value = get_post_meta($product_id, '_stock_at_' . (int) $id, true);
        if (is_numeric($value)) $balances[(int) $id] = (float) $value;
    }
    return $balances;
}

function pc_stock_positive_total(array $balances): float {
    $total = 0.0;
    foreach ($balances as $value) $total += max(0.0, (float) $value);
    return round($total, 3);
}

// WC caches wc_get_product_terms() separately from WordPress term relationships.
// Flush only when the assignment actually changes, not for each repeated import.
function pc_stock_location_change($object_id, $term_ids, $taxonomy): void {
    if ($taxonomy !== 'location') return;
    if (class_exists('WC_Cache_Helper')) WC_Cache_Helper::invalidate_cache_group('product_' . (int) $object_id);
    unset($GLOBALS['slu_location_stock_request_cache'][(int) $object_id]);
}
add_action('added_term_relationship', 'pc_stock_location_change', 10, 3);
add_action('deleted_term_relationships', 'pc_stock_location_change', 10, 3);

/** Called only by trusted stock writers. Keep the existing metadata write barriers. */
function pc_stock_publish_total(int $product_id, float $total, bool $update_status = true, bool $reconcile = false): ?float {
    global $wpdb;
    $held = pc_stock_sale_blocked($product_id);
    $total = $held ? 0.0 : max(0.0, round($total, 3));
    $status = $total > 0 ? 'instock' : 'outofstock';
    $raw = get_post_meta($product_id, '_stock', true);
    $qty_changed = !is_numeric($raw) || (float) $raw !== $total;
    $status_changed = ($update_status || $held) && get_post_meta($product_id, '_stock_status', true) !== $status;
    if (!$qty_changed && !$status_changed && !$reconcile && !$held) return $total;
    if ($qty_changed && !update_post_meta($product_id, '_stock', wc_format_decimal($total, 3))) return null;
    if ($status_changed && !update_post_meta($product_id, '_stock_status', $status)) return null;
    // Only touch existing index rows and fields whose writes succeeded. Never save an
    // entire WC_Product in the importer (SLW would re-enter its own stock handler).
    $fields = [];
    if (get_post_meta($product_id, '_manage_stock', true) === 'yes') $fields['stock_quantity'] = $total;
    // A previous import can leave the index status blank even when postmeta is correct.
    if (($update_status || $held) && get_post_meta($product_id, '_stock_status', true) === $status) {
        $fields['stock_status'] = $status;
    }
    if ($fields && isset($wpdb->wc_product_meta_lookup)) {
        if (false === $wpdb->update($wpdb->wc_product_meta_lookup, $fields, ['product_id'=>$product_id])) return null;
        wp_cache_delete('lookup_table', 'object_' . $product_id);
    }
    if (isset($fields['stock_status']) && taxonomy_exists('product_visibility') && get_post_type($product_id) === 'product') {
        $term = get_term_by('slug', 'outofstock', 'product_visibility');
        $should_hide = $total <= 0;
        if ($term && has_term((int) $term->term_id, 'product_visibility', $product_id) !== $should_hide) {
            if ($total > 0) wp_remove_object_terms($product_id, (int) $term->term_id, 'product_visibility');
            else wp_add_object_terms($product_id, (int) $term->term_id, 'product_visibility');
        }
    }
    if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($product_id);
    return $total;
}

/**
 * Bridge the interval before the next import and SLW's signed sum on product save.
 * Only correct a recognizable signed aggregate. Do not revive a separate manual zero.
 * The fast path uses the post-meta cache already primed for catalogue products.
 */
function pc_stock_corrected_total(WC_Product $product): ?float {
    $id = (int) $product->get_id();
    if (!$id || !$product->is_type(['simple','variation'])) return null;
    if (pc_stock_sale_blocked($id)) return 0.0;
    $raw = $product->get_stock_quantity('edit');
    if (!is_numeric($raw)) return null;
    foreach (get_post_meta($id) as $key => $rows) {
        if (!str_starts_with($key, '_stock_at_') || (float) ($rows[0] ?? 0) >= 0) continue;
        $balances = pc_stock_location_quantities($id);
        if (!$balances || min($balances) >= 0) return null;
        $positive = pc_stock_positive_total($balances);
        $signed = round(array_sum($balances), 3);
        if ((float) $raw === $signed || (float) $raw === $positive) return $positive;
        return null;
    }
    return null;
}

function pc_stock_view_quantity($qty, $product) {
    if (!$product instanceof WC_Product) return $qty;
    $corrected = pc_stock_corrected_total($product);
    return $corrected === null ? $qty : wc_stock_amount($corrected);
}

function pc_stock_view_status($status, $product) {
    if (!$product instanceof WC_Product) return $status;
    if (pc_stock_sale_blocked((int) $product->get_id())) return 'outofstock';
    if ($status !== 'outofstock' || (float) $product->get_stock_quantity('edit') > 0) return $status;
    $qty = pc_stock_corrected_total($product);
    return $qty > abs((float) get_option('woocommerce_notify_no_stock_amount', 0)) ? 'instock' : $status;
}

foreach (['woocommerce_product_get_', 'woocommerce_product_variation_get_'] as $prefix) {
    add_filter($prefix . 'stock_quantity', 'pc_stock_view_quantity', 11, 2);
    add_filter($prefix . 'stock_status', 'pc_stock_view_status', 11, 2);
}

// Stock Locations for WooCommerce recomputes a signed sum at priority 10.
// Respect its explicit store selection. Paint Core checks the pinned store of each
// cart line separately, so a change of the retail header must not invalidate it.
function pc_stock_after_slw($available, $product) {
    if (!$product instanceof WC_Product) return $available;
    if (pc_stock_sale_blocked((int) $product->get_id())) return false;
    if ($available || !has_filter(current_filter(), 'slw_woocommerce_product_is_in_stock')) return $available;
    if (function_exists('get_slw_stock_location_selected') && get_slw_stock_location_selected()) return $available;
    return pc_stock_corrected_total($product) > 0 && $product->get_stock_status() === 'instock';
}
foreach (['woocommerce_product_is_in_stock', 'woocommerce_variation_is_in_stock'] as $hook) {
    add_filter($hook, 'pc_stock_after_slw', 11, 2);
}

function pc_stock_allow_purchase($allowed, $product) {
    return $allowed && (!$product instanceof WC_Product || !pc_stock_sale_blocked((int) $product->get_id()));
}
add_filter('woocommerce_is_purchasable', 'pc_stock_allow_purchase', 999, 2);
add_filter('woocommerce_variation_is_purchasable', 'pc_stock_allow_purchase', 999, 2);

add_action('woocommerce_before_product_object_save', static function ($product): void {
    if (!$product instanceof WC_Product || !$product->get_id() || !$product->get_manage_stock('edit')) return;
    if (!array_intersect(['stock_quantity','stock_status'], array_keys($product->get_changes()))) return;
    $qty = pc_stock_corrected_total($product);
    if ($qty === null) return;
    $product->set_stock_quantity($qty);
    if (pc_stock_sale_blocked((int) $product->get_id())) $product->set_stock_status('outofstock');
});
