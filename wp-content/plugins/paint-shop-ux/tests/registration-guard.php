<?php
/** In-memory signup checks. Set WC_ROOT to also exercise Woo's actual handler and form. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
use PSU_Registration_Guard as Guard;
require dirname(__DIR__).'/inc/registration-guard.php';

$checks = $customers = $counter = 0;
$hooks = $outcomes = $notices = [];
$disabled = $logged = $broken = false;
function check($ok, $what) {
    if (!$ok) throw new RuntimeException($what);
    ++$GLOBALS['checks'];
}
class WP_Error {
    private $messages = [];
    function has_errors() { return (bool)$this->messages; }
    function add($code, $message) { $this->messages[$code] = $message; }
    function get_error_messages() { return array_values($this->messages); }
    function get_error_message() { return reset($this->messages); }
}
function add_action($name,$cb,$priority=10,$args=1) { $GLOBALS['hooks'][$name][$priority][] = [$cb,$args]; }
function add_filter(...$args) { add_action(...$args); }
function apply_filters($name,$value,...$args) {
    if ($name==='psu_registration_guard_enabled') return !$GLOBALS['disabled'];
    $list = $GLOBALS['hooks'][$name] ?? [];
    ksort($list);
    foreach ($list as $items) foreach ($items as [$cb,$n]) $value=$cb(...array_slice([$value,...$args],0,$n));
    return $value;
}
function do_action($name,...$args) {
    if ($name==='psu_registration_outcome') {
        if ($GLOBALS['broken']) throw new RuntimeException();
        $GLOBALS['outcomes'][]=$args;
    }
    foreach ($GLOBALS['hooks'][$name] ?? [] as $items) foreach ($items as [$cb]) $cb(...$args);
}
function get_current_blog_id() { return 1; }
function wp_hash($data,$scheme) { return hash_hmac('sha256',$data,'fixture-'.$scheme); }
function is_user_logged_in() { return $GLOBALS['logged']; }
function is_email($s) { return filter_var($s,FILTER_VALIDATE_EMAIL); }
function sanitize_email($s) { return trim($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function __($s,$domain='') { return $s; }
function get_transient($key) {
    if ($GLOBALS['broken']) throw new RuntimeException();
    return $GLOBALS['counter'];
}
function set_transient($key,$n,$ttl) {
    check(preg_match('/^psu_signup_count_[0-9]+$/D',$key) && is_int($n) && $ttl===600,'Shop-wide count only');
    $GLOBALS['counter']=$n;
}
function form() {
    ob_start();
    do_action('woocommerce_register_form');
    return ob_get_clean();
}
function token($html) {
    if (!preg_match('/name="psu_signup" value="([^"]+)"/',$html,$m)) throw new RuntimeException('Missing marker');
    return $m[1];
}
function aged($seconds,$email=null) {
    $time=time()-$seconds;
    $method=new ReflectionMethod(Guard::class,'proof');
    return $time.'.'.$method->invoke(null,$time,$email);
}
function submit($token,$address='test@example.org',$decoy='') {
    $_POST=['psu_signup'=>$token,'psu_site_link'=>$decoy];
    $errors=apply_filters('woocommerce_process_registration_errors',new WP_Error(),'','',$address);
    return !$errors->has_errors();
}
function created() {
    check(apply_filters('woocommerce_registration_auth_new_customer',false,42)===false,'Do not change auto-login');
    do_action('shutdown');
}
Guard::boot();
check(array_keys($hooks)===['woocommerce_register_form','woocommerce_process_registration_errors','woocommerce_registration_auth_new_customer','shutdown'],'Standalone form only');
$html=form();
check(str_contains($html,'hidden inert aria-hidden="true"') && str_contains($html,'tabindex="-1"') && !str_contains($html,'script'),'No visible challenge or JS');
$marker=token($html);
check(submit($marker),'Autofill');
created();
check($outcomes===[['created']],'Only one creation, no email payload');
check(submit(aged(9),'a.b.c@gmail.com'),'Dotted Gmail with normal timing');
created();
check(submit($marker,'a.b.c@example.org'),'Other domain');
created();
check(submit($marker,'ab+u.s.a@gmail.com'),'Ignore dots in tags');
created();
check(!submit($marker) && end($outcomes)===['burst'],'Fast burst');
check(submit(aged(12)),'Slow users during burst');
do_action('shutdown');
check(end($outcomes)===['unconfirmed'],'No inferred creation on Woo rejection');
$counter=0;
foreach ([0,1,1,1,2,3] as $seconds) {
    check(!submit(aged($seconds),'a.b.c@Gmail.com') && end($outcomes)===['quick'],'Fast signup with additional signal');
}
$again=form();
check(!str_contains($again,'psu_site_link') && !str_contains($again,'a.b.c'),'No autofill loop or address in new markup');
$retry=token($again);
check(!submit($retry,'changed@example.org') && end($outcomes)===['form'],'Cannot reuse on another address');
check(submit($retry,'a.b.c@gmail.com'),'Second press even with immediate autofill');
created();
check(end($outcomes)===['recovered'],'Count recovery once');
check(!submit($marker,'test@example.org','unexpected') && end($outcomes)===['trap'],'Autofill decoy');
check(submit(token(form())),'Decoy recovery');
created();
foreach ([null,[],aged(901,'test@example.org'),aged(-50),aged(90000),$marker.'x'] as $bad) {
    check(!submit($bad) && end($outcomes)===['form'],'Refresh stale or invalid form without creating a user');
    check(submit(token(form())),'Fresh repeat works');
    created();
}
$n=count($outcomes);
check(submit(null,'invalid'),'Woo handles invalid email');
$disabled=true;
check(submit(null) && form()==='','Rollback switch');
$disabled=false;
$logged=true;
check(submit(null) && form()==='','Logged-in customers unaffected');
$logged=false;
created();
check(count($outcomes)===$n,'No counting unrelated customer operations');
$broken=true;
check(submit($marker),'Cache failure does not interrupt');
created();
$broken=false;
$counter=0;

// Optional integration with Woo core only. Never boot WordPress or a real mailer.
function is_wp_error($v) { return $v instanceof WP_Error; }
function get_option($key) { return 'yes'; }
function wp_unslash($s) { return $s; }
function wc_clean($s) { return $s; }
function wp_verify_nonce($value,$action) { return $action==='woocommerce-register' && $value==='ok'; }
function wc_create_new_customer(...$args) { ++$GLOBALS['customers']; return 42; }
function wc_add_notice($text,...$args) { $GLOBALS['notices'][]=$text; }
function esc_attr_e($s,...$args) { echo esc_attr($s); }
function esc_html_e($s,...$args) { echo htmlspecialchars($s); }
function esc_url($s) { return $s; }
function wp_lostpassword_url() { return '/lost/'; }
function wp_nonce_field(...$args) {}
function wc_wp_theme_get_element_class_name(...$args) { return ''; }
if ($wc=getenv('WC_ROOT')) {
    require $wc.'/includes/class-wc-form-handler.php';
    add_filter('woocommerce_registration_auth_new_customer',fn()=>false,20);
    $_POST=['register'=>'yes','email'=>'a.b.c@gmail.com','woocommerce-register-nonce'=>'bad','psu_signup'=>aged(1)];
    $n=count($outcomes);
    WC_Form_Handler::process_registration();
    check(!$customers && count($outcomes)===$n,'Woo nonce first');
    $_POST['woocommerce-register-nonce']='ok';
    WC_Form_Handler::process_registration();
    check(!$customers && count($notices)===1 && str_contains($notices[0],'press Register'),'Woo stops before customer creation');
    ob_start();
    require $wc.'/templates/myaccount/form-login.php';
    $page=ob_get_clean();
    check(str_contains($page,'value="a.b.c@gmail.com"'),'Woo retains the email');
    $_POST['psu_signup']=token($page);
    WC_Form_Handler::process_registration();
    check($customers===1 && end($outcomes)===['recovered'],'Woo permits exactly one signup on confirmation');
    echo "PASS: native registration handler and template\n";
}
echo "PASS: $checks signup checks\n";
