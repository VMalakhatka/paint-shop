<?php
/** WP-CLI only. Compare persisted simple catalogue products, never invoke import or repair. */
if (!defined('WP_CLI') || !WP_CLI) exit(1);
if (!class_exists('Lavka_Stock_Index') || !function_exists('lavka_map_collect')) {
    WP_CLI::error('Stock index checker unavailable.');
}
$locations = [];
foreach (lavka_map_collect() as $row) {
    if (!empty($row['term_id']) && array_filter((array) ($row['codes'] ?? []), 'strlen')) {
        $locations[] = (int) $row['term_id'];
    }
}
try {
    WP_CLI::line(wp_json_encode(Lavka_Stock_Index::audit($locations)));
} catch (Throwable $e) {
    WP_CLI::error('Stock audit incomplete. Verify the catalogue scope, warehouses and WooCommerce tables.');
}
