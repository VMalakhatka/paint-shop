<?php
// CLI only, outside WordPress. No live accounts, network traffic, persistent data or mail.
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
define('ABSPATH', __DIR__ . '/');
define('WP_CONTENT_DIR', dirname(__DIR__, 3));
require WP_CONTENT_DIR . '/vendor/autoload.php';
require dirname(__DIR__) . '/inc/customer-documents.php';
require dirname(__DIR__) . '/inc/expense-pdf.php';

class WP_Error {
    function __construct(public $code, public $message, public $data = []) {}
    function get_error_data() { return $this->data; }
    function get_error_message() { return $this->message; }
}
class Result extends RuntimeException {
    function __construct(public $ok, public $data) {parent::__construct($data['message'] ?? '');}
}
function check($ok, $what) { if (!$ok) throw new RuntimeException($what); echo "PASS $what\n"; }
function __($s, $domain = '') {return $GLOBALS['messages'][$s] ?? $s;}
function home_url() { return 'https://store.example'; }
function wp_parse_url($u, $part) { return parse_url($u, $part); }
function get_bloginfo($prop) {return 'Тест';}
function wp_create_nonce($v) {return hash('sha256', $v);}
function wp_salt($scheme) {return 'fixture';}
function wp_date($f, $d=null) {return date($f, $d);}
function wp_is_uuid($id, $v) {return (bool) preg_match('/^[0-9a-f-]{36}$/D', $id);}
function is_email($s) {return filter_var($s, FILTER_VALIDATE_EMAIL);}
function get_current_user_id() {return $GLOBALS['manager'] ? 9 : 8;}
function current_user_can($cap) {return $GLOBALS['manager'] && $cap === 'manage_woocommerce';}
function get_userdata($id) {return (object)['user_email'=>'client@example.invalid'];}
function add_action(...$a) {}
function add_filter(...$a) {}
function add_shortcode(...$a) {}
function apply_filters($hook, $value) {return $value;}
function is_wp_error($v) {return $v instanceof WP_Error;}
function check_ajax_referer($key) {if (($_POST['_ajax_nonce'] ?? '') !== wp_create_nonce($key)) wp_send_json_error(['message'=>'nonce']);}
function wp_send_json_error($data,$code=0) {throw new Result(false,$data);}
function wp_send_json_success($data) {throw new Result(true,$data);}
function wp_json_encode($v) {return json_encode($v, JSON_THROW_ON_ERROR);}
function absint($v) {return abs((int)$v);}
function wp_unslash($v) {return $v;}
function sanitize_key($v) {return strtolower($v);}
function get_theme_mod($key) {return 0;}
function wp_check_filetype($file) {return ["ext"=>pathinfo($file, PATHINFO_EXTENSION)];}
function get_option($key,$default=[]) {if ($key==='woocommerce_bacs_accounts') return test_bank();if ($key===PC_FOLIO_WHOLESALE_OPTION) return test_wholesale();return $GLOBALS['options'][$key]??$default;}
function maybe_serialize($v) {return serialize($v);}
function wp_cache_delete(...$args) {}
$wpdb=new class {
    public $options = 'options';
    function prepare($sql,...$params) {return [$sql, ...$params];}
    function query($args) {
        [$sql,$key,$state]=$args;
        if (str_starts_with($sql,'DELETE') && serialize($GLOBALS['options'][$key]??null)===$state) {
            unset($GLOBALS['options'][$key]);
            return 1;
        }
        if (str_starts_with($sql,'INSERT IGNORE') && !isset($GLOBALS['options'][$key])) {
            $GLOBALS['options'][$key]=unserialize($state,['allowed_classes'=>false]);
            return 1;
        }
        return 0;
    }
};
function update_option($key,$v,...$args) {$GLOBALS['options'][$key]=$v;return true;}
function get_user_meta($id,$key,$single) {return $GLOBALS['meta'][$id][$key]??'';}
function update_user_meta($id,$key,$v,$prev) {
    if (get_user_meta($id,$key,true)!==$prev || !empty($GLOBALS['fail_history'])) return false;
    $GLOBALS['meta'][$id][$key]=$v;return true;
}
function pc_folio_balance_user_context() {return $GLOBALS['context'];}
function pc_folio_balance_valid_date($d) {return $d==='2026-02-01';}
function test_bank() {
    $row=['account_name'=>'Retail recipient','tax_id'=>'0000000000','bank_name'=>'Retail bank','sort_code'=>'000000','iban'=>'UA89'.str_repeat('0',25)];
    $row['pc_folio_confirmed_hash']=pc_folio_bacs_confirmation_hash($row);
    return [$row];
}
function test_wholesale() {
    if (isset($GLOBALS['savedWholesale'])) return $GLOBALS['savedWholesale'];
    if (empty($GLOBALS['confirmed'])) return null;
    $key='00000000-0000-4000-8000-000000000001';
    $row=['name'=>'Test payee','tax_id'=>'0000000000','iban'=>'UA89'.str_repeat('0',25),'bank'=>$GLOBALS['bankName'] ?? 'Test bank','mfo'=>'000000'];
    return pc_folio_wholesale_pack([$key=>$row],$key);
}
function add_query_arg($args,$url) {return $url.'?'.http_build_query($args);}
function lps_java_get($url,$args) {
    if (isset($GLOBALS['documents'])) {
        if (!preg_match('~/EXPENSE/(\d+)\?partnerShortName=TEST$~D', $url, $parts)) throw new RuntimeException('Unexpected document URL');
        return $GLOBALS['documents'][$parts[1]] ?? ['ok'=>false];
    }
    return $GLOBALS['fixture'];
}
function wp_remote_retrieve_response_code($r) {return 200;}
function wp_remote_retrieve_body($r) {return wp_json_encode($r);}
function wp_mail($to,$subject,$body,$headers,$files) {
    global $mails, $fail, $tmp;
    $tmp=reset($files);
    if ((fileperms($tmp)&0777)!==0600) throw new RuntimeException('mode');
    $mails[] = [$to,$subject,key($files),file_get_contents($tmp),$body];
    if ($fail==='throw') throw new RuntimeException('transport');
    return $fail!=='reject';
}
$context=['user_id'=>8,'short_name'=>'TEST'];
$doc=['documentType'=>'EXPENSE','documentId'=>7,'documentNumber'=>'00042','documentDate'=>'2026-02-01',
    'totalAmount'=>813.75,'warehouseName'=>'Одеса','items'=>[]];
