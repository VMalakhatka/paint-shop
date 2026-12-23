<?php
/** php -d memory_limit=64M tests/broadcast-stock-offline.php. No database or email. */
use PaintCore\PCOE\{BroadcastStock, PriceList};
define('ABSPATH', __DIR__);
define('ARRAY_N', 'ARRAY_N');
foreach (['PriceList','BroadcastPricing','BroadcastStock'] as $name) require dirname(__DIR__).'/inc/'.$name.'.php';
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); }
function wp_raise_memory_limit($scope) {}
function wc_set_time_limit($seconds) {}
function lavka_get_locations_mapping_for_java() {
    return [['codes'=>['1'],'id'=>31],['codes'=>['5'],'id'=>35]];
}

class WC_Product {
    public function __construct(private int $id) {}
    public function get_id() { return $this->id; }
    public function get_status() { return 'publish'; }
    public function get_type() { return $this->id <= 2 ? 'variation' : 'simple'; }
    public function is_type($name) { return $this->get_type() === $name; }
    public function get_manage_stock() { return 'parent'; }
    public function get_parent_id() { return $this->id <= 2 ? 9000+$this->id : 0; }
    public function get_catalog_visibility() { return 'visible'; }
    public function get_sku() { return 'SKU-'.$this->id; }
}
function wc_get_product($id) { return new WC_Product($id); }

// The production hold guard reads _sku. A cold read loads all metadata of that product.
$cache = [];
$peak = $flushes = 0;
function _prime_post_caches($ids, $terms, $meta) {
    foreach ($ids as $id) $GLOBALS['cache'][$id] = true;
}
function pc_stock_sale_blocked($id) {
    global $cache, $peak;
    $cache[$id] = true;
    $peak = max($peak, count($cache));
    return $id === 9001 || $id === 7777;
}
function wp_cache_supports($feature) { return $feature === 'flush_runtime'; }
function wp_cache_flush_runtime() { $GLOBALS['cache'] = []; ++$GLOBALS['flushes']; }

$wpdb = new class {
    public $postmeta='postmeta', $last_error='', $reads=0;
    public function prepare($sql, $keys) {
        check($keys === ['_stock_at_31','_stock_at_35'], 'Unexpected locations');
        check(str_contains($sql, '9001,9002') && str_contains($sql, 'ORDER BY meta_id'), 'Missing parents or unstable metadata ordering');
        return $sql;
    }
    public function get_results($sql, $mode) {
        ++$this->reads;
        $rows = [[9001,'_stock_at_31',10],[9001,'_stock_at_35',9],[9002,'_stock_at_31',7],[2,'_stock_at_35',-1]];
        for ($i=3; $i<=8656; ++$i) {
            $rows[]=[$i,'_stock_at_31',2];
            if ($i!==3) $rows[]=[$i,'_stock_at_35',5];
        }
        $rows[]=[4,'_stock_at_31',999];
        return $rows;
    }
};
$ids=range(1,8656);
$snapshot=BroadcastStock::capture($ids);
check($wpdb->reads===1 && array_keys($snapshot['values'])===$ids, 'One common stock read, original ID order');
check($flushes===35 && $peak<=252 && !$cache, 'SKU hold lookup escaped the primed product batches');
foreach ($snapshot['values'] as $id=>$stock) {
    $expected=match ($id) {1,7777=>0.0, 3=>null, default=>7.0};
    check($stock===$expected,'Incorrect held, inherited, missing or available stock for '.$id);
}
check(PriceList::stock_total([31,35],1,9001,static fn()=>8)===0.0, 'Account export must also respect parent holds');
echo "PASS 8656 products, $flushes batches, peak $peak cached products, one stock read.\n";
