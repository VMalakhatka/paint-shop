<?php
defined('ABSPATH') || exit;

const LAVKA_STOCK_JOB = 'lavka_full_stock_job';
const LAVKA_STOCK_LIST = 'lavka_full_stock_skus';
const LAVKA_STOCK_TICK = 'lavka_full_stock_continue';

// Keep the normal calendar independent of recovery. A delayed tick cannot start a job.
function lavka_full_stock_schedule(): bool {
    return wp_next_scheduled(LAVKA_STOCK_TICK)
        || wp_schedule_single_event(time() + MINUTE_IN_SECONDS, LAVKA_STOCK_TICK);
}

add_action('init', static function () {
    // Repair a lost single event (including a kill just after WP-Cron dequeued it).
    if (wp_doing_cron() && get_option(LAVKA_STOCK_JOB)) lavka_full_stock_schedule();
});

add_action('lavka_auto_pull_all', static function () {
    $cfg = lavka_get_auto_full_cfg();
    $next = lavka_calc_next_ts($cfg);
    if (!$next) return;
    if (!wp_next_scheduled('lavka_auto_pull_all')) wp_schedule_single_event($next, 'lavka_auto_pull_all');

    if (!get_option(LAVKA_STOCK_JOB)) {
        add_option(LAVKA_STOCK_JOB, [
            'id' => wp_generate_uuid4(), 'started' => microtime(true),
            'batch' => max(LAVKA_BATCH_MIN, min(200, (int)$cfg['batch'])),
            'completed' => 0, 'failed' => 0, 'processed' => 0, 'missing' => 0, 'attempts' => 0,
            'details' => ['updated' => [], 'not_found' => [], 'truncated' => 0],
        ], '', false);
    }
    lavka_full_stock_tick();
});

function lavka_full_stock_owns(string $token): bool {
    // A long HTTP call may outlive the lock cached at the start of this request.
    wp_cache_delete(LAVKA_ECOSYSTEM_LOCK_OPTION, 'options');
    $lock = lavka_ecosystem_lock_get();
    return ($lock['token'] ?? '') === $token && !lavka_ecosystem_lock_is_stale($lock);
}

function lavka_full_stock_save(array $state, string $token): void {
    if (!lavka_full_stock_owns($token)) throw new RuntimeException('STOCK_LEASE_LOST');
    if (!update_option(LAVKA_STOCK_JOB, $state, false)) throw new RuntimeException('STOCK_CHECKPOINT_FAILED');
}

function lavka_full_stock_clear(string $token): void {
    if (!lavka_full_stock_owns($token)) throw new RuntimeException('STOCK_LEASE_LOST');
    delete_option(LAVKA_STOCK_JOB);
    delete_option(LAVKA_STOCK_LIST);
    wp_clear_scheduled_hook(LAVKA_STOCK_TICK);
}

