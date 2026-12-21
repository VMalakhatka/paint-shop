<?php
/** Offline Woo session, translated header and real AJAX callback for the browser test. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const DAY_IN_SECONDS = 86400, COOKIEPATH = '/', COOKIE_DOMAIN = '';
class WP_Term {
    public function __construct(public int $term_id, public string $slug, public string $name) {}
}
function get_terms($args) { return [new WP_Term(11,'kiev1','Киев ОПТ'), new WP_Term(22,'odesa','Одесса')]; }
function is_wp_error($v) { return false; }
function add_filter(...$args) {}
function add_action(...$args) {}
function pc_wholesale_customer_can_access() { return in_array($GLOBALS['role'], ['opt','partner','opt_osn','schule'], true); }
function WC() { return $GLOBALS['wc']; }
function wp_json_encode($v) { return json_encode($v, JSON_THROW_ON_ERROR); }
function wp_create_nonce($action) { return 'nonce'; }
function check_ajax_referer($action,$key) {
    if ($action !== 'pc_alloc_nonce' || $_POST[$key] !== 'nonce') throw new RuntimeException('Invalid nonce');
}
function wp_unslash($s) { return $s; }
function sanitize_text_field($s) { return trim($s); }
function admin_url($path) { return '/'.$path; }
function selected($a, $b) { if ($a === $b) echo 'selected'; }
function disabled($a) { if ($a) echo 'disabled'; }
function __($s, $domain) { return isset($GLOBALS['mo']) ? $GLOBALS['mo']->translate($s) : $s; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_html__($s,$domain) { return esc_html(__($s, $domain)); }
function esc_attr__($s,$domain) { return esc_html__($s, $domain); }
function wp_send_json_success($data) { $GLOBALS['response'] = ['success'=>true,'data'=>$data]; }
function wp_send_json_error($data,$status) { $GLOBALS['response'] = ['success'=>false,'data'=>$data]; }
$wc = (object) [
    'session'=>new class {
        public $pref = ['mode'=>'single', 'term_id'=>11];
        public $writes = 0;
        function get($key, $default) { return $this->pref; }
        function set($key, $value) { $this->writes++; $this->pref = $value; }
    },
    'cart'=>new class {
        public $items = [];
        function get_cart() { return $this->items; }
    },
];
require dirname(__DIR__).'/inc/header-allocation-switcher.php';
$role = 'guest';
if (($argv[1] ?? '') === '--html') {
    require (getenv('WP_ROOT') ?: dirname(__DIR__, 4)).'/wp-includes/pomo/mo.php';
    $role = $argv[2];
    $mo = new MO();
    if (!$mo->import_from_file(dirname(__DIR__).'/languages/paint-core-'.$argv[3].'.mo')) throw new RuntimeException('Missing translations');
    pc_render_alloc_control();
    exit;
}
function send_switch(int $from, array $items, array $request): array {
    global $wc, $response;
    $wc->session->writes = 0;
    $wc->session->pref = ['mode'=>'single','term_id'=>$from];
    $wc->cart->items = $items;
    $_POST = $request + ['nonce'=>'nonce','mode'=>'single','term_id'=>'22'];
    if (!isset($request['wholesale_switch'])) $_POST += ['retail_switch'=>'1'];
    $response = null;
    pc_ajax_set_alloc_pref();
    if ($wc->cart->items !== $items) throw new RuntimeException('Changed cart');
    return $response + ['writes'=>$wc->session->writes,'saved'=>$wc->session->pref];
}
function line(int $id): array { return ['pc_retail_location_id'=>$id,'quantity'=>2]; }
if (($argv[1] ?? '') === '--ajax') {
    $fixture = json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $role = $fixture['role'];
    echo wp_json_encode(send_switch($fixture['from'], array_map('line',$fixture['stores']), $fixture['post']));
    exit;
}
function check_switch($ok, $label) { if (!$ok) throw new RuntimeException($label); }
foreach (['guest','customer'] as $role) {
    foreach ([[],[line(22)],[['quantity'=>0]+line(11)]] as $items) {
        $r = send_switch(11, $items, []);
        check_switch($r['writes']===1 && $r['saved']['term_id']===22 && $r['data']['warehouse_changed'], 'Direct switch');
    }
    foreach ([[line(11)], [line(22),line(11)], [['quantity'=>1,'pc_alloc_plan'=>[11=>1]]],
              [['quantity'=>2,'pc_retail_location_review'=>true,'pc_alloc_plan'=>[11=>1,22=>1]]]] as $items) {
        $r = send_switch(11, $items, []);
        check_switch($r['writes']===0 && $r['data']['confirmation_required'] && empty($r['data']['warehouse_changed']), 'No write on proposal');
        $r = send_switch(11, $items, ['confirm_from'=>'11']);
        check_switch($r['writes']===1 && $r['saved']['term_id']===22 && $r['data']['warehouse_changed'], 'Confirmed switch');
    }
    $r = send_switch(22,[line(11)],[]);
    check_switch(empty($r['data']['confirmation_required']) && !$r['data']['warehouse_changed'], 'Already selected');
    foreach ([['confirm_from'=>'22'],['term_id'=>999],['wholesale_switch'=>'1']] as $request) {
        $r = send_switch(11,[line(11)],$request);
        check_switch(!$r['success'] && !$r['writes'], 'Stale or invalid preference');
    }
}
foreach (['opt','partner','opt_osn','schule'] as $role) {
    $r = send_switch(11,[line(11)],[]);
    check_switch(!$r['success'] && !$r['writes'], 'Old retail tab cannot change wholesale mode');
    $r = send_switch(11,[line(11)],['wholesale_switch'=>'1','mode'=>'manual']);
    check_switch($r['success'] && $r['writes']===1 && $r['saved']['mode']==='manual', 'Wholesale mode preserved');
}
check_switch(pc_retail_store_label(new WP_Term(33,'other','Other'))==='Other','Unrecognised location');
echo "PASS retail confirmation and wholesale isolation\n";