for ($n=1;$n<=7;$n++) {
    $doc['items'][]=['sku'=>'XX-'.str_pad($n,4,'0',STR_PAD_LEFT),'name'=>'Фарба акрилова для живопису «Лагуна» 100 мл, відтінок №'.$n,
        'quantity'=>$n===1 ? 1.5 : 2,'price'=>$n===1 ? 62.50 : 60,'amount'=>$n===1 ? 93.75 : 120];
}
$fixture=['ok'=>true,'partner'=>['shortName'=>'TEST','name'=>'ТОВ «Приклад»'],'document'=>$doc];
$messages = [];
if (isset($argv[2])) {
    foreach (json_decode(file_get_contents($argv[2]), true) as $key=>$v) $messages[$key]=$v;
}
$manager=false; $confirmed=false; $mails=[]; $fail='';

// Render real markup and localized settings for the isolated Playwright test.
if (($argv[1] ?? '') === '--ui') {
    function is_wc_endpoint_url($v){return true;}
    function admin_url($p){return '/'.$p;}
    function content_url($p){return '/content'.$p;}
    function wp_enqueue_style(...$a){}
    function wp_enqueue_script(...$a){}
    function wp_localize_script($handle,$name,$data){$GLOBALS['data']=$data;}
    function current_time($f){return '2026-02-01';}
    function current_datetime(){return new DateTimeImmutable('2026-02-01');}
    function esc_attr($v){return htmlspecialchars($v);}
    function esc_attr__($v,$d){return esc_attr(__($v,$d));}
    function esc_attr_e($v,$d){echo esc_attr__($v,$d);}
    function esc_html__($v,$d){return esc_attr__($v,$d);}
    function esc_html_e($v,$d){echo esc_attr__($v,$d);}
    function esc_html($v){return esc_attr($v);}
    $context['name']='ТОВ «Приклад»';
    $views=[];
    foreach ([0,8] as $i) {
        $manager=$i>0;
        pc_folio_documents_enqueue_assets($i);
        ob_start();
        pc_folio_documents_render_endpoint($i);
        $views[$i]=['html'=>ob_get_clean(),'labels'=>$data,'doc'=>$doc];
    }
    echo wp_json_encode($views);
    exit;
}

$preview=pc_folio_delivery_preview($context,$doc);
$post=['_ajax_nonce'=>wp_create_nonce('pc_folio_customer_documents'),'mode'=>'email','format'=>'expense_pdf',
    'document_type'=>'EXPENSE','document_id'=>7,'preview'=>$preview['token'],'email'=>'client@example.invalid',
    'request_key'=>'00000000-0000-4000-8000-000000000001'];
