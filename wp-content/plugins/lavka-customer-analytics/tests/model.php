<?php
/** Offline regression tests: no WP database, email, payment or HTTP. */
define('ABSPATH', __DIR__);
$options = []; $caps = []; $cookie = []; $products = []; $orders = [];
$ajax = true; $admin = true;
class Session { public $data=[]; function get($key,$default=null) { return $this->data[$key] ?? $default; } function set($key,$value) { $this->data[$key]=$value; } }
class Cart { public $removed_cart_contents=[]; public $row; function get_cart_item($key) { return $this->row; } function get_cart() { return [$this->row]; } }
$wc = (object) ['session'=>new Session, 'cart'=>new Cart];
function WC() { global $wc; return $wc; }
function wp_doing_ajax() { global $ajax; return $ajax; }
function is_admin() { global $admin; return $admin; }
function is_order_received_page() { return false; }
function is_checkout_pay_page() { return false; }
function sanitize_key($key) { return $key; }
function wc_get_product($id) { return new WC_Product; }
function wp_generate_uuid4() { static $n=0; return 'fixture-' . ++$n; }
function add_action(...$args) {
    if ($args[0] === 'pc_wholesale_help_after_sections') $GLOBALS['guide_callback'] = $args[1];
    if ($args[0] === 'wp_footer') $GLOBALS['footer_marker'] = $args;
    if ($args[0] === 'wp_body_open') $GLOBALS['body_loader'] = $args;
}
function add_filter(...$args) {}
function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
function current_user_can($cap) { global $caps; return !empty($caps[$cap]); }
class WP_User { public function __construct(public int $ID, public array $roles) {} }
function wp_get_current_user() { return new WP_User(get_current_user_id(), $GLOBALS['fixture_roles'] ?? ['customer']); }
function wp_parse_url(...$args) { return parse_url(...$args); }
function wc_get_price_excluding_tax($p) { return $p->price; }
function get_woocommerce_currency() { return 'UAH'; }
function wc_get_order($id) { global $orders; return $orders[$id] ?? false; }
function get_query_var($key) { return $key === 'order-received' ? 10 : ($GLOBALS['test_query_vars'][$key] ?? 0); }
function absint($id) { return abs((int) $id); }
function wc_clean($s) { return $s; }
function wp_unslash($s) { return stripslashes($s); }
class GroupFixture { const META = '_pcoe_customer_group'; }
class_alias(GroupFixture::class, 'PaintCore\\PCOE\\CustomerGroups');
function get_user_meta($user, $key, $single) {
    if ($key!==GroupFixture::META || !$single) throw new RuntimeException('Unexpected profile lookup');
    return $GLOBALS['fixture_group'] ?? '';
}
function get_current_user_id() { return $GLOBALS['fixture_user'] ?? 0; }
class WC_Product {
    public $price = 25;
    function get_sku() { return 'TEST-SKU'; } function get_id() { return 1; } function get_name() { return 'Public product'; }
}
class WC_Order {
    public $meta = []; public $id; public $status = 'processing'; public $customer = 0; public $currency = 'UAH';
    public string $method = 'bacs', $transaction = '', $via = 'checkout';
    public bool $paid = false;
    function get_created_via() { return $this->via; }
    function get_payment_method() { return $this->method; }
    function get_transaction_id() { return $this->transaction; }
    function get_date_paid() { return $this->paid ? new DateTimeImmutable() : null; }
    function __construct($id) { $this->id = $id; }
    function get_id() { return $this->id; } function get_meta($key) { return $this->meta[$key] ?? ''; }
    function meta_exists($key) { return array_key_exists($key, $this->meta); }
    function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    function delete_meta_data($key) { unset($this->meta[$key]); }
    function save_meta_data() {} function get_customer_id() { return $this->customer; }
    function get_order_key() { return 'private-key'; } function get_status() { return $this->status; }
    function get_currency() { return $this->currency; } function get_shipping_total() { return 10; } function get_total_tax() { return 0; }
    function get_items() { return [new Line]; }
}
class Line {
    function get_variation_id() { return 0; } function get_product_id() { return 1; }
    function get_product() { return new WC_Product; } function get_quantity() { return 2; } function get_total() { return 40; }
}
require dirname(__DIR__,3) . '/mu-plugins/pc-folio-order-link.php';
require dirname(__DIR__) . '/lavka-customer-analytics.php';
$n = 0;
function check($result, $message) { global $n; if (!$result) { throw new Exception($message); } $n++; }
check(!Lavka_Customer_Analytics::enabled(), 'Default disabled');
$options['lca_settings'] = ['enabled' => 'no', 'measurement_id' => 'G-TEST1234'];
check(!Lavka_Customer_Analytics::enabled(), 'Truthy text cannot enable');
$options['lca_settings'] = ['enabled' => true, 'measurement_id' => 'bad'];
check(!Lavka_Customer_Analytics::enabled(), 'Reject invalid measurement');
$options['lca_settings']['measurement_id'] = 'G-TEST1234';
check(Lavka_Customer_Analytics::enabled(), 'Explicit setting enables');
check(Lavka_Customer_Analytics::settings()['notice_page_id'] === 0, 'No portable hardcoded notice ID');
$options['lca_settings']['notice_page_id'] = 77;
check(Lavka_Customer_Analytics::settings()['notice_page_id'] === 77, 'Explicit analytics notice assignment');
check(Lavka_Customer_Analytics::token('person@example.com') === '', 'No emails');
check(Lavka_Customer_Analytics::token('380671234567') === '', 'No phone tokens');
check(Lavka_Customer_Analytics::token('google') === 'google', 'Allow campaign source');
check(Lavka_Customer_Analytics::public_path('/product/paint/?key=secret&s=email@example.com') === '/product/paint/', 'Strip queries');
check(Lavka_Customer_Analytics::public_path('/checkout/order-received/10/?key=secret') === '/', 'Strip private route');
$event = Lavka_Customer_Analytics::ecommerce([Lavka_Customer_Analytics::item(new WC_Product, 3)]);
check($event['value'] === 75.0 && $event['currency'] === 'UAH', 'Quantity/value');
$root = $orders[10] = new WC_Order(10); $child = $orders[11] = new WC_Order(11);
$root->meta = ['_lca_segment' => 'wholesale', '_lca_consent' => 'granted', '_lca_payment_confirmed_at' => 'date', '_folio_child_order_ids' => [11]];
$child->meta['_folio_split_from_order_id'] = 10;
Lavka_Customer_Analytics::inherit($child);
check($child->get_meta('_lca_segment') === 'wholesale', 'Segment inheritance');
check(!$child->get_meta('_lca_payment_confirmed_at'), 'Do not copy payment evidence');
$_COOKIE['lca_consent'] = 'granted';
$_GET['key'] = 'wrong';
check(Lavka_Customer_Analytics::receipt_events() === [], 'Reject wrong receipt key');
$_GET['key'] = 'private-key';
$events = Lavka_Customer_Analytics::receipt_events();
check(count($events) === 1 && $events[0]['params']['value'] === 40.0, 'No parent+child double count');
check($events[0]['params']['payment_state'] === 'unconfirmed', 'Processing is not payment');
$child->meta['_lca_payment_confirmed_at'] = 'legacy';
check(count(Lavka_Customer_Analytics::receipt_events()) === 1, 'Generic payment hooks do not prove a charge');
$root->method = 'wayforpay';
$root->transaction = 'private-transaction';
$root->paid = true;
$root->status = 'pc-draft';
$root->meta['_pc_wfp_verified'] = ['reference'=>'private-transaction', 'amount_cents'=>5000, 'currency'=>'UAH'];
$paidEvents = Lavka_Customer_Analytics::receipt_events();
check(array_column($paidEvents,'name') === ['purchase','payment_confirmed'], 'Paid parent covers a split once');
check($paidEvents[1]['params']['value'] == 50 && $paidEvents[0]['params']['value'] == 40, 'Separate card amount and product revenue');
check(!str_contains(json_encode($paidEvents), 'private-'), 'No gateway reference or key');
$root->transaction = 'wrong';
check(count(Lavka_Customer_Analytics::receipt_events()) === 1, 'Reject mismatched gateway reference');
$root->transaction = 'private-transaction';
$root->meta['_folio_child_order_ids'] = [11,11];
check(!Lavka_Customer_Analytics::receipt_events(), 'Duplicate split rejected');
$root->meta['_folio_child_order_ids'] = [11,999];
check(!Lavka_Customer_Analytics::receipt_events(), 'Partial split rejected');
$root->meta['_folio_child_order_ids'] = [11];
$child->status = 'failed';
check(Lavka_Customer_Analytics::receipt_events() === [], 'Do not purchase failed split');
$child->status = 'processing'; $child->customer = 123;
check(Lavka_Customer_Analytics::receipt_events() === [], 'Reject unrelated child customer');
$child->customer = 0; $child->currency = 'USD';
check(Lavka_Customer_Analytics::receipt_events() === [], 'Reject mixed currencies');
$large = Lavka_Customer_Analytics::ecommerce(array_fill(0, 201, ['price' => 1, 'quantity' => 1]));
check($large['items_truncated'] && count($large['items']) === 200 && $large['value'] === 201.0, 'Flag GA4 large-basket limit');
unset($_COOKIE['lca_consent']);
check(!Lavka_Customer_Analytics::receipt_events(), 'Revoked receipt consent');
$_REQUEST['action'] = 'pcoe_import_cart';
check(!Lavka_Customer_Analytics::collection_request(), 'No mutation queue before consent');
$_COOKIE['lca_consent'] = 'granted';
check(Lavka_Customer_Analytics::collection_request(), 'Actual PCOE import action supported');
$wc->cart->row = ['data'=>new WC_Product,'quantity'=>2];
Lavka_Customer_Analytics::add_to_cart('key',1,2,0);
check(count($wc->session->data['lca_event_queue']) === 1, 'Successful Woo hook produces one queued event');
check($wc->session->data['lca_event_queue'][0]['params']['items'][0]['quantity'] === 2.0, 'Actual successful quantity');
Lavka_Customer_Analytics::quantity('key',2,2,$wc->cart);
check(count($wc->session->data['lca_event_queue']) === 1, 'No event for unchanged quantity');
Lavka_Customer_Analytics::quantity('key',1,2,$wc->cart);
check($wc->session->data['lca_event_queue'][1]['name'] === 'remove_from_cart', 'Quantity decrement');
$wc->cart->removed_cart_contents['key']=$wc->cart->row;
Lavka_Customer_Analytics::removed('key',$wc->cart);
check($wc->session->data['lca_event_queue'][2]['name'] === 'remove_from_cart', 'Successful remove');
$_REQUEST['action']='pcoe_manager';
check(!Lavka_Customer_Analytics::collection_request(), 'Exclude manager route');
$_REQUEST['action']='pc_cart_update_item'; $caps['manage_woocommerce']=true;
check(!Lavka_Customer_Analytics::collection_request(), 'Exclude staff mutation');
$caps=[]; $_REQUEST['wc-ajax']='checkout';
check(!Lavka_Customer_Analytics::collection_request(), 'Checkout emptying is not customer removal');
unset($_REQUEST['wc-ajax']);
Lavka_Customer_Analytics::emptied();
check(count($wc->session->data['lca_event_queue'])===4, 'Customer import/draft cart replacement emits old cart removal');
$_POST['lca_attribution'] = json_encode(['device'=>'mobile','source'=>'catalog']);
$sample = new WC_Order(19);
Lavka_Customer_Analytics::snapshot($sample);
check(!$sample->meta_exists('_lca_kind'), 'Legacy consent only');
$_COOKIE['lca_consent']='granted_v2';
Lavka_Customer_Analytics::snapshot($sample);
check($sample->get_meta('_lca_kind')==='guest', 'Guest');
check($sample->get_meta('_lca_consent')==='granted' && $sample->get_meta('_lca_device')==='mobile', 'Checkout carries consent and device');
unset($_POST['lca_attribution']);
$fixture_user=1; $fixture_roles=['schule']; $fixture_group='schools-studios';
Lavka_Customer_Analytics::snapshot($sample);
check($sample->get_meta('_lca_kind')==='schule' && $sample->get_meta('_lca_segment')==='wholesale','School and wholesale');
check($sample->get_meta('_lca_group')==='schools-studios','Manager group snapshot');
$sample = new WC_Order(20); $fixture_group='private@example.invalid';
$fixture_roles=['partner','opt'];
Lavka_Customer_Analytics::snapshot($sample);
check($sample->get_meta('_lca_kind')==='other', 'Mixed price roles not guessed');
check(!$sample->meta_exists('_lca_group'),'Do not save arbitrary manager text');
$_COOKIE['lca_consent']='denied'; $no = new WC_Order(21);
Lavka_Customer_Analytics::snapshot($no);
check(!$no->meta, 'No order attribution without consent');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
check(!Lavka_Customer_Analytics::maker_consent(), 'No maker event after refusal');
$_COOKIE['lca_consent']='granted';
check(!Lavka_Customer_Analytics::maker_consent(), 'Basic analytics excludes maker interaction events');
$_COOKIE['lca_consent']='granted_v2';
check(Lavka_Customer_Analytics::maker_consent(), 'Updated analytics permits anonymous maker counts');
$caps['manage_woocommerce'] = true;
check(!Lavka_Customer_Analytics::maker_consent(), 'Staff suppressed at collection');
unset($caps['manage_woocommerce']);
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch;prerender';
check(!Lavka_Customer_Analytics::maker_consent(), 'Skip speculative page loads');
unset($_SERVER['HTTP_SEC_PURPOSE']);
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';
check(!Lavka_Customer_Analytics::maker_consent(), 'Skip crawler');
// Inline configuration is produced once per page. Heavy cart contents must
// stay off unrelated pages and appear only once at checkout.
function is_account_page() { return false; }
function is_front_page() { return !empty($GLOBALS['front_fixture']); }
function is_shop() { return !$GLOBALS['checkout_fixture']; }
function is_product_taxonomy() { return false; }
function is_product() { return false; }
function is_cart() { return false; }
function is_search() { return isset($_GET['catalog_search']); }
function is_checkout() { return $GLOBALS['checkout_fixture']; }
function get_search_query($escaped) { return ''; }
function admin_url($p) { return $p; }
function has_action($action) { return $action === 'wp_ajax_nopriv_pcoe_maker_event' && $GLOBALS['maker_enabled']; }
function psu_makers_landing_url() { return $GLOBALS['landing_url'] ?? '/dlia-maistriv/'; }
function wp_create_nonce($n) { return 'test'; }
function home_url($p) { return $p; }
function get_post_status($id) { return 'publish'; }
function get_permalink($id) { return '/notice/'; }
function __($s, $domain) { return $s; }
function plugins_url($p,$f='') { return $p; }
function wp_enqueue_script($handle, ...$args) { $GLOBALS['scripts'][$handle] = $args; }
function wp_script_is($handle, $status) {
    return $status === 'enqueued' ? isset($GLOBALS['scripts'][$handle]) : in_array($handle, $GLOBALS['printed'], true);
}
function wp_scripts() {
    return new class {
        function do_items($handle) { $GLOBALS['printed'][] = $handle; }
    };
}
function wp_enqueue_style(...$a) {}
function wp_json_encode($v,$flags) { return json_encode($v,$flags); }
function wp_add_inline_script($id,$s,$pos) { $GLOBALS['inline']=$s; }
function is_page() { return true; }
function in_the_loop() { return true; }
function is_main_query() { return true; }
function get_the_ID() { return $GLOBALS['notice_id']; }
function esc_html__($s,$domain) { return $s; }
function esc_html_e($s,$domain) { echo $s; }
ob_start(); Lavka_Customer_Analytics::help(); $help = ob_get_clean();
check(str_contains($help, 'A verified WayForPay payment is recorded separately.'), 'Payment help');
check(str_contains($help, 'Customize opens the optional support log setting'), 'Optional diagnostics help');
check(str_contains($help, 'id="analytics-preferences"') && str_contains($help, 'appear below the cart'), 'Inline consent help');
check(str_contains($help, 'purchase options and product code') && str_contains($help, 'categories and search results') &&
    str_contains($help, 'below the contact options'), 'Preferences placement explained in storefront help');
