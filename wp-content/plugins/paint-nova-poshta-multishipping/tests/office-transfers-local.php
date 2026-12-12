<?php
/** Disposable tables, intercepted HTTP, no Java plugins or production credentials. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='local'
    || !defined('PNPM_NOVA_POSHTA_API_KEY') || PNPM_NOVA_POSHTA_API_KEY!=='synthetic-test-key'
    || function_exists('lps_java_get') || function_exists('pc_folio_documents_java_get')) throw new RuntimeException('Run with only WooCommerce and PNPM on the intercepted local test site.');
use Paint\NovaPoshta\Infrastructure\{ApiClient,ApiRequestThrottle,CourierPickup,CourierStorage,CourierQueue,StoreTransfer,TransferInvoices,ShipmentLifecycle};
use Paint\NovaPoshta\Registry\{Schema,Store,PackageFacts};
use Paint\NovaPoshta\Admin\{CourierPage,TransferPanel};

if (!function_exists('lps_java_get')) {
    function lps_java_get($path,$options) {
        parse_str(parse_url($path,PHP_URL_QUERY),$query);
        if ($query['warehouses']!=='1,7' || $query['partnerShortName']!=='TEST') throw new RuntimeException('Incorrect origin');
        $rows=array_values($GLOBALS['testInvoices']);
        $data=['ok'=>true,'partner'=>['shortName'=>'TEST'],'documents'=>empty($query['cursor'])?array_slice($rows,0,1):array_slice($rows,1),
            'hasMore'=>empty($query['cursor']),'nextCursor'=>'more'];
        return ['response'=>['code'=>200],'body'=>wp_json_encode($data)];
    }
    function pc_folio_documents_java_get($path,$query) {
        return str_ends_with($path,'/values') ? ['ok'=>false] :
            ['ok'=>true,'partner'=>['shortName'=>'TEST'],'document'=>$GLOBALS['testInvoices'][basename($path)]];
    }
}
global $wpdb;
$prefix=$wpdb->prefix;
$oldUser=$GLOBALS['current_user'];
$manager=new WP_User();
$manager->ID=PHP_INT_MAX-1;
$manager->allcaps=['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true,'manage_options'=>true];
$GLOBALS['current_user']=$manager;
$checks=0;
$check=static function($ok,$label) use (&$checks) { if (!$ok) throw new RuntimeException($label); ++$checks; };
$reject=static function($fn,$label) use ($check) {
    try { $fn(); } catch (RuntimeException|InvalidArgumentException $e) { $check(true,$label); return; }
    throw new RuntimeException('Not blocked: '.$label);
};
$terms=get_terms(['taxonomy'=>'location','hide_empty'=>false,'fields'=>'ids']);
if (is_wp_error($terms) || count($terms)<2) throw new RuntimeException('Two fixture locations needed');
[$from,$to]=array_map('intval',$terms);
$ref=[];
foreach (range(1,20) as $n) $ref[$n]=sprintf('00000000-0000-0000-0000-%012d',$n);
$mapping=['enabled'=>'yes','counterparty_ref'=>$ref[1],'city_ref'=>$ref[2],'contact_ref'=>$ref[3],'phone'=>'380000000001',
    'handover_warehouse_ref'=>$ref[4],'sender_address_ref'=>$ref[5],'customer_label'=>'Fixture'];
add_filter('pre_option_pnpm_location_mappings',static fn()=>[$from=>$mapping,$to=>['city_ref'=>$ref[6]]+$mapping]);
add_filter('get_term_metadata',static function ($value,$id,$key) use ($from) {
    if ($key==='lavka_folio_warehouses') return [$id===$from?[['id'=>1],['id'=>7]]:[['id'=>5]]];
    return $value;
},10,3);
$enabled=true;
add_filter('pre_option_pnpm_settings',static function () use (&$enabled) { return ['writes_enabled'=>$enabled?'yes':'no']; });
$api=new ApiClient(new class extends ApiRequestThrottle { public function run(string $key,callable $request) { return $request(); } });
$enrolled=false;
add_filter('pre_option_pnpm_courier_enrollment',static function () use (&$enrolled,$api,$ref) {
    return $enrolled ? [$ref[1]=>['account'=>$api->accountFingerprint()]] : [];
});
$today=current_time('Y-m-d');
foreach (range(1,6) as $id) $GLOBALS['testInvoices'][$id]=[
    'documentType'=>'EXPENSE','documentId'=>$id,'documentNumber'=>'F'.$id,'documentDate'=>$today,'totalAmount'=>'12.30',
    'warehouseId'=>$id===2?7:1,'operationKind'=>$id===6?'Sale':'*ПЕРЕМЕЩЕНИЕ','returnDocument'=>false,
];
$draft=['IntDocNumber'=>'59000000000001','Ref'=>$ref[11],'CanCourierCall'=>true,'StateId'=>1,'DeletionMark'=>false,
    'Sender'=>$ref[1],'CitySender'=>$ref[2],'ContactSender'=>$ref[3],'SenderAddress'=>$ref[5],'SendersPhone'=>'380000000001',
    'ServiceType'=>'DoorsWarehouse','Weight'=>'3','SeatsAmount'=>'2','RecipientDescription'=>'Fixture recipient'];
$drafts=[$draft,['IntDocNumber'=>'59000000000002','SenderAddress'=>$ref[12],'Ref'=>$ref[13]]+$draft,
    ['IntDocNumber'=>'59000000000003','CanCourierCall'=>false]+$draft,['IntDocNumber'=>'59000000000004','PickupNumber'=>'102-10000000']+$draft,
    ['IntDocNumber'=>'59000000000005','ServiceType'=>'WarehouseDoors']+$draft,['IntDocNumber'=>'59000000000006','Sender'=>$ref[19]]+$draft];
$mode='ok'; $writes=[]; $next=59000000000100;
add_filter('pre_http_request',static function($pre,$args,$url) use ($ref,&$drafts,&$mode,&$writes,&$next) {
    if (str_starts_with($url,'https://my.novaposhta.ua/orders/print')) {
        return ['response'=>['code'=>200],'headers'=>['content-type'=>'application/pdf'],'body'=>'%PDF-synthetic'];
    }
    if ($url!=='https://api.novaposhta.ua/v2.0/json/') throw new RuntimeException('Unexpected transport');
    $request=json_decode($args['body'],true);
    $p=$request['methodProperties'];
    $m=$request['calledMethod'];
    $sender=($p['CounterpartyProperty'] ?? '')==='Sender';
    $extra=[];
    if ($m==='getCounterparties') {
        $data=[['Ref'=>$sender?$ref[1]:$ref[7],'Description'=>'Test Co','EDRPOU'=>!$sender && $mode==='foreign'?'87654321':'12345678']];
    } elseif ($m==='getCounterpartyAddresses') {
        $data=$sender?[['Ref'=>$ref[5],'CityRef'=>$ref[2],'Description'=>'Pickup'],['Ref'=>$ref[12],'CityRef'=>$ref[2],'Description'=>'Second address']]:
            [['Ref'=>$ref[8],'CityRef'=>$ref[6],'Description'=>'Store door'],['Ref'=>$ref[15],'CityRef'=>$ref[2],'Description'=>'Other city']];
    } elseif ($m==='getCounterpartyContactPersons') {
        $data=$p['Ref']===$ref[1]?[['Ref'=>$ref[3],'Description'=>'Sender','Phones'=>'380000000001']]:
            [['Ref'=>$ref[9],'Description'=>'Recipient','Phones'=>'380000000002']];
    } elseif ($m==='getEWTemplateList') {
        if (isset($p['IsPickupTable'])) throw new RuntimeException('Incorrect draft filter');
        $data=$p['Page']==='1'||$mode==='repeat'?$drafts:[];
        $extra=['info'=>['totalCount'=>count($drafts)]];
    } elseif ($m==='getWarehouses') $data=[['Ref'=>$ref[4],'CityRef'=>$ref[2],'Description'=>'Working branch','WarehouseStatus'=>'Working','PlaceMaxWeightAllowed'=>30]];
    elseif ($m==='getDocumentPrice') $data=[['Cost'=>120]];
    elseif ($m==='getPickupTimeIntervals') $data=[['Number'=>'test','Start'=>'09:00','End'=>'17:00']];
    elseif ($m==='save' && $request['modelName']==='InternetDocumentGeneral') {
        $writes[]=$p;
        if ($mode==='timeout') return new WP_Error('timeout','Synthetic');
        $data=[['Ref'=>$ref[10],'IntDocNumber'=>(string)++$next,'CostOnSite'=>'120']];
    } elseif ($m==='saveCourierCall') { $writes[]=$p; $data=[['Barcode'=>'102-12345678']]; }
    elseif ($m==='insertDocuments') { $writes[]=$p; $data=[['Barcode'=>$p['Number'],'succeeded'=>$p['LinkedDocuments']]]; }
    else throw new RuntimeException('Unexpected carrier operation '.$m);
    return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>true,'data'=>$data]+$extra)];
},PHP_INT_MAX,3);

$input=['origin'=>$from,'destination'=>$to,'address'=>$ref[8],'contact'=>$ref[9].'|380000000002','handover'=>'doors',
    'partner'=>'TEST','date_from'=>$today,'date_to'=>$today,'documents'=>['1','2'],'payment'=>'NonCash',
    'boxes'=>[['weight'=>'1.5','length'=>20,'height'=>12,'width'=>10],['weight'=>'2','length'=>30,'width'=>15,'height'=>10]]];
$service=new StoreTransfer($api);
$courier=new CourierPickup($api);
$oldRegistry=get_option('pnpm_registry_schema',null);
$oldCourier=get_option('pnpm_courier_schema',null);
$wpdb->prefix=$prefix.'ot_'.bin2hex(random_bytes(5)).'_';
$oldPrefix=$wpdb->prefix;
$tokens=[];
try {
    if ($wpdb->query("CREATE TABLE {$oldPrefix}pnpm_shipments LIKE {$prefix}pnpm_shipments")===false) throw new RuntimeException('Fixture table');
    Schema::install();
    CourierStorage::install();
    $check(CourierStorage::transfersReady(),'Storage');
    $check(count((new TransferInvoices())->listing($input))===5,'Two warehouses, second page and sale excluded');
    $choices=$service->choices($input);
    $check(count($choices['addresses'])===1 && isset($choices['contacts'][$input['contact']]),'Recipient directory and city');
    $mode='foreign'; $reject(fn()=>$service->choices($input),'Foreign business'); $mode='ok';
    $reject(fn()=>$service->preview($input),'Enrollment');
    $enrolled=true;
    foreach ([['address'=>$ref[15]],['contact'=>$ref[3].'|380000000001'],['documents'=>['6']],['boxes'=>[]],['destination'=>$from]] as $bad) {
        $reject(fn()=>$service->preview($bad+$input),'Invalid transfer');
    }
    $preview=$service->preview($input);
    $tokens[]='pnpm_transfer_'.$preview['token'];
    $check(!$writes && $preview['total']==='24.60' && $preview['declared']===25 && $preview['weight']===3.5,'Preview totals');
    $enabled=false; $reject(fn()=>$service->create($preview['token']),'Write gate'); $enabled=true;
    $GLOBALS['testInvoices'][2]['totalAmount']='99.99';
    $reject(fn()=>$service->create($preview['token']),'Changed invoice');
    $GLOBALS['testInvoices'][2]['totalAmount']='12.30';
    $tokens[]='pnpm_transfer_'.($second=$service->preview(['documents'=>['2','3']]+$input)['token']);
    $created=$service->create($preview['token']);
    $check($created['registry']>0 && count($writes)===1,'Only one TTN, no booking or recipient mutation');
    $check($writes[0]['Recipient']===$ref[7] && $writes[0]['ContactRecipient']===$ref[9] && $writes[0]['ServiceType']==='DoorsDoors'
        && count($writes[0]['OptionsSeat'])===2 && !isset($writes[0]['AfterpaymentOnGoodsCost']),'Verified own-business destination');
    $reject(fn()=>$service->create($preview['token']),'Replay');
    $reject(fn()=>$service->create($second),'Overlapping invoice set');
    $registry=(new Store())->find($created['registry']);
    $check($registry['direction']==='internal' && $registry['purpose']==='transfer' && (int)$registry['revision']===4,'Two automatic registry links');
    $check($service->register($created['id'])===$created['registry'] && count($writes)===1,'Idempotent local registry');
    $check(count(PackageFacts::savedLocal($created['ttn'])[0]['places'])===2,'Packed boxes');
    foreach (['document','a4','zebra'] as $label) $check((new ShipmentLifecycle($api))->pdf(0,$created['id'],$label)==='%PDF-synthetic','Print '.$label);
    $branch=['documents'=>['3'],'handover'=>'branch']+$input;
    $enrolled=false;
    $service->create($service->preview($branch)['token']);
    $check($writes[1]['ServiceType']==='WarehouseDoors' && $writes[1]['SenderAddress']===$ref[4],'Self handover');
    $enrolled=true;
    $more=$service->preview(['documents'=>['4']]+$input);
    $mode='timeout'; $reject(fn()=>$service->create($more['token']),'Unconfirmed carrier reply'); $mode='ok';
    $reject(fn()=>$service->preview(['documents'=>['4']]+$input),'Permanent timeout lock');
    $check(count($writes)===3,'No retry');
    $check($courier->importDrafts()===['added'=>2,'updated'=>0,'skipped'=>4],'Eligible only');
    $store=new Store();
    $importId=(int)$wpdb->get_var("SELECT id FROM {$oldPrefix}pnpm_registry WHERE ttn='59000000000001'");
    $store->classify($importId,1,['partner_code'=>'KEPT','direction'=>'outgoing','purpose'=>'sale']);
    $check($courier->importDrafts()['updated']===2,'No duplicates');
    $check($store->find($importId)['partner_code']==='KEPT','Import preserves classification');
    $check((new Paint\NovaPoshta\Infrastructure\ShipmentRepository())->findByOrder(0)===[],'No pseudo-order exposes shipment rows');
    $mode='repeat'; $reject(fn()=>$courier->importDrafts(),'Repeated page'); $mode='ok';
    $queue=(new CourierQueue())->createdPage();
    $check($queue['total']===3 && count($queue['groups'])===2,'Branch excluded, two addresses');
    $imports=$wpdb->get_col("SELECT id FROM {$oldPrefix}pnpm_shipments WHERE source='np_cabinet' ORDER BY id");
    $reject(fn()=>$courier->selection($imports),'Mixed origins');
    $reject(fn()=>(new ShipmentLifecycle($api))->pdf(0,(int)$imports[0],'a4'),'No arbitrary row printing');
    $ids=[$created['id'],$imports[0]];
    $tomorrow=wp_date('Y-m-d',time()+86400,new DateTimeZone('Europe/Kyiv'));
    $pickup=$courier->preview($ids,$tomorrow,'test','6.5');
    $tokens[]='pnpm_pickup_'.$pickup['token'];
    $check($pickup['places']===4 && $pickup['weight']===6.5,'Mixed totals');
    $drafts[0]['PickupNumber']='102-11111111';
    $reject(fn()=>$courier->create($pickup['token']),'Already called in cabinet');
    $check(count($writes)===3,'No booking on stale draft');
    unset($drafts[0]['PickupNumber']);
    $call=$courier->create($pickup['token']);
    $check($call['status']==='documents_added' && count($writes)===5 && count($writes[4]['LinkedDocuments'])===2,'One mixed pickup, both TTNs attached');
    $courier->create($pickup['token']);
    $check(count($writes)===5,'No duplicate call');
    $drafts=[];
    $courier->importDrafts();
    $check((new CourierQueue())->createdPage()['total']===0,'Stale draft removed');
    ob_start(); (new CourierPage())->render(); $html=ob_get_clean();
    $check(str_contains($html,'pnpm-transfer-history') && !str_contains($html,'synthetic-test-key'),'History and safe HTML');
    if ($dir=getenv('PNPM_COURIER_FIXTURE_DIR')) {
        file_put_contents($dir.'/transfer.html','<!doctype html><meta charset="utf-8">'.$html.'<script>window.pnpmTransfer='.wp_json_encode(TransferPanel::labels()).'</script>');
    }
    $manager->allcaps=[];
    $reject(fn()=>$service->row($created['id']),'Role gate');
    echo "Store transfers and draft import: $checks checks passed, synthetic requests only.\n";
} finally {
    foreach ($tokens as $token) delete_transient($token);
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($oldPrefix.'pnpm_').'%')) as $table) {
        if (str_starts_with($table,$oldPrefix.'pnpm_')) $wpdb->query("DROP TABLE $table");
    }
    $wpdb->prefix=$prefix;
    foreach (['pnpm_courier_schema'=>$oldCourier,'pnpm_registry_schema'=>$oldRegistry] as $key=>$value) {
        if ($value===null) delete_option($key); else update_option($key,$value,false);
    }
    $GLOBALS['current_user']=$oldUser;
}