function invoke(array $extra=[],bool $asManager=false): Result {
    $_POST=$extra+$GLOBALS['post'];
    try {pc_folio_invoice_ajax($asManager);} catch(Result $out) {return $out;}
    throw new RuntimeException('Missing endpoint response');
}
check(!invoke(['_ajax_nonce'=>'bad'])->ok && !invoke([],true)->ok,'Nonce and manager permission');
check(!invoke(['format'=>'rogue'])->ok && !invoke(['document_type'=>'ACCOUNT'])->ok && !invoke(['document_type'=>'PAYMENT'])->ok,'Format allowlist and document type');
check(!invoke(['document_id'=>9])->ok && !invoke(['preview'=>'stale'])->ok,'Identity and preview check');
$context['short_name']='ИНЕТ КЛ';
check(!invoke()->ok,'Shared retail partner rejected');
$context['short_name']='OTHER';
check(!invoke()->ok,'Cross-partner rejected');
$context['short_name']='TEST';
$fixture['document']['items'][0]['name']='Changed';
check(!invoke()->ok,'Changed document requires new preview');
$fixture['document']=$doc;
$fixture['document']['returnDocument']=true;
check(!invoke()->ok,'Return rejected');
$fixture['document']=$doc;
$fixture['document']['totalAmount']=999;
check(!invoke()->ok,'Invalid totals rejected');
$fixture['document']=$doc;
check(!invoke(['format'=>'invoice_xlsx'])->ok && !$mails,'Unconfirmed payee blocks payment invoice');
$manager=true;
check(!invoke(['email'=>'stranger@example.invalid'],true)->ok && !$mails,'Manager cannot redirect mail');
$out=invoke([],true);
check($out->ok && count($mails)===1 && str_starts_with($mails[0][3],'%PDF-') && !file_exists($tmp),'Manager PDF sent to stub without BACS and private file removed');
$history=$out->data['result']['history'];
check($history[0]['manager'] && $history[0]['status']==='accepted' && !str_contains(json_encode($history),'client@'),'History is scoped and masked');
check(invoke([],true)->ok && count($mails)===1 && !invoke(['format'=>'expense_xlsx'],true)->ok,'No repeat or concurrent email');
$options['pc_folio_invoice_mail_8']['until']=time()-1; $manager=false;
check(invoke(['format'=>'expense_xlsx','email'=>'another@example.invalid'])->ok && $mails[1][0]==='another@example.invalid' && str_starts_with($mails[1][3],'PK'),'Customer expense XLSX');
$xlsx=new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
$reopen=function ($bytes) use ($xlsx) {
    $path=tempnam(sys_get_temp_dir(),'test-xlsx');
    try {file_put_contents($path,$bytes);return $xlsx->load($path)->getActiveSheet();} finally {unlink($path);}
};
$sheet=$reopen($mails[1][3]);
check($sheet->getCell('G21')->getValue()==813.75 && $sheet->getCell('C6')->getValue()==='Одеса' && !$sheet->getCell('C8')->getValue(),'Historical amount, warehouse, no bank details');
$options=[]; $confirmed=true;
$paymentPreview=pc_folio_delivery_preview($context,$doc);
check($paymentPreview['payee']==='Test payee' && pc_folio_payment_details()['name']==='Retail recipient','Verified wholesale and BACS recipients are independent');
check(!invoke(['format'=>'invoice_xlsx'])->ok,'Expense token cannot authorize a payment invoice');
$bankName='Changed wholesale bank';
check(!invoke(['format'=>'invoice_xlsx','preview'=>$paymentPreview['paymentToken']])->ok,'Stale single-invoice payment preview blocked');
unset($bankName);
check(invoke(['format'=>'invoice_xlsx','preview'=>$paymentPreview['paymentToken']])->ok && $reopen($mails[2][3])->getCell('C6')->getValue()==='Test payee','Payment XLSX uses verified wholesale default');
$options=[]; $fail='throw';
$retry=['request_key'=>'00000000-0000-4000-8000-000000000002','format'=>'expense_xlsx'];
$out=invoke($retry);
check(!$out->ok && $out->data['history'][0]['status']==='unknown' && !is_file($tmp),'Unknown transport outcome is retained');
$options=[];
check(!invoke($retry)->ok && count($mails)===4,'Unknown outcome cannot be replayed');
$fail='reject';$retry['request_key']='00000000-0000-4000-8000-000000000003';
$out=invoke($retry);
check(!$out->ok && $out->data['history'][0]['status']==='failed','Rejected mail visible');
$options=[];$fail_history=true;
check(!invoke(['format'=>'expense_xlsx','email'=>'other@example.invalid'])->ok && count($mails)===5,'History failure prevents sending');
check(pc_folio_delivery_preview(['user_id'=>10,'short_name'=>'TEST'],$doc)['history']===[],'History isolated by account');
if (isset($argv[1])) {
    file_put_contents($argv[1].'/sample.pdf',$mails[0][3]);
    $model=pc_folio_invoice_model($fixture,'EXPENSE',7);
    $model['warehouse']='Одеса';
    $model['rows']=array_merge(...array_fill(0,30,$model['rows']));
    $model['total']*=30;
    file_put_contents($argv[1].'/many.pdf',pc_folio_expense_pdf($model));
    echo 'Peak MiB '.round(memory_get_peak_usage(true)/1048576)."\n";
}
