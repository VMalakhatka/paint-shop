<?php
if (!defined('ABSPATH')) exit;

if (!defined('LTS_ECOSYSTEM_LOCK_TTL')) {
    define('LTS_ECOSYSTEM_LOCK_TTL', 2 * HOUR_IN_SECONDS);
}

function lts_ecosystem_lock_acquire(string $process, string $source, string $label): array {
    if (!function_exists('lavka_ecosystem_lock_acquire')) {
        return ['ok' => true, 'token' => null, 'lock' => null];
    }

    return lavka_ecosystem_lock_acquire(
        'lavka-total-sync',
        $process,
        $source,
        $label,
        LTS_ECOSYSTEM_LOCK_TTL
    );
}

function lts_ecosystem_lock_release(?string $token): void {
    if ($token && function_exists('lavka_ecosystem_lock_release')) {
        if (lavka_ecosystem_lock_release($token)) {
            do_action('lts_catalog_released');
        }
    }
}

function lts_ecosystem_lock_is_owned(?string $token): bool {
    if (!$token || !function_exists('lavka_ecosystem_lock_get')) {
        return false;
    }

    $lock = lavka_ecosystem_lock_get();

    return !empty($lock['token']) && hash_equals((string) $lock['token'], $token);
}

function lts_ecosystem_lock_error(array $result): array {
    return [
        'ok'      => false,
        'error'   => 'lavka_sync_locked',
        'message' => $result['message'] ?? __('Synchronization is already running. Please try again later.', 'lavka-total-sync'),
        'lock'    => $result['lock'] ?? null,
    ];
}

function lts_ecosystem_schedule_retry(string $hook, string $process, ?array $blocking_lock = null): int {
    $delay = defined('LAVKA_ECOSYSTEM_LOCK_CRON_DELAY')
        ? LAVKA_ECOSYSTEM_LOCK_CRON_DELAY
        : 10 * MINUTE_IN_SECONDS;
    $timestamp = time() + $delay;
    $scheduled = wp_schedule_single_event($timestamp, $hook);

    if (function_exists('lavka_ecosystem_log_event')) {
        lavka_ecosystem_log_event($scheduled ? 'cron_rescheduled' : 'cron_reschedule_failed', [
            'level'        => $scheduled ? 'warning' : 'error',
            'owner'        => 'lavka-total-sync',
            'process'      => $process,
            'source'       => 'cron',
            'message'      => $scheduled
                ? 'Total synchronization cron was postponed because another synchronization is running.'
                : 'Total synchronization cron retry could not be scheduled.',
            'scheduled_at' => $timestamp,
            'context'      => [
                'hook'          => $hook,
                'blocking_lock' => $blocking_lock,
            ],
            'user_id' => 0,
        ]);
    }

    return $timestamp;
}

/**
 * Retrieve and normalize plugin options for Lavka Total Sync.
 *
 * Options are stored as a single array in the wp_options table under the key
 * defined by LTS_OPT. This helper ensures sane defaults and casts to the
 * appropriate types when options are missing. The default values mirror
 * sensible defaults used in other Lavka sync modules, but exclude price
 * and stock synchronisation.
 *
 * @return array The merged options array with defaults applied.
 */
function lts_get_options(): array {
    $o = get_option(LTS_OPT, []);
    return wp_parse_args(is_array($o) ? $o : [], [
        'base_url'    => '',            // Base URL of the remote Java service
        'api_token'   => '',            // API token for authentication
        'path_sync'   => '/sync/goods', // Endpoint to trigger a goods synchronisation
        'path_status' => '/sync/goods/{id}', // Endpoint to poll task status
        'path_cancel' => '/sync/goods/{id}/cancel', // Endpoint to cancel a task
        'batch'       => LTS_DEF_BATCH, // Batch size for pagination
        'timeout'     => 160,           // HTTP timeout in seconds
    ]);
}

