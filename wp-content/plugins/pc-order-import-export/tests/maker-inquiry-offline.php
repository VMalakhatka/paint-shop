<?php
/** Run with and without "retry". No WordPress bootstrap, database, HTTP or mail. */
use PaintCore\PCOE\Conversations as Chat;
use PaintCore\PCOE\ConversationStore as Store;

if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit(1);
define('ABSPATH',__DIR__.'/fixture/');
define('PCOE_DIR',dirname(__DIR__));
define('PCOE_URL','https://shop.invalid/plugin/');
define('DAY_IN_SECONDS',86400);
require PCOE_DIR.'/inc/Conversations.php';
require PCOE_DIR.'/inc/ConversationStore.php';
require PCOE_DIR.'/inc/CustomerManagers.php';

$checks=0;
function expect($value,$reason) {
    if (!$value) throw new RuntimeException($reason);
    ++$GLOBALS['checks'];
}
function rejected(callable $fn) {
    try { $fn(); } catch (RuntimeException $e) { return true; }
    return false;
}
function output(callable $fn) { ob_start(); $fn(); return ob_get_clean(); }
function add_action($key,$fn) { $GLOBALS['hooks'][$key]=$fn; }
function add_filter($key,$fn) { add_action($key,$fn); }
function remove_action($key,$fn) { unset($GLOBALS['hooks'][$key]); }
function do_action($key,...$args) {
    if ($key==='pcoe_chat_message_saved') $GLOBALS['events'][]=get_post_meta($args[0],'_pcoe_maker_lead',true);
    if ($key==='pcoe_maker_registered') $GLOBALS['registrations'][]=$args[0];
}
function get_current_user_id() { return $GLOBALS['uid']; }
function is_user_logged_in() { return get_current_user_id()>0; }
function get_userdata($id) { return (object)['roles'=>[$id===7?'customer':'shop_manager']]; }
function current_user_can($permission) { return get_current_user_id()===9; }
function get_user_meta() { return []; }
function get_option($key) { return $GLOBALS['options'][$key]??$GLOBALS['enabled']; }
function set_transient($key,$value,$ttl) { $GLOBALS['temporary'][$key]=[$value,$ttl]; }
function get_transient($key) { return $GLOBALS['temporary'][$key][0]??false; }
function delete_transient($key) { unset($GLOBALS['temporary'][$key]); }
function wc_get_page_permalink($page) { return 'https://shop.invalid/sub/kabinet/'; }
function wp_make_link_relative($url) { return parse_url($url,PHP_URL_PATH); }
function add_query_arg($args,$url,$base=null) {
    if ($base!==null) return add_query_arg([$args=>$url],$base);
    return $args?$url.(str_contains($url,'?')?'&':'?').http_build_query($args):$url;
}
function admin_url($path) { return 'https://shop.invalid/wp-admin/'.$path; }
function is_account_page() { return true; }
function is_wc_endpoint_url() { return false; }
function is_admin() { return false; }
function nocache_headers() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_localize_script() {}
function wp_style_is() { return true; }
function wp_generate_uuid4() { return sprintf('00000000-0000-4000-8000-%012d',++$GLOBALS['serial']); }
function wp_create_nonce($action) { return hash('sha256',get_current_user_id().':'.$action); }
function wp_verify_nonce($nonce,$action) { return $nonce===wp_create_nonce($action); }
function wp_nonce_field($action,$key='_wpnonce') { echo '<input name="'.$key.'" value="'.wp_create_nonce($action).'">'; }
function check_admin_referer($action,$key='_wpnonce') {
    if (($_POST[$key]??'')!==wp_create_nonce($action)) throw new RuntimeException('Invalid token');
}
function __($s) { return $s; }
function esc_attr($s) { return htmlspecialchars($s,ENT_QUOTES); }
function esc_html($s) { return esc_attr($s); }
function esc_html__($s) { return esc_attr($s); }
function esc_url($s) { return esc_attr($s); }
function esc_textarea($s) { return esc_attr($s); }
function sanitize_textarea_field($s) { return trim($s); }
function sanitize_text_field($s) { return trim($s); }
function sanitize_key($s) { return $s; }
function absint($value) { return abs((int)$value); }
function wp_slash($value) { return $value; }
function wp_unslash($value) { return $value; }
function wp_cache_delete() {}
function clean_post_cache() {}
function current_time() { return '2026-01-01 01:00:00'; }
function wp_safe_redirect($url) { $GLOBALS['redirect']=$url; }
function status_header($status) { $GLOBALS['status']=$status; }

