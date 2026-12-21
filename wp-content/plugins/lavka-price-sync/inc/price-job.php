<?php
defined('ABSPATH') || exit;

const LPS_PRICE_JOB = 'lps_price_sync_job';
const LPS_PRICE_LIST = 'lps_price_sync_skus';
const LPS_PRICE_TICK = 'lps_price_sync_continue';

class LPS_Price_Job_Error extends RuntimeException {}

// Only calendar events create jobs. A late retry must not start another run.
function lps_price_job_start(): array {
    $cfg = get_option(LPS_OPT_CRON, []);
    if (empty($cfg['enabled'])) return ['ok' => false, 'error' => 'schedule_disabled'];

    if (!get_option(LPS_PRICE_JOB)) {
        add_option(LPS_PRICE_JOB, [
            'id' => wp_generate_uuid4(),
            'batch' => max(LPS_MIN_BATCH, min(LPS_DEF_BATCH, (int)($cfg['batch'] ?? LPS_DEF_BATCH))),
            'offset' => 0, 'attempts' => 0, 'failed_pages' => [],
            'updated_retail' => 0, 'updated_roles' => 0, 'missing' => [], 'sample' => [],
        ], '', false);
    }
    $job = get_option(LPS_PRICE_JOB);
    if (!$job) return ['ok' => false, 'error' => 'job_not_saved'];
    lps_price_job_tick($job['id']);
    return ['ok' => true, 'job_id' => $job['id']];
}

function lps_price_job_schedule(string $id): bool {
    return wp_next_scheduled(LPS_PRICE_TICK, [$id])
        || wp_schedule_single_event(time() + MINUTE_IN_SECONDS, LPS_PRICE_TICK, [$id]);
}

add_action('init', static function () {
    // WP-Cron dequeues a single event before invoking its callback.
    if (!wp_doing_cron()) return;
    $job = get_option(LPS_PRICE_JOB);
    if ($job) lps_price_job_schedule($job['id']);
});
add_action(LPS_PRICE_TICK, 'lps_price_job_tick');

function lps_price_job_owns(string $token): bool {
    wp_cache_delete(LAVKA_ECOSYSTEM_LOCK_OPTION, 'options');
    $lock = lavka_ecosystem_lock_get();
    return ($lock['token'] ?? '') === $token && !lavka_ecosystem_lock_is_stale($lock);
}

function lps_price_job_report(array $job): array {
    $total = $job['total'] ?? 0;
    $progress = [
        'job_id' => $job['id'], 'batch' => $job['batch'],
        'page' => $job['offset'] === $total ? (int)ceil($total / $job['batch']) : intdiv($job['offset'], $job['batch']),
        'pages' => (int)ceil($total / $job['batch']),
        'confirmed' => $job['offset'] - array_sum(array_column($job['failed_pages'], 'count')),
        'attempts' => $job['attempts'], 'failed_pages' => $job['failed_pages'],
        'retries' => $job['retries'] ?? 0, 'last_retry' => $job['last_retry'] ?? null,
        'last_error' => $job['last_error'] ?? '', 'last_page_at' => $job['last_page_at'] ?? null,
    ];
    return [
        'total' => $total, 'updated_retail' => $job['updated_retail'],
        'updated_roles' => $job['updated_roles'], 'not_found' => count($job['missing']),
        'sample' => ['progress' => $progress, 'sample' => $job['sample']],
    ];
}

function lps_price_job_save(array $job, string $token): void {
    if (!lps_price_job_owns($token)) throw new LPS_Price_Job_Error('LEASE_LOST');
    if (!update_option(LPS_PRICE_JOB, $job, false)) throw new LPS_Price_Job_Error('CHECKPOINT_FAILED');
    lps_log_progress($job['log_id'], lps_price_job_report($job));
}

