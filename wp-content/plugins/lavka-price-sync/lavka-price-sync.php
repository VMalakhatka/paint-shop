<?php
/**
 * Plugin Name: Lavka Price Sync
 * Description: Sync role-based prices from Java service to WooCommerce (meta: _wpc_price_role_<role>).
 * Version: 0.7.2
 * Text Domain: lavka-price-sync
 * Domain Path: /languages
 */
if (!defined('ABSPATH')) exit;

add_action('init', function () {
    load_plugin_textdomain('lavka-price-sync', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

define('LPS_OPT_MAIN',    'lps_options');
define('LPS_OPT_MAPPING', 'lps_role_contract_map');
define('LPS_CRON_HOOK',   'lps_cron_price_sync');
define('LPS_CAP',         'manage_lavka_prices');
define('LPS_DEF_BATCH',   500);
define('LPS_MIN_BATCH',   50);
define('LPS_MAX_BATCH',   2000);

// ---- CRON (price sync) ----
if (!defined('LPS_OPT_CRON')) define('LPS_OPT_CRON', 'lps_cron_price'); // опция расписания

require_once __DIR__.'/inc/helpers.php';
require_once __DIR__.'/inc/logs.php';
require_once __DIR__ . '/inc/cron.php';
require_once __DIR__ . '/inc/accounting-prices-cron.php';
require_once __DIR__ . '/inc/accounting-price-diagnostics.php';
require_once __DIR__ . '/inc/accounting-price-campaign.php';
require_once __DIR__ . '/inc/purchase-planning-model.php';
require_once __DIR__ . '/inc/product-availability.php';
require_once __DIR__ . '/inc/analytics-scenarios.php';

register_activation_hook(__FILE__, function () {
    if (function_exists('lps_cron_reschedule_price')) lps_cron_reschedule_price();
    if (function_exists('lps_accounting_prices_native_reschedule')) lps_accounting_prices_native_reschedule();
    if (function_exists('lps_analytics_scenarios_install')) lps_analytics_scenarios_install();
});
register_deactivation_hook(__FILE__, function () {
    if (function_exists('lps_cron_clear_all')) lps_cron_clear_all();
    wp_unschedule_hook(LPS_PRICE_TICK);
    if (function_exists('lps_accounting_prices_native_clear_schedules')) lps_accounting_prices_native_clear_schedules();
});

require_once __DIR__.'/inc/admin-ui.php';
require_once __DIR__.'/inc/mapping.php';
require_once __DIR__.'/inc/sync.php';
require_once __DIR__.'/inc/accounting-prices.php';
require_once __DIR__.'/inc/product-analytics.php';
require_once __DIR__.'/inc/analytics-snapshot-queue.php';
require_once __DIR__.'/inc/product-analytics-export.php';
require_once __DIR__.'/inc/monthly-investment-export.php';
require_once __DIR__.'/inc/purchase-drafts.php';
require_once __DIR__.'/inc/purchase-planning.php';
require_once __DIR__.'/inc/supplier-prices.php';
require_once __DIR__.'/inc/folio-product-cards.php';
require_once __DIR__.'/inc/folio-product-cards-import.php';
require_once __DIR__.'/inc/folio-product-cards-xlsx.php';
require_once __DIR__.'/inc/folio-currency.php';
require_once __DIR__.'/inc/folio-manager.php';

add_action('init', function () {
  foreach (['administrator','shop_manager'] as $r) {
    if ($role = get_role($r)) $role->add_cap(LPS_CAP);
  }
});

// anchor: ACTIVATION-LOGS
register_activation_hook(__FILE__, function(){
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    global $wpdb;
    $table = $wpdb->prefix . 'lps_price_logs';
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE {$table} (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      started_at DATETIME NOT NULL,
      finished_at DATETIME NULL,
      mode VARCHAR(20) NOT NULL DEFAULT 'manual',   -- manual|cron
      triggered_by BIGINT UNSIGNED NULL,            -- user id, если есть
      ok TINYINT(1) NOT NULL DEFAULT 0,
      total INT UNSIGNED NOT NULL DEFAULT 0,
      updated_retail INT UNSIGNED NOT NULL DEFAULT 0,
      updated_roles INT UNSIGNED NOT NULL DEFAULT 0,
      not_found INT UNSIGNED NOT NULL DEFAULT 0,
      csv_path TEXT NULL,                           -- путь к CSV (uploads)
      sample_json LONGTEXT NULL,                    -- маленький sample
      PRIMARY KEY (id),
      KEY started_at (started_at),
      KEY mode (mode)
    ) {$charset};";
    dbDelta($sql);
});
