<?php
/** Run with php -d memory_limit=32M. No WordPress, network or customer data. */
namespace PaintCore\PCOE;
define('ABSPATH', __DIR__);
require dirname(__DIR__).'/inc/BroadcastPricing.php';
function wp_json_encode($value) { return json_encode($value); }
function get_locale() { return 'uk'; }
function get_woocommerce_currency() { return 'UAH'; }
function wp_cache_supports($feature) { return $feature === 'flush_runtime'; }
function wp_cache_flush_runtime() { ++$GLOBALS['flushes']; }
function wc_get_price_to_display($product, $args) { return $args['price']; }
final class PriceList {
    public static function headers() { return ['Артикул', 'Ваша ціна']; }
}
final class FixtureProduct {
    public function __construct(private int $id) {}
    public function get_id() { return $this->id; }
    public function get_parent_id() { return $this->id === 2 ? 1 : 0; }
    public function get_regular_price($context) { return $this->id === 1 ? '' : '12.30'; }
    public function get_short_description() { return "Тест\n/".$this->id; }
    public function get_description() { return str_repeat('product ',1500).$this->id; }
    public function get_image_id() { return 100+$this->id; }
    public function get_meta($key) { return ''; }
    public function get_attribute($key) { return 'шт.'; }
}
function wc_get_product($id) { return $id === 0 ? false : new FixtureProduct($id); }

$method = new \ReflectionMethod(BroadcastPricing::class, 'signature');
$rows = [['heading'=>'Група'], ['product_id'=>0], ['product_id'=>2, 'values'=>['XX-2',null,12.3]]];
$expectedDetails = [null, null];
foreach ([2,1] as $id) {
    $product=wc_get_product($id);
    $expectedDetails[]=[$id,$product->get_short_description(),$product->get_description(),100+$id,'','шт.',$id===2?12.3:null];
}
$GLOBALS['flushes']=0;
foreach (['offer','price'] as $format) {
    $legacy = hash('sha256',wp_json_encode(['grouped-offer-v5-batched-photos',$rows,$format==='offer'?$expectedDetails:[],PriceList::headers(),get_locale(),get_woocommerce_currency(),$format]));
    if ($method->invoke(null,$rows,$format)!==$legacy) throw new \RuntimeException("Different signature for $format");
}
$rows = [];
for ($i=1;$i<=8437;$i++) $rows[]=['product_id'=>$i];
$signature = $method->invoke(null,$rows,'offer');
if (strlen($signature)!==64 || $GLOBALS['flushes']!==33) throw new \RuntimeException('Incomplete catalogue traversal');
echo 'PASS: v5 signatures and 8437 products compared, peak '.round(memory_get_peak_usage(true)/1048576)." MiB.\n";
