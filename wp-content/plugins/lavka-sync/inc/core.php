<?php
if (!defined('ABSPATH')) exit;

if (!defined('LAVKA_SYNC_OPTION')) {
    define('LAVKA_SYNC_OPTION', 'lavka_sync_options');
}

function lavka_sync_debug_enabled(): bool {
    if (defined('LAVKA_SYNC_DEBUG_LOG')) {
        return (bool) LAVKA_SYNC_DEBUG_LOG;
    }

    return defined('WP_DEBUG') && WP_DEBUG;
}

function lavka_sync_debug_log(string $message): void {
    if (!lavka_sync_debug_enabled()) {
        return;
    }

    error_log($message);
}

function lavka_sync_release_memory(): void {
    if (isset($GLOBALS['wp_object_cache']->cache)) {
        $GLOBALS['wp_object_cache']->cache = [];
    }

    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
}

/** Опции плагина (единая точка правды) */
if (!function_exists('lavka_sync_get_options')) {
    function lavka_sync_get_options(): array {
        $defaults = [
            // UI / интеграционные настройки
            'java_base_url' => 'http://127.0.0.1:8080',
            'api_token'     => '',
            'supplier'      => 'KREUL',
            'stock_id'      => '7',
            'schedule'      => 'off', // off|hourly|twicedaily|daily
            'java_wh_path'    => '/warehouses', // <— НОВОЕ: эндпоинт Java со справочником складов
            'java_stock_query_path' => '/admin/stock/stock/query',
            'java_stock_movement_path'    => '/admin/stock/stock/movements',

            // Флаги поведения при записи остатков
            'set_manage'          => true,
            'upd_status'          => true,
            'attach_terms'        => true,
            'set_primary'         => false,
            'duplicate_slug_meta' => false,
        ];
        $options = wp_parse_args(get_option(LAVKA_SYNC_OPTION, []), $defaults);

        // Legacy primary location was used as a display/allocation hint and can
        // make individual products prefer the wrong warehouse. Keep it off.
        $options['set_primary'] = false;

        return $options;
    }
}

add_action('admin_init', 'lavka_sync_maybe_upgrade');

function lavka_sync_install(){ lavka_sync_run_dbdelta(); update_option('lavka_sync_db_ver','1.1'); }
function lavka_sync_maybe_upgrade(){
  $v = get_option('lavka_sync_db_ver','1.0');
  if (version_compare($v,'1.1','<')) {
    lavka_sync_run_dbdelta();
    update_option('lavka_sync_db_ver','1.1');
  }
}
function lavka_sync_run_dbdelta(){
  global $wpdb;
  $t = $wpdb->prefix.'lavka_sync_logs';
  $charset = $wpdb->get_charset_collate();
  $sql = "CREATE TABLE $t (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ts DATETIME NOT NULL,
    action VARCHAR(64) NOT NULL,
    supplier VARCHAR(191) NOT NULL DEFAULT '',
    stock_id INT NOT NULL DEFAULT 0,
    dry TINYINT(1) NOT NULL DEFAULT 0,
    changed_since_hours INT NULL,
    updated INT NOT NULL DEFAULT 0,
    not_found INT NOT NULL DEFAULT 0,
    duration_ms INT NOT NULL DEFAULT 0,
    status VARCHAR(32) NOT NULL DEFAULT 'OK',
    message TEXT NULL,
    errors LONGTEXT NULL,
    user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY action (action),
    KEY ts (ts),
    KEY status (status)
  ) $charset;";
  require_once ABSPATH.'wp-admin/includes/upgrade.php';
  dbDelta($sql);
}

function lavka_sync_grant_capabilities(): void {
    foreach (['administrator','shop_manager','lavka_manager'] as $role_name) {
        if ($role = get_role($role_name)) {
            if (!$role->has_cap('manage_lavka_sync')) {
                $role->add_cap('manage_lavka_sync');
            }
            if (!$role->has_cap('view_lavka_reports')) {
                $role->add_cap('view_lavka_reports');
            }
        }
    }
}