check(str_contains($help, 'Customer roles and manager groups stay in the store.'), 'Customer help matches expanded notice');
$admin=false; $notice_id=76;
check(Lavka_Customer_Analytics::notice('Original')==='Original','Other pages unchanged');
$notice_id=77;
check(str_contains(Lavka_Customer_Analytics::notice('Original'),'Store diagnostics'),'Notice extended');
$checkout_fixture=false;
$maker_enabled=true;
$_GET=['catalog_search'=>'private@example.invalid','product_cat'=>'test'];
Lavka_Customer_Analytics::assets();
check(!str_contains($inline,'makerNonce'), 'No maker collector on bot render');
check(isset($scripts['jquery']) && $scripts['lca-storefront'][1] === [], 'Keep jQuery in its own script group');
check($scripts['lca-storefront'][3] === ['in_footer'=>true, 'strategy'=>'defer'], 'Defer with standard footer fallback');
check($body_loader[2] < 5 && str_starts_with($inline,'window.lavkaAnalyticsConfig='), 'Before storefront header');
$printed = [];
$body_loader[1]();
$body_loader[1]();
check($printed === ['lca-storefront'], 'Print only the supervisor once, even if the body hook runs twice');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
$maker_enabled=false;
Lavka_Customer_Analytics::assets();
check(!str_contains($inline,'makerNonce'), 'No maker requests when PCOE collector is unavailable');
$maker_enabled=true;
$_SERVER['HTTP_SEC_PURPOSE']='prefetch';
Lavka_Customer_Analytics::assets();
check(str_contains($inline, '"makerNonce":"test"') && str_contains($inline, 'dlia-maistriv'), 'Config usable when a prefetched page is opened');
unset($_SERVER['HTTP_SEC_PURPOSE']);
foreach ([$inline, $help, Lavka_Customer_Analytics::notice('Original')] as $content)
    check(str_contains($content, 'count views of the makers banner') && str_contains($content, 'cooperation offers in categories and on product pages'), 'Maker measurement disclosure');
