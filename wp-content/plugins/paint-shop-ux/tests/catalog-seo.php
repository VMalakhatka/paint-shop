<?php
/** Offline snapshots of the filters, without loading a store or changing Woo data. */
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter($hook, $callback, $priority) { $GLOBALS['hooks'][$hook] = $callback; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_feed() { return false; }
function is_search() { return false; }
function is_preview() { return false; }
function is_404() { return false; }
function is_singular($type) { return $type === $GLOBALS['type']; }
function is_tax($tax) { return in_array($GLOBALS['type'], $tax, true); }
function get_queried_object_id() { return 7; }
function get_queried_object() { return (object) ['taxonomy'=>$GLOBALS['type'], 'parent'=>8]; }
function get_post_meta($id, $key, $single) { return $GLOBALS['custom']; }
function get_term_meta($id, $key, $single) { return $GLOBALS['custom']; }
function get_term($id, $tax) { return (object) ['name'=>'Картон']; }
function __($s, $domain) { return 'Лавка Художника'; }
function check($ok, $msg) { if (!$ok) throw new RuntimeException($msg); }

require dirname(__DIR__) . '/inc/catalog-seo.php';
$title = $hooks['rank_math/frontend/title'];
$ld = $hooks['rank_math/json_ld'];
$woo = $hooks['woocommerce_structured_data_product'];
$type = 'product';
$custom = '';
check($title('Фарба| 10 мл - |') === 'Фарба 10 мл — Лавка Художника', 'Default product title');
check($title('Фарба — бренд') === 'Фарба — бренд', 'Future template');
$custom = 'My title';
check($title('Фарба - |') === 'Фарба - |', 'Custom SEO title');
$custom = '';
foreach (['96385074','036000291452','4000798499525','10012345000017'] as $gtin) {
    check(PSU_Catalog_SEO::valid_gtin($gtin), 'Valid GTIN '.$gtin);
}
foreach (['','13410','002078','140261','00000000','4000798499524','2019012000036','26092201',
    '40007984995-5', '4000798499525 ', null, [], true, 1.5] as $gtin) {
    check(!PSU_Catalog_SEO::valid_gtin($gtin), 'Invalid or restricted GTIN');
}
$item = ['@id'=>'#product', '@type'=>'Product', 'name'=>'XL | 37 мл - |', 'sku'=>'002078',
    'gtin'=>'002078','gtin13'=>'4000798499525','gtin14'=>'4000798499525',
    'image'=>[['@type'=>'ImageObject','url'=>'https://example.org/a.jpg']],
    'offers'=>['@type'=>'Offer','price'=>'109.00','priceCurrency'=>'UAH','availability'=>'OutOfStock',
        'gtin8'=>'80004607','gtin12'=>'036000291452']];
$schema = ['product'=>$item,'page'=>['@type'=>'ItemPage','name'=>$item['name'],'mainEntity'=>['@id'=>'#product']],
    'org'=>['@type'=>'Organization','name'=>'Company']];
$out = $ld($schema);
$p = $out['product'];
$escaped = 'Фарби олійні &gt; Імпортні &gt; Pebeo 37мл &gt; Класичні кольори';
$path = 'Фарби олійні > Імпортні > Pebeo 37мл > Класичні кольори';
$check = $woo(['category'=>$escaped] + $item);
check($check['category'] === $path && $ld(['product'=>$check])['product'] === $check, 'Product category is plain text in both filters');
$gpc = ['@type'=>'CategoryCode','inCodeSet'=>'https://example.org/codes','codeValue'=>'2271'];
check($woo(['category'=>[$gpc,'  А&amp;gt;Б &#62; В   Г ', 'A > > B']] + $item)['category'] === [$gpc,'А > Б > В Г'], 'Keep category codes and valid custom paths');
foreach (['A &gt; ', 'A <script> B',str_repeat('Я',751)] as $bad) {
    $clean = $woo(['category'=>$bad] + $item);
    check(!isset($clean['category']) && $clean['offers']===$p['offers'],'Invalid category omits only that property');
}
check(!isset($p['gtin']) && !isset($p['gtin14']) && !isset($p['offers']['gtin8']), 'Filter wrong codes');
check($p['offers']['gtin12']==='036000291452' && $p['gtin13']==='4000798499525', 'Preserve leading zeroes');
check($p['sku']==='002078' && $p['name']==='XL 37 мл' && $p['offers']['availability']==='OutOfStock', 'Stock and SKU');
check($out['page']['name']==='XL 37 мл — Лавка Художника' && $schema['product']===$item && $woo($item)===$p, 'Both renderers');
check($ld($out)===$out, 'Idempotence');
foreach ([['offers'=>[]],['offers'=>['price'=>'']],['offers'=>['price'=>'0.00']],['image'=>[]],
    ['image'=>'https://example.org/woocommerce-placeholder.png']] as $change) {
    $bad = $ld(['product'=>$change+$item]+$schema);
    check(!isset($bad['product']) && !isset($bad['page']['mainEntity']) && isset($bad['page'],$bad['org'])
        && $woo($change+$item)===[], 'Omit incomplete node only');
}
foreach ([['lowPrice'=>'17.20'],[['price'=>'55']],['priceSpecification'=>[['price'=>'9.99']]]] as $offer) {
    check((bool)$woo(['offers'=>$offer]+$item), 'Multiple Woo price shapes');
}
$type = 'product_cat';
check($title('A4 - |') === 'A4 — Картон — Лавка Художника', 'Parent context');
check($title('A4 — 2 - |') === 'A4 — 2 — Картон — Лавка Художника', 'Keep pagination');
$custom = 'custom';
check($title('A4 - |') === 'A4 - |', 'Honor term override');
$custom = '';
$type = 'product_brand';
check(!isset($ld($schema)['product']) && $title('Kreul - |') === 'Kreul — Лавка Художника', 'No stray product on brand');
$type = 'other';
check($ld($schema)===$schema && $title('Site - |')==='Site - |', 'Unrelated routes');
echo "Catalog titles, GTIN and Product markup: OK\n";