class WP_Post { public function __construct(public $post_type,public $post_status,public $post_author) {} }
function get_post($id) { $p=$GLOBALS['posts'][$id]; return new WP_Post($p['post_type'],$p['post_status'],$p['post_author']); }
function get_posts($filter) {
    return array_keys(array_filter($GLOBALS['posts'],static function($post)use($filter){
        return $post['post_type']===$filter['post_type'] && $post['post_status']===$filter['post_status']
            && $post['post_name']===$filter['name'] && ($post['post_parent']??0)===($filter['post_parent']??0);
    }));
}
function wp_insert_post($post) {
    if ($GLOBALS['fail']==='message' && $post['post_type']===Store::MESSAGE) throw new RuntimeException('Insert failed');
    $id=1+count($GLOBALS['posts']); $GLOBALS['posts'][$id]=$post; return $id;
}
function wp_update_post($post) { return $post['ID']; }
function is_wp_error($value) { return false; }
function get_post_meta($id,$key) { return $GLOBALS['meta'][$id][$key]??''; }
function update_post_meta($id,$key,$value) {
    if ($GLOBALS['fail']===$key) return false;
    $GLOBALS['meta'][$id][$key]=(string)$value; return true;
}
$wpdb=new class {
    public string $prefix='test_';
    private array $snapshot=[];
    public function prepare($sql,...$params) { return $sql; }
    public function get_var($sql) { return 1; }
    public function query($sql) {
        global $posts,$meta;
        if ($sql==='START TRANSACTION') $this->snapshot=[$posts,$meta];
        if ($sql==='ROLLBACK') [$posts,$meta]=$this->snapshot;
        return true;
    }
};
$uid=0; $serial=0; $enabled='yes'; $temporary=$posts=$meta=$events=$registrations=$options=[]; $fail='';
Chat::hooks();
$root=wc_get_page_permalink('myaccount');
$link=$root.'?pcoe_chat=1&pcoe_maker=1#pcoe-maker-form';
expect(Chat::maker_url()===$link,'Use the configured WooCommerce account URL');
$route=['pcoe_chat'=>'1','pcoe_maker'=>'1'];
foreach ([['pcoe_chat'=>'1'],['pcoe_maker'=>'1'],$route+['pcoe_assortment'=>1],$route+['chat_id'=>12],$route+['new_order'=>9]] as $_GET) {
    Chat::route();
    expect(!isset($hooks['woocommerce_login_form_end']),'Do not intercept an unrelated login');
}
$_GET=$route;
$enabled='no'; Chat::route();
expect(!isset($hooks['woocommerce_register_form_end']),'Disabled chat must not change registration');
$enabled='yes'; Chat::route();
foreach (['woocommerce_login_form_end','woocommerce_register_form_end'] as $hook) {
    expect(str_contains(output($hooks[$hook]),'name="redirect" value="'.esc_url($link).'"'),'Woo redirect in '.$hook);
}
$guest=static fn()=>output($GLOBALS['hooks']['woocommerce_before_customer_login_form']);
expect(str_contains($guest(),'id="pcoe-maker-form"') && str_contains($guest(),'is-register') && str_contains($guest(),'Enter your email'),'Email registration first');
expect(str_contains($guest(),'pcoe_maker_login=1#pcoe-maker-form'),'Link to the login form without JS');
$_GET['pcoe_maker_login']='1';
expect(str_contains($guest(),'is-login') && str_contains($guest(),esc_url($link)),'Login can switch back to registration');
unset($_GET['pcoe_maker_login']);
$_POST=['login'=>'Login'];
expect(str_contains($guest(),'is-login'),'Keep login after failed login');
$options['woocommerce_registration_generate_username']='no';
$_POST=[];
expect(!str_contains($guest(),'Enter your email'),'Respect custom username settings');
$options['woocommerce_enable_myaccount_registration']='no';
expect(str_contains($guest(),'is-login') && !str_contains($guest(),'pcoe-maker-switch'),'Offer login only if signup is disabled');
$options=[];
$intent='pcoe_maker_registration_nonce';
$token=wp_create_nonce('pcoe_maker_registration');
expect(!str_contains(output($hooks['woocommerce_login_form_end']),$intent) && str_contains(output($hooks['woocommerce_register_form_end']),$token),'Only signup carries the marker');
$signup=['register'=>'Register','redirect'=>$link,$intent=>$token];
$register=$hooks['woocommerce_registration_auth_new_customer']; $login=$hooks['woocommerce_login_redirect'];
$recent=(object)['ID'=>7,'user_registered'=>gmdate('Y-m-d H:i:s')];
foreach ([['register'=>'Register','redirect'=>$link],[$intent=>'invalid']+$signup,[$intent=>[]]+$signup,['redirect'=>$root]+$signup,[$intent=>$token,'redirect'=>$link]] as $_POST) {
    expect(!$register(false,7) && !$registrations && !$temporary,'Ignore missing or mismatched signup intent');
}
$_POST=$signup;
$enabled='no';
expect($register(true,7) && !$registrations,'Chat disabled');
$enabled='yes';
expect($register(true,8) && $register(true,8) && !$temporary && $registrations===[8],'Count auto-login once, do not force a second login');
expect(!$register(false,7) && $temporary['pcoe_maker_return_7']===['1',DAY_IN_SECONDS] && $registrations===[8,7],'Count separate login once, keep one-day intent');
expect(str_contains($guest(),'is-login'),'Switch to login when WC requires a separate login');
expect($login($root,(object)['ID'=>8,'user_registered'=>$recent->user_registered])===$root,'No cross-user redirect');
expect($login(wp_make_link_relative($root),$recent)===$link && $login($root,$recent)===$root,'One return after setting a password');
$register(false,7);
expect($login('/checkout/order-pay/123/',$recent)==='/checkout/order-pay/123/' && !$temporary,'Preserve explicit payment route');
$_POST=[]; $register(false,7);
expect(!$temporary && $registrations===[8,7],'Ordinary registration is unchanged');

