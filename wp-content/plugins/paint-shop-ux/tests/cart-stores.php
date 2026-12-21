<?php
/** Standalone cart-store projection checks. No request, database or cart writes. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function check($ok, $case) { if (!$ok) throw new RuntimeException($case); }
function add_action($name,$callback,$priority=10,$args=1) { $GLOBALS['hooks'][$name] = $callback; }
function apply_filters($name,$value,$line) { return empty($line['hidden']); }
function WC() { return $GLOBALS['wc']; }
function get_term($id,$taxonomy) {
    check($taxonomy === 'location', 'Physical terms only');
    $GLOBALS['reads']++;
    return isset([1=>1, 2=>1, 3=>1][$id]) ? new WP_Term($id) : false;
}
class WP_Term { public function __construct(public int $term_id) {} }
function pc_retail_store_label(WP_Term $term) { return $term->term_id === 2 ? 'Одеса' : 'Київ'; }
class WC_Product { public function needs_shipping() { return true; } }
class WC_Cart {
    public $lines = [], $displayed = 660, $coupons = [], $tax = false;
    public function get_cart() { return $this->lines; }
    public function get_displayed_subtotal() { return $this->displayed; }
    public function get_applied_coupons() { return $this->coupons; }
    public function display_prices_including_tax() { return $this->tax; }
}
function wc_get_price_decimals() { return 2; }
function wp_json_encode($v) { return json_encode($v); }
function wc_price($n) { return '<span class="amount">' . number_format($n,2,',',' ') . '&nbsp;₴</span>'; }
function esc_attr($v) { return htmlspecialchars($v); }
function esc_html($v) { return htmlspecialchars($v); }
function wp_kses_post($v) { return $v; }
function __($s,$domain) {
    check($domain === 'paint-shop-ux','Domain');
    return $GLOBALS['translations'][$s] ?? throw new RuntimeException('Missing Ukrainian translation: '.$s);
}
function _n($single, $plural, $n) { return $GLOBALS['counts'][$n === 1 ? 0 : ($n < 5 ? 1 : 2)]; }
function render_summary() { ob_start(); PSU_Cart_Stores::summary(); return ob_get_clean(); }
function row($plan,$price) {
    return ['data'=>new WC_Product(),'quantity'=>array_sum($plan),'pc_alloc_plan'=>$plan,
        'line_subtotal'=>$price, 'line_total'=>$price,'line_subtotal_tax'=>0];
}
require dirname(__DIR__).'/inc/cart-stores.php';
$catalog = file_get_contents(dirname(__DIR__).'/languages/paint-shop-ux-uk.po');
preg_match_all('/msgid "([^"\n]+)"\nmsgstr "([^"\n]+)"/u', $catalog, $strings);
$translations = array_combine($strings[1],$strings[2]);
preg_match_all('/msgstr\[\d\] "([^"\n]+)"/u', substr($catalog,strpos($catalog,'msgid "%d product line"')), $counts);
$counts=$counts[1];
$cart=new WC_Cart();
$wc=(object)['cart'=>$cart];
$base=['blue'=>row([1=>2],240),'red'=>row([2=>1],160),'lime'=>row([1=>1],120),'gold'=>row([2=>1],140)];
$cart->lines=$base;
$before=serialize($cart); $reads=0;
$view=PSU_Cart_Stores::groups($cart);
check($reads===2 && $before===serialize($cart), 'No cart changes and one term resolution per store');
check($view['stores']===['Київ','Одеса'] && array_column($view['groups'],'amount')===[360,300], 'Localized labels and exact goods values');
check($view['groups'][0]['keys']===['blue','lime'] && $view['groups'][1]['keys']===['red','gold'], 'Preserve keys and relative order');
$html=['initial'=>render_summary()];
check(str_contains($html['initial'],'Нова пошта') && substr_count($html['initial'],'2 позиції')===2, 'No-JS summary with localized counts');
check(str_contains($html['initial'],'доступна післяплата') && str_contains($html['initial'],'кожну посилку окремо'),
    'Do not promise a specific payment method before checkout');
foreach ($base as $key=>$line) {
    ob_start(); PSU_Cart_Stores::marker($line,$key);
    $html['markers'][$key]=ob_get_clean();
}
$cart->lines['blue']=row([1=>3],360); $cart->displayed=780;
$html['updated']=render_summary();
check(str_contains($html['updated'],'480,00'), 'AJAX totals refresh');
$cart->lines=$base; $cart->displayed=660;
$cart->coupons=['gift'];
check(!str_contains(render_summary(),'class="amount"'), 'Coupon suppresses derived amounts');
$cart->coupons=[]; $cart->tax=true; $cart->lines['blue']['line_subtotal_tax']=12.12; $cart->displayed=672.12;
check(str_contains(render_summary(),'372,12'), 'Includes displayed tax');
$cart->displayed=671;
check(!str_contains(render_summary(),'class="amount"'), 'Suppress inconsistent totals');
$cart->tax=false; $cart->lines=$base; $cart->displayed=660;
$cart->lines['blue']['line_total']=220;
check(!str_contains(render_summary(),'class="amount"'), 'No discount apportionment');
$cart->lines['blue']=row([1=>1,2=>1],240);
$html['split']=render_summary();
check(str_contains($html['split'],'З кількох магазинів') && !str_contains($html['split'],'class="amount"'), 'Split line remains editable once, no invented amount');
foreach ([['pc_alloc_plan'=>[1=>1]], ['pc_alloc_plan'=>[404=>2]], ['pc_alloc_plan'=>['1invalid'=>2]],
    ['pc_alloc_plan'=>[]], ['pc_retail_location_review'=>true], ['pc_retail_location_id'=>2]] as $bad) {
    $cart->lines['blue']=$bad+$base['blue'];
    $html['partial']=render_summary();
    check(str_contains($html['partial'],'Перевірте розподіл') && !str_contains($html['partial'],'Нова пошта')
        && !str_contains($html['partial'],'class="amount"'), 'Do not promise shipping from incomplete allocations');
}
$cart->lines=['x'=>row([1=>2],50),'y'=>row([3=>1],30)];
check(render_summary()==='', 'Two Kyiv sources represent one store');
$cart->lines=$base; $cart->lines['blue']['hidden']=true;
check(render_summary()==='', 'Do not leak hidden items');
$cart->lines=array_fill_keys(array_map(static fn($n)=>'key'.$n, range(1,200)),row([1=>1],10));
$cart->lines['key99']=row([2=>1],10); $cart->displayed=2000; $reads=0;
check(count(PSU_Cart_Stores::groups($cart)['groups'][0]['keys'])===199 && $reads===2, '200 lines, two term reads');
echo in_array('--html',$argv,true) ? json_encode($html,JSON_UNESCAPED_UNICODE) : "Store cart projection checks passed\n";