function lps_price_job_finish(array $job, string $token, string $error = ''): void {
    if (!lps_price_job_owns($token)) return;
    if ($error !== '') $job['last_error'] = $error;
    $result = lps_price_job_report($job);
    $result['ok'] = !$error && !$job['failed_pages'] && $job['offset'] === ($job['total'] ?? -1);
    $result['csv_path'] = lps_save_not_found_csv($job['missing']);
    if (!lps_price_job_owns($token) || !lps_log_finish($job['log_id'], $result)) return;
    if (delete_option(LPS_PRICE_JOB)) {
        delete_option(LPS_PRICE_LIST);
        wp_clear_scheduled_hook(LPS_PRICE_TICK, [$job['id']]);
    }
}

function lps_price_job_tick(string $id): void {
    $pending = get_option(LPS_PRICE_JOB);
    if (($pending['id'] ?? '') !== $id) return;
    // Arm recovery before I/O, even if PHP dies without running shutdown handlers.
    if (!lps_price_job_schedule($id) || !function_exists('lavka_ecosystem_lock_acquire')) {
        error_log('[LPS] Price continuation or ecosystem lock unavailable');
        return;
    }
    $lock = lavka_ecosystem_lock_acquire('lavka-price-sync', 'price_sync_scheduled', 'cron',
        __('Price synchronization', 'lavka-price-sync'), 5 * MINUTE_IN_SECONDS, ['price_job_id' => $id]);
    if (empty($lock['ok'])) return;

    $token = $lock['token'];
    $release = static function () use (&$token) {
        if ($token && lps_price_job_owns($token)) lavka_ecosystem_lock_release($token);
        $token = null;
    };
    register_shutdown_function($release);
    try {
        wp_cache_delete(LPS_PRICE_JOB, 'options');
        $job = get_option(LPS_PRICE_JOB);
        if (($job['id'] ?? '') !== $id) return;
        if (empty($job['log_id'])) {
            $job['log_id'] = lps_log_start('cron');
            if (!$job['log_id']) throw new LPS_Price_Job_Error('LOG_START_FAILED');
            lps_price_job_save($job, $token);
        }
        if (empty(get_option(LPS_OPT_CRON, [])['enabled'])) {
            lps_price_job_finish($job, $token, 'SCHEDULE_DISABLED');
            return;
        }
        lps_price_job_slice($job, $token);
    } catch (Throwable $e) {
        // Never persist exception text, HTTP bodies, tokens or unconfirmed counters.
        $code = $e instanceof LPS_Price_Job_Error ? $e->getMessage()
            : 'EXCEPTION:' . basename($e->getFile()) . ':' . $e->getLine();
        error_log('[LPS] job=' . $id . ' ' . $code);
        if (lps_price_job_owns($token)) {
            wp_cache_delete(LPS_PRICE_JOB, 'options');
            $saved = get_option(LPS_PRICE_JOB);
            if (($saved['id'] ?? '') === $id && !empty($saved['log_id'])) {
                $saved['last_error'] = $code;
                update_option(LPS_PRICE_JOB, $saved, false);
                lps_log_progress($saved['log_id'], lps_price_job_report($saved));
            }
        }
    } finally {
        $release();
    }
}