$uid=7; Chat::route();
$html=output($hooks['woocommerce_account_content']);
expect(!$posts && str_contains($html,'id="pcoe-maker-form"') && str_contains($html,'value="Maker collaboration"'),'Open maker form with subject but no message saved');
expect(!str_contains($html,'name="order_id"') && str_contains($html,'aria-describedby="pcoe-maker-hint"'),'No order required, message has instructions');
preg_match_all('/<input [^>]*name="([^"]+)"[^>]*value="([^"]*)"/',$html,$matches);
$form=array_combine($matches[1],$matches[2]);
expect(isset($form['pcoe_maker_nonce'],$form['request_id'],$form['_wpnonce']),'Scoped and standard nonce');
$_POST=array_replace($form,['request_id'=>wp_generate_uuid4()]);
expect(rejected([Chat::class,'post']) && !$posts,'Signed request cannot be reused for a different form');
$uuid=wp_generate_uuid4();
$start=static fn($maker)=>Store::start(7,0,'Maker collaboration','Need paint',$uuid,$maker);
$uid=9; expect(rejected(fn()=>$start(true)),'A manager cannot generate a maker lead for a customer');
$uid=7;
expect(rejected(fn()=>Store::start(7,12,'Subject','Message',$uuid,true)),'No order thread tagging');
expect(rejected(fn()=>Store::start(7,0,'Subject','   ',$uuid,true)) && !$posts,'Blank message rejected');
foreach (['_pcoe_maker_lead','message'] as $fail) {
    expect(rejected(fn()=>$start(true)) && !$posts && !$meta,'Atomic rollback on '.$fail.' failure');
}
$fail='';
$normal=$start(false);
expect($start(true)===$normal && !get_post_meta($normal,'_pcoe_maker_lead',true),'Same subject or retry cannot tag an existing ordinary conversation');

$_POST=$form+['message'=>'Paint & <examples>'];
$retry=($argv[1]??'')==='retry';
if ($retry) $fail='message';
ob_start();
register_shutdown_function(static function()use($retry,$form,$root) {
    global $checks,$posts,$meta,$events,$redirect,$status;
    $html=ob_get_clean();
    if ($retry) {
        expect($status===400 && count($posts)===2 && count($events)===1,'Failed send does not generate a lead');
        expect(str_contains($html,$form['request_id']) && str_contains($html,$form['pcoe_maker_nonce']) && str_contains($html,'Paint &amp; &lt;examples&gt;'),'Retry keeps marker, ID and escaped original text');
    } else {
        expect($redirect===$root.'?pcoe_chat=1&chat_id=3' && count($posts)===4,'Direct return to the created thread');
        expect($posts[3]['post_status']==='private' && $posts[3]['post_author']===7 && $events===['','1'],'Source set only on private customer thread before saved event');
        expect(Store::start(7,0,'Edited subject','Again',$form['request_id'],true)===3 && count($posts)===4 && $meta[3]['_pcoe_maker_lead']==='1','Repeated POST preserves a single lead and message');
    }
    echo "PASS: $checks maker flow checks (".($retry?'retry':'success').").\n";
});
Chat::post();