/** Разрешаем Application Passwords в локалке/HTTP (если нужно) */
add_filter('wp_is_application_passwords_available', function ($available) {
    if ($available) return true;
    if (defined('LAVKA_ALLOW_APP_PW_OVER_HTTP') && LAVKA_ALLOW_APP_PW_OVER_HTTP) return true;

    $host    = $_SERVER['HTTP_HOST']   ?? '';
    $remote  = $_SERVER['REMOTE_ADDR'] ?? '';
    $is_local = in_array($remote, ['127.0.0.1','::1'], true)
             || str_contains($host, 'localhost')
             || str_ends_with($host, '.local');
    return $is_local ? true : $available;
}, 10, 1);

/** Роли/права + таблица логов на активации (регаем из core, указывая главный файл) */
register_activation_hook(dirname(__DIR__) . '/lavka-sync.php', function () {
    // Роль на базе shop_manager
    $base = get_role('shop_manager');
    if ($base && !get_role('lavka_manager')) {
        add_role('lavka_manager', 'Lavka Manager', $base->capabilities);
    }
    lavka_sync_grant_capabilities();

    // Таблица логов
    global $wpdb;
    $table   = $wpdb->prefix . 'lavka_sync_logs';
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta("
        CREATE TABLE {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        ts DATETIME NOT NULL,
        action VARCHAR(50) NOT NULL,
        supplier VARCHAR(100) NOT NULL,
        stock_id INT NOT NULL,
        dry TINYINT(1) NOT NULL DEFAULT 0,
        changed_since_hours INT NULL,
        updated INT NOT NULL DEFAULT 0,
        not_found INT NOT NULL DEFAULT 0,
        duration_ms INT NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT 'OK',
        message TEXT NULL,
        errors LONGTEXT NULL,
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY ts (ts),
        KEY action (action)
        ) {$charset};
    ");
});

/** На всякий случай — дожимаем капы на init */
add_action('init', 'lavka_sync_grant_capabilities');

/* =========================
 * ВСПОМОГАТЕЛЬНЫЕ ФУНКЦИИ
 * ========================= */

/** Быстрый поиск товара по SKU (product/variation) */
function lavka_find_product_id_by_sku(string $sku): int {
    $sku = trim($sku);
    if ($sku === '') return 0;

    if (function_exists('wc_get_product_id_by_sku')) {
        $pid = (int) wc_get_product_id_by_sku($sku);
        if ($pid) return $pid;
    }
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT p.ID
         FROM {$wpdb->posts} p
         JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sku'
         WHERE m.meta_value = %s AND p.post_type IN ('product','product_variation')
         LIMIT 1", $sku
    ));
}

/** Кэш термов location по slug */
function lavka_get_location_term_by_slug(string $slug) {
    static $cache = [];
    $slug = sanitize_title($slug);
    if ($slug === '') return null;
    if (array_key_exists($slug, $cache)) return $cache[$slug];
    $t = get_term_by('slug', $slug, 'location');
    $cache[$slug] = ($t && !is_wp_error($t)) ? $t : null;
    return $cache[$slug];
}

/** Привязка товара к термину location (если отсутствует) */
function lavka_attach_location_term(int $product_id, int $term_id): void {
    $terms = wp_get_object_terms($product_id, 'location', ['fields' => 'ids']);
    if (is_wp_error($terms)) return;
    if (!in_array($term_id, array_map('intval', $terms), true)) {
        wp_set_object_terms($product_id, array_merge($terms ?: [], [$term_id]), 'location', false);
    }
}

/** Поставить primary location, если не стоит */
function lavka_set_primary_location_if_missing(int $product_id, int $term_id): void {
    $cur = (int) get_post_meta($product_id, '_yoast_wpseo_primary_location', true);
    if (!$cur) update_post_meta($product_id, '_yoast_wpseo_primary_location', $term_id);
}

/**
 * Java sends the complete list of mapped term IDs. Bulk/slug callers can send
 * one location at a time. In either case an explicit zero replaces old stock.
 */
