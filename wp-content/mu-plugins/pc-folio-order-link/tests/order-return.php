<?php
/** Offline owner checks. Optionally pass a local WP root for core hooks + Woo form handlers. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ACCOUNT', 'https://shop.invalid/account/');
define('LOST', ACCOUNT . 'recover/');
define('VIEW', ACCOUNT . 'view-order/12/');
define('HINT', 'pc_view_order');
$n = 0;
function check($ok, $label) {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    ++$n;
}
if (isset($argv[1])) {
    require $argv[1] . '/wp-includes/plugin.php';
    require $argv[1] . '/wp-content/plugins/woocommerce/includes/class-wc-form-handler.php';
} else {
    function add_filter($hook, $callback, $priority=10, $args=1) {
        global $hooks;
        $hooks[$hook][$priority][] = [$callback,$args];
        ksort($hooks[$hook]);
    }
    function add_action(...$args) { add_filter(...$args); }
    function remove_filter($hook, $callback, $priority=10) {
        global $hooks;
        foreach ($hooks[$hook][$priority] ?? [] as $k => [$fn]) {
            if ($callback === $fn) unset($hooks[$hook][$priority][$k]);
        }
    }
    function remove_all_filters($hook) { unset($GLOBALS['hooks'][$hook]); }
    function remove_action(...$args) { remove_filter(...$args); }
    function apply_filters($hook, $value, ...$args) {
        foreach ($GLOBALS['hooks'][$hook] ?? [] as $list) foreach ($list as [$fn,$accepted]) {
            $value = $fn(...array_slice([$value, ...$args], 0, $accepted));
        }
        return $value;
    }
    function do_action($hook, ...$args) { apply_filters($hook, ...($args ?: [''])); }
}

class WP_User { function __construct(public int $ID) {} }
class WC_Order {
    function __construct(public int $id, public int $owner, public string $method='bacs', public string $url=VIEW) {}
    function get_meta($key) { return $key === '_pc_guest_customer_register_status' ? 'attached' : ''; }
    function get_id() { return $this->id; }
    function get_customer_id() { return $this->owner; }
    function get_order_key() { return 'sample-order-key'; }
    function get_payment_method() { return $this->method; }
    function get_view_order_url() { return $this->url; }
}
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function get_current_user_id() { return $GLOBALS['current']; }
function get_user_by($field, $login) { return new WP_User($login === 'owner' ? 42 : 5); }
function user_can($user,$cap,$id) { return $cap === 'view_order' && $id !== 13; }
function wc_get_page_permalink($page) { return ACCOUNT; }
function wc_get_endpoint_url($endpoint,$id,$base) { return $base.$endpoint.'/'.$id.'/'; }
function home_url() { return 'https://shop.invalid'; }
function wp_parse_url($url,$part) { return parse_url($url,$part); }
function wp_validate_redirect($url,$fallback) { return $url; } // Even a whitelisted external host must be rejected.
function get_option($name,$default=null) { return $name === 'woocommerce_myaccount_lost_password_endpoint' ? 'recover' : $default; }
function is_account_page() { return true; }
function is_view_order_page() { return isset($GLOBALS['wp']->query_vars['view-order']); }
function is_order_received_page() { return isset($GLOBALS['wp']->query_vars['order-received']); }
function is_user_logged_in() { return get_current_user_id() > 0; }
function wc_clean($value) { return $value; }
function esc_url($url) { return $url; }
function esc_html($text) { return htmlspecialchars($text); }
function __($text,$domain) { return $text; }
function esc_html__($text,$domain) { return htmlspecialchars($text); }
function wp_unslash($text) { return $text; }
function add_query_arg($arg, $value, $url=null) {
    if (is_array($arg)) $url = $value;
    return $url . (str_contains($url,'?') ? '&' : '?') . http_build_query(is_array($arg) ? $arg : [$arg=>$value]);
}
function wc_lostpassword_url() { return apply_filters('woocommerce_get_endpoint_url', LOST, 'recover'); }
function login_form($endpoint,$id,$key='') {
    global $wp;
    $wp = (object) ['query_vars'=>[$endpoint=>$id]];
    $_GET = ['key'=>$key];
    ob_start();
    do_action('woocommerce_login_form_start');
    do_action('woocommerce_login_form');
    $url = apply_filters('lostpassword_url', LOST);
    do_action('woocommerce_login_form_end');
    return [ob_get_clean(),$url];
}
class MailFixture {
    public string $set_password_url;
    public int $sent = 0;
    function mailer() { return $this; }
    function get_emails() { return ['WC_Email_Customer_New_Account'=>$this]; }
    function trigger($user_id) {
        $this->set_password_url = LOST.'?action=newaccount&key=sample&login=owner';
        if (apply_filters('woocommerce_email_enabled_customer_new_account',true,new WP_User($user_id),$this)) {
            ++$this->sent;
            do_action('woocommerce_email_sent',true,'customer_new_account',$this);
        }
    }
}
function WC() { return $GLOBALS['mailer']; }
$mailer = new MailFixture();
require dirname(__DIR__).'/order-return.php';
require dirname(__DIR__,2).'/pc-guest-customer-register.php';
$orders = [
    12=>new WC_Order(12,42), 13=>new WC_Order(13,42), 14=>new WC_Order(14,9),
    15=>new WC_Order(15,0), 16=>new WC_Order(16,42,'cod'),
    17=>new WC_Order(17,42,'bacs','https://outside.invalid/'),
    18=>new WC_Order(18,42,'bacs','https://shop.invalid:8443/'),
    19=>new WC_Order(19,42,'bacs',ACCOUNT.'view-order/19/?key=sample'),
];
$current = 0;
$owner = new WP_User(42);
function account_result($id, $key) {
    $_GET = ['key' => $key];
    ob_start();
    do_action('woocommerce_thankyou', $id);
    return ob_get_clean();
}
check(account_result(12, 'wrong') === '', 'No thank-you links without access');
$result = account_result(12, 'sample-order-key');
check(str_contains($result, 'href="'.VIEW.'"') && str_contains($result, 'href="'.LOST.'?pc_view_order=12"')
    && !str_contains($result, 'sample-order-key'), 'Guest thank-you account and recovery links resume without key');
$result = account_result(16, 'sample-order-key');
check(str_contains($result, 'href="'.ACCOUNT.'"') && str_contains($result, 'href="'.LOST.'"')
    && !str_contains($result, HINT), 'Unchanged COD account links');
$view = login_form('view-order','12');
check(str_contains($view[0], 'name="pc_view_order" value="12"') && $view[1]===LOST.'?pc_view_order=12','Account login carries only the id');
check(str_starts_with($view[0], '<p class="woocommerce-info') && str_contains($view[0], 'use the new one.'),'Return guidance precedes the fields');
check(apply_filters('lostpassword_url', LOST) === LOST,'No link leak after login form');
check(login_form('order-received','12','sample-order-key') === $view,'Key and original URL never forwarded');
check(login_form('view-order','99')[1] === LOST.'?pc_view_order=99','No anonymous order oracle');
foreach ([['order-received',12,'wrong'],['order-received',16,'sample-order-key'],['order-received',15,'sample-order-key'],['other',12]] as $args) {
    check(login_form(...$args) === ['',LOST], 'Unrelated/invalid order-received ignores hint');
}
check(apply_filters('woocommerce_login_redirect','/review/',$owner)==='/review/','Unrelated login');
foreach (['-12','12x','012',[], 'https://other.invalid/', '0','13','14','15','17','18','19','99'] as $bad) {
    $_POST = [HINT=>$bad];
    check(apply_filters('woocommerce_login_redirect','https://other.invalid/',$owner)===ACCOUNT,'Reject bad route or owner');
}
$_POST = [HINT=>'12'];
check(apply_filters('woocommerce_login_redirect','https://other.invalid/',$owner)===VIEW,'Authenticated owner, no reliance on request cookie');
check(apply_filters('woocommerce_login_redirect',VIEW,new WP_User(9))===ACCOUNT,'Unrelated account');
$_GET = [HINT=>'12'];
add_action('woocommerce_reset_password_notification',static function () {
    $GLOBALS['email_url'] = wc_lostpassword_url();
});
do_action('woocommerce_reset_password_notification','other','unused');
check($email_url===LOST,'Wrong reset recipient');
do_action('woocommerce_reset_password_notification','owner','unused');
check($email_url===LOST.'?pc_view_order=12' && wc_lostpassword_url()===LOST,'Reset link only in the matching email');
check(pc_guest_customer_send_new_account_email(42,$orders[12]) && $mailer->sent===1
    && $mailer->set_password_url===LOST.'?action=newaccount&key=sample&login=owner&pc_view_order=12','First password in same welcome message');
foreach ([$orders[14],$orders[16],null] as $unrelated) {
    pc_guest_customer_send_new_account_email(42,$unrelated);
    check(!str_contains($mailer->set_password_url,HINT),'No unrelated setup link changed');
}

class RedirectFixture extends Error {}
class WP_Error { function get_error_code() { return ''; } }
function is_wp_error($value) { return $value instanceof WP_Error; }
function is_multisite() { return false; }
function is_ssl() { return true; }
function remove_query_arg($args,$url) { return $url; }
function wp_signon($creds) { return get_user_by('login',$creds['user_login']); }
function wp_redirect($url) { wp_safe_redirect($url); }
class WC_Shortcode_My_Account {
    static function set_reset_password_cookie($value) {}
    static function check_password_reset_key($key,$login) { return $key === 'sample' ? get_user_by('login',$login) : false; }
    static function reset_password($user,$pass) {
        if (empty($GLOBALS['guest_after_reset'])) $GLOBALS['current']=$user->ID;
    }
}
function wp_safe_redirect($url) { throw new RedirectFixture(apply_filters('wp_redirect',$url)); }
function wc_get_var(&$var,$default) { return $var ?? $default; }
function wp_verify_nonce($value,$action) { return $value === 'valid'; }
function wc_add_wp_error_notices($e) {}
function wc_notice_count($type) { return 0; }
function sanitize_user($s) { return $s; }
function sanitize_text_field($s) { return $s; }
function reset_attempt($owner) {
    $default = ACCOUNT.'?password-reset=true';
    if (class_exists('WC_Form_Handler')) {
        try { WC_Form_Handler::process_reset_password(); } catch (RedirectFixture $e) { return $e->getMessage(); }
        return null;
    }
    do_action('woocommerce_customer_reset_password',$owner);
    return apply_filters('wp_redirect',$default);
}
$_GET = [HINT=>'12','login'=>'owner','key'=>'sample'];
if (class_exists('WC_Form_Handler')) {
    $_POST = [HINT=>'12','login'=>1,'username'=>'owner','password'=>'fixture','redirect'=>'https://outside.invalid/'];
    $_REQUEST = ['woocommerce-login-nonce'=>'valid'];
    try { WC_Form_Handler::process_login(); } catch (RedirectFixture $e) { $target = $e->getMessage(); }
    check($target===VIEW,'Woo sign-in targets the authorized order');
    try { do_action('template_redirect'); } catch (RedirectFixture $e) { $clean = $e->getMessage(); }
} else {
    add_action('template_redirect',static function () {
        $GLOBALS['clean']=add_query_arg('show-reset-form','true',wc_lostpassword_url());
    });
    do_action('template_redirect');
    check(wc_lostpassword_url()===LOST,'Reset navigation hook released');
}
check(str_contains($clean,'pc_view_order=12') && str_contains($clean,'show-reset-form=true') && !str_contains($clean,'key='),'Reset form preserves no URL credential');
parse_str(parse_url($clean,PHP_URL_QUERY), $_GET);
$_POST=['wc_reset_password'=>'true','reset_key'=>'sample','reset_login'=>'owner','password_1'=>'fixture','password_2'=>'fixture'];
$_REQUEST=['woocommerce-reset-password-nonce'=>'valid'];
if (class_exists('WC_Form_Handler')) {
    $_POST['reset_key']='wrong';
    check(reset_attempt($owner)===null,'Failed reset has no redirect');
    $_POST['reset_key']='sample';
}
$default = ACCOUNT.'?password-reset=true';
$current=9;
do_action('woocommerce_customer_reset_password',$owner);
check(apply_filters('wp_redirect',$default)===$default,'Do not mix authenticated accounts');
$current=42;
$_GET[HINT]='14';
check(reset_attempt($owner)===$default,'No return to a different owner');
$_GET[HINT]='12';
check(reset_attempt($owner)===VIEW.'?password-reset=true','Woo 11.0 signed-in owner resumes the order');
check(apply_filters('wp_redirect',ACCOUNT)===ACCOUNT,'No redirect interception outside Woo reset');
remove_all_filters('wp_redirect');

// 11.3.2 preserves a reset-token on the intermediate form and does not sign in guests.
$current=0;
$guest_after_reset=true;
$_GET = [HINT=>'12','login'=>'owner','key'=>'sample'];
PC_Folio_Order_Return::recovery_form();
$token_form = add_query_arg(['show-reset-form'=>'true','action'=>'newaccount','reset-token'=>'sample-token'],wc_lostpassword_url());
PC_Folio_Order_Return::clear_recovery();
parse_str(parse_url($token_form,PHP_URL_QUERY), $_GET);
check($_GET === [HINT=>'12','show-reset-form'=>'true','action'=>'newaccount','reset-token'=>'sample-token'],'Preserve Woo reset token only on the intermediate form');
$_POST['reset_login']='someone-else';
check(reset_attempt(new WP_User(5))===$default, 'Guest with unrelated reset account');
$_POST['reset_login']='owner';
remove_all_filters('wp_redirect');
check(reset_attempt($owner)===VIEW.'?password-reset=true' && $current===0,'Guest returns to protected login without auth or reset credentials');
check(login_form('view-order','12')===$view && $current===0,'Normal sign-in remains required after reset');
$_POST = [HINT=>'12'];
check(apply_filters('woocommerce_login_redirect',ACCOUNT,new WP_User(7))===ACCOUNT,'Guest finally signs in under another account');
check(apply_filters('woocommerce_login_redirect',ACCOUNT,$owner)===VIEW,'Guest finally signs in with the correct account');
echo "PASS $n order return assertions\n";
