<?php
/** No installed site. Exercise the real support handlers, SQL and table renderer in memory. */
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
define('ARRAY_A', 'ARRAY_A');
require dirname(__DIR__).'/checkout-report.php';
require dirname(__DIR__).'/issues.php';
class Lavka_Customer_Analytics {
    static bool $staff=false;
    static function enabled(){return true;}
    static function staff(){return self::$staff;}
    static function segment(){return $GLOBALS['kind']??'retail';}
}
class Lavka_Delivery_Health {
    static array $counts = [];
    static function record(string $code) {
        self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
    }
}
class WC_Order {
    function get_created_via(){return 'checkout';}
    function get_id(){return 123;}
    function get_customer_id(){return 27;}
    function get_meta($k){return $GLOBALS['child'] ?? '';}
    function get_order_number(){return 123;}
    function get_status(){return 'processing';}
    function get_edit_order_url(){return '/test-order';}
}
class DB {
    public $prefix='test_', $last_error='', $db;
    public bool $suppressed = false;
    function suppress_errors($state) {
        $previous=$this->suppressed;
        $this->suppressed=$state;
        return $previous;
    }
    function __construct() {
        $this->db=new PDO('sqlite::memory:');
        $this->db->exec("CREATE TABLE test_lca_issues (id INTEGER PRIMARY KEY,occurred INTEGER,flow_key TEXT,user_id INTEGER,
            segment TEXT,device TEXT,code TEXT,product_id INTEGER DEFAULT 0,requested INTEGER DEFAULT -1,
            accepted INTEGER DEFAULT -1,order_id INTEGER DEFAULT 0)");
    }
    function prepare($sql,...$params) {
        return preg_replace_callback('/%[ds]/',function($m)use(&$params){
            $p=array_shift($params);return $m[0]==='%d'?(int)$p:$this->db->quote($p);
        },$sql);
    }
    function get_var($sql){return !empty($GLOBALS['failRead']) ? null : $this->db->query($sql)->fetchColumn();}
    function get_row($sql,$mode){
        if ($sql!=="SHOW COLUMNS FROM test_lca_issues WHERE Field = 'event_key'") throw new Exception('Unexpected schema query');
        return $this->db->query("SELECT type AS Type, CASE WHEN [notnull]=0 THEN 'YES' ELSE 'NO' END AS [Null]
            FROM pragma_table_info('test_lca_issues') WHERE name='event_key'")->fetch(PDO::FETCH_ASSOC);
    }
    function get_results($sql,$mode){
        if ($sql==="SHOW INDEX FROM test_lca_issues WHERE Key_name = 'delivery'") {
            $sql="SELECT i.name AS Column_name, 1-d.[unique] AS Non_unique, NULL AS Sub_part
                FROM pragma_index_list('test_lca_issues') d JOIN pragma_index_info(d.name) i WHERE d.name='delivery'";
        }
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    function query($sql){return $this->db->exec($sql);}
    function insert($table,$row){
        if (!empty($GLOBALS['failInsert'])) return false;
        $q=$this->db->prepare("INSERT INTO $table (".implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
        try {
            return $q->execute(array_values($row)) ? $q->rowCount() : false;
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000' || !$this->suppressed) throw $e;
            return false;
        }
    }
}
$wpdb=new DB();
$account=27;
$admin=true;
function WC(){return (object)['session'=>new class {
    function has_session(){return true;}
    function get_customer_id(){return 'fixture';}
}];}
function get_current_user_id(){return $GLOBALS['account'];}
function current_user_can($cap){return $GLOBALS['admin'];}
function get_option($k){return $k==='lca_issues_schema' || !empty($GLOBALS['migrated']) ? '1' : false;}
function get_post_type($id){return 'product';}
function wp_salt($k){return 'test';}
function check_ajax_referer($action,$key){if ($action!=='lca_issue'||$key!=='nonce') throw new Exception('nonce');}
function wp_send_json_success(){throw new RuntimeException('200');}
function wp_send_json_error($data,$status){throw new RuntimeException((string)$status);}
function wp_die($message){throw new RuntimeException('blocked');}
function wp_date($fmt,$time){return gmdate($fmt,$time);}
function get_userdata($id){return (object)['display_name'=>'<tester>'];}
function get_post_meta(...$args){return '<test-sku>';}
function wc_get_order($id){return new WC_Order();}
function wc_get_order_status_name($s){return $s;}
function admin_url($s){return $s;}
function esc_url($s){return $s;}
function esc_attr($s){return esc_html($s);}
function esc_html($s){return htmlspecialchars($s);}
function __($s,$d){return $s;}
function esc_html__($s,$d){return esc_html($s);}
function esc_html_e($s,$d){echo esc_html($s);}
function selected(...$args){}
function check($ok,$msg){if (!$ok) throw new Exception($msg);}
function postIssue($status) {
    try {Lavka_Shopper_Issues::receive();}catch(RuntimeException $e){check($e->getMessage()==(string)$status,'response '.$status);return;}
    throw new Exception('No response');
}
function report(){
    ob_start();
    Lavka_Shopper_Issues::screen();
    return ob_get_clean();
}
$_POST=['lca_flow'=>str_repeat('a',32),'lca_device'=>'desktop','code'=>'adjusted','requested'=>'25','accepted'=>'20',
    'product_id'=>'42','order_id'=>'987','user_id'=>'999','extra'=>'private'];
$_COOKIE=['lca_consent'=>'granted_v2'];
postIssue(400);
$_COOKIE['lca_support']='allow1';
Lavka_Customer_Analytics::$staff=true;postIssue(400);Lavka_Customer_Analytics::$staff=false;
$failRead=true;
postIssue(500);
$failRead=false;
$failInsert=true;
postIssue(500);
Lavka_Shopper_Issues::created(new WC_Order());
check(!$wpdb->get_var('SELECT COUNT(*) FROM test_lca_issues'),'Failed writes create no confirmation, checkout continues');
$failInsert=false;
postIssue(200);
$r=$wpdb->get_results('SELECT * FROM test_lca_issues',ARRAY_A)[0];
check($r['user_id']===27 && $r['order_id']===0 && !str_contains(json_encode($r),'private'),'untrusted fields');
check(!Lavka_Shopper_Issues::fields(['code'=>'order']),'no browser orders');
check(!Lavka_Shopper_Issues::fields(['code'=>'adjusted','requested'=>'abc']+$_POST),'strict numbers');
check(str_contains(report(),'25 → 20') && str_contains(report(),'No order confirmed'),'adjustment');
$child=1;Lavka_Shopper_Issues::created(new WC_Order());$child=0;
$account=0;$_POST['code']='terms';postIssue(200);
$account=27;
check(!str_contains(report(),'#123'),'split and guest isolated');
Lavka_Shopper_Issues::created(new WC_Order());
$_POST['code']='connection';postIssue(200);
$html=report();
check(substr_count($html,'#123')===2 && substr_count($html,'Waiting for an order')===2,'correlation or late arrival');
check(str_contains($html,'&lt;tester&gt;') && str_contains($html,'&lt;test-sku&gt;'),'escaping');
$_GET['segment']='wholesale';
$emptyReport = report();
check(str_contains($emptyReport,'No matching events recorded.'),'segment');
check(str_contains($emptyReport,'cannot rule out errors') && !str_contains($emptyReport,'Saw an availability warning: 0'),
    'No false all-clear when the support journal has no observations for this group');
$_GET=[];
$admin=false;
try { Lavka_Shopper_Issues::screen();throw new Exception('capability'); }catch(RuntimeException $e){check($e->getMessage()==='blocked','access');}
$admin=true;
for ($i=0; $i<37; $i++) {
    $_POST['lca_flow']=str_pad(dechex($i),32,'0',STR_PAD_LEFT);
    postIssue(200);
}
postIssue(429);
$wpdb->query('UPDATE test_lca_issues SET occurred=0');
check(str_contains(report(),'No matching events recorded.'),'age visibility');
Lavka_Shopper_Issues::prune();
check(!$wpdb->get_var('SELECT COUNT(*) FROM test_lca_issues'),'purge');
// A late order can precede a keepalive problem by a few seconds. A retry or a cart
// adjustment alone is not a failed checkout. Different tabs cannot repair each other.
check(!Lavka_Shopper_Issues::fields(['code'=>'phone']) && !Lavka_Shopper_Issues::fields(['code'=>'retry']), 'Earlier log permission');
$_COOKIE['lca_support']='allow2';
check(Lavka_Shopper_Issues::fields(['code'=>'phone','raw'=>'private'])===['code'=>'phone'], 'Code only');
$time=time();
$summary = new ReflectionMethod(Lavka_Shopper_Issues::class, 'checkout_summary');
$summary->setAccessible(true);
$fixture = function($tab,$code,$age,$device='mobile',$segment='retail') use ($time,$wpdb) {
    $wpdb->insert('test_lca_issues',['flow_key'=>$tab,'occurred'=>$time-$age,'user_id'=>27,
        'segment'=>$segment,'device'=>$device,'code'=>$code,'order_id'=>$code==='order'?123:0]);
};
$fixture('a','phone',2000); $fixture('a','email',2000); $fixture('a','retry',1980); $fixture('a','retry',1970);
$fixture('a','order',1960); $fixture('b','terms',1800); $fixture('c','phone',1799);
$fixture('d','order',10); $fixture('d','connection',1); $fixture('e','retry',30);
$fixture('f','quote',2200); $fixture('f','order',1); $fixture('g','cart_failed',2000);
$fixture('h','server',2400,'desktop','wholesale'); $fixture('i','order',2300,'desktop','wholesale');
$result=$summary->invoke(null,'all',$time);
check(count($result)===2 && $result[0]['device']==='mobile' && array_map('intval',array_slice(array_values($result[0]),1))===[5,1,2,1,2], 'Affected journeys, repeats, orders, waiting, missing');
check($result[1]['missing']==1 && count($summary->invoke(null,'retail',$time))===1, 'Device, segment and tab boundaries');
check(str_contains(report(),'No linked order after 30 minutes') && str_contains(report(),'Invalid phone number'), 'Outcome renderer');
$wpdb->query('DELETE FROM test_lca_issues');
$_COOKIE['lca_support']='allow1';
// Distinguish consent versions, real actions in the affected flow, repeat
// accounts and an order created in another tab. The report counts accounts.
$kind='wholesale';
$_POST=['lca_flow'=>str_repeat('c',32),'lca_device'=>'desktop','code'=>'stock_blocked',
    'product_id'=>'42','requested'=>'8','accepted'=>'123','warehouse'=>'private'];
postIssue(400); // Earlier support consent covers only the original diagnostics.
$_COOKIE['lca_support']='allow2';
$kind='retail';postIssue(400);$kind='wholesale';
$account=0;postIssue(400);$account=27;
postIssue(200);postIssue(200);
$_POST['code']='stock_removed';postIssue(400);
$_POST['accepted']='0';postIssue(200);
foreach (['stock_switch','stock_mode','stock_cleared'] as $name) {
    $_POST['code']=$name;
    postIssue(200);
}
check($wpdb->get_var("SELECT COUNT(*) FROM test_lca_issues WHERE code='stock_switch' AND product_id=0 AND requested=-1 AND accepted=-1")==1,'discard extra fields');
$_POST['lca_flow']=str_repeat('d',32);
Lavka_Shopper_Issues::created(new WC_Order());
$account=28;
$_POST['code']='warehouse_change';postIssue(200);
$_POST['code']='stock_blocked';postIssue(200);
$_POST['lca_flow']=str_repeat('e',32);
$_POST['code']='stock_switch';postIssue(200); // same account, wrong tab
function stockSummary() {
    $method=new ReflectionMethod(Lavka_Shopper_Issues::class, 'warehouse_summary');
    return $method->invoke(null);
}
check(stockSummary()===['switches'=>2,'blocked'=>2,'changed'=>1,'modes'=>1,'removed'=>1,'cleared'=>1,'orders'=>0], 'unique affected accounts and tab scope');
$account=27;
$_POST['lca_flow']=str_repeat('c',32);
Lavka_Shopper_Issues::created(new WC_Order());
check(stockSummary()['orders']===1,'same actor and tab');
$_GET['segment']='wholesale';
$html=report();
check(str_contains($html,'Saw an availability warning: 2') && str_contains($html,'Saved quantity: 8') && !str_contains($html,'private'),'warehouse view');
$_GET['segment']='retail';
check(!str_contains(report(),'Wholesale cart'),'retail filter excludes wholesale outcomes');
$wpdb->query("UPDATE test_lca_issues SET occurred=occurred-1900 WHERE code='stock_blocked'");
check(stockSummary()['orders']===0 && stockSummary()['changed']===0,'old journey never attributed');
$wpdb->query("UPDATE test_lca_issues SET occurred=0");
check(stockSummary()['blocked']===0,'14 day visibility');
// Existing rows keep NULL, repeated delivery uses the unique index. No older
// client can opt in to an unsafe replay before the table has been migrated.
check(Lavka_Shopper_Issues::ready() && !Lavka_Shopper_Issues::delivery_ready(),'Legacy schema');
$_POST=['lca_flow'=>str_repeat('b',32),'code'=>'phone','delivery_id'=>str_repeat('c',32)];
postIssue(400);
$schema=new ReflectionMethod(Lavka_Shopper_Issues::class, 'verified_schema');
$schema->setAccessible(true);
check(!$schema->invoke(null),'Missing delivery schema');
$wpdb->query('ALTER TABLE test_lca_issues ADD COLUMN event_key CHAR(64) DEFAULT NULL');
check(!$schema->invoke(null),'Key column alone does not permit replays');
$wpdb->query('CREATE INDEX delivery ON test_lca_issues (event_key)');
check(!$schema->invoke(null),'Non-unique key cannot prevent duplicate rows');
$wpdb->query('DROP INDEX delivery');
$wpdb->query('CREATE UNIQUE INDEX delivery ON test_lca_issues (event_key)');
check($schema->invoke(null),'A unique full key permits replays');
$migrated=true;
check(Lavka_Shopper_Issues::delivery_ready(),'Migrated schema');
Lavka_Delivery_Health::$counts=[];
foreach (['',str_repeat('g',32),['invalid']] as $invalid) {
    $_POST['delivery_id']=$invalid;
    postIssue(400);
}
$_POST['delivery_id']=str_repeat('c',32);
$failInsert=true; postIssue(500); $failInsert=false;
postIssue(200); postIssue(200);
check(!$wpdb->suppressed,'SQL warning mode restored');
check($wpdb->get_var('SELECT COUNT(*) FROM test_lca_issues WHERE event_key IS NOT NULL')===1,'Lost ACK produces one row');
check(!str_contains($wpdb->get_var('SELECT event_key FROM test_lca_issues WHERE event_key IS NOT NULL'),$_POST['delivery_id']),'No raw delivery token');
unset($_COOKIE['lca_support']); postIssue(400);
$_COOKIE['lca_support']='allow2';
$_POST['lca_flow']=str_repeat('a',32); postIssue(200);
$account=28; postIssue(200); $account=27;
check($wpdb->get_var('SELECT COUNT(DISTINCT event_key) FROM test_lca_issues')===3,'Scope by tab and actor');
for ($i=0; $i<38; ++$i) {
    $_POST['delivery_id']=str_pad(dechex($i),32,'0',STR_PAD_LEFT);
    postIssue(200);
}
postIssue(200); // Last confirmation lost, already at the cap.
$_POST['delivery_id']=str_repeat('f',32); postIssue(429);
check($wpdb->get_var('SELECT COUNT(*) FROM test_lca_issues WHERE occurred > 0 AND user_id=27')===40,'Duplicates are outside the rate budget');
check(Lavka_Delivery_Health::$counts===['issue_received'=>43,'issue_failed'=>1,'issue_stored'=>41,
    'issue_duplicate'=>2,'issue_limited'=>1], 'Only aggregate eligible delivery outcomes');
unset($_POST['delivery_id']); $account=28;
postIssue(200); postIssue(200);
check($wpdb->get_var('SELECT COUNT(*) FROM test_lca_issues WHERE event_key IS NULL AND occurred > 0')===2,'Legacy delivery remains usable');
echo "Support storage, consent, correlation, renderer and retention passed\n";