function lavka_write_stock_for_sku(string $sku, array $lines, array $opts): array {
    $pid = lavka_find_product_id_by_sku($sku);
    if (!$pid) {
        return ['sku' => $sku, 'found' => false];
    }

    // A stale lookup SKU must not redirect a warehouse update to another product.
    if (trim((string)get_post_meta($pid, '_sku', true)) !== trim($sku)) {
        return ['sku'=>$sku, 'found'=>false, 'lines'=>[['ok'=>false, 'error'=>'stock_sku_mismatch']]];
    }
    $dry = !empty($opts['dry']);
    $rows = [];
    $incoming = [];
    $mapped = $opts['location_ids'] ?? null;
    foreach ($lines as $row) {
        if (!is_numeric($row['qty'] ?? null)) {
            $rows[] = ['ok' => false, 'error' => 'qty_invalid'];
            continue;
        }
        $qty = (float)$row['qty'];
        $tid = (int)($row['term_id'] ?? $row['id'] ?? 0);
        $term = $tid > 0 ? get_term($tid, 'location')
            : lavka_get_location_term_by_slug((string)($row['location_slug'] ?? ''));
        if (!$term || is_wp_error($term) || ($mapped !== null && !in_array((int)$term->term_id, $mapped, true))) {
            $rows[] = ['ok' => false, 'term_id' => $tid, 'qty' => $qty, 'error' => 'term_not_found'];
            continue;
        }
        // A later line for the same term replaces the previous one, as in postmeta.
        $incoming[(int)$term->term_id] = wc_format_decimal($qty, 3);
    }

    $writeFailed = false;
    $sum = 0.0;
    if ($incoming) {
        $quantities = $incoming;
        if ($mapped === null && function_exists('pc_stock_location_quantities')) {
            $quantities += pc_stock_location_quantities($pid, true);
        } else {
            // Complete Java batches do not need to fetch existing stock.
            $ids = $mapped ?? get_terms(['taxonomy' => 'location', 'hide_empty' => false, 'fields' => 'ids']);
            if (!is_wp_error($ids)) {
                foreach ($ids as $id) {
                    $quantities[$id] ??= get_post_meta($pid, '_stock_at_' . (int)$id, true);
                }
            }
        }
        $sum = function_exists('pc_stock_positive_total') ? pc_stock_positive_total($quantities)
            : round(array_sum(array_map(static fn($qty) => max(0.0, (float)$qty), $quantities)), 3);

        if (!$dry) {
            foreach ($incoming as $tid => $value) {
                $key = '_stock_at_' . $tid;
                if (!update_post_meta($pid, $key, $value) && get_post_meta($pid, $key, true) !== $value) {
                    $rows[] = ['ok' => false, 'term_id' => $tid, 'error' => 'stock_write_failed'];
                    $writeFailed = true;
                    break;
                }
            }
            if (!$writeFailed && !empty($opts['attach_terms'])) {
                wp_set_object_terms($pid, array_keys($incoming), 'location', true);
            }
        }
    }

    if (!$incoming || $writeFailed) {
        // Never publish an empty or rejected batch as a zero-stock snapshot.
        $sum = (float)get_post_meta($pid, '_stock', true);
    } elseif (!$dry && function_exists('pc_stock_publish_total')) {
        $sum = pc_stock_publish_total($pid, $sum, !empty($opts['upd_status']), min($quantities) < 0);
        if ($sum === null) {
            $rows[] = ['ok' => false, 'error' => 'stock_total_write_failed'];
            $sum = (float) get_post_meta($pid, '_stock', true);
        }
    } else {
        $held = function_exists('pc_stock_sale_blocked') && pc_stock_sale_blocked($pid);
        if ($held) $sum = 0.0;
        if (!$dry) {
            update_post_meta($pid, '_stock', wc_format_decimal($sum, 3));
            if ($held || !empty($opts['upd_status'])) {
                update_post_meta($pid, '_stock_status', $sum > 0 ? 'instock' : 'outofstock');
            }
            if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($pid);
        }
    }

    return [
        'sku'        => $sku,
        'found'      => true,
        'product_id' => (int)$pid,
        'total'      => (float)$sum,
        'lines'      => $rows,
        'dry'        => $dry,
    ];
}
