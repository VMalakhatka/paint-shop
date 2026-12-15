<?php
// Offline WP/Java doubles for the scheduled retail and role price job.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const LPS_OPT_MAPPING = 'map', LPS_OPT_CRON = 'cron', LPS_DEF_BATCH = 500, LPS_MIN_BATCH = 50;
const LAVKA_ECOSYSTEM_LOCK_OPTION = 'lock', MINUTE_IN_SECONDS = 60;
$options = ['map' => ['partner' => 'Partner'], 'cron' => ['enabled' => true]];
$events = $actions = $logs = $requests = [];
$wpdb = (object)['last_error' => ''];
$size = 37220;
$mode = 'interrupt';
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function add_action($name, $fn) { $GLOBALS['actions'][$name] = $fn; }
function add_filter(...$args) {}
function __($s, $domain) { return $s; }
function wp_generate_uuid4() { static $n = 0; return 'id-' . ++$n; }
function wp_cache_delete(...$args) {}
function wp_doing_cron() { return true; }
function current_time($format) { return 'now'; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, ...$args) { return !get_option($key) && update_option($key, $value); }
function update_option($key, $value, ...$args) {
    if (get_option($key) === $value) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function wp_next_scheduled($name, $args) { return $GLOBALS['events'][$name][$args[0]] ?? false; }
function wp_schedule_single_event($ts, $name, $args) { $GLOBALS['events'][$name][$args[0]] = $ts; return true; }
function wp_clear_scheduled_hook($name, $args) { unset($GLOBALS['events'][$name][$args[0]]); }
function tick() {
    $id = get_option(LPS_PRICE_JOB)['id'];
    check(wp_next_scheduled(LPS_PRICE_TICK, [$id]), 'recovery armed');
    wp_clear_scheduled_hook(LPS_PRICE_TICK, [$id]);
    $GLOBALS['actions'][LPS_PRICE_TICK]($id);
}
function lavka_ecosystem_lock_get() { return get_option('lock'); }
function lavka_ecosystem_lock_is_stale($lock) { return false; }
function lavka_ecosystem_lock_acquire(...$args) {
    if (get_option('lock')) return ['ok' => false];
    $lock = ['ok' => true, 'token' => wp_generate_uuid4()];
    update_option('lock', $lock);
    return $lock;
}
function lavka_ecosystem_lock_release($token) {
    check(get_option('lock')['token'] === $token, 'foreign release');
    delete_option('lock');
}
function lps_log_start($mode) { return count($GLOBALS['logs']) + 1; }
function lps_log_progress($id, $data) { $GLOBALS['logs'][$id] = $data; }
function lps_log_finish($id, $data) { $GLOBALS['logs'][$id] = $data; return true; }
function lps_save_not_found_csv($items) { $GLOBALS['csv'] = $items; }
function lps_get_skus_slice($offset, $limit) { return array_map('strval', range(0, $GLOBALS['size'] - 1)); }
function lps_get_options() { return ['path_prices' => '/prices']; }
function lps_release_memory() {}
function lps_java_post($path, $payload) {
    global $mode, $requests;
    $items = [];
    $requests[] = $payload['skus'][0];
    if ($mode === 'lose') update_option('lock', ['token' => 'successor']);
    foreach ($payload['skus'] as $s) {
        $items[] = ['sku' => $s, 'price' => $mode === 'interrupt' ? 100 : 200, 'prices' => ['partner' => 80]];
    }
    if ($mode === 'short' && $payload['skus'][0] === '0') array_pop($items);
    return ['items' => $items];
}
function is_wp_error($r) { return false; }
function wp_remote_retrieve_response_code($r) { return 200; }
function wp_remote_retrieve_header(...$args) { return 'application/json'; }
function wp_remote_retrieve_body($r) { return json_encode($r); }
function sanitize_key($key) { return $key; }
function lps_find_product_id_by_sku($s) { return in_array($s, ['1000','17000'], true) ? 0 : (int)$s + 1; }
function lps_role_meta_key($role) { return $role; }
function get_transient($key) { return $GLOBALS['mode'] === 'busy'; }
function set_transient(...$args) {}
function delete_transient($key) {}
function update_post_meta($id, $key, $value) {
    global $mode, $lastPrice;
    if ($mode === 'lose') throw new LogicException('lost lease wrote data');
    if ($mode === 'reject') return false;
    if ($key === '_price' && $id === 16006) {
        $lastPrice = $value;
        if ($mode === 'interrupt') throw new RuntimeException('simulated fatal; private details');
    }
    return true;
}
function get_post_meta(...$args) { return '9'; }
require dirname(__DIR__) . '/inc/cron.php';
require dirname(__DIR__) . '/inc/sync.php';

$id = lps_run_price_sync_now()['job_id'];
for ($i = 0; $i < 6; $i++) tick();
$job = get_option(LPS_PRICE_JOB);
check($job['offset'] === 16000 && $job['attempts'] === 1 && $lastPrice === 100.0, 'page 33 interrupted');
check($logs[1]['sample']['progress']['page'] === 32 && !str_contains(json_encode($logs), 'private details'), 'safe progress');
wp_clear_scheduled_hook(LPS_PRICE_TICK, [$id]);
$actions['init']();
$mode = 'normal';
$size = 5; // No new catalogue query on continuation.
for ($i = 0; $i < 12 && get_option(LPS_PRICE_JOB); $i++) tick();
$p = $logs[1]['sample']['progress'];
check(count($logs) === 1 && $logs[1]['ok'] && $p['confirmed'] === 37220 && $p['page'] === 75, '75 pages');
check($logs[1]['updated_retail'] === 37218 && $logs[1]['updated_roles'] === 37218 && $csv === ['1000','17000'], 'totals and CSV');
check(count($requests) === 76 && $requests[33] === '16000' && $lastPrice === 200.0 && $p['retries'] === 1, 'fresh unconfirmed page only');
check(!get_option(LPS_PRICE_JOB) && !get_option('lock') && !get_option(LPS_PRICE_LIST), 'cleanup');

$size = 515;
$mode = 'short';
lps_run_price_sync_now();
lps_price_job_tick($id);
check(get_option(LPS_PRICE_JOB)['attempts'] === 1, 'stale tick ignored');
tick();
tick();
tick();
$p = $logs[2]['sample']['progress'];
check(!$logs[2]['ok'] && $p['failed_pages'][1]['error'] === 'INCOMPLETE_PAGE' && $p['confirmed'] === 15
    && $p['failed_pages'][1]['first_sku'] === '0' && $p['failed_pages'][1]['last_sku'] === '499'
    && $logs[2]['updated_retail'] === 15 && !get_option(LPS_PRICE_JOB), 'bad page bounded, remaining page processed');

$mode = 'lose';
lps_run_price_sync_now();
check(get_option('lock')['token'] === 'successor' && get_option(LPS_PRICE_JOB)['offset'] === 0, 'lease not stolen');
delete_option('lock');
$mode = 'busy';
tick();
check(get_option(LPS_PRICE_JOB)['last_error'] === 'ROLE_PRICE_BUSY', 'busy role not confirmed');
$mode = 'reject';
tick();
check(get_option(LPS_PRICE_JOB)['last_error'] === 'META_WRITE_FAILED', 'failed write not confirmed');
update_option('cron', ['enabled' => false]);
tick();
check(!$logs[3]['ok'] && !$logs[3]['updated_retail'] && !get_option(LPS_PRICE_JOB), 'disable stops pending');
update_option('cron', ['enabled' => true]);
$mode = 'short';
lps_run_price_sync_now();
delete_option(LPS_PRICE_LIST);
tick();
check(!$logs[4]['ok'] && $logs[4]['sample']['progress']['last_error'] === 'SKU_SNAPSHOT_MISSING', 'no live OFFSET fallback');
lps_run_price_sync_now();
update_option('map', ['partner' => 'Changed']);
tick();
check(!$logs[5]['ok'] && $logs[5]['sample']['progress']['last_error'] === 'PRICE_MAP_CHANGED', 'do not mix contracts');
echo "OK: 32/75 -> 75/75 (37,220 SKUs), CSV, lease, lost tick, retries, failed writes, disable, missing snapshot\n";
