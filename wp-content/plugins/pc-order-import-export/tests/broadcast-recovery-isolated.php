<?php
/** Run with wp eval-file on the disposable WooCommerce installation. */
use PaintCore\PCOE\{BroadcastPhotos,BroadcastRecovery,BroadcastSelection,BroadcastSources,BroadcastStore,Broadcasts};

if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'pcoe_assortment' || !str_starts_with(ABSPATH, '/private/tmp/pcoe-assortment-')) {
    throw new RuntimeException('Disposable test database required');
}
function recovery_check(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
$actor = get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
wp_set_current_user($actor);
$products = [];
$terms = [];
$campaign = 0;
$mail_calls = 0;
add_filter('pre_wp_mail', static function () use (&$mail_calls) { $mail_calls++; return true; }, PHP_INT_MAX);
register_shutdown_function(static function () use (&$products, &$terms, &$campaign) {
    if ($campaign) {
        wp_clear_scheduled_hook(Broadcasts::PREPARE_HOOK, [$campaign]);
        wp_clear_scheduled_hook(Broadcasts::HOOK, [$campaign]);
        wp_delete_post($campaign, true);
    }
    foreach ($products as $product) $product->delete(true);
    foreach (array_reverse($terms) as [$term,$taxonomy]) wp_delete_term($term,$taxonomy);
});
$tag = wp_generate_uuid4();
foreach (['product_brand','product_cat','product_cat'] as $i=>$taxonomy) {
    $term = wp_insert_term("Fixture $tag $i", $taxonomy, $i === 2 ? ['parent'=>$terms[1][0]] : []);
    recovery_check(!is_wp_error($term), 'Could not create fixture term');
    $terms[] = [(int)$term['term_id'],$taxonomy];
}
foreach (['one','two','three','four'] as $index=>$suffix) {
    $product = new WC_Product_Simple();
    $product->set_name("Test $suffix");
    $product->set_sku("$tag-$suffix");
    $product->set_status('publish');
    $product->set_regular_price('10');
    $product->save();
    $products[]=$product;
    if ($index < 3) wp_set_object_terms($product->get_id(),[$terms[0][0]],'product_brand');
    if ($index !== 2) wp_set_object_terms($product->get_id(),[$terms[2][0]],'product_cat');
}
$ids=array_map(static fn($p)=>$p->get_id(),$products);
$catalogue=BroadcastSources::products('price',['mail_brand'=>$terms[0][0],'mail_category'=>$terms[1][0]]);
recovery_check($catalogue['ids']===array_slice($ids,0,2),'File ignored brand, category or a descendant');
$campaign=wp_insert_post(['post_type'=>BroadcastStore::TYPE,'post_title'=>'Recovery fixture','post_status'=>'private']);
$groupA=hash('sha256','group-a');
$groupB=hash('sha256','group-b');
$base=['actor'=>$actor,'status'=>'error','format'=>'offer','kind'=>'price','error'=>'Interrupted',
    'groups'=>[$groupA=>['building'=>true,'ready'=>false,'user'=>$actor,'ids'=>array_slice($ids,0,2)],
               $groupB=>['ready'=>false,'user'=>$actor,'ids'=>array_slice($ids,1,2)]],
    'ids'=>$ids,'recipients'=>[['status'=>'pending','group'=>$groupA],['status'=>'pending','group'=>$groupB]],
    'photo_progress'=>['total'=>3,'done'=>array_fill_keys(array_slice($ids,0,3),'unavailable'),'attempts'=>array_fill_keys(array_slice($ids,0,3),2)]];
BroadcastStore::save($campaign,$base);
$initial=BroadcastStore::get($campaign);
try {
    BroadcastRecovery::prepare($campaign,$products[0]->get_sku());
    throw new LogicException('Empty second group was accepted');
} catch (RuntimeException $expected) {}
recovery_check(BroadcastStore::get($campaign)===$initial && !wp_next_scheduled(Broadcasts::PREPARE_HOOK,[$campaign]),'Failed validation modified campaign');
$sku=$products[1]->get_sku();
BroadcastRecovery::prepare($campaign, "$sku\r\n$sku\n$tag-four\nunknown\n");
$d=BroadcastStore::get($campaign);
foreach ($d['groups'] as $group) {
    recovery_check(BroadcastSelection::group_ids($group,$d)===[$ids[1]] && empty($group['building']),'Group broadened or retained interrupted build');
}
recovery_check($d['recovery_skus']===['matched'=>1,'missing'=>["$tag-four",'unknown']] && $d['ids']===$ids,'Incorrect result or lost cleanup list');
recovery_check($d['status']==='preparing' && $d['recipients']===$base['recipients'] && BroadcastPhotos::prepare($campaign,$d) && $d['photo_progress']['total']===1,'Could not reuse checked photo statuses');
recovery_check((bool)wp_next_scheduled(Broadcasts::PREPARE_HOOK,[$campaign]) && !wp_next_scheduled(Broadcasts::HOOK,[$campaign]) && $mail_calls===0,'Recovery started delivery');
$active = $base;
$active['status'] = 'preparing';
recovery_check(!BroadcastRecovery::available($active), 'Live Excel assembly could be changed');
unset($active['groups'][$groupA]['building']);
$active['photo_progress']['done']=[$ids[0]=>'unavailable',$ids[1]=>'ready'];
$active['photo_progress']['attempts']=[$ids[0]=>2,$ids[1]=>1,$ids[2]=>1];
$active['subject']='Fixture'; $active['message']=''; $active['source']=[]; $active['missing']=[]; $active['skipped']=0;
foreach ($active['groups'] as &$g) { $g['label']='Fixture'; $g['count']=1; } unset($g);
foreach ($active['recipients'] as &$r) { $r['name']='Fixture'; $r['email']='fixture@example.invalid'; } unset($r);
$expected_recipients=$active['recipients'];
BroadcastStore::save($campaign,$active);
$_GET['mailing']=$campaign;
ob_start();include dirname(__DIR__).'/inc/broadcast-view.php';$html=ob_get_clean();
recovery_check(str_contains($html,'value="recover_offer"') && str_contains($html,sprintf(__('Selected products: %d','pc-order-import-export'),2)), 'Selection size or early recovery form missing');
BroadcastRecovery::prepare($campaign,$sku);
$active=BroadcastStore::get($campaign);
recovery_check($active['photo_progress']===['total'=>1,'done'=>[$ids[1]=>'ready'],'attempts'=>[$ids[1]=>1]],'Early narrowing restarted or retained unrelated photos');
recovery_check($active['status']==='preparing' && $active['recipients']===$expected_recipients && $mail_calls===0,'Early narrowing changed delivery');
$base['groups'][$groupA]['ready']=true;
recovery_check(!BroadcastRecovery::available($base),'Replaced an existing ready file');
$base['groups'][$groupA]['ready']=false;
$base['recipients'][0]['status']='accepted';
recovery_check(!BroadcastRecovery::available($base),'Permitted recovery after a send');
echo "PASS: catalogue brand and category, descendant matching, per-group intersection, unknown SKUs, reused photos, retained audience, separate delivery.\n";