function lps_price_job_slice(array $job, string $token): void {
    global $wpdb;
    $deadline = microtime(true) + 12;
    $map = lps_build_price_map_from_option();
    if (!$map || (isset($job['map']) && $job['map'] !== $map)) {
        lps_price_job_finish($job, $token, $map ? 'PRICE_MAP_CHANGED' : 'EMPTY_PRICE_MAP');
        return;
    }

    // Freeze identities, not prices: deletion or insertion must not shift the cursor.
    if (!isset($job['total'])) {
        if ($job['attempts'] >= 3) {
            lps_price_job_finish($job, $token, 'SKU_SNAPSHOT_FAILED');
            return;
        }
        $job['attempts']++;
        lps_price_job_save($job, $token);
        $skus = lps_get_skus_slice(0, PHP_INT_MAX);
        if ($wpdb->last_error || !$skus) throw new LPS_Price_Job_Error('SKU_READ_FAILED');
        $list = ['id' => $job['id'], 'skus' => $skus];
        if (!lps_price_job_owns($token)) return;
        if (!update_option(LPS_PRICE_LIST, $list, false) && get_option(LPS_PRICE_LIST) !== $list) {
            throw new LPS_Price_Job_Error('SKU_SNAPSHOT_NOT_SAVED');
        }
        $job['total'] = count($skus);
        $job['map'] = $map;
        $job['attempts'] = 0;
        unset($job['last_error']);
        lps_price_job_save($job, $token);
    } else {
        $list = get_option(LPS_PRICE_LIST);
        if (($list['id'] ?? '') !== $job['id'] || !is_array($list['skus'] ?? null)
            || count($list['skus']) !== $job['total']) {
            lps_price_job_finish($job, $token, 'SKU_SNAPSHOT_MISSING');
            return;
        }
        $skus = $list['skus'];
    }

    for ($i = 0; $i < 5 && $job['offset'] < $job['total']; $i++) {
        $page = intdiv($job['offset'], $job['batch']) + 1;
        $end = min($job['total'], $page * $job['batch']);
        if ($job['attempts'] >= 3) {
            $job['failed_pages'][$page] = [
                'offset' => $job['offset'], 'count' => $end - $job['offset'],
                'first_sku' => $skus[$job['offset']], 'last_sku' => $skus[$end - 1],
                'error' => $job['last_error'] ?? 'PAGE_INTERRUPTED',
            ];
            $job['offset'] = $end;
            $job['attempts'] = 0;
            unset($job['last_error']);
            lps_price_job_save($job, $token);
            continue;
        }

        // Persist the attempt first, so repeated hard kills cannot starve the rest.
        if ($job['attempts']) {
            $job['retries'] = ($job['retries'] ?? 0) + 1;
            $job['last_retry'] = ['page' => $page, 'error' => $job['last_error'] ?? 'PAGE_INTERRUPTED'];
        }
        $job['attempts']++;
        unset($job['last_error']);
        lps_price_job_save($job, $token);
        $batch = array_slice($skus, $job['offset'], $end - $job['offset']);
        $reply = lps_java_fetch_prices_multi($batch, $map);
        if (empty($reply['ok'])) {
            throw new LPS_Price_Job_Error(($reply['error'] ?? '') === 'INCOMPLETE_PAGE' ? 'INCOMPLETE_PAGE' : 'JAVA_FETCH_FAILED');
        }
        if (array_column($reply['items'], 'sku') !== $batch) throw new LPS_Price_Job_Error('INCOMPLETE_PAGE');
        foreach ($reply['items'] as $item) {
            if (array_diff_key($item['roles'], $map)) throw new LPS_Price_Job_Error('UNKNOWN_ROLE');
        }

        $guard = static function () use ($token) {
            if (!lps_price_job_owns($token)) throw new LPS_Price_Job_Error('LEASE_LOST');
        };
        // At a soft deadline commit the prefix and re-fetch only the remainder next tick.
        foreach (array_chunk($reply['items'], 50) as $chunk) {
            $result = lps_apply_prices_multi($chunk, false, $guard);
            foreach ($result['items'] as $row) {
                if (!$row['found']) $job['missing'][] = $row['sku'];
                if (count($job['sample']) < 10) $job['sample'][] = $row;
            }
            $job['updated_retail'] += $result['updated_retail'];
            $job['updated_roles'] += $result['updated_roles'];
            $job['offset'] += count($chunk);
            if (microtime(true) >= $deadline) break;
        }
        $job['attempts'] = 0;
        $job['last_page_at'] = current_time('mysql');
        lps_price_job_save($job, $token);
        lps_release_memory();
        if (microtime(true) >= $deadline) break;
    }
    if ($job['offset'] === $job['total']) lps_price_job_finish($job, $token);
}
