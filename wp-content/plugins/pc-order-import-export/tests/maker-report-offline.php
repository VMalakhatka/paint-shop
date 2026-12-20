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
function wp_timezone() { return new DateTimeZone('Europe/Kyiv'); }
function wp_date($format, $time) { return (new DateTimeImmutable('@' . $time))->setTimezone(wp_timezone())->format($format); }
function apply_filters($name, $value, $from, $to) {
    check($name === 'pcoe_maker_funnel_counts' && $value === [], 'local funnel counters only');
    $GLOBALS['windows'][] = [$from, $to];
    return array_shift($GLOBALS['funnel']) ?? [];
}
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
    function get_transaction_id() { return $this->meta['_transaction_id'] ?? ''; }
    function get_currency() { return 'UAH'; }
    function get_status() { return $this->status; }
    function get_order_number() { return $this->id . '<bad>'; }
    function get_edit_order_url() {
        check(current_user_can('edit_shop_order', $this->id), 'object permission required');
        return '/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id;
    }
}
function wc_get_order($id) { return $GLOBALS['parts'][$id] ?? false; }
function wc_get_orders($args) {
    check($args['type']==='shop_order' && $args['parent']===0 && $args['order']==='ASC' &&
        !array_intersect(['wc-checkout-draft','wc-cancelled','wc-failed','wc-refunded'], $args['status']), 'valid Woo statuses');
    if (isset($args['customer'])) {
        ++$GLOBALS['batchCalls'];
        check(count($args['customer']) && !in_array(0, $args['customer']) && $args['limit']===50
            && $args['orderby']==='ID' && $args['page']>0, 'bounded account cohort query');
    } else {
        ++$GLOBALS['calls'];
        check($args['limit']===21 && $args['orderby']==='date', 'bounded Woo lookup');
    }
    if ($GLOBALS['fail']) throw new RuntimeException('DO NOT DISCLOSE');
    [$start, $end] = array_map('intval', explode('...', $args['date_created']));
    // Leave status, relation and ownership checks to the report even for a misbehaving store adapter.
    $orders = array_filter($GLOBALS['orders'], fn($o) => $o->timestamp >= $start && $o->timestamp <= $end);
    if (isset($args['customer'])) {
        usort($orders, static fn($a, $b) => $a->id <=> $b->id);
        return array_slice($orders, ($args['page'] - 1) * $args['limit'], $args['limit']);
    }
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
require __DIR__ . '/../inc/MakerOrders.php';
require __DIR__ . '/../inc/MakerPeriods.php';
require __DIR__ . '/../inc/MakerReport.php';
function screen(bool $handled=true): string {
    ob_start();
    $result = MakerReport::messages(false);
    $html = ob_get_clean();
    check($result === $handled, 'manager workspace fallthrough');
    return $html;
}

$checks = $calls = $batchCalls = 0;
$windows = $funnel = [];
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
$parts = [
    204=>new WC_Order(204,5,$t+601,'processing','pc-folio-split',['_folio_split_from_order_id'=>203],203),
    205=>new WC_Order(205,5,$t+601,'on-hold','pc-folio-split',['_folio_parent_order_id'=>203],203),
];
$orders = [
    new WC_Order(100,4,$t-1), new WC_Order(101,4,$t+1,'checkout-draft'), new WC_Order(102,4,$t+2,'pc-draft'),
    new WC_Order(103,4,$t+3,'completed','pcoe-manager'), new WC_Order(104,4,$t+4,'processing','checkout',['_folio_parent_order_id'=>55]),
    new WC_Order(105,4,$t+5,'processing','checkout',['_folio_split_from_order_id'=>55]),
    new WC_Order(106,4,$t+6,'processing','checkout',[],55), new WC_Order(107,6,$t+7),
    new WC_Order(108,4,$t+8,'cancelled'), new WC_Order(109,4,$t+9,'failed'), new WC_Order(110,4,$t+10,'refunded'),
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
// Outcomes are independent of pagination, consent coverage and the number of requests per account.
function row_values(string $html, string $name): array {
    $pattern = '~<th scope="row">' . preg_quote($name, '~') . '</th>\s*<td>([^<]*)</td>\s*<td>([^<]*)</td>~';
    if (!preg_match($pattern, $html, $m)) throw new RuntimeException('Missing summary row ' . $name);
    return [$m[1], $m[2]];
}
$today = new DateTimeImmutable('today', wp_timezone());
$from30 = $today->modify('-29 days')->getTimestamp();
$from7 = $today->modify('-6 days')->getTimestamp();
$end = $today->modify('+1 day')->getTimestamp();
$wpdb = new Fixture();
$wpdb->lead(1,7,$from30);
$wpdb->lead(2,8,$from7-1);
$wpdb->lead(3,7,$from7);
$wpdb->lead(4,7,$from7+50);
$wpdb->lead(5,9,$from7+60);
$wpdb->lead(6,10,$from7+70);
$wpdb->lead(7,11,$from7+80);
$wpdb->lead(8,12,$from7+90);
$wpdb->lead(9,13,$from30-1);
$wpdb->lead(10,14,$end+1);
$wpdb->lead(11,15,$from7,'trash');
$wpdb->lead(12,16,$from7,'private','0');
$wpdb->meta[] = "(4,'_pcoe_maker_lead','1')";
$wpdb->message(1,$from30+180,'manager','public');
$wpdb->message(2,$from7+119,'manager','public');
$wpdb->message(3,$from7+60,'manager','public');
$wpdb->message(4,$from7+55,'manager','internal');
$wpdb->message(4,$from7+80,'manager','public');
$wpdb->message(5,$from7+80,'customer','public',9);
$wpdb->message(6,$from7+90,'manager','public',10);
$wpdb->message(7,$from7+100,'manager','internal');
$wpdb->message(8,$end+55,'manager','public');
$_GET = ['maker_report'=>'1'];
$orders = [new WC_Order(44,7,$from7,'processing')];
$html = screen();
check(str_contains($html, 'WayForPay verification is unavailable') &&
    row_values($html, 'Paid via WayForPay') === ['—','—'], 'unavailable payment verifier is not zero');
check(row_values($html, 'Homepage banner views') === ['—','—'], 'missing event service is not zero');

// Test double for the shared verifier, whose full signature and amount checks are tested in analytics.
if (!function_exists('pc_folio_order_has_verified_wayforpay_payment')) {
    function pc_folio_order_has_verified_wayforpay_payment($order) {
        return $order->get_transaction_id() && $order->get_meta('_pc_wfp_verified') === true;
    }
}
function signed_meta($transaction) { return ['_pc_wfp_verified'=>true, '_transaction_id'=>'private-tx-' . $transaction]; }
$parts = [
    204=>new WC_Order(204,12,$from7+120,'processing','pc-folio-split',['_folio_split_from_order_id'=>203],203),
    205=>new WC_Order(205,12,$from7+121,'on-hold','pc-folio-split',['_folio_parent_order_id'=>203],203),
];
$root = new WC_Order(203,12,$from7+110,'pc-draft','checkout',['_folio_child_order_ids'=>[204,205]] + signed_meta(11));
$orders = [
    new WC_Order(1,7,$from30-1,'completed','checkout',signed_meta(1)),
    new WC_Order(2,7,$from30,'completed','checkout',signed_meta(2)),
    new WC_Order(3,7,$from7+10,'completed','checkout',signed_meta(3)),
    new WC_Order(4,8,$from7+10,'completed','checkout',signed_meta(4)),
    new WC_Order(5,9,$from7+59,'processing','checkout',signed_meta(5)),
    new WC_Order(6,9,$from7+60,'completed','store-api',signed_meta(6)),
    new WC_Order(7,9,$from7+60,'completed','checkout',signed_meta(7)),
    new WC_Order(8,10,$from7+80,'processing','checkout',['_transaction_id'=>'manual']),
    new WC_Order(9,10,$from7+95,'pending','checkout'),
    new WC_Order(10,11,$from7+100,'completed','checkout',['_pcoe_execution_source_id'=>8] + signed_meta(9)),
    new WC_Order(11,11,$from7+100,'completed','admin',signed_meta(10)),
    new WC_Order(12,11,$from7+100,'refunded','checkout',signed_meta(12)),
    new WC_Order(13,11,$from7+100,'cancelled','checkout',signed_meta(13)),
    new WC_Order(14,11,$from7+100,'failed','checkout',signed_meta(14)),
    new WC_Order(15,13,$from7+100,'completed','checkout',signed_meta(15)),
    $root, $root, $parts[204], $parts[205],
];
$windows = [];
$funnel = [
    ['since'=>'2026-03-01', 'banner_view'=>9, 'menu_click'=>2, 'registered'=>0, 'category_view'=>5, 'product_click'=>1, 'guest_received'=>2],
    ['since'=>'2026-03-01', 'banner_view'=>19, 'menu_click'=>3, 'registered'=>4, 'category_view'=>17, 'product_click'=>3, 'guest_received'=>6],
];
$batchCalls = 0;
$html = screen();
check($windows === [[$from7, $end], [$from30, $end]], 'site-local boundaries including current day');
check($batchCalls === 1 && !str_contains($html,'private-tx-'), 'one combined Woo query without transaction markup');
check(str_contains($html, 'Event and registration counts start on 2026-03-01.'), 'start date of actual event coverage');
check(row_values($html,'Homepage banner views') === ['9','19'] && row_values($html,'Top menu clicks') === ['2','3']
    && row_values($html,'Registrations through the maker offer') === ['0','4'], 'event and registration counts');
check(row_values($html,'Maker link views in categories') === ['5','17']
    && row_values($html,'Maker link clicks on product pages') === ['1','3']
    && row_values($html,'Guest messages received, separate from accounts and orders') === ['2','6'], 'placements and guest messages');
check(row_values($html,'Maker requests') === ['6','8'] && row_values($html,'Customer accounts') === ['5','6'], 'marked conversations versus account scope');
check(row_values($html,'Requests with a public reply') === ['2','4'] && row_values($html,'Without a first reply') === ['4','4'], 'only public staff replies before now');
check(row_values($html,'Median time to first reply (hh:mm:ss)') === ['00:00:45','00:01:30'], 'median for all answered leads in window');
check(row_values($html,'Placed an order') === ['4','5'] && row_values($html,'Paid via WayForPay') === ['3','4'], 'first valid order versus verified payment');
check(row_values($html,'Share of applicants who ordered') === ['80,0%','83,3%']
    && row_values($html,'Share of applicants who paid via WayForPay') === ['60,0%','66,7%'], 'rates use distinct applicants');
check(row_values($html,'Placed at least two orders') === ['2','3'] &&
    row_values($html,'Paid for at least two orders via WayForPay') === ['1','2'], 'distinct purchases after first in-period request');

$orders[] = new WC_Order(17,12,$from7+125,'completed','checkout',signed_meta(11));
check(row_values(screen(),'Paid for at least two orders via WayForPay') === ['1','2'], 'a repeated transaction cannot count as two payments');
array_pop($orders);
$parts[204]->status = 'cancelled';
check(row_values(screen(),'Paid via WayForPay') === ['2','3'], 'invalid split excluded');
$parts[204]->owner = 13;
$html = screen();
check(row_values($html,'Placed an order') === ['—','—'] && row_values($html,'Maker requests') === ['6','8'] &&
    str_contains($html,'Dashes replace incomplete results.'), 'invalid split linkage preserves request counts and warns');

$orders = [];
for ($i=0; $i<50; ++$i) $orders[] = new WC_Order($i+10,9,$from7+65,'pc-draft');
$orders[] = new WC_Order(90,9,$from7+65,'completed','checkout',signed_meta(99));
for ($i=0; $i<23; ++$i) $wpdb->lead(200+$i,7,$from7+900+$i);
$_GET['maker_page'] = '2';
$batchCalls = 0;
$html = screen();
check($batchCalls===2 && row_values($html, 'Maker requests') === ['29','31'] &&
    row_values($html, 'Paid via WayForPay') === ['1','1'], 'full period metrics across request and order pages');
$orders = array_fill(0,501,new WC_Order(88,9,$from7+65,'completed','checkout',signed_meta(100)));
$html = screen();
check(row_values($html, 'Paid via WayForPay') === ['—','—'] && str_contains($html, 'Dashes replace incomplete results.'), 'no truncated cohort results');
$fail = true;
$html = screen();
check(row_values($html, 'Maker requests') === ['29','31'] && row_values($html, 'Placed an order') === ['—','—']
    && !str_contains($html, 'DO NOT DISCLOSE'), 'Woo exception keeps other metrics');
echo "PASS $checks maker report checks\n";