function lavka_full_stock_tick(): void {
    $state = get_option(LAVKA_STOCK_JOB);
    if (!$state) return;
    // Schedule before the first expensive operation. A fatal need not run finally or shutdown.
    if (!lavka_full_stock_schedule() || !function_exists('lavka_ecosystem_lock_acquire')) {
        error_log('lavka-sync: stock continuation or ecosystem lock unavailable');
        return;
    }
    $lock = lavka_sync_lock_acquire('stock_full_auto', 'cron',
        __('Automatic FULL stock synchronization', 'lavka-sync'), 5 * MINUTE_IN_SECONDS);
    if (empty($lock['ok'])) {
        if (empty($state['attempts']) && empty($state['log_id'])) {
            lavka_log_write(['action' => 'auto_pull_all', 'status' => 'SKIP', 'user_id' => 0,
                'message' => 'WAITING_QUEUE job=' . $state['id']]);
        }
        return;
    }
    $token = $lock['token'];
    $release = static function () use (&$token) {
        if ($token && lavka_full_stock_owns($token)) lavka_sync_lock_release($token);
        $token = null;
    };
    register_shutdown_function($release);
    $trace = null;
    try {
        wp_cache_delete(LAVKA_STOCK_JOB, 'options');
        $job = get_option(LAVKA_STOCK_JOB);
        if (!$job || $job['id'] !== $state['id']) return;
        $trace = new Lavka_Full_Stock_Trace($job);
        if (!lavka_calc_next_ts(lavka_get_auto_full_cfg())) {
            $trace->interrupt('SCHEDULE_DISABLED');
            lavka_full_stock_clear($token);
            return;
        }
        $job['log_id'] = $trace->logId();
        lavka_full_stock_slice($job, $trace, $token);
    } catch (Throwable $e) {
        if ($trace) $trace->interrupt('PHP_EXCEPTION type=' . (new ReflectionClass($e))->getShortName()
            . ' at=' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $release();
    }
}
add_action(LAVKA_STOCK_TICK, 'lavka_full_stock_tick');

function lavka_full_stock_slice(array $job, Lavka_Full_Stock_Trace $trace, string $token): void {
    global $wpdb;
    $deadline = microtime(true) + 12;
    // Freeze identities, never quantities. OFFSET into a live catalogue skips SKUs after deletions.
    if (!isset($job['pages'])) {
        $trace->stage('READ_SKUS');
        $skus = lavka_stock_query_skus(lavka_get_skus_slice(0, PHP_INT_MAX));
        if ($wpdb->last_error || !$skus) {
            $trace->interrupt('SKU_SNAPSHOT_FAILED');
            lavka_full_stock_clear($token);
            return;
        }
        $job['pages'] = (int)ceil(count($skus) / $job['batch']);
        if (!lavka_full_stock_owns($token)) throw new RuntimeException('STOCK_LEASE_LOST');
        if (!update_option(LAVKA_STOCK_LIST, ['id' => $job['id'], 'skus' => $skus], false)
            && get_option(LAVKA_STOCK_LIST) !== ['id' => $job['id'], 'skus' => $skus]) {
            $trace->interrupt('SKU_SNAPSHOT_NOT_SAVED');
            lavka_full_stock_clear($token);
            return;
        }
        lavka_full_stock_save($job, $token);
    } else {
        $snapshot = get_option(LAVKA_STOCK_LIST);
        if (($snapshot['id'] ?? '') !== $job['id'] || empty($snapshot['skus'])) {
            $trace->interrupt('SKU_SNAPSHOT_MISSING');
            lavka_full_stock_clear($token);
            return;
        }
        $skus = $snapshot['skus'];
    }

    $end = min($job['pages'], $job['completed'] + $job['failed'] + 5);
    while (($page = $job['completed'] + $job['failed']) < $end) {
        $trace->page($page + 1, $job['pages']);
        if ($job['attempts'] >= 3) {
            // Even repeated hard kills on one page must not block all subsequent stock.
            $code = $job['last_error'] ?? 'PAGE_INTERRUPTED';
            $job['first_failure'] ??= ($page + 1) . ':' . $code;
            $job['failed']++;
            $job['attempts'] = 0;
            unset($job['last_error']);
            lavka_full_stock_save($job, $token);
            $trace->pageFailed($code);
            continue;
        }
        $batch = array_slice($skus, $page * $job['batch'], $job['batch']);
        $job['attempts']++;
        unset($job['last_error']);
        lavka_full_stock_save($job, $token);
        $trace->stage('PREPARE_MAPPING');
        $res = lavka_sync_java_query_and_apply($batch, ['dry' => false, 'isolate_conflicts' => true], $trace,
            static fn() => lavka_full_stock_owns($token));
        $conflicts = $res['conflicts'] ?? [];
        $partial = $conflicts && ($res['diagnostic'] ?? '') === 'STOCK_SKU_AMBIGUOUS';
        if ((!$partial && empty($res['ok'])) || ($res['processed'] ?? 0) + count($conflicts) !== count($batch)) {
            $job['last_error'] = $res['diagnostic'] ?? 'INCOMPLETE_PAGE';
            lavka_full_stock_save($job, $token);
            $trace->interrupt($job['last_error'] . ' attempt=' . $job['attempts']);
            return;
        }
        foreach ($res['results'] as $row) {
            $key = empty($row['found']) ? 'not_found' : 'updated';
            if (count($job['details'][$key]) >= 300) {
                $job['details']['truncated'] = 1;
                continue;
            }
            $job['details'][$key][] = $key === 'not_found' ? [$row['sku']]
                : [$row['sku'], $row['total'] ?? null, wp_json_encode($row['lines'] ?? [])];
        }
        $job['processed'] += $res['processed'];
        $job['missing'] += $res['not_found'];
        if ($partial) {
            $job['first_failure'] ??= ($page + 1) . ':STOCK_SKU_AMBIGUOUS';
            $job['failed']++;
            $job['details']['conflict_count'] = ($job['details']['conflict_count'] ?? 0) + count($conflicts);
            foreach ($conflicts as $sku) {
                if (count($job['details']['conflicts'] ?? []) >= 300) {
                    $job['details']['truncated'] = 1;
                    break;
                }
                $job['details']['conflicts'][] = [$sku];
            }
        } else {
            $job['completed']++;
        }
        $job['attempts'] = 0;
        lavka_full_stock_save($job, $token);
        if ($partial) $trace->pageFailed('STOCK_SKU_AMBIGUOUS', $res['processed'], $res['not_found']);
        else $trace->pageDone($res['processed'], $res['not_found']);
        unset($res);
        lavka_sync_release_memory();
        if (microtime(true) >= $deadline) break;
    }
    if ($job['completed'] + $job['failed'] < $job['pages']) {
        $trace->pause();
        return;
    }
    $trace->finish(sprintf('Auto paged pull finished (batch=%d, pages=%d)', $job['batch'], $job['pages']),
        (string)wp_json_encode($job['details'], JSON_UNESCAPED_UNICODE));
    lavka_full_stock_clear($token);
}