check(str_contains($inline, '"customize":"Customize"') && str_contains($inline, '"close":"Close without changes"'), 'Compact controls translated in config');
check(!str_contains($inline,'TEST-SKU') && !str_contains($inline,'private@example.invalid') && str_contains($inline,'"filtered":true'),'No cart payload or search term on shop');
$_GET=[];
$landing_url='';
Lavka_Customer_Analytics::assets();
check(str_contains($inline, '"makerNonce":"test"') && str_contains($inline, '"makerUrl":""'), 'Other offers independent of the makers page');
unset($landing_url);
$inline=''; $scripts=[]; $body_loader=null;
$_POST=['pcoe_guest_submit'=>'1', 'pcoe_guest_contact'=>'private@example.invalid'];
Lavka_Customer_Analytics::assets();
check($inline==='' && !$scripts && !$body_loader, 'No analytics or visitors tag on guest contact submission responses');
$_POST=[]; $checkout_fixture=true;
Lavka_Customer_Analytics::assets();
check(substr_count($inline,'TEST-SKU')===1 && str_contains($inline,'begin_checkout'), 'Cart encoded only once at checkout');
check(str_contains($inline,'"issueCodes":') && str_contains($inline,'"phone_missing"'), 'Checkout cause allowlist');
check(str_contains(Lavka_Customer_Analytics::notice('Original'),'checkout problem categories for up to 30 minutes') &&
    str_contains($help,'checkout problem categories for up to 30 minutes'), 'Notice and guide cover retry scope');
