<?php
// Synthetic settings and hooks. No WordPress installation, network, real recipients or mail.
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
define('ABSPATH', __DIR__);
define('DB_NAME', 'test');
require dirname(__DIR__) . '/inc/customer-invoice.php';
require dirname(__DIR__,3) . '/plugins/pc-order-import-export/inc/ApprovalBundle.php';
class WP_Error { public function __construct(public $code, public $message) {} }
function is_wp_error($v) {return $v instanceof WP_Error;}
function add_action($tag, $callback, ...$args) {$GLOBALS['hooks'][$tag][]=$callback;}
function add_shortcode(...$args) {}
function add_filter(...$args) {}
function __($s, ...$args) {return $s;}
function esc_html($s) {return htmlspecialchars($s);}
function esc_attr($s) {return esc_html($s);}
function esc_url($s) {return esc_attr($s);}
function esc_html__($s, ...$args) {return esc_html($s);}
function admin_url($s) {return '/'.$s;}
function wp_nonce_field($action,$key,...$args){echo '<input type="hidden" name="'.$key.'" value="nonce">';}
function submit_button($s,...$args){echo '<button>'.esc_html($s).'</button>';}
function wp_salt($s){return 'fixture';}
function sanitize_text_field($s){return trim(strip_tags($s));}
function wp_is_uuid($id,$version){return (bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$id);}
function wp_generate_uuid4(){static $n=0;return sprintf('00000000-0000-4000-8000-%012d',++$n);}
function wp_json_encode($v){return json_encode($v, JSON_THROW_ON_ERROR);}
function current_user_can($cap){return $cap==='manage_options' && $GLOBALS['admin'];}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$args){if(!$GLOBALS['writable'])return false;$GLOBALS['options'][$key]=$value;return true;}
function get_theme_mod(...$args){return 0;}
function absint($value){return abs((int)$value);}
function wp_cache_delete(...$args){}
function wp_unslash($value){return $value;}
function check_admin_referer($action,$field){throw new RuntimeException('nonce check');}
function wp_die(...$args){throw new RuntimeException('forbidden');}
function ok($value,$label){if(!$value)throw new RuntimeException($label);echo "PASS $label\n";}
$wpdb=new class {
    public $options='options';
    public $busy=false;
    function prepare($sql,...$params){return $sql;}
    function get_var($sql){return $this->busy?'0':'1';}
};
$admin=false;$writable=true;
$wc=['account_name'=>'Retail','bank_name'=>'BACS only','tax_id'=>'0000000000','sort_code'=>'000000','iban'=>'UA89'.str_repeat('0',25)];
$wc['pc_folio_confirmed_hash']=pc_folio_bacs_confirmation_hash($wc);
$options=['woocommerce_bacs_accounts'=>[$wc],'pc_folio_invoice_settings'=>['name'=>'Obsolete','logo_id'=>77]];
$original=$options;
$a=['name'=>'Wholesale A','tax_id'=>'00000000','iban'=>$wc['iban'],'bank'=>'Test A','mfo'=>'000000'];
$b=['name'=>'Wholesale B','tax_id'=>'1111111111','iban'=>'UA62'.str_repeat('0',24).'1','bank'=>'Test "B"','mfo'=>'000000'];
$first=['recipient_id'=>'','recipient'=>$a,'confirmed'=>'1','make_default'=>'1','revision'=>'empty'];
ok(pc_folio_invoice_settings()===['logo_id'=>77] && pc_folio_payment_details()['name']==='Retail','Empty wholesale cannot expose BACS or legacy finance');
ok(is_wp_error(pc_folio_wholesale_save($first)),'Administrator required');
$admin=true;
$_POST=$first;
try { $hooks['admin_post_pc_folio_wholesale_save'][0]();ok(false,'Missing nonce'); }
catch(RuntimeException $e){ok($e->getMessage()==='nonce check'&&$options===$original,'Nonce required before any writes');}
$wpdb->busy=true;
ok(is_wp_error(pc_folio_wholesale_save($first)) && $options===$original,'Busy lock blocks saving');
$wpdb->busy=false;
$writable=false;
ok(is_wp_error(pc_folio_wholesale_save($first)),'Failed write never reports success');
$writable=true;
foreach([['confirmed'=>'0'],['make_default'=>'0'],['recipient'=>['mfo'=>'123456']+$a],['recipient'=>['iban'=>'UA00'.str_repeat('0',25)]+$a],['recipient'=>['tax_id'=>[]]+$a]] as $bad){
    ok(is_wp_error(pc_folio_wholesale_save($bad+$first)) && $options===$original,'Invalid or unconfirmed input blocked');
}
ok(pc_folio_wholesale_save($first)===true,'Create default A');
$state=pc_folio_wholesale_read();
$add=['revision'=>$state['proof'],'make_default'=>'0']+$first;
ok(is_wp_error(pc_folio_wholesale_save($add)),'Duplicate IBAN blocked');
ok(pc_folio_wholesale_save(['recipient'=>$b]+$add)===true,'Save B');
ok(is_wp_error(pc_folio_wholesale_save($add)),'Stale tab blocked');
$state=pc_folio_wholesale_read();
ok(count($state['recipients'])===2 && pc_folio_invoice_settings()['name']===$a['name'],'Adding B keeps A as default');
$before=['payment_details'=>$a];
ob_start();PaintCore\PCOE\ApprovalBundle::payment_panel($before);$visible=ob_get_clean();
ok(str_contains($visible,'Wholesale A'),'Current approval displays A');
$change=['revision'=>$state['proof'],'recipient_id'=>array_key_last($state['recipients']),'recipient'=>$b]+$first;
ok(pc_folio_wholesale_save($change)===true && pc_folio_invoice_settings()['name']===$b['name'],'Switch default to B');
ob_start();PaintCore\PCOE\ApprovalBundle::payment_panel($before);$hidden=ob_get_clean();
ok(!str_contains($hidden,'Wholesale') && str_contains($hidden,'pcoe-payment-details-unavailable'),'Historical approval hides old bank details');
ob_start();pc_folio_wholesale_admin();$html=ob_get_clean();
ok(substr_count($html,'<form ')===3 && strpos($html,'Wholesale B')<strpos($html,'Wholesale A') && str_contains($html,'&quot;B&quot;'),'Admin list displays active recipient first and escapes names');
ok(array_intersect_key($options,$original)===$original && pc_folio_payment_details()['name']==='Retail','Retail and logo untouched');
unset($options['woocommerce_bacs_accounts']);
ok(pc_folio_payment_details()===[] && pc_folio_invoice_settings()['name']==='Wholesale B','Wholesale independent of missing BACS');
$options[PC_FOLIO_WHOLESALE_OPTION]['default']=$state['default'];
ok(pc_folio_wholesale_default()===[] && is_wp_error(pc_folio_wholesale_read()),'Tampered default disables invoices');
