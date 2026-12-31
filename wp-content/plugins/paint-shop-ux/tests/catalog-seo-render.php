<?php
/** Real WP actions, KSES and JSON encoding, no wp-load, database or HTTP. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', rtrim(getenv('WP_ROOT') ?: dirname(__DIR__, 4), '/') . '/');
define('WPINC', 'wp-includes');
foreach (['plugin','functions','formatting','kses'] as $lib) require ABSPATH.WPINC.'/'.$lib.'.php';
function is_admin(){return false;}
function wp_doing_ajax(){return false;}
function is_search(){return false;}
function is_feed(){return false;}
function is_preview(){return false;}
function is_404(){return false;}
function is_tax($type){return false;}
function is_singular($type){return $GLOBALS['onProduct'] && $type==='product';}
function check($ok,$msg){if (!$ok) throw new RuntimeException($msg);}
require dirname(__DIR__).'/inc/catalog-seo.php';
add_action('rank_math/head', static function(){echo $GLOBALS['markup'];},90,0);
function render_head(string $markup): string {
    $GLOBALS['markup']=$markup;
    $base=ob_get_level();
    ob_start();
    do_action('rank_math/head');
    check(ob_get_level()===$base+1, 'Preserve surrounding output buffers');
    return ob_get_clean();
}
$onProduct=true;
$item=['@type'=>'Product','name'=>'KREUL','sku'=>'P-937028','category'=>'Фарби олійні &gt; Імпортні > Pebeo 37мл',
    'description'=>'Порівняння > 100 &amp; інше','image'=>'https://example.org/a.jpg',
    'offers'=>['@type'=>'Offer','price'=>'221.00','priceCurrency'=>'UAH']];
$graph=apply_filters('rank_math/json_ld', ['item'=>$item,'org'=>['@type'=>'Organization','category'=>'A > B']]);
$doc=['@context'=>'https://schema.org','@graph'=>array_values($graph)];
$escaped=wp_kses_post_deep($doc);
check(str_contains($escaped['@graph'][0]['category'],' &gt; '),'Reproduce escaping after data filters');
$expected=$escaped;
$expected['@graph'][0]['category']='Фарби олійні > Імпортні > Pebeo 37мл';
foreach (['schema','schema-pro'] as $class) {
    $tag='<script type="application/ld+json" class="rank-math-'.$class.'">';
    foreach ([JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT] as $flags) {
        $raw=$tag.wp_json_encode($escaped,$flags).'</script>';
        $before='<meta name="example" content="A &gt; B">';
        $after='<script type="application/ld+json">{"category":"A &gt; B"}</script>';
        $out=render_head($before.$raw.$after);
        check(str_starts_with($out,$before.$tag) && str_ends_with($out,'</script>'.$after),'Only Rank Math JSON');
        $json=substr($out,strlen($before.$tag),-strlen('</script>'.$after));
        check(json_decode($json,true,512,JSON_THROW_ON_ERROR)===$expected,'Only the Product path changes');
        check(str_contains($json,'\u003E') && !str_contains($json,'<'),'Safe JSON delimiter');
        check(render_head($out)===$out,'Idempotent');
        $onProduct=false;
        check(render_head($raw)===$raw,'Leave other pages untouched');
        $onProduct=true;
    }
}
foreach (['', 'unrelated', $tag.'broken &gt; data</script>', $tag.'{"@graph":null}</script>'] as $invalid) {
    check(render_head($invalid)===$invalid,'Leave unrelated or incomplete output intact');
}
echo "Product JSON-LD after WordPress KSES: OK\n";
