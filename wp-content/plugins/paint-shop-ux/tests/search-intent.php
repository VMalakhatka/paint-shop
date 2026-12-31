<?php
/** Offline search contract. SQLite-backed SKU lookup and synthetic Woo/Relevanssi hooks. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH',__DIR__);
function check($ok,$msg){if (!$ok) throw new RuntimeException($msg);}
function __($s,$domain){
    return ['Similar products'=>'Схожі товари','No matching products.'=>'Товарів не знайдено.',
        'No exact matches. Similar products are shown below.'=>'Точних збігів немає. Нижче наведено схожі товари.'][$s] ?? $s;
}
function esc_html__($s,$domain){return esc_html(__($s,$domain));}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES);}
function esc_url($s){return esc_html($s);}
function add_action(...$args){}
function add_filter(...$args){}
function apply_filters($name,$value){return $value;}
function is_admin(){return false;}
function is_shop(){return true;}
function is_product_taxonomy(){return false;}
function is_paged(){return false;}
function psu_catalog_category(){return null;}
function wc_get_page_permalink($page){return 'https://shop.invalid/catalog/';}
function add_query_arg($args,$url){return $url.'?'.implode('&',array_map(fn($k)=>$k.'='.$args[$k],array_keys($args)));}
function psu_catalog_search_text(){return $_GET['catalog_search'] ?? $_GET['s'] ?? '';}
function get_current_blog_id(){return $GLOBALS['site_id']??1;}
function wp_unslash($value){return $value;}
function sanitize_text_field($value){return $value;}
function sanitize_title($value){return $value;}
function is_wp_error($term){return false;}
function get_term_by($field,$slug,$tax){return $slug==='a-neisp'?(object)['term_id'=>7,'term_taxonomy_id'=>17]:false;}
function get_term_children($term,$tax){return [8];}
function get_terms($args){
    check($args['fields']==='tt_ids' && $args['include']===[8],'Resolve archive descendants in bulk');
    return get_current_blog_id()===1?[18]:[];
}
function has_term($terms,$tax,$id){return $id===11 && in_array(8,$terms,true);}
function wc_get_product_visibility_term_ids(){return ['exclude-from-search'=>3];}
function get_option($key){return 'no';}
function wp_get_post_parent_id($id){return (int)$id===21?2:0;}
function psu_find_exact_identifier_product_ids($needle){return $needle==='0012345678905'?[1]:[];}
function wc_get_product_id_by_sku($needle){return 0;}
function _prime_post_caches(...$args){}
function get_post_thumbnail_id($id){return $id;}
function wp_list_pluck($rows,$key){return array_column($rows,$key);}
function get_permalink($id){return '/p/'.$id.'/';}
function get_post_field($key,$id){return $id===13?'locked':'';}
function wp_kses_post($html){return $html;}
function wp_get_attachment_image_url($id,$size){return '/img/'.strtolower(wc_get_product($id)->get_sku()).'-100x100.jpg';}
function wc_get_product($id){
    return new class($id) {
        function __construct(public int $id){}
        function get_status(){return $this->id===14?'draft':'publish';}
        function get_catalog_visibility(){return $this->id===12?'hidden':'visible';}
        function get_image_id(){return $this->id;}
        function get_sku(){return [1=>'KR-16296',2=>'KR-16210',3=>'KR-16234',4=>'P-050-014'][$this->id]??'not-visible';}
        function get_name(){return 'Фарба для скла та порцеляни KREUL, '.([1=>'блакитна',2=>'рожева',3=>'чорна'][$this->id]??'інша');}
        function get_price_html(){return !empty($GLOBALS['test_wholesale']) ? '<span>82,00 ₴</span>' : '<span>100,00 ₴</span>';}
        function is_in_stock(){return true;}
    };
}
class WP_Query {
    public $posts=[],$found_posts=0;
    function __construct(public array $args=[]){
        if (isset($args['post__in']) && $this->get('_psu_unit_filter')!=='wrong') {
            foreach ($args['post__in'] as $id) $this->posts[]=(object)['ID'=>$id];
        }
    }
    function parse_query($args){$this->args=$args;}
    function set($name,$value){$this->args[$name]=$value;}
    function get($name){return $this->args[$name]??'';}
    function is_main_query(){return $this===($GLOBALS['wp_query']??null);}
}
function relevanssi_do_query($query){
    $GLOBALS['indexed'][]=$query->args;
    // Include stale or restricted IDs deliberately. The renderer must recheck.
    $query->posts=match ($query->get('s')){
        'фарба склу'=>[11,12,13,14,1],
        'склу'=>[11,12,13,14,1,2,3],
        default=>[],
    };
}
$wpdb = new class {
    public $prefix='t_', $postmeta='t_postmeta', $queries=0;
    public $db;
    function __construct(){
        $this->db=new PDO('sqlite::memory:');
        $this->db->exec("CREATE TABLE t_wc_product_meta_lookup(product_id INTEGER PRIMARY KEY,sku TEXT);
            CREATE INDEX lookup ON t_wc_product_meta_lookup(sku);
            CREATE TABLE t_postmeta(post_id INTEGER,meta_key TEXT,meta_value TEXT);
            CREATE INDEX by_post ON t_postmeta(post_id);
            INSERT INTO t_wc_product_meta_lookup VALUES(4,'P-050-014'),(21,'KR-16210'),(22,'KR-11111');
            INSERT INTO t_postmeta VALUES(4,'_sku','P-050-014'),(21,'_sku','KR-16210'),(22,'_sku','KR-22222')");
    }
    function prepare($sql,$values){return preg_replace_callback('/%s/',function ()use(&$values){return $this->db->quote(array_shift($values));},$sql);}
    function get_col($sql){
        ++$this->queries;
        check(!preg_match('/LIKE|REPLACE|REGEXP/iu',$sql),'No unbounded identifier search');
        return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
};
require dirname(__DIR__).'/inc/catalog-search.php';
foreach (['краски по стеклу','фарби для скла','rhfcrb gj cntrke','afh,b lkz crkf','paint for glass'] as $raw) {
    check(PSU_Search_Intent::normalize($raw)==='фарба склу','Mixed language and layouts '.$raw);
    check(PSU_Search_Intent::code($raw)==='glass','Glass intent');
}
foreach (['полимерная глина'=>'полімерний моделін','полімерна глина'=>'полімерний моделін','polymer clay'=>'полімерний моделін',
    'Кисти'=>'пензель','акриловые краски по ткани'=>'акрилова фарба тканин','paint on ceramic'=>'фарба кераміці',
    'маркер по стеклу'=>'маркер скла','маркеры для фарфора'=>'маркер порцеляни','маркер по керамике'=>'маркер кераміки',
    'marker for fabric'=>'маркер тканини','контуры для ткани'=>'контур тканини','контур тканини'=>'контур тканини',
    'скла'=>'скла','порцеляни'=>'порцеляни','кераміки'=>'кераміки','тканин'=>'тканин','декупаж'=>'декупажу',
    'РЕВЕО'=>'РЕВЕО','лкугд'=>'kreul','КРЕУЛ'=>'kreul','акварель'=>'акварель','Cernit'=>'cernit'] as $raw=>$expected) {
    check(PSU_Search_Intent::normalize($raw)===$expected,'Synonym '.$raw);
}
foreach ([null,[],str_repeat('фарба',42),'shop@example.invalid','невідоме слово'] as $raw) {
    check(PSU_Search_Intent::code($raw)==='other','Never report arbitrary text');
}
check(PSU_Search_Intent::code('лак 125 мл')==='varnish','Volume does not turn a name into a SKU');
check(PSU_Search_Intent::code('KR79406')==='sku' && PSU_Search_Intent::code('0012345678905')==='sku','Identifier group only');
check(PSU_Search_Intent::code('краска по ткани')==='textile' && PSU_Search_Intent::code('контуры')==='contours','Specific intent');
check(in_array('P-520560-20R',PSU_Search_Intent::sku_candidates('P52056020R'),true),'Suffix');
check(in_array('CL-96371CR4',PSU_Search_Intent::sku_candidates('cl96371cr4'),true),'Letters and suffix');
foreach (['РСУ-9405546434','РСУ-GPA1832535','Ж-AS-0229','DR-DU816R','ФС-0832013J','ММД-3/R202','NSIF145-100000','БР-S01012-01',
    'KR-810050 R','A-P2039-WHITE 10','IHR-L 501360','ВИТ-10-N-BP','CRP-4 6252 0127','ПО-REGWDAMSP250','ОФ-1572','ШК-PB-GB-020-087'] as $sku) {
    $variants = PSU_Search_Intent::sku_candidates(mb_strtolower(str_replace('-', ' ', $sku)));
    check(in_array($sku,$variants,true) && count($variants)<=40, 'Supplier code '.$sku);
}
check(PSU_Search_Intent::normalize('пебэо') === 'pebeo' && !PSU_Search_Intent::sku_candidates('лак 125 мл')
    && !PSU_Search_Intent::sku_candidates('A4'), 'Brand, paper format and volume');
$help = new ReflectionMethod(PSU_Catalog_Search::class, 'help');
ob_start();$help->invoke(null,'А & Б + 01',['brand'=>'sample','unrelated'=>'private']);$retry=ob_get_clean();
check(str_contains($retry,'rel="nofollow"') && str_contains($retry,'catalog_search='.rawurlencode('А & Б + 01')) && !str_contains($retry,'sample') && !str_contains($retry,'private'), 'Opt-in clean search without filter or unrelated values');
ob_start();$help->invoke(null,'abc', ['min_price'=>'']);$retry=ob_get_clean();
check(!str_contains($retry,'href='),'No retry loop on unrestricted search');
function main_query($raw){
    $_GET=['s'=>$raw];
    $GLOBALS['wp_query']=$q=new WP_Query(['_psu_catalog_query'=>true,'s'=>$raw]);
    PSU_Catalog_Search::prepare_search($q);
    return $q;
}
$q=main_query('rhfcrb gj cntrke');
check($q->get('s')==='фарба склу' && $q->get('_psu_original_search')===$_GET['s'],'Native form retains original text');
check($q->get('tax_query')[0]['terms']===[17,18] && $q->get('tax_query')[0]['field']==='term_taxonomy_id'
    && $q->get('tax_query')[1]['terms']===[3],'Distinct relationship IDs for branch and visibility exclusions');
$indexed=[];$related=[];
$items=PSU_Catalog_Search::products(['catalog_search'=>'краски по стеклу'],$related);
check(array_column($items,'id')===[1] && !$related && count($indexed)===1 && $wpdb->queries===0,'Single indexed text hit with live exclusions');
foreach (['P050014'=>4,'p 050 014'=>4,'З050014'=>4,'KR16210'=>2,'лк16210'=>2] as $raw=>$id) {
    $q=main_query($raw);
    check($q->get('post__in')===[$id] && $q->get('s')==='','Main exact '.$raw);
    $matches=PSU_Catalog_Search::products(['catalog_search'=>$raw]);
    check(array_column($matches,'id')===[$id],'Suggestions exact '.$raw);
}
foreach ([false, true, false] as $test_wholesale) {
    $items = PSU_Catalog_Search::products(['catalog_search'=>'0012345678905']);
    check(array_column($items,'id') === [1] && $items[0]['price'] === ($test_wholesale ? '<span>82,00 ₴</span>' : '<span>100,00 ₴</span>'),
        'Same barcode recomputes price for each guest and wholesale request');
}
check(count($indexed)===1,'Resolved code skips broad index query');
check(main_query('KR11111')->get('post__in')==='','Ignore stale lookup');
$items=PSU_Catalog_Search::products(['catalog_search'=>'KR16210','unit'=>'wrong'],$related);
check(!$items && !$related,'Exact code outside selection does not bypass filters');
check(!PSU_Catalog_Search::products(['catalog_search'=>'фарби','brand'=>'missing'],$related) && !$related,'Invalid filter');
$indexed=[];$related=[];
$raw='Краски по стеклу несуществующийцвет';
$items=PSU_Catalog_Search::products(['catalog_search'=>$raw,'unit'=>'20 мл','in_stock'=>'1'],$related);
check(!$items && array_column($related,'id')===[1,2,3],'Separate related products, live visibility recheck');
check(count($indexed)===2 && $indexed[1]['s']==='склу' && $indexed[1]['_psu_unit_filter']==='20 мл' && $indexed[1]['meta_query'][0]['value']==='instock','One bounded second query in same scope');
$q=main_query($raw);
ob_start(); PSU_Catalog_Search::empty_results(); PSU_Catalog_Search::empty_results(); $html=ob_get_clean();
check(substr_count($html,'<section')===1 && substr_count($html,'<li>')===3 && !str_contains($html,'not-visible') && $q->found_posts===0,'No duplicate panels or false search hits');
$site_id=2;
check(main_query('P050014')->get('post__in')===[0] && !PSU_Catalog_Search::products(['catalog_search'=>'KR16210']),'Missing archive relationships fail closed');
echo ($argv[1]??'')==='--fixture' ? json_encode(compact('html','related'),JSON_THROW_ON_ERROR) : "Catalog intent, layout, compact SKU, recommendations and visibility passed\n";
