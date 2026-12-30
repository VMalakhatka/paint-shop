<?php
defined('ABSPATH') || exit;

/**
 * Use Woo's non-empty _price range, never a role price or the Java payload.
 * Only change the two price columns: a full row REPLACE can overwrite stock.
 * Replaying unchanged meta must also repair a stale index.
 */
function lps_sync_price_lookup(array $product_ids, ?callable $guard = null, bool $preview = false): int {
    global $wpdb;
    $changed = 0;
    $ids = array_unique(array_map('intval', $product_ids));
    foreach (array_chunk($ids, 100) as $batch) {
        $in = implode(',', $batch);
        $lookup = $wpdb->prefix . 'wc_product_meta_lookup';
        $source = "SELECT post_id, MIN(CAST(meta_value AS DECIMAL(19,4))) AS lo,
                           MAX(CAST(meta_value AS DECIMAL(19,4))) AS hi
                    FROM {$wpdb->postmeta}
                   WHERE post_id IN ($in) AND meta_key = '_price' AND meta_value <> ''
                   GROUP BY post_id
                  HAVING SUM(meta_value NOT REGEXP '^-?[0-9]{1,15}([.][0-9]+)?$') = 0";
        $join = "$lookup AS l INNER JOIN ($source) AS p ON p.post_id = l.product_id";
        $match = 'l.min_price <=> p.lo AND l.max_price <=> p.hi';
        $check = "SELECT COUNT(*) FROM $join WHERE $match";
        if ($preview) {
            $verified = $wpdb->get_var($check);
            if ($wpdb->last_error || $verified === null) {
                throw new LPS_Price_Job_Error('PRICE_LOOKUP_NOT_CONFIRMED');
            }
            $changed += count($batch) - (int) $verified;
            continue;
        }
        if ($guard) $guard();
        $rows = $wpdb->query("UPDATE $join SET l.min_price = p.lo, l.max_price = p.hi
                              WHERE l.product_id IN ($in) AND NOT ($match)");
        if ($rows === false) {
            throw new LPS_Price_Job_Error('PRICE_LOOKUP_WRITE_FAILED');
        }
        if ($rows) {
            $changed += $rows;
            foreach ($batch as $id) {
                wp_cache_delete('lookup_table', 'object_' . $id);
            }
            wp_cache_set_posts_last_changed();
        }
        // Zero affected rows can mean either a valid replay or missing data.
        $verified = $wpdb->get_var($check);
        if ($wpdb->last_error || (int) $verified !== count($batch)) {
            throw new LPS_Price_Job_Error('PRICE_LOOKUP_NOT_CONFIRMED');
        }
    }
    return $changed;
}
