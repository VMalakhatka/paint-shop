<?php
/** wp eval-file in a disposable WooCommerce installation. All transport stays local. */
use PaintCore\PCOE\AssortmentReport as Report;
use PaintCore\PCOE\AssortmentWorkspace as UI;
use PaintCore\PCOE\AssortmentDelivery as Delivery;
use PaintCore\PCOE\CustomerSubscriptions;
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'pcoe_assortment' || !str_starts_with(ABSPATH,'/private/tmp/pcoe-assortment-')) throw new RuntimeException('Isolated database only');
global $wpdb;
function lps_java_post($path,$request,$options) {
    if ($path!=='/admin/folio/assortment/supplement' || $request['publishedWarehouses']!==[1,5]) throw new RuntimeException('Unexpected supplement scope');
    if ($GLOBALS['supplement_error'] ?? false) return new WP_Error('fixture','unavailable');
    if ($GLOBALS['jackson_dates'] ?? false) {
        foreach (['from', 'through'] as $key) {
            $request[$key] = array_map('intval', explode('-', $request[$key]));
        }
    }
    $request = array_replace($request, $GLOBALS['changed_scope'] ?? []);
    return ['response'=>['code'=>200],'body'=>wp_json_encode($request+['turnoverVersion'=>1,'rows'=>$GLOBALS['extra_rows'] ?? []])];
}
$count = 0;
$check = static function ($ok, $why) use (&$count) {if (!$ok) throw new RuntimeException($why); $count++;};
$reject = static function ($fn) use ($check) {try {$fn();} catch (RuntimeException $e) {$check(true,'Rejected');return;} throw new RuntimeException('Expected rejection');};
$mails = [];
add_filter('pre_wp_mail',static function ($sent,$args) use (&$mails) {foreach($args['attachments'] as $name=>$path) {
    $book=\PhpOffice\PhpSpreadsheet\IOFactory::load($path);
    $args['sheet']=$book->getActiveSheet()->toArray(null,true,false);
    $args['format']=$book->getActiveSheet()->getStyle('D5')->getNumberFormat()->getFormatCode();
    $book->disconnectWorksheets();
} $mails[]=$args;return true;},PHP_INT_MAX,2);
foreach (['opt','partner'] as $role) add_role($role,$role,['read'=>true]);
$suffix = substr(wp_generate_uuid4(),0,8);
$user = static function ($role,$org) use ($suffix) {
    $login = wp_generate_uuid4();
    $id=wp_insert_user(['user_login'=>$login,'user_pass'=>wp_generate_password(),'user_email'=>$login.'@example.invalid','role'=>$role]);
    if (is_wp_error($id)) throw new RuntimeException('Fixture creation failed');
    update_user_meta($id,'_folio_partner_short_name',$org.$suffix);
    return $id;
};
$manager=$user('shop_manager','M');$owner=$user('partner','A');$same=$user('partner','B');
$alias=$user('partner','A');$second=$user('partner','B');$opt=$user('opt','C');
$wpdb->query("CREATE TEMPORARY TABLE folio_product_snapshot_generation (id INT, warehouse_id INT, source_database VARCHAR(64), status VARCHAR(16), completed_at DATE, as_of_date DATE, horizon_months INT, analytics_schema_version INT)");
$wpdb->query("CREATE TEMPORARY TABLE folio_product_movement_fact (generation_id INT, source_database VARCHAR(64), accounted INT, document_date DATE, sku VARCHAR(64), counterparty_short_name VARCHAR(32), movement_class VARCHAR(32), document_type VARCHAR(4), quantity DECIMAL(20,4),sale_amount DECIMAL(20,4)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$today=current_datetime()->format('Y-m-d');$date=current_datetime()->modify('yesterday')->format('Y-m-d');
foreach ([[1,1,'REPLACED'],[2,1,'ACTIVE'],[3,5,'ACTIVE']] as [$id,$wh,$state]) $wpdb->insert('folio_product_snapshot_generation',['id'=>$id,'warehouse_id'=>$wh,'status'=>$state,'as_of_date'=>$today,'completed_at'=>$today,'source_database'=>'Paint_Ua','horizon_months'=>36,'analytics_schema_version'=>7]);
$fact=static function ($sku,$org,$units,$class='SALE',$gen=2,$accounted=1,$when=null,$doc=null) use ($wpdb,$suffix,$date) {
    $wpdb->insert('folio_product_movement_fact',['generation_id'=>$gen,'source_database'=>'Paint_Ua','accounted'=>$accounted,'document_date'=>$when ?? $date,'sku'=>$sku.'-'.$suffix,'counterparty_short_name'=>$org.$suffix,'movement_class'=>$class,'document_type'=>$doc ?? ($class==='CUSTOMER_RETURN'?'П':'Р'),'quantity'=>$units,'sale_amount'=>$units*($sku==='OTHER' ? 50 : 10)]);
};
foreach (['OWN','OTHER','RETURNED','NET-ZERO','HIDDEN'] as $sku) $fact($sku,'B',3);
$fact('OWN','A',1,'SALE',3);$fact('RETURNED','A',1);$fact('RETURNED','A',1,'CUSTOMER_RETURN',3);
$fact('NET-ZERO','B',3,'CUSTOMER_RETURN',3);$fact('OPT','C',3);$fact('SHOP','RETAIL',3);
$fact('PAST-PURCHASE-RETURN','B',2,'CUSTOMER_RETURN');
$fact('INVOICE','B',10,'SALE',3,1,null,'С');$fact('DRAFT','B',3,'SALE',2,0);
$fact('PAST','B',3,'SALE',2,1,'2001-01-01');$fact('ARCHIVED','B',3,'SALE',1);$fact('TRANSFER','B',3,'TRANSFER_OUT');
$arr = static fn($names)=>array_map(static fn($s)=>$s.'-'.$suffix,$names);
wp_set_current_user($manager);
$group=Report::build($owner,'group',90);$network=Report::build($owner,'network',90);
$check($group['skus']===$arr(['HIDDEN','OTHER','RETURNED']), 'Same role, net returns, own shared organisation, cross-warehouse purchase, period, invoices and generations');
$check($network['skus']===$arr(['HIDDEN','OPT','OTHER','RETURNED','SHOP']), 'Network includes retail and other wholesale roles');
$check(Report::build($opt,'group',90)['skus']===[], 'Other role has its own cohort');
$otherKey=mb_strtolower('OTHER-'.$suffix);
$check(abs($group['shares'][$otherKey]['quantity']-3/11)<1e-10 && abs($group['shares'][$otherKey]['amount']-150/230)<1e-10,'Full group denominators include own, hidden and return-only SKUs and historical invoice amounts');
$check(abs($network['shares'][$otherKey]['quantity']-3/17)<1e-10 && abs($network['shares'][$otherKey]['amount']-150/290)<1e-10,'Independent whole-network denominators including retail');
$reject(fn()=>Report::build($manager,'network',90));$reject(fn()=>Report::build($owner,'custom',90));
$GLOBALS['jackson_dates'] = true;
$check(Report::build($owner,'group',90) === $group, 'Jackson date arrays preserve the exact report period');
foreach (['from'=>[2000,1,1], 'through'=>[2026,1], 'publishedWarehouses'=>[1], 'turnoverVersion'=>0] as $key=>$value) {
    $GLOBALS['changed_scope'] = [$key=>$value];
    $reject(fn()=>Report::build($owner,'group',90));
}
unset($GLOBALS['changed_scope']);
$wpdb->query("INSERT INTO folio_product_snapshot_generation VALUES (4,7,'Paint_Ua','FAILED',NULL,NULL,36,7)");
$GLOBALS['extra_rows']=[
    ['sku'=>'OTHER-'.$suffix,'org'=>'A'.$suffix,'units'=>'1','salesAmount'=>'37'],
    ['sku'=>'MIXED-'.$suffix,'org'=>'B'.$suffix,'units'=>'1.5','salesAmount'=>'100'],
    ['sku'=>'HIDDEN-'.$suffix,'org'=>'B'.$suffix,'units'=>'-3','salesAmount'=>'-30'],
];
$check(Report::build($owner,'group',90)['skus']===$arr(['MIXED','RETURNED']),'Unpublished warehouses supply purchases and returns before own and cohort comparison');
$mixed=Report::build($owner,'group',90)['shares'][mb_strtolower('MIXED-'.$suffix)];
$check(abs($mixed['quantity']-1.5/10.5)<1e-10 && abs($mixed['amount']-100/337)<1e-10,'Supplement affects numerator and denominator for both metrics');
$GLOBALS['extra_rows'][]=['sku'=>'REFUND-'.$suffix,'org'=>'B'.$suffix,'units'=>'-100','salesAmount'=>'-1000'];
$missing=Report::build($owner,'group',90)['shares'][mb_strtolower('MIXED-'.$suffix)];
$check($missing===['quantity'=>null,'amount'=>null],'Undefined shares for nonpositive denominators');
$GLOBALS['extra_rows']=[['sku'=>'PARTIAL','org'=>'B'.$suffix,'units'=>'1']];
$reject(fn()=>Report::build($owner,'group',90));
$GLOBALS['supplement_error']=true;$reject(fn()=>Report::build($owner,'network',90));$GLOBALS['supplement_error']=false;
$GLOBALS['extra_rows']=[];$wpdb->query('DELETE FROM folio_product_snapshot_generation WHERE id=4');
$catalog=[];
foreach (['OTHER','HIDDEN','RETURNED','SHOP'] as $sku) {
    $p=new WC_Product_Simple();$p->set_name($sku);$p->set_sku($sku.'-'.$suffix);$p->set_status('publish');$p->set_regular_price('10');
    if ($sku==='HIDDEN') $p->set_catalog_visibility('hidden');$p->save();$catalog[$sku]=$p->get_id();
}
wp_set_current_user($manager);
$id=Delivery::prepare($owner,'group',90);$d=Delivery::read($owner,$id);
$check($id===Delivery::prepare($owner,'group',90),'Same report reused');
$reject(fn()=>Delivery::read($same,$id));
$_GET=['assortment_report'=>$id];
ob_start();UI::render($owner,true);$form=ob_get_clean();
$check(str_contains($form,'OTHER-'.$suffix) && !str_contains($form,'HIDDEN-'.$suffix) && str_contains($form,'value="email"'),'Manager sees visible rows and sending action');
$reject(fn()=>Delivery::draft($owner,$id,[$catalog['SHOP']=>'2'],wp_generate_uuid4()));
$reject(fn()=>Delivery::draft($owner,$id,[$catalog['HIDDEN']=>'2'],wp_generate_uuid4()));
$key=wp_generate_uuid4();$selection=[$catalog['OTHER']=>'2'];
$draft=Delivery::draft($owner,$id,$selection,$key);
$o=wc_get_order($draft);$check($o->has_status('pc-draft') && $o->get_customer_id()===$owner && $o->get_item_count()===2 && (float)$o->get_total()===20.0,'Customer-owned ordinary draft with correct items and totals');
$check(Delivery::draft($owner,$id,$selection,$key)===$draft,'Retry does not duplicate draft');
CustomerSubscriptions::set_manager_excluded($owner,true);$reject(fn()=>Delivery::email($owner,$id));
$check(!$mails,'Manager opt-out respected');CustomerSubscriptions::set_manager_excluded($owner,false);
Delivery::email($owner,$id);Delivery::email($owner,$id);
$check(count($mails)===1 && $mails[0]['to']===get_userdata($owner)->user_email && str_contains($mails[0]['message'],'assortment_report='.$id),'Report delivered once to owner with a private link');
CustomerSubscriptions::set_manager_excluded($owner,true);$reject(fn()=>Delivery::email($owner,$id,true));
CustomerSubscriptions::set_manager_excluded($owner,false);
Delivery::email($owner,$id,true);Delivery::email($owner,$id,true);
$excel=$mails[1];
$check(count($mails)===2 && count($excel['attachments'])===1 && str_ends_with(array_key_first($excel['attachments']),'.xlsx') && !is_file(reset($excel['attachments'])),'Excel has its own idempotent email, named attachment and cleanup');
$check(count($excel['sheet'])===6 && $excel['sheet'][4][0]==='OTHER-'.$suffix && abs($excel['sheet'][4][3]-3/11)<1e-10 && abs($excel['sheet'][4][4]-150/230)<1e-10 && $excel['format']==='0.0000%','Real XLSX opens with visible products, numeric fractions and percent style');
wp_set_current_user($owner);$reject(fn()=>Delivery::email($owner,$id));$reject(fn()=>Report::build($same,'network',90));ob_start();UI::render($owner,false);$self=ob_get_clean();
$check(str_contains($self,'OTHER-'.$suffix) && !str_contains($self,'value="email"'), 'Self-service report and draft');
$check(Delivery::draft($owner,$id,[$catalog['RETURNED']=>'1'],wp_generate_uuid4())!==$draft,'Customer can create own draft');
// Exercise the shared My Account landing redirect and Woo account content, as in a report email link.
require_once dirname(PCOE_DIR,2).'/mu-plugins/pc-account-tweaks.php';
$_GET=['pcoe_assortment'=>1,'assortment_report'=>$id];
$_SERVER['REQUEST_METHOD']='GET';
add_filter('woocommerce_is_account_page','__return_true');
add_filter('redirect_canonical','__return_false');
add_filter('wp_redirect',static function ($url) { throw new RuntimeException('Unexpected redirect from report to '.$url); });
foreach (['template_redirect','woocommerce_account_content'] as $hook) {
    // Limit this request to the account routing under test, without running CLI-unrelated theme handlers.
    foreach (($GLOBALS['wp_filter'][$hook]->callbacks ?? []) as $priority=>$callbacks) {
        foreach ($callbacks as $callback) {
            $fn = $callback['function'];
            if ($fn === 'woocommerce_account_content') continue;
            $file = $fn instanceof Closure ? (new ReflectionFunction($fn))->getFileName() : '';
            if (!in_array(basename((string)$file),['pc-account-tweaks.php','AssortmentWorkspace.php'],true)) remove_action($hook,$fn,$priority);
        }
    }
}
do_action('template_redirect');
ob_start();do_action('woocommerce_account_content');$landing=ob_get_clean();
$check(str_contains($landing,'OTHER-'.$suffix) && !has_action('woocommerce_account_content','woocommerce_account_content'),'Opened private report link on the account landing page');
$check(isset(wc_get_account_menu_items()['pcoe-assortment']) && str_contains(wc_get_account_endpoint_url('pcoe-assortment'),'pcoe_assortment=1'),'Customer menu opens the assortment route');
$legacy=$d;
unset($legacy['shares']);
update_post_meta($id,'_pcoe_assortment',wp_slash($legacy));
ob_start();UI::render($owner,false);$oldForm=ob_get_clean();
$check(str_contains($oldForm,'OTHER-'.$suffix) && str_contains($oldForm,'value="build"') && !str_contains($oldForm,'value="download_xlsx"'),'Previous saved report stays readable with rebuild available');
$reject(fn()=>\PaintCore\PCOE\AssortmentWorkbook::attachment($owner,$id));
update_user_meta($owner,'_folio_partner_short_name','SOMEONE-ELSE');$reject(fn()=>Delivery::read($owner,$id));
echo "PASS $count checks, real WooCommerce, intercepted mail.\n";
