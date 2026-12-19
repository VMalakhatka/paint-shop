<?php
/** php tests/maker-report-offline.php. Synthetic SELECT-only CTEs, no WordPress install or network. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
use PaintCore\PCOE\MakerReport;

function check($ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
    ++$GLOBALS['checks'];
}
function esc_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function __($s, $domain) { return $s; }
function esc_html__($s, $domain) { return esc_html($s); }
function esc_html_e($s, $domain) { echo esc_html($s); }
function esc_url($s) { return esc_html($s); }
function wp_date($format, $time) { return gmdate($format, $time + 7200); }
function absint($value) { return abs((int)$value); }
function add_filter($hook, $handler) { $GLOBALS['hooks'][$hook] = $handler; }
function is_admin() { return $GLOBALS['admin']; }
function current_user_can($permission, $id = 0) {
    return $permission === 'manage_woocommerce' ? $GLOBALS['manager'] :
        ($permission === 'edit_shop_order' && $id && $GLOBALS['edit']);
}
function admin_url($path) { return '/wp-admin/' . $path; }
function add_query_arg($args, $base) { return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($args); }
function wc_get_order_status_name($status) { return strtoupper($status); }
class WC_Order {
    public function __construct(public int $id, public int $owner, public int $timestamp, public string $status='processing',
        public string $via='checkout', public array $meta=[], public int $parent=0) {}
    function get_id() { return $this->id; }
    function get_customer_id() { return $this->owner; }
    function get_parent_id() { return $this->parent; }
    function get_date_created() { return new DateTimeImmutable('@' . $this->timestamp); }
    function get_created_via() { return $this->via; }
    function get_meta($key) { return $this->meta[$key] ?? ''; }
    function get_status() { return $this->status; }
    function get_order_number() { return $this->id . '<bad>'; }
    function get_edit_order_url() {
        check(current_user_can('edit_shop_order', $this->id), 'object permission required');
        return '/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id;
    }
}
function wc_get_orders($args) {
    ++$GLOBALS['calls'];
    check($args['type']==='shop_order' && $args['parent']===0 && $args['limit']===21 && $args['order']==='ASC'
        && $args['orderby']==='date' && !in_array('wc-checkout-draft', $args['status'], true), 'bounded Woo lookup');
    if ($GLOBALS['fail']) throw new RuntimeException('DO NOT DISCLOSE');
    [$start, $end] = array_map('intval', explode('...', $args['date_created']));
    // Leave status, relation and ownership checks to the report even for a misbehaving store adapter.
    $orders = array_filter($GLOBALS['orders'], fn($o) => $o->timestamp >= $start && $o->timestamp <= $end);
    usort($orders, static fn($a, $b) => $a->timestamp <=> $b->timestamp);
    return array_slice($orders, 0, $args['limit']);
}

final class Fixture {
    public $posts='posts', $postmeta='postmeta', $last_error='', $queries=0;
    public array $rows=[], $meta=[];
    private PDO $db;
    public function __construct() { $this->db = new PDO('sqlite::memory:'); }
    function prepare($sql, ...$args) {
        return preg_replace_callback('/%[sd]/', function ($m) use (&$args) {
            $value = array_shift($args);
            return $m[0] === '%d' ? (int)$value : $this->db->quote($value);
        }, $sql);
    }
    function get_results($sql, $shape) {
        ++$this->queries;
        $cte = 'WITH posts(ID,post_author,post_date_gmt,post_type,post_status,post_parent) AS (VALUES '
            . implode(',', $this->rows) . '), postmeta(post_id,meta_key,meta_value) AS (VALUES ' . implode(',', $this->meta) . ') ';
        return $this->db->query($cte . $sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    function get_row($sql, $shape) { return $this->get_results($sql, $shape)[0]; }
    function lead(int $id, int $owner, int $at, string $status='private', string $marker='1') {
        $date = gmdate('Y-m-d H:i:s', $at);
        $this->rows[] = "($id,$owner,'$date','pcoe-chat','$status',0)";
        $this->meta[] = "($id,'_pcoe_maker_lead','$marker')";
    }
    function message(int $parent, int $at, string $actor, string $visibility, int $author=901, string $status='private') {
        $id = 1000 + count($this->rows);
        $date = gmdate('Y-m-d H:i:s', $at);
        $this->rows[] = "($id,$author,'$date','pcoe-chat-message','$status',$parent)";
        $this->meta[] = "($id,'_chat_actor','$actor')";
        $this->meta[] = "($id,'_chat_visibility','$visibility')";
    }
}
require __DIR__ . '/../inc/ConversationStore.php';
require __DIR__ . '/../inc/Conversations.php';
require __DIR__ . '/../inc/ManagerWorkspace.php';
require __DIR__ . '/../inc/MakerReport.php';
function screen(bool $handled=true): string {
    ob_start();
    $result = MakerReport::messages(false);
    $html = ob_get_clean();
    check($result === $handled, 'manager workspace fallthrough');
    return $html;
}

$checks = $calls = 0;
$admin = $manager = $edit = $fail = false;
$hooks = $orders = [];
$wpdb = new Fixture();
MakerReport::boot();
check(!$hooks, 'no storefront hook');
$admin = true;
MakerReport::boot();
check(is_callable($hooks['pcoe_manager_messages_view']), 'manager hook');
$_GET = ['maker_report'=>'1'];
check(screen(false) === '' && !$wpdb->queries, 'no data for unauthorized users');
$manager = $edit = true;
$_GET = [];
check(str_contains(screen(false), 'view=messages&amp;maker_report=1') && !$wpdb->queries, 'link only on ordinary conversations');
$_GET = ['maker_report'=>'1'];
$t = strtotime('2026-01-02 10:00:00 UTC');
$wpdb->lead(1,1,$t,'private','0');
$wpdb->lead(2,1,$t,'publish');
check(str_contains(screen(), 'No maker requests yet.') && !$calls, 'skip unrelated and non-private threads');
$wpdb->lead(10,4,$t);
$wpdb->meta[] = "(10,'_pcoe_maker_lead','1')";
$wpdb->lead(11,4,$t+300);
$wpdb->lead(12,5,$t);
$wpdb->message(10,$t+1,'manager','internal');
$wpdb->message(10,$t+2,'system','public');
$wpdb->message(10,$t+3,'customer','public',4);
$wpdb->message(10,$t+4,'manager','public',4);
$wpdb->message(10,$t+5,'manager','public',901,'trash');
$wpdb->message(10,$t+60,'manager','public');
$wpdb->message(10,$t+90,'manager','public');
$wpdb->message(11,$t+330,'manager','internal');
$wpdb->message(12,$t+180,'manager','public');
$orders = [
    new WC_Order(100,4,$t-1), new WC_Order(101,4,$t+1,'checkout-draft'), new WC_Order(102,4,$t+2,'pc-draft'),
    new WC_Order(103,4,$t+3,'completed','pcoe-manager'), new WC_Order(104,4,$t+4,'processing','checkout',['_folio_parent_order_id'=>55]),
    new WC_Order(105,4,$t+5,'processing','checkout',['_folio_split_from_order_id'=>55]),
    new WC_Order(106,4,$t+6,'processing','checkout',[],55), new WC_Order(107,6,$t+7),
    new WC_Order(202,4,$t+300,'cancelled'), new WC_Order(201,4,$t+300,'pending'),
    new WC_Order(203,5,$t+600,'pc-draft','checkout',['_folio_child_order_ids'=>[204,205]]),
];
$html = screen();
check(str_contains($html,'All maker requests <strong>3</strong>') && str_contains($html,'Customer accounts <strong>2</strong>'), 'unique threads and accounts');
check(str_contains($html,'Without a first reply <strong>1</strong>') && str_contains($html,'<strong>00:02:00</strong>'), 'response scope and median');
check(str_contains($html,'02.01.2026 12:01:00') && str_contains($html,'00:01:00'), 'first public reply in store time');
check(str_contains($html,'chat_id=10') && str_contains($html,'Requests followed by an order <strong>2 / 3</strong>'), 'chat navigation and results');
check(substr_count($html,'id=201"')===1 && str_contains($html,'PENDING') && str_contains($html,'No order found'), 'first valid order belongs to most recent request only');
check(str_contains($html,'wc-orders&amp;action=edit&amp;id=203') && str_contains($html,'Split by warehouse'), 'real checkout root after split');
check(!str_contains($html,'<bad>') && str_contains($html,'#201&lt;bad&gt;'), 'escape order numbers');
$edit=false;
$html=screen();
check(!str_contains($html,'wc-orders') && !str_contains($html,'PENDING') && str_contains($html,'Order placed'), 'suppress order details without permission');
$fail=true;
$html=screen();
check(str_contains($html,'Order lookup incomplete') && !str_contains($html,'DO NOT DISCLOSE'), 'do not mistake failed lookup for no order');
$fail=false;
$wpdb = new Fixture();
$wpdb->lead(1,4,$t);
$wpdb->lead(2,4,$t);
for ($i=3; $i<=21; $i++) $wpdb->lead($i,7,$t+$i);
$orders = [new WC_Order(99,4,$t+10)];
$calls=0;
$html=screen();
check(str_contains($html,'maker_page=2') && $calls<=20 && str_contains($html,'1 / 20'), 'bounded page of leads');
$_GET['maker_page']='2';
$html=screen();
check(str_contains($html,'No order found') && !str_contains($html,'Order placed') && str_contains($html,'Previous page'), 'same-second tie across page boundaries');
$_GET['maker_page']='1';
$orders = array_fill(0,21,new WC_Order(98,7,$t+200,'pc-draft'));
check(str_contains(screen(),'Order lookup incomplete'), 'bounded scans do not report false negatives');
// Queue membership comes from the first public staff response even after closing the chat.
$wpdb = new Fixture();
$edit = true;
$t = time() - 3 * 86400 - 125;
$wpdb->lead(71, 8, $t);
$wpdb->lead(72, 8, $t+10);
$wpdb->message(71, $t+8, 'manager', 'internal');
$wpdb->message(71, $t+9, 'customer', 'public', 8);
$wpdb->meta[] = "(71,'_chat_state','closed')";
$wpdb->message(72, $t+25, 'manager', 'public');
$wpdb->meta[] = "(1004,'_chat_channel','telegram')";
$orders = [new WC_Order(330,8,$t+1,'checkout-draft','store-api'),
    new WC_Order(331,8,$t+11,'completed','store-api')];
$_GET = ['maker_report'=>'1'];
$html = screen();
check(substr_count($html,'id=331"')===1 && !str_contains($html,'id=330"'), 'Store API submitted order only');
check(str_contains($html, '00:00:15') && str_contains($html, '72:02:'), 'live wait is separate from completed response time');
$_GET['maker_waiting'] = '1';
$html = screen();
check(str_contains($html,'chat_id=71') && !str_contains($html,'chat_id=72') && !str_contains($html,'id=331"'),
    'Telegram manager reply counts and caps older open request even outside queue');
check(!str_contains($html,'Median time to first reply') && substr_count($html, '72:02:')===2,
    'first reply queue shows wait and maximum without mixing medians');
$wpdb->message(71, $t+180, 'manager', 'public');
check(str_contains(screen(),'All requests have received a reply.'), 'empty queue');

$orders = [];
for ($i=1; $i<=21; $i++) $wpdb->lead(100+$i,8,$t+$i);
$html = screen();
check(str_contains($html,'This page 1 / 2') && str_contains($html,'maker_page=2&amp;maker_waiting=1')
    && strpos($html,'chat_id=101') < strpos($html,'chat_id=120') && !str_contains($html,'chat_id=121'),
    'oldest first and queue filter on next page');
$_GET['maker_page']='2';
$html = screen();
check(str_contains($html,'chat_id=121') && !str_contains($html,'chat_id=120') && !str_contains($html,'chat_id=72')
    && str_contains($html,'maker_page=1&amp;maker_waiting=1'), 'queue filter precedes pagination');
echo "PASS $checks maker report checks\n";