// Render the role-gated account endpoint with the plugin's actual section hook.
function apply_filters($key, $value) { return $value; }
function sanitize_html_class($s) { return $s; }
function get_page_by_path($path) { return null; }
function wc_get_account_endpoint_url($slug) { return '/account/' . $slug . '/'; }
function wc_get_page_permalink($page) { return '/' . $page . '/'; }
function add_query_arg($key,$value,$url) { return $url . '?' . $key . '=' . $value; }
function content_url($path) { return $path; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_attr($s) { return esc_html($s); }
function esc_attr_e($s, $domain) { echo esc_attr($s); }
function esc_url($s) { return $s; }
function do_action($hook) { if ($hook === 'pc_wholesale_help_after_sections') ($GLOBALS['guide_callback'])(); }
require dirname(__DIR__, 3) . '/mu-plugins/pc-wholesale-help.php';
$fixture_roles = ['opt'];
Lavka_Customer_Analytics::assets();
check(str_contains($inline,'#analytics-preferences'), 'Wholesale preferences link to guide');
ob_start(); pc_wholesale_help_render_endpoint(); $guide = ob_get_clean();
check(substr_count($guide, 'id="analytics-preferences"') === 1 && str_contains($guide,'analytics-consent-mobile.png') && str_contains($guide,'Customize opens'), 'One analytics section for wholesale');
$fixture_roles = ['customer'];
Lavka_Customer_Analytics::assets();
ob_start(); pc_wholesale_help_render_endpoint(); $guide = ob_get_clean();
check($guide === '' && !str_contains($inline, '#analytics-preferences'), 'Retail does not see gated guide');
echo "PASS: $n model assertions\n";
