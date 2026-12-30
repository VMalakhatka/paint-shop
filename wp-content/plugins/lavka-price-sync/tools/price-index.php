<?php
// wp eval-file wp-content/plugins/lavka-price-sync/tools/price-index.php [preview|repair]
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) exit;

(static function (array $args): void {
    global $wpdb;
    if (!in_array($args, [[], ['preview'], ['repair']], true) || !function_exists('lps_sync_price_lookup')) {
        WP_CLI::error('Activate Lavka Price Sync and specify preview or repair.');
    }
    $preview = $args !== ['repair'];
    $guard = null;
    $token = null;
    if (!$preview) {
        if (!function_exists('lavka_ecosystem_lock_acquire') || get_option(LPS_PRICE_JOB)) {
            WP_CLI::error('Price job pending or ecosystem lock unavailable.');
        }
        $lock = lavka_ecosystem_lock_acquire('lavka-price-sync', 'price_lookup_repair', 'cli',
            'WooCommerce price index', 15 * MINUTE_IN_SECONDS);
        if (empty($lock['ok']) || empty($lock['token'])) WP_CLI::error('Synchronization busy.');
        $token = $lock['token'];
        $guard = static function () use ($token): void {
            if (!lps_price_job_owns($token)) throw new LPS_Price_Job_Error('LEASE_LOST');
        };
    }
    $last = $total = $count = 0;
    $error = null;
    try {
        do {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                  WHERE p.post_type='product' AND p.post_status='publish' AND p.ID > %d
                    AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m
                                 WHERE m.post_id=p.ID AND m.meta_key='_price' AND m.meta_value<>'')
                  ORDER BY p.ID LIMIT 500", $last
            ));
            if ($wpdb->last_error) throw new LPS_Price_Job_Error('PRICE_SCAN_FAILED');
            if (!$ids) break;
            $count += lps_sync_price_lookup($ids, $guard, $preview);
            $total += count($ids);
            $last = (int) end($ids);
        } while (count($ids) === 500);
    } catch (LPS_Price_Job_Error $e) {
        $error = $e->getMessage();
    } finally {
        if ($token && lps_price_job_owns($token)) lavka_ecosystem_lock_release($token);
    }
    if ($error) WP_CLI::error("$error; last complete page ended at ID $last. Run preview again.");
    WP_CLI::success(sprintf('checked=%d %s=%d', $total, $preview ? 'mismatched' : 'updated', $count));
})($args ?? []);
