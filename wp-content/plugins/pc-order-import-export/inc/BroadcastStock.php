<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** One read of all location quantities, under the campaign lock, before any file is built. */
final class BroadcastStock {
    public static function capture(array $ids): array {
        global $wpdb;
        $locations = PriceList::location_ids();
        if (!$locations) throw new \RuntimeException(__('Selling warehouses are not mapped.','pc-order-import-export'));
        wp_raise_memory_limit('admin');
        wc_set_time_limit(180);
        $parents = $held = [];
        foreach (BroadcastPricing::products($ids) as $product) {
            $id = $product->get_id();
            $parent = $parents[$id] = PriceList::stock_parent($product);
            // The SKU hold check reads post meta. Run it inside the primed product batch,
            // before products() releases that batch's runtime cache.
            if (PriceList::stock_blocked($id, $parent)) $held[$id] = true;
        }
        unset($product);
        $owners = array_unique(array_merge(array_keys($parents), array_filter($parents)));
        if (!$owners) throw new \RuntimeException(__('No published products are available for this mailing.','pc-order-import-export'));

        // Use the same first meta value as get_post_meta(..., true), without mixing cached
        // values from different syncs. Never hold a transaction open while building Excel.
        $keys = array_map(static fn($location) => '_stock_at_' . $location, $locations);
        $list = implode(',', array_map('intval', $owners));
        $params = implode(',', array_fill(0, count($keys), '%s'));
        $at = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
             WHERE post_id IN ($list) AND meta_key IN ($params) ORDER BY meta_id", $keys
        ), ARRAY_N);
        if (!is_array($rows) || $wpdb->last_error) {
            throw new \RuntimeException(__('Could not capture stock for the mailing. No emails were sent.', 'pc-order-import-export'));
        }
        $meta = [];
        foreach ($rows as [$owner, $key, $value]) $meta[$owner][$key] ??= $value;
        $read = static fn($id, $key) => $meta[$id][$key] ?? '';
        $values = array_fill_keys($ids, null);
        foreach ($parents as $id => $parent) {
            $values[$id] = isset($held[$id]) ? 0.0 : PriceList::sum_locations($locations, $id, $parent, $read);
        }
        return ['at'=>$at, 'locations'=>$locations, 'values'=>$values];
    }
}
