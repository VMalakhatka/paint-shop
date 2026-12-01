<?php
/** Run with wp eval-file on a disposable WooCommerce installation. */
use PaintCore\PCOE\BroadcastStore;
use PaintCore\PCOE\BroadcastSelection;
use PaintCore\PCOE\Broadcasts;
use PaintCore\PCOE\BroadcastUi;

if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'pcoe_assortment' || !str_starts_with(ABSPATH, '/private/tmp/pcoe-assortment-')) {
    throw new RuntimeException('Disposable test database required');
}
function mailing_check($ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
global $wpdb;
$actor = get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
wp_set_current_user($actor);
$sent = 0;
add_filter('pre_wp_mail', static function () use (&$sent) { $sent++; return true; }, PHP_INT_MAX);
$id = wp_insert_post(['post_type'=>BroadcastStore::TYPE,'post_title'=>'Preparation fixture','post_status'=>'private'],true);
mailing_check(!is_wp_error($id), 'Could not create fixture');
register_shutdown_function(static function () use ($id) {
    wp_clear_scheduled_hook(Broadcasts::PREPARE_HOOK, [$id]);
    wp_clear_scheduled_hook(Broadcasts::HOOK, [$id]);
    wp_delete_post($id,true);
});

$ids = range(50000,58436);
$group = ['ready'=>false,'user'=>$actor,'label'=>'Fixture','count'=>1,'ids'=>$ids];
$groups = [];
for ($i=0; $i<83; $i++) $groups[hash('sha256',(string)$i)] = $group;
foreach ([[13,12],[13,12],[12,13],[]] as $i=>$subset) $groups[hash('sha256','subset'.$i)] = ['ids'=>$subset] + $group;
$recipients = [['status'=>'pending']];
$d = ['actor'=>$actor,'status'=>'preparing','ids'=>$ids,'groups'=>$groups,'recipients'=>$recipients,'error'=>''];
$raw = serialize($d);
mailing_check($wpdb->insert($wpdb->postmeta,['post_id'=>$id,'meta_key'=>'_pcoe_mailing','meta_value'=>$raw])===1,'Could not create legacy fixture');
$size = static fn()=>(int)$wpdb->get_var($wpdb->prepare("SELECT OCTET_LENGTH(meta_value) FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_pcoe_mailing'",$id));
$oldSize = strlen($raw);
unset($raw,$d);
$d = BroadcastStore::get($id);
mailing_check($size()===$oldSize, 'Opening status changed saved metadata');
mailing_check(count($d['selections'])===3 && strlen(serialize($d)) < $oldSize/20, 'Repeated selections were not compacted');
BroadcastStore::save($id,$d);
$d = BroadcastStore::get($id);
mailing_check($size() < $oldSize/20, 'Database still stores duplicate selections');
foreach ($groups as $key=>$original) {
    mailing_check(BroadcastSelection::group_ids($d['groups'][$key],$d)===$original['ids'], 'Selection or order changed');
}
$bad = $d['groups'][hash('sha256','subset0')];
try {
    BroadcastSelection::group_ids($bad,[]);
    throw new LogicException('Missing selection broadened to full catalogue');
} catch (RuntimeException $expected) {}

Broadcasts::queue_preparation($id);
Broadcasts::queue_preparation($id);
$events = 0;
foreach (_get_cron_array() as $hooks) foreach ($hooks[Broadcasts::PREPARE_HOOK]??[] as $event) {
    if ($event['args']===[$id]) $events++;
}
mailing_check($events===1 && !wp_next_scheduled(Broadcasts::HOOK,[$id]),'Repeat click created duplicate or delivery-capable jobs');
$d['status']='running';
BroadcastStore::save($id,$d);
do_action(Broadcasts::PREPARE_HOOK,$id);
$after=BroadcastStore::get($id);
mailing_check($sent===0 && $after['status']==='running' && $after['recipients']===$recipients && !wp_next_scheduled(Broadcasts::HOOK,[$id]), 'Late preparation click advanced delivery');

$d['status']='preparing';
foreach ($d['groups'] as &$item) $item['ready']=true;
unset($item);
BroadcastStore::save($id,$d);
do_action(Broadcasts::PREPARE_HOOK,$id);
$after=BroadcastStore::get($id);
mailing_check($sent===0 && $after['status']==='ready' && $after['recipients']===$recipients, 'Preparation did not stop for review');
wp_clear_scheduled_hook(Broadcasts::PREPARE_HOOK,[$id]);
$_POST=['operation'=>'prepare','mailing'=>(string)$id,'_wpnonce'=>wp_create_nonce('pcoe_broadcast')];
$_REQUEST=$_POST;
remove_all_filters('wp_redirect');
add_filter('wp_redirect',static function ($url) use ($id,$sent) {
    mailing_check($url===add_query_arg('preparation_requested',1,BroadcastUi::url($id)) && wp_next_scheduled(Broadcasts::PREPARE_HOOK,[$id]) && $sent===0,'POST failed to queue or redirect to this mailing');
    echo "PASS: legacy full and filtered selections, empty/ordered subsets, compact save, deduplicated cron, delayed click, explicit review and admin-post redirect.\n";
    return false;
});
do_action('admin_post_pcoe_broadcast');
throw new RuntimeException('Expected admin-post redirect');