/**
 * Persist plugin options for Lavka Total Sync.
 *
 * This helper simply updates the options array in the database. It does
 * minimal validation; callers should sanitise values before calling.
 *
 * @param array $o The options array to store.
 * @return void
 */
function lts_update_options(array $o): void {
    update_option(LTS_OPT, $o, false);
}

/**
 * Build a full Java service URL from a path.
 *
 * Concatenates the configured base URL and the provided path, ensuring
 * leading/trailing slashes are handled gracefully. Does not perform any
 * network requests.
 *
 * @param string $path The relative path or endpoint.
 * @return string Full URL to the endpoint on the Java service.
 */
function lts_build_url(string $path): string {
    $o = lts_get_options();
    $base = rtrim($o['base_url'], '/');
    $path = '/' . ltrim($path, '/');
    return $base . $path;
}

/**
 * Perform a GET request to the Java service.
 *
 * Wraps WordPress's wp_remote_get() with appropriate headers (API token and
 * JSON accept header) and timeout. Returns the raw response; callers
 * should handle errors and decode JSON if necessary.
 *
 * @param string $path Relative path on the Java service.
 * @param array $args Additional request arguments.
 * @return array|WP_Error Response from wp_remote_get().
 */
function lts_java_get(string $path, array $args = []) {
    $o = lts_get_options();
    $url = lts_build_url($path);
    $args = wp_parse_args($args, [
        'timeout' => (int)($o['timeout'] ?? 160),
        'headers' => [
            'X-Auth-Token' => (string)($o['api_token'] ?? ''),
            'Accept'       => 'application/json',
        ],
    ]);
    return wp_remote_get($url, $args);
}

/**
 * Perform a POST request to the Java service.
 *
 * Like lts_java_get() but for POST requests, automatically encoding the
 * body as JSON when necessary and setting the appropriate content type.
 *
 * @param string $path Relative path on the Java service.
 * @param mixed  $body Request payload; array/object will be JSON encoded.
 * @param array $args Additional request arguments.
 * @return array|WP_Error Response from wp_remote_post().
 */
function lts_java_post(string $path, $body, array $args = []) {
    $o = lts_get_options();
    $url = lts_build_url($path);
    $args = wp_parse_args($args, [
        'timeout' => (int)($o['timeout'] ?? 160),
        'headers' => [
            'X-Auth-Token'   => (string)($o['api_token'] ?? ''),
            'Accept'         => 'application/json',
            'Content-Type'   => 'application/json',
        ],
        'body'    => is_string($body) ? $body : wp_json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    return wp_remote_post($url, $args);
}

function lts_recount_all_product_cat_counts(): void {
    global $wpdb;

    // 1) пересчёт всех product_cat одним SQL
    $wpdb->query("
        UPDATE {$wpdb->term_taxonomy} tt
        LEFT JOIN (
          SELECT tr.term_taxonomy_id, COUNT(*) AS real_cnt
          FROM {$wpdb->term_relationships} tr
          JOIN {$wpdb->posts} p
            ON p.ID = tr.object_id
           AND p.post_type = 'product'
           AND p.post_status = 'publish'
          GROUP BY tr.term_taxonomy_id
        ) x ON x.term_taxonomy_id = tt.term_taxonomy_id
        SET tt.count = COALESCE(x.real_cnt, 0)
        WHERE tt.taxonomy = 'product_cat'
    ");

    // 2) сбросим кэши термов, чтобы админ/виджеты увидели новые значения
    // Получим все term_id для product_cat и почистим кэш
    $term_ids = $wpdb->get_col("
        SELECT term_id FROM {$wpdb->term_taxonomy}
        WHERE taxonomy = 'product_cat'
    ");
    if ($term_ids) {
        clean_term_cache(array_map('intval', $term_ids), 'product_cat');
    }

    // 3) сброс product transients (на всякий случай)
    if (function_exists('wc_delete_product_transients')) {
        wc_delete_product_transients();
    }
}
