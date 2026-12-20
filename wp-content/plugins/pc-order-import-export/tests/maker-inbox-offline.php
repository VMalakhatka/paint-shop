<?php
/** Standalone manager authorization and manual status transitions with synthetic data. */
namespace PaintCore\PCOE;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
require __DIR__ . '/../inc/MakerInbox.php';
require __DIR__ . '/../inc/MakerGuest.php';
require __DIR__ . '/../inc/Conversations.php';
require __DIR__ . '/../inc/ConversationStore.php';
require __DIR__ . '/../inc/ManagerWorkspace.php';

function check($ok, $label) { if (!$ok) throw new \LogicException($label); }
function is_admin() { return true; }
function current_user_can($cap) { return $cap === 'manage_woocommerce' && $GLOBALS['manager']; }
function get_post_type($id) { return $id === 1 ? MakerGuest::TYPE : 'post'; }
function get_post_status($id) { return $GLOBALS['status']; }
function get_post_field($key, $id) { return '2026-12-19 10:15:00'; }
function get_date_from_gmt($value) { return $value; }
function wp_date($format, $time) { return gmdate($format, $time); }
function absint($value) { return abs((int)$value); }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_html__($s) { return esc_html($s); }
function esc_html_e($s) { echo esc_html($s); }
function __($s) { return $s; }
function esc_url($s) { return esc_html($s); }
function admin_url($s) { return 'https://store.invalid/wp-admin/' . $s; }
function add_query_arg($args,$url) { return $url . '?' . http_build_query($args); }
function is_email($s) { return str_contains($s, '@'); }
function wp_nonce_field($key) { $GLOBALS['nonce'] = $key; }
function check_admin_referer($key) {
    if (($_POST['_wpnonce'] ?? '') !== $key) throw new \RuntimeException('nonce');
}
function wp_die($error, $title, $args) { throw new \RuntimeException((string)$args['response']); }
function wp_safe_redirect($url, $code) {
    check(!str_contains($url,'@') && $code === 303 && str_contains($url,'maker_guests=1'), 'local redirect');
    throw new \RuntimeException('redirect');
}
function get_post_meta($id, $key) { return $GLOBALS['meta'][$key] ?? ''; }
function add_post_meta($id, $key, $v, $unique) {
    check($id === 1 && $unique && $key === '_pcoe_guest_replied_gmt', 'only guest status');
    $GLOBALS['meta'][$key] = $v;
    return true;
}
function delete_post_meta($id, $key, $previous) {
    check($id === 1 && get_post_meta($id, $key) === $previous && $previous > 0, 'matched status');
    unset($GLOBALS['meta'][$key]);
    return true;
}
function wp_delete_post($id, $force) {
    check($id === 1 && $force, 'only confirmed guest deletion');
    $GLOBALS['meta'] = [];
    return true;
}
function command($operation, $expect, $id=1) {
    $_POST['operation']=$operation;
    $_POST['guest_id']=$id;
    try { MakerInbox::post(); throw new \LogicException('unexpected return'); }
    catch (\RuntimeException $e) { check($e->getMessage()===$expect, $operation.' '.$e->getMessage()); }
}
function detail() {
    $_GET=['maker_guests'=>'1','guest_id'=>'1'];
    ob_start();
    $handled=MakerInbox::messages(false);
    check($handled === $GLOBALS['manager'], 'private route');
    return ob_get_clean();
}

$manager=false;
$status='private';
$meta=[MakerGuest::CONSENT=>'reply_v1', MakerGuest::CONTACT=>'maker+test@example.invalid',
    MakerGuest::MESSAGE=>'<script>untrusted</script>'];
$_SERVER['REQUEST_METHOD']='POST';
check(detail()==='', 'no disclosure for visitor');
command('answered','403');
$manager=true;
$status='publish';
check(!str_contains(detail(),'maker+test'), 'exclude non-private data');
command('delete','403');
$status='private';
$html=detail();
check(str_contains($html,'mailto:maker%2Btest@example.invalid') && str_contains($html,'&lt;script&gt;')
    && !str_contains($html,'<script>') && str_contains($html,'value="answered"'), 'escaped private detail');
command('answered','nonce');
$_POST['_wpnonce']=$nonce;
command('delete','403',2);
$_SERVER['REQUEST_METHOD']='GET';
command('answered','403');
$_SERVER['REQUEST_METHOD']='POST';
command('unknown','409');
command('answered','redirect');
command('delete','nonce');
check(str_contains(detail(),'value="reopen"'), 'manual answer recorded');
$_POST['_wpnonce']=$nonce;
command('reopen','redirect');
check(str_contains(detail(),'value="answered"'), 'request back in queue');
$_POST['_wpnonce']=$nonce;
command('delete','redirect');
check(!$meta, 'guest permanently removed');
echo "PASS: guest inbox capability, scope, escaping, nonce, status, deletion\n";
