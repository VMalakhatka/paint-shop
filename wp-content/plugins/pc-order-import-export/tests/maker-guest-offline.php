<?php
/** No WordPress bootstrap, database, network, mail, or real contact details. */
use PaintCore\PCOE\MakerGuest as Guest;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__ . '/fixture/');
define('PCOE_DIR', dirname(__DIR__));
define('PCOE_URL', 'https://store.invalid/plugin/');
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
require PCOE_DIR . '/inc/ConversationStore.php';
require PCOE_DIR . '/inc/MakerGuest.php';

function check($ok, $test) { if (!$ok) throw new RuntimeException($test); }
function add_action($key, $fn) { $GLOBALS['hooks'][$key] = $fn; }
function add_filter($key, $fn) { add_action($key, $fn); }
function apply_filters($key, $value) { return $key === 'pcoe_maker_guest_enabled' && $GLOBALS['enabled']; }
function do_action(...$args) { $GLOBALS['events'][] = $args; }
function register_post_type($type, $args) { $GLOBALS['types'][$type] = $args; }
function is_page($slug) { return $slug === $GLOBALS['slug']; }
function is_admin() { return false; }
function is_feed() { return false; }
function is_embed() { return false; }
function is_preview() { return false; }
function is_user_logged_in() { return $GLOBALS['signed']; }
function is_main_query() { return true; }
function in_the_loop() { return $GLOBALS['loop']; }
function get_queried_object() { return $GLOBALS['page']; }
function get_queried_object_id() { return 7; }
function get_the_ID() { return 7; }
function get_privacy_policy_url() { return home_url('/privacy/'); }
function get_permalink($id) { return home_url('/dlia-maistriv/'); }
function home_url($path) { return 'https://store.invalid' . $path; }
function wp_parse_url($url) { return parse_url($url); }
function nocache_headers() { $GLOBALS['uncached'] = true; }
function wp_salt() { return 'fixture'; }
function wp_verify_nonce($value, $action) { return $action === 'pcoe_guest_submit' && $value === 'valid'; }
function wp_nonce_field($action, $name, $referer) {
    check(wp_verify_nonce('valid', $action) && !$referer, 'guest nonce contract');
    echo '<input type="hidden" name="' . $name . '" value="valid">';
}
function checked($yes) { if ($yes) echo 'checked'; }
function __($s) { return $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_attr($s) { return esc_html($s); }
function esc_html__($s) { return esc_html($s); }
function esc_html_e($s) { echo esc_html($s); }
function esc_textarea($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function sanitize_textarea_field($s) { return sanitize_text_field($s); }
function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
function wp_unslash($s) { return stripslashes($s); }
function wp_slash($s) { return addslashes($s); }
function is_wp_error($s) { return false; }
function get_transient($key) { return $GLOBALS['rates'][$key] ?? false; }
function set_transient($key, $value, $seconds) {
    check($seconds === 600, 'short-lived throttle');
    if ($GLOBALS['fail'] === 'rate') return false;
    $GLOBALS['rates'][$key] = $value;
    return true;
}
function get_posts($args) {
    $dates = $args['date_query'][0];
    check($dates['column'] === 'post_date_gmt' && $args['fields'] === 'ids', 'UTC dates and IDs only');
    $ids = [];
    foreach ($GLOBALS['posts'] as $id => $post) {
        if ($post['post_type'] !== $args['post_type'] || !in_array($post['post_status'], (array)$args['post_status'], true)) continue;
        if (isset($dates['before']) && $post['post_date_gmt'] > $dates['before']) continue;
        if (isset($dates['after']) && $post['post_date_gmt'] < $dates['after']) continue;
        if (isset($args['post_name__in']) && !in_array($post['post_name'], $args['post_name__in'], true)) continue;
        $ids[] = $id;
    }
    return array_slice($ids, 0, $args['numberposts']);
}
function get_post($id) { return (object)$GLOBALS['posts'][$id]; }
function wp_cache_delete($id, $group) {}
function wp_insert_post($post) {
    if ($GLOBALS['fail'] === 'slug') $post['post_name'] = '';
    if ($GLOBALS['fail'] === 'visibility') $post['post_status'] = 'publish';
    if ($GLOBALS['fail'] === 'insert') return 0;
    $id = count($GLOBALS['posts']) + 1;
    $GLOBALS['posts'][$id] = $post;
    return $id;
}
function wp_delete_post($id, $force) {
    check($force, 'purge guest data permanently');
    unset($GLOBALS['posts'][$id], $GLOBALS['meta'][$id]);
    return true;
}
function add_post_meta($id, $key, $value) {
    check($GLOBALS['wpdb']->suppressed, 'PII in failed SQL insert must not be logged');
    if ($GLOBALS['fail'] === $key) return false;
    $GLOBALS['meta'][$id][$key] = wp_unslash($value);
    return true;
}
$wpdb = new class {
    public string $prefix = 'fixture_', $posts = 'posts', $postmeta = 'postmeta', $last_error = '';
    public bool $suppressed = false;
    public function suppress_errors($yes = true) {
        $old = $this->suppressed;
        $this->suppressed = $yes;
        return $old;
    }
    private array $snapshot = [];
    public function prepare($sql, ...$args) { return $sql; }
    public function get_var($sql) {
        if (str_contains($sql, 'SELECT ENGINE')) return $GLOBALS['fail'] === 'engine' ? 'Other' : 'InnoDB';
        return $GLOBALS['fail'] === 'lock' ? 0 : 1;
    }
    public function query($sql) {
        global $posts, $meta, $rates;
        if ($sql === 'START TRANSACTION') $this->snapshot = [$posts, $meta, $rates];
        if ($sql === 'ROLLBACK') [$posts, $meta, $rates] = $this->snapshot;
        return true;
    }
};
function render(array $data = [], array $headers = []): string {
    global $hooks, $page, $uncached;
    $uncached = false;
    $_SERVER = $headers + ['REQUEST_METHOD'=>$data ? 'POST' : 'GET', 'HTTP_ORIGIN'=>'https://store.invalid', 'REMOTE_ADDR'=>'192.0.2.7'];
    $_POST = [];
    foreach ($data as $key => $value) $_POST['pcoe_guest_' . $key] = is_string($value) ? wp_slash($value) : $value;
    unset($hooks['the_content']);
    $hooks['template_redirect']();
    return isset($hooks['the_content']) ? $hooks['the_content']($page->post_content) : $page->post_content;
}

$page = (object)['post_status'=>'publish', 'post_password'=>'', 'post_content'=>file_get_contents(dirname(PCOE_DIR, 3) . '/content/makers-landing/page.html')];
$posts = $meta = $events = $rates = [];
$fail = '';
$enabled = $loop = true;
$signed = false;
$slug = 'dlia-maistriv';
$valid = ['submit'=>'1', 'nonce'=>'valid', 'contact'=>'maker@example.invalid', 'message'=>"Paint & wood\nI'm looking for 12 jars.", 'consent'=>'1'];

Guest::boot();
$hooks['init']();
$type = $types[Guest::TYPE];
foreach (['public', 'publicly_queryable', 'show_ui', 'show_in_rest', 'can_export', 'query_var'] as $key) check(!$type[$key], 'private ' . $key);
check($type['exclude_from_search'], 'exclude from search');
$html = render();
check(substr_count($html, '<form id="pcoe-maker-guest"') === 1 && str_contains($html, 'href="#pcoe-maker-guest"'), 'one native form plus lower anchor');
check(strpos($html, 'class="lm-button"') < strpos($html, 'id="pcoe-guest"') && !str_contains($html, 'class="pcoe-guest" open'), 'primary account offer unchanged');
check(str_contains($html, 'method="post" action="https://store.invalid/dlia-maistriv/#pcoe-guest"') && !str_contains($html, ' checked')
    && str_contains($html, 'https://store.invalid/privacy/'), 'anonymous, unchecked, privacy link, no URL parameters');
$loop = false;
check(render() === $page->post_content, 'no excerpt or head markup');
$loop = true;
$signed = true;
check(render($valid) === $page->post_content, 'authenticated visitors use conversations');
$signed = $enabled = false;
check(render($valid) === $page->post_content, 'disabled offer');
$enabled = true;
$slug = 'other';
check(render($valid) === $page->post_content, 'landing page only');
$slug = 'dlia-maistriv';
foreach ([['HTTP_ORIGIN'=>'https://store.invalid.example'], ['HTTP_ORIGIN'=>'https://store.invalid:8818'],
    ['HTTP_SEC_FETCH_SITE'=>'cross-site'], ['HTTP_ORIGIN'=>'null']] as $headers) {
    $html = render($valid, $headers);
    check(str_contains($html, 'role="alert"') && !str_contains($html, $valid['contact']), 'reject untrusted origins without reflecting details');
}
foreach ([['website'=>'filled'], ['contact'=>'bad'], ['contact'=>['bad']], ['contact'=>'+380123'], ['nonce'=>'old'],
    ['message'=>' '], ['message'=>str_repeat('ї', 601)], ['consent'=>''], ['consent'=>['1']]] as $bad) {
    $html = render($bad + $valid);
    check($uncached && str_contains($html, 'role="alert"') && str_contains($html, 'class="pcoe-guest" open'), 'recoverable error');
}
$html = render(['contact'=>'" autofocus onfocus="bad', 'message'=>'Text & paint'] + $valid);
check(!str_contains($html, 'onfocus="bad') && str_contains($html, 'Text &amp; paint'), 'escape data and keep message');
foreach (['lock', 'engine', 'insert', 'slug', 'visibility', Guest::MESSAGE, 'rate'] as $fail) {
    check(str_contains(render($valid), 'role="alert"') && !$posts && !$meta && !$events && !$wpdb->suppressed, 'atomic failure ' . $fail);
}
$fail = '';
$html = render($valid);
check($uncached && str_contains($html, 'role="status"') && !str_contains($html, $valid['contact']), 'receipt without contact details');
check($posts[1]['post_status'] === 'private' && !str_contains(json_encode([$posts, $rates]), $valid['contact'])
    && !str_contains(json_encode([$posts, $rates]), $_SERVER['REMOTE_ADDR']), 'no personal details in post or rate keys');
check($meta[1] === [Guest::CONTACT=>$valid['contact'], Guest::MESSAGE=>$valid['message'], Guest::CONSENT=>'reply_v1'], 'reply-only protected fields');
check(str_contains(render($valid), 'role="status"') && count($posts) === 1 && $events === [['pcoe_maker_guest_received']], 'single accepted event on retry');
render(['contact'=>'(050) 000-00-00'] + $valid);
check($meta[2][Guest::CONTACT] === '+380500000000', 'local phone normalized');
render(['contact'=>'+380 50 000 00 00'] + $valid);
check(count($posts) === 2, 'dedup normalized phone, same nonce allowed for other guests');
foreach ([2, 3] as $i) render(['message'=>'Question ' . $i] + $valid);
check(str_contains(render(['message'=>'Question 4'] + $valid), '10 minutes') && count($events) === 4, 'per-contact limit');
foreach (range(5, 8) as $i) render(['contact'=>"maker$i@example.invalid"] + $valid);
check(str_contains(render(['contact'=>'maker9@example.invalid'] + $valid), '10 minutes') && count($events) === 8, 'network limit');
$posts[1]['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS);
$posts[9] = ['post_type'=>'unrelated'] + $posts[1];
$enabled = false;
$hooks['wp_scheduled_delete']();
check(!isset($posts[1]) && !isset($meta[1]) && isset($posts[2], $posts[9]), 'delete only expired guest requests while disabled');
echo "Maker guest checks passed.\n";
