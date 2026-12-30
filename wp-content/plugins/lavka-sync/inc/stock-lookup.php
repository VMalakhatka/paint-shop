<?php
defined('ABSPATH') || exit;

/**
 * Checkpointed stock pulls must repair stale lookup values even on an unchanged
 * replay. Read only persisted Woo values. Never replace a row or change prices.
 */
function lavka_reconcile_stock_lookup(array $product_ids, ?callable $guard = null): void {
    global $wpdb;
    $ids = array_unique(array_map('intval', $product_ids));
    if (!$ids) return;
    if (min($ids) < 1) throw new RuntimeException('INVALID_STOCK_PRODUCT');
    foreach (array_chunk($ids, 100) as $batch) {
        $in = implode(',', $batch);
        $lookup = $wpdb->prefix . 'wc_product_meta_lookup';
        $source = "SELECT post_id,
                 MAX(CASE WHEN meta_key = '_stock' THEN meta_value END) AS qty,
                 MAX(CASE WHEN meta_key = '_manage_stock' THEN meta_value END) AS managed,
                 MAX(CASE WHEN meta_key = '_stock_status' THEN meta_value END) AS state
            FROM {$wpdb->postmeta}
           WHERE post_id IN ($in) AND meta_key IN ('_stock','_stock_status','_manage_stock')
           GROUP BY post_id
          HAVING SUM(meta_key='_stock')=1 AND SUM(meta_key='_stock_status')=1
             AND SUM(meta_key='_manage_stock')<=1
             AND (managed IS NULL OR managed IN ('yes','no',''))
             AND qty REGEXP '^-?[0-9]{1,15}([.][0-9]{1,6})?$'
             AND state IN ('instock','outofstock','onbackorder')";
        $join = "$lookup AS l INNER JOIN ($source) AS s ON s.post_id=l.product_id";
        $quantity = "IF(s.managed='yes',CAST(s.qty AS DECIMAL(21,6)),l.stock_quantity)";
        $match = "(l.stock_quantity <=> $quantity) AND (l.stock_status <=> s.state)";
        if ($guard && !$guard()) throw new RuntimeException('STOCK_LEASE_LOST');
        $rows = $wpdb->query("UPDATE $join SET l.stock_quantity=$quantity, l.stock_status=s.state
                               WHERE l.product_id IN ($in) AND NOT ($match)");
        if ($rows === false) throw new RuntimeException('STOCK_LOOKUP_WRITE_FAILED');
        if ($rows) {
            foreach ($batch as $id) wp_cache_delete('lookup_table', 'object_' . $id);
            wp_cache_set_posts_last_changed();
        }
        // Zero affected rows alone is not evidence that the submitted IDs exist.
        $count = $wpdb->get_var("SELECT COUNT(*) FROM $join WHERE $match");
        if ($wpdb->last_error || (int)$count !== count($batch)) {
            throw new RuntimeException('STOCK_LOOKUP_NOT_CONFIRMED');
        }
    }
}
