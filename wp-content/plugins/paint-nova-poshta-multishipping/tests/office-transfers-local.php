<?php
/** Disposable tables, intercepted HTTP, no Java plugins or production credentials. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='local'
    || !defined('PNPM_NOVA_POSHTA_API_KEY') || PNPM_NOVA_POSHTA_API_KEY!=='synthetic-test-key'
    || function_exists('lps_java_get') || function_exists('pc_folio_documents_java_get')) throw new RuntimeException('Run with only WooCommerce and PNPM on the intercepted local test site.');
use Paint\NovaPoshta\Infrastructure\{AccountDrafts,DispatchPoints,ApiClient,ApiRequestThrottle,CourierPickup,CourierStorage,CourierQueue,StoreTransfer,TransferInvoices,ShipmentLifecycle};
use Paint\NovaPoshta\Registry\{Schema,Store,PackageFacts};
use Paint\NovaPoshta\Admin\{CourierPage,TransferPanel,AccountPanel};

if (!function_exists('lps_java_get')) {
    function lps_java_get($path,$options) {
        parse_str(parse_url($path,PHP_URL_QUERY),$query);
        if (!in_array($query['warehouses'],['1,7','1,7,5','5,1,7','5'],true) || $query['partnerShortName']!=='TEST') throw new RuntimeException('Incorrect origin');
        $GLOBALS['listedType']=$query['types'];
        $rows=array_values(array_filter($GLOBALS['testInvoices'],static fn($r)=>in_array((string)$r['warehouseId'],explode(',',$query['warehouses']),true)));
        $data=['ok'=>true,'partner'=>['shortName'=>'TEST'],'documents'=>empty($query['cursor'])?array_slice($rows,0,1):array_slice($rows,1),
            'hasMore'=>empty($query['cursor']),'nextCursor'=>'more'];
        return ['response'=>['code'=>200],'body'=>wp_json_encode($data)];
    }
    function pc_folio_documents_java_get($path,$query) {
        if (str_ends_with($path,'/basis-account')) return $GLOBALS['transferBasis'] ?? ['ok'=>false];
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
add_filter('pre_option_pnpm_location_mappings',static function () use ($from,$to,&$mapping,$ref) {
    return [$from=>$mapping,$to=>['city_ref'=>$ref[6]]+$mapping];
});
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
$senderRef=$ref[3];
$mode='ok'; $writes=[]; $next=59000000000100;
add_filter('pre_http_request',static function($pre,$args,$url) use ($ref,&$drafts,&$mode,&$writes,&$next,&$senderRef) {
    if (str_starts_with($url,'https://my.novaposhta.ua/orders/print')) {
        return ['response'=>['code'=>200],'headers'=>['content-type'=>'application/pdf'],'body'=>'%PDF-synthetic'];
    }
    if ($url!=='https://api.novaposhta.ua/v2.0/json/') throw new RuntimeException('Unexpected transport');
    $request=json_decode($args['body'],true);
    $p=$request['methodProperties'];
    $m=$request['calledMethod'];
    $sender=($p['CounterpartyProperty'] ?? '')==='Sender';
    $extra=[];
    if ($m==='searchSettlements') $data=[['Addresses'=>[['DeliveryCity'=>$ref[6],'Ref'=>$ref[6],'Present'=>'Test town']]]];
    elseif ($m==='getStreet') $data=[['Ref'=>$ref[18],'Description'=>'Test street','StreetsType'=>'вул.']];
    elseif ($m==='getWarehouses' && $p['CityRef']===$ref[2] && ($p['Ref'] ?? '')!==$ref[4]) {
        $point=['Ref'=>$ref[13],'Description'=>'Other sender branch','CityRef'=>$ref[2],'WarehouseStatus'=>'Working','Number'=>'77','PlaceMaxWeightAllowed'=>10];
        $data=[['Ref'=>$ref[14],'CategoryOfWarehouse'=>'Postomat']+$point, ['Ref'=>$ref[15],'DenyToSelect'=>1]+$point,
            ['Ref'=>$ref[16],'CityRef'=>$ref[6]]+$point, $point];
    }
    elseif ($m==='getWarehouses' && $p['CityRef']===$ref[6]) $data=[['Ref'=>$ref[16],'Description'=>'Test branch','CityRef'=>$ref[6],'WarehouseStatus'=>'Working']];
    elseif ($m==='save' && $request['modelName']==='CounterpartyGeneral') {
        $writes[]=$p;
        $data=[['Ref'=>$ref[7],'ContactPerson'=>['success'=>true,'data'=>[['Ref'=>$ref[17]]]]]];
    } elseif ($m==='getCounterpartyContactPersons' && $p['Ref']===$ref[7] && str_starts_with($mode,'sale')) {
        $data=[['Ref'=>$ref[17],'LastName'=>'Тестовий','FirstName'=>'Іван','Phones'=>$mode==='sale_bad'?'380000000003':'380000000002']];
    } elseif ($m==='save' && $request['modelName']==='Address') {
        $writes[]=$p;
        $data=[['Ref'=>$ref[19]]];
    } elseif ($m==='getCounterpartyOptions') {
        if ($p!==['Ref'=>$ref[1]]) throw new RuntimeException('Unexpected payment control sender');
        $data=[['CanAfterpaymentOnGoodsCost'=>$mode!=='sale_denied']];
    } elseif ($m==='getCounterparties') {
        $data=[['Ref'=>$sender?$ref[1]:$ref[7],'Description'=>'Test Co','EDRPOU'=>!$sender && $mode==='foreign'?'87654321':'12345678']];
    } elseif ($m==='getCounterpartyAddresses') {
        $data=$sender?[['Ref'=>$ref[5],'CityRef'=>$ref[2],'Description'=>'Pickup'],['Ref'=>$ref[12],'CityRef'=>$ref[2],'Description'=>'Second address']]:
            [['Ref'=>$ref[8],'CityRef'=>$ref[6],'Description'=>'Store door'],['Ref'=>$ref[15],'CityRef'=>$ref[2],'Description'=>'Other city']];
    } elseif ($m==='getCounterpartyContactPersons') {
        if ($p['Ref']===$ref[1]) {
            $data=[['Ref'=>$senderRef,'Description'=>$mode==='reassigned'?'Other':'Sender','Phones'=>'380000000001']];
            if ($mode==='incomplete') $extra=['info'=>['totalCount'=>2]];
            if ($mode==='duplicate') $data[]=['Ref'=>$ref[11],'Description'=>'Sender','Phones'=>'380000000001'];
            if ($mode==='old_active') $data[]=['Ref'=>$ref[3],'Description'=>'Other','Phones'=>'380000000003'];
        } else $data=$mode==='empty_people'?[]:[['Ref'=>$ref[9],'Description'=>'Recipient','Phones'=>'380000000002']];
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
    } elseif ($m==='saveCourierCall') { $writes[]=$p; $data=[['Barcode'=>'102-'.(12345678+count($writes))]]; }
    elseif ($m==='insertDocuments') { $writes[]=$p; $data=[['Barcode'=>$p['Number'],'succeeded'=>$p['LinkedDocuments']]]; }
    else throw new RuntimeException('Unexpected carrier operation '.$m);
    return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>true,'data'=>$data]+$extra)];
},PHP_INT_MAX,3);

$input=['origin'=>$from,'destination'=>$to,'address'=>$ref[8],'contact'=>$ref[9].'|380000000002','handover'=>'doors',
    'partner'=>'TEST','date_from'=>$today,'date_to'=>$today,'documents'=>['1','2'],'payment'=>'NonCash',
    'boxes'=>[['weight'=>'1.5','length'=>20,'height'=>12,'width'=>10],['weight'=>'2','length'=>30,'width'=>15,'height'=>10]]];
$service=new StoreTransfer($api);
$courier=new CourierPickup($api);
$shortcutKey='pnpm_dispatch_points_'.$from;
$oldShortcuts=get_option($shortcutKey,null);
$oldDispatchDrafts=get_option('pnpm_folio_dispatch_drafts',null);
$oldRegistry=get_option('pnpm_registry_schema',null);
$oldCourier=get_option('pnpm_courier_schema',null);
$wpdb->prefix=$prefix.'ot_'.bin2hex(random_bytes(5)).'_';
$oldPrefix=$wpdb->prefix;
$tokens=[];
try {
    if ($wpdb->query("CREATE TABLE {$oldPrefix}pnpm_shipments LIKE {$prefix}pnpm_shipments")===false) throw new RuntimeException('Fixture table');
    delete_option('pnpm_folio_dispatch_drafts');
    Schema::install();
    CourierStorage::install();
    $check(CourierStorage::transfersReady(),'Storage');
    $check(count((new TransferInvoices())->listing($input))===5,'Two warehouses, second page and sale excluded');
    $choices=$service->choices($input);
    $check(count($choices['addresses'])===1 && isset($choices['contacts'][$input['contact']]),'Recipient directory and city');
    $senderRef=$ref[20];
    $warned=$service->choices($input);
    $check($warned['addresses']===$choices['addresses'] && $warned['contacts']===$choices['contacts']
        && !empty($warned['warning']),'Missing sender contact leaves the recipient directory usable with a warning');
    $enrolled=true;
    $reject(fn()=>$service->preview($input),'Stale sender blocks TTN preview even with valid recipient');
    $check(!$writes && get_option('pnpm_location_mappings')[$from]['contact_ref']===$ref[3],'No implicit contact replacement');
    $senderRef=$ref[3]; $enrolled=false;
    $mode='empty_people'; $reject(fn()=>$service->choices($input),'Missing recipient contacts');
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
    $dispatch=new DispatchPoints($api);
    delete_option($shortcutKey);
    $lookup=$dispatch->request('search',$from,'77',1);
    $check(array_column($lookup['items'],'ref')===[$ref[13]],'Only open branches in the dispatch city');
    $check(array_column($dispatch->request('remember',$from,$ref[13],1)['items'],'ref')===[$ref[4],$ref[13]],'Default first and shortcut second');
    $reject(fn()=>$dispatch->request('forget',$from,$ref[4],1),'Cannot forget default');
    $check(count($dispatch->request('forget',$from,$ref[13],1)['items'])===1,'Forget shortcut');
    foreach ([$ref[14],$ref[15],$ref[16],'bad'] as $badRef) {
        $reject(fn()=>$service->preview(['dispatch_ref'=>$badRef]+$branch),'Locker, disabled, wrong city or malformed sender Ref');
    }
    $reject(fn()=>$service->preview(['dispatch_ref'=>$ref[13],'boxes'=>[['weight'=>11]+$input['boxes'][0]]]+$branch),'Alternate point weight limit');
    $alternate=$service->preview(['dispatch_ref'=>$ref[13]]+$branch);
    $tokens[]='pnpm_transfer_'.$alternate['token'];
    $check($alternate['pickup']==='Other sender branch','Selected branch verified for transfer');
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
    // Accounts and expenses may have identical IDs. User-specific metadata only on the synthetic local site.
    $client=(int)get_users(['fields'=>'ID','number'=>1])[0];
    $oldPartner=get_user_meta($client,'_folio_partner_short_name',true);
    $bookKey='_pnpm_folio_destinations_'.hash('sha256','TEST');
    $oldBook=get_user_meta($client,$bookKey,true);
    update_user_meta($client,'_folio_partner_short_name','TEST');
    $mode='sale';
    foreach ($GLOBALS['testInvoices'] as $i=>&$doc) {
        $doc['documentType']='ACCOUNT';
        $doc['documentNumber']=(string)(11000+$i);
        $doc['documentNumberSuffix']='/коп';
        $doc['accounted']=true;
    }
    unset($doc);
    $sale=['kind'=>'customer','customer'=>(string)$client,'origin'=>(string)$from,'partner'=>'TEST',
        'numbers'=>'11001, 11002','FirstName'=>'Іван','LastName'=>'Тестовий','phone'=>'0000000002',
        'delivery'=>'branch','point_query'=>'1','point'=>$ref[16],'city_query'=>'Test town','city'=>$ref[6],
        'payer'=>'Recipient','handover'=>'doors','boxes'=>$input['boxes'],'date_from'=>$today,'date_to'=>$today];
    $reject(fn()=>$service->preview(['numbers'=>'11001,11001/коп']+$sale),'Duplicate invoice');
    $reject(fn()=>$service->preview(['partner'=>'OTHER']+$sale),'Other partner');
    $reject(fn()=>$service->preview(['point'=>$ref[2]]+$sale),'Wrong branch');
    $reject(fn()=>$service->preview(['numbers'=>'1100']+$sale),'Partial number');
    $reject(fn()=>$service->preview(['phone'=>'']+$sale),'Phone required');
    $GLOBALS['testInvoices'][6]['documentNumber']='11001';
    $GLOBALS['testInvoices'][6]['documentNumberSuffix']='/2';
    $reject(fn()=>$service->preview($sale),'Ambiguous number');
    $sale['numbers']='11001/коп, 11002';
    $branchPreview=AccountPanel::request('account_preview',['handover'=>'branch','dispatch_ref'=>$ref[13]]+$sale);
    $tokens[]='pnpm_transfer_'.$branchPreview['token'];
    $check($branchPreview['pickup']==='Other sender branch' && $branchPreview['service']==='WarehouseWarehouse','Folio customer shipment override');
    $check(get_option('pnpm_location_mappings')[$from]['handover_warehouse_ref']===$ref[4],'No default changed');
    $list=AccountPanel::request('account_invoices',$sale);
    $check($list['total']==='24.60' && $list['declared']===25 && count($list['items'])===2,'Exact match with suffix and rounding after addition');
    // No origin required to browse. First choice binds one physical location for the TTN.
    $GLOBALS['testInvoices'][9]=['documentId'=>9,'warehouseId'=>5,'documentNumber'=>'11999']+$GLOBALS['testInvoices'][1];
    $browse=['origin'=>'','document_type'=>'ACCOUNT']+$sale;
    $choices=AccountPanel::request('account_documents',$browse)['items'];
    $check(count($choices)===7 && $choices[0]['origin']===(string)$to && $choices[0]['id']==='9'
        && end($choices)['origin']===(string)$from && !end($choices)['used'],'Mapped locations and newest ID first');
    $check(count(AccountPanel::request('account_documents',$sale)['items'])===6,'Filter one physical origin');
    $reject(fn()=>AccountPanel::request('account_documents',['partner'=>'OTHER']+$browse),'Forged customer catalogue');
    $reject(fn()=>AccountPanel::request('account_documents',['document_type'=>'RECEIPT']+$browse),'Bad customer document type');
    $reject(fn()=>AccountPanel::request('account_documents',['date_from'=>'2020-01-01']+$browse),'Overlong period');
    $picked=['document_type'=>'ACCOUNT','document_ids'=>'2,1','numbers'=>'11002/коп, 11001/коп']+$sale;
    $check(AccountPanel::request('account_invoices',$picked)['total']==='24.60','Two selected IDs from one physical location');
    $reject(fn()=>AccountPanel::request('account_invoices',['document_ids'=>'1,1','numbers'=>'11001/коп, 11001/коп']+$sale),'Duplicate selection IDs');
    $reject(fn()=>AccountPanel::request('account_invoices',['document_ids'=>'9,1','numbers'=>'11999/коп, 11001/коп']+$sale),'Cross-location selection');
    $reject(fn()=>AccountPanel::request('account_invoices',['document_ids'=>'6,1']+$picked),'Stale numbers');
    $reject(fn()=>AccountPanel::request('account_invoices',['origin'=>'']+$picked),'Cannot ship without origin');
    $reject(fn()=>AccountPanel::request('account_invoices',['document_ids'=>'2,1,']+$picked),'Invalid ID list');
    unset($GLOBALS['testInvoices'][9]);
    $customers=AccountPanel::request('account_customers',$sale)['items'];
    $check($customers[0]['ref']===(string)$client,'Direct customer shortcut');
    $book=AccountPanel::request('account_save',$sale)['items'];
    $check(count($book)===1 && !isset($book[0]['data']['numbers']),'Only recipient is remembered');
    $reject(fn()=>AccountPanel::request('account_book',['partner'=>'OTHER']+$sale),'Cannot read another partner book');
    $check(AccountPanel::request('account_remove',['key'=>$book[0]['ref']]+$sale)['items']===[],'Remove address');
    // No directory, tariff or Folio requests are needed to save partial work.
    $lines="1) 1,5 кг, 20*10*12\n2) 2 кг, 30*15*10";
    $post=['dispatch_ref'=>$ref[13],'packages'=>$lines,'agreed'=>'1','token'=>'never-save','carrier'=>['ignored']]+$sale;
    $saved=AccountPanel::request('account_draft_save',$post);
    $bind=static fn($row)=>['draft'=>$row['ref'],'revision'=>(string)$row['revision']];
    $initial=$bind($saved);
    $opened=AccountPanel::request('account_draft_open',$initial);
    $check($opened['data']['dispatch_ref']===$ref[13] && $opened['data']['packages']===$lines && $opened['data']['numbers']===$sale['numbers'] &&
        $opened['data']['point']===$ref[16] && !array_intersect(['boxes','agreed','token','carrier'],array_keys($opened['data'])),'Allowlisted fields and exact box lines');
    $check(count(AccountDrafts::items($client))===1 && !AccountDrafts::items($client+1) && !isset(AccountDrafts::items(0)[0]['data']),'Only summaries and current customer');
    $check(!isset(wp_load_alloptions()['pnpm_folio_dispatch_drafts']),'Drafts never autoload');
    $reject(fn()=>AccountPanel::request('account_draft_open',['scope'=>(string)($client+1)]+$initial),'Other customer card');
    $reject(fn()=>AccountPanel::request('account_draft_save',['partner'=>'OTHER']+$initial+$post),'Forged partner');
    $reject(fn()=>AccountPanel::request('account_draft_save',['packages'=>str_repeat('x',4097)]+$post),'Package size');
    $reject(fn()=>AccountPanel::request('account_draft_save',['packages'=>[]]+$post),'Package shape');
    update_user_meta($client,'_folio_partner_short_name','CHANGED');
    $check(AccountDrafts::items(0)===[],'Remapped draft hidden');
    $reject(fn()=>AccountPanel::request('account_draft_open',$initial),'Remapped draft denied');
    update_user_meta($client,'_folio_partner_short_name','TEST');
    $partial=AccountPanel::request('account_draft_save',['customer'=>(string)$client,'partner'=>'TEST','packages'=>'2) unfinished']);
    $check(count(AccountDrafts::items(0))===2,'Two drafts including incomplete input for same customer');
    AccountPanel::request('account_draft_remove',$bind($partial));
    $reject(fn()=>AccountPanel::request('account_draft_open',$bind($partial)),'Removed draft cannot reopen');
    $reject(fn()=>AccountPanel::request('account_preview',['packages'=>'other']+$initial+$post),'Unreviewed changes');
    $previous=$service->preview($initial+$post);
    $tokens[]='pnpm_transfer_'.$previous['token'];
    $edited=['MiddleName'=>'Тест']+$post;
    $newVersion=AccountPanel::request('account_draft_save',$initial+$edited);
    $check($newVersion['revision']===2 && $newVersion['ref']===$saved['ref'],'Same draft edited');
    $reject(fn()=>AccountPanel::request('account_draft_save',$initial+$post),'Stale tab update');
    $reject(fn()=>AccountPanel::request('account_draft_remove',$initial),'Stale tab deletion');
    $reject(fn()=>$service->create($previous['token'],true),'Draft changed since preview');
    $check(count($writes)===5 && !$wpdb->get_var("SELECT COUNT(*) FROM {$oldPrefix}pnpm_courier_account_documents"),'No reservations or carrier writes');
    $final=$bind(AccountPanel::request('account_draft_save',$bind($newVersion)+$post));
    $view=AccountPanel::request('account_preview',$final+$post);
    $reject(fn()=>$service->create($view['token']),'Cross-mode token');
    $check(count($writes)===5 && $view['payer']==='Recipient','Preview is read-only');
    $sent=$service->create($view['token'],true);
    $check(!AccountDrafts::items(0),'Confirmed customer TTN retires its draft');
    $reject(fn()=>AccountPanel::request('account_draft_save',$final+$post),'Stale tab cannot revive a completed draft');
    $check(count($writes)===7 && $writes[6]['SenderAddress']===$ref[5] && $writes[6]['PayerType']==='Recipient' && $writes[6]['ServiceType']==='DoorsWarehouse'
        && $writes[6]['Cost']===25 && $writes[6]['RecipientAddress']===$ref[16],'Sale to branch, exact value');
    $registry=$store->find($sent['registry']);
    $check($registry['direction']==='outgoing' && $registry['purpose']==='sale' && (int)$registry['revision']===4,'Sale and both links registered');
    $check((new ShipmentLifecycle($api))->pdf(0,$sent['id'],'a4')==='%PDF-synthetic','Customer labels');
    $reject(fn()=>$service->preview($sale),'No duplicate customer shipment');
    $door=['numbers'=>'11003','delivery'=>'address','point_query'=>'Test','point'=>$ref[18],'house'=>'21Г','flat'=>'106','note'=>'1 поверх']+$sale;
    $sent2=$service->create($service->preview($door)['token'],true);
    $check(count($writes)===10 && $writes[8]['StreetRef']===$ref[18] && $writes[8]['BuildingNumber']==='21Г'
        && $writes[8]['Flat']==='106' && $writes[8]['Note']==='1 поверх' && $writes[9]['RecipientAddress']===$ref[19]
        && $writes[9]['ServiceType']==='DoorsDoors' && !isset($writes[9]['AfterpaymentOnGoodsCost']),'Verified delivery to office, no COD or automatic call');
    $pair=$courier->selection([$sent['id'],$sent2['id']]);
    $check($pair['weight']===7.0 && $pair['places']===4,'Group customer TTNs from same sender');
    $oldGet=$_GET;
    $_GET=['page'=>'pcoe-customers','customer_id'=>$client];
    ob_start(); AccountPanel::link(); $card=ob_get_clean();
    $_GET=$oldGet;
    $check(str_contains($card,$sent['ttn']) && str_contains($card,$sent2['ttn']) && str_contains($card,'pnpm-registry'),'TTNs on customer card');
    $mode='sale_bad';
    $mismatch=['numbers'=>'11004']+$post;
    $badDraft=$bind(AccountPanel::request('account_draft_save',$mismatch));
    $badToken=$service->preview($badDraft+$mismatch)['token'];
    $reject(fn()=>$service->create($badToken,true),'Wrong phone from carrier');
    $check(count($writes)===11,'No TTN after identity mismatch');
    $check(AccountPanel::request('account_draft_open',$badDraft)['data']['packages']===$lines,'Failed creation keeps draft');
    $reject(fn()=>$service->preview($badDraft+$mismatch),'Draft does not bypass a shipment claim');
    AccountPanel::request('account_draft_remove',$badDraft);
    // A transfer can precede the expense. Its account is not a customer sale.
    $mode='ok';
    $transferAccounts=['document_type'=>'ACCOUNT','documents'=>['5','7'],'origin'=>(string)$from,
        'destination'=>(string)$to]+$input;
    $GLOBALS['testInvoices'][7]=['documentId'=>7,'documentNumber'=>'17007','warehouseId'=>7,
        'operationKind'=>'Переміщення','sourceInfo'=>'Destination','totalAmount'=>'7.71']+$GLOBALS['testInvoices'][5];
    $GLOBALS['testInvoices'][8]=['documentId'=>8,'documentNumber'=>'17008','returnDocument'=>true]+$GLOBALS['testInvoices'][5];
    $items=TransferPanel::request('transfer_invoices',$transferAccounts)['items'];
    $check($GLOBALS['listedType']==='ACCOUNT' && array_column($items,'id')===['1','2','3','4','5','7']
        && end($items)['source_info']==='Destination','Transfer accounts from both warehouses, excluding sales and returns');
    $reject(fn()=>TransferPanel::request('transfer_invoices',['document_type'=>'RECEIPT']+$transferAccounts),'Invalid transfer type');
    $reject(fn()=>TransferPanel::request('transfer_preview',['document_type'=>['ACCOUNT']]+$transferAccounts),'Bad type shape');
    $reject(fn()=>$service->preview(['documents'=>['1']]+$transferAccounts),'Customer account already claimed');
    $reject(fn()=>$service->preview(['documents'=>['6']]+$transferAccounts),'Account marked sale');
    $reject(fn()=>$service->preview(['documents'=>['7','7']]+$transferAccounts),'Same account twice');
    $reject(fn()=>$service->preview(['document_type'=>'EXPENSE']+$transferAccounts),'Account IDs not valid as expenses');
    $GLOBALS['testInvoices'][5]['accounted']=false;
    $reject(fn()=>$service->preview($transferAccounts),'Excluded account');
    $GLOBALS['testInvoices'][5]['accounted']=true;
    // NP issued a new contact reference after both customer TTNs. An administrator verified the mapping.
    $senderRef=$ref[20];
    $reject(fn()=>$courier->preview([$sent['id'],$sent2['id']],$tomorrow,'test','7'),'Stale saved contact blocks pickup before mapping correction');
    $mapping['contact_ref']=$senderRef;
    $transferView=TransferPanel::request('transfer_preview',$transferAccounts);
    $check($transferView['document_type']==='ACCOUNT' && $transferView['numbers']===['11005/коп','17007/коп']
        && $transferView['total']==='20.01' && $transferView['declared']===21 && count($writes)===11,'Accounts preview uses header total once');
    $reject(fn()=>$service->create($transferView['token'],true),'Transfer cannot be issued as customer shipment');
    $GLOBALS['testInvoices'][7]['totalAmount']='7.70';
    $reject(fn()=>$service->create($transferView['token']),'Changed account after preview');
    $GLOBALS['testInvoices'][7]['totalAmount']='7.71';
    $moved=TransferPanel::request('transfer_create',['agreed'=>'1','token'=>$transferView['token']]);
    $check(count($writes)===12 && $writes[11]['Cost']===21 && $writes[11]['PayerType']==='Sender'
        && $writes[11]['Recipient']===$ref[7] && $writes[11]['ServiceType']==='DoorsDoors','Only store TTN, no booking or customer');
    $moveRow=$service->row($moved['id']);
    $moveReg=$store->find($moved['registry']);
    $check($moveRow['source']==='store_transfer' && $moveReg['direction']==='internal' && $moveReg['purpose']==='transfer'
        && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$oldPrefix}pnpm_registry_links WHERE registry_id=".(int)$moved['registry']." AND active=1 AND document_type='ACCOUNT' AND role='other'")===2,'Internal links for both accounts');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$oldPrefix}pnpm_courier_account_documents WHERE customer_id=0 AND shipment_id=".(int)$moved['id'])===2,'Transfer claims use the account namespace');
    $group=$courier->selection([$sent['id'],$sent2['id'],$moved['id']]);
    $check($group['places']===6 && $group['weight']===10.5 && count($group['ttns'])===3,'One pickup for two sales and one account transfer');
    $batch=[$sent['id'],$sent2['id'],$moved['id']];
    $check(count((new CourierQueue())->createdPage()['groups'])===1 && $group['sender']['contact_ref']===$ref[20]
        && $writes[11]['ContactSender']===$ref[20],'One displayed group with the updated sender contact');
    foreach (['duplicate','reassigned','old_active','incomplete'] as $mode) {
        $reject(fn()=>$courier->preview($batch,$tomorrow,'test','10.5'),'Unsafe contact for shared pickup: '.$mode);
    }
    $mode='ok';
    $future=wp_date('Y-m-d',time()+3*86400,new DateTimeZone('Europe/Kyiv'));
    $groupPreview=$courier->preview($batch,$future,'test','10.5');
    $check($groupPreview['sender_name']==='Sender','Preview identifies the verified contact');
    $tokens[]='pnpm_pickup_'.$groupPreview['token'];
    $mapping['contact_ref']=$ref[3];
    $reject(fn()=>$courier->create($groupPreview['token']),'Changed mapping invalidates call');
    $mapping['contact_ref']=$ref[20];
    $mode='duplicate';
    $reject(fn()=>$courier->create($groupPreview['token']),'Ambiguous sender after preview');
    $mode='ok';
    $check(count($writes)===12,'No courier request on a changed contact');
    $reject(fn()=>$service->preview($transferAccounts),'Duplicate account transfer');
    $reject(fn()=>$service->preview(['numbers'=>'11005']+$sale),'Cannot send a transfer account as a customer shipment');
    $reject(fn()=>$service->create($transferView['token']),'Duplicate create');
    $GLOBALS['testInvoices'][5]['documentType']='EXPENSE';
    $GLOBALS['testInvoices'][5]['documentNumber']='E5';
    $later=['documents'=>['5']]+$input;
    $GLOBALS['transferBasis']=['ok'=>true,'status'=>'MATCHED','partnerShortName'=>'TEST','expenseId'=>5,'basis'=>'',
        'account'=>['partnerShortName'=>'TEST','documentType'=>'ACCOUNT','documentId'=>7,'documentDate'=>$today,
            'documentNumber'=>'17007','documentNumberSuffix'=>'/коп','source'=>'ARCHIVE_LEDGER','warehouseId'=>7]];
    $reject(fn()=>$service->preview($later),'Do not ship the matched expense after the account');
    unset($GLOBALS['transferBasis']);
    $separate=$service->preview($later);
    $tokens[]='pnpm_transfer_'.$separate['token'];
    $check($separate['document_type']==='EXPENSE' && $separate['numbers']===['E5/коп'] && count($writes)===12,
        'Unrelated expense with same numeric ID is still usable');
    $confirmed=$courier->create($groupPreview['token']);
    $check($confirmed['status']==='documents_added' && count($writes)===14 && $writes[12]['ContactSenderRef']===$ref[20]
        && count($writes[13]['LinkedDocuments'])===3,'One pickup request with the current reference and all three TTNs');
    $check(json_decode($service->row($sent['id'])['sender_snapshot'],true)['contact_ref']===$ref[3],'Historical sender not rewritten');
    // Customer expenses use the expense reservation namespace, even with overlapping ACCOUNT IDs.
    $mode='sale';
    $used=array_column(AccountPanel::request('account_documents',$sale)['items'],'used','id');
    $check($used[1] && $used[2] && $used[7] && !$used[6],'Used accounts identified including store transfers');
    foreach ([5,6] as $i) {
        $GLOBALS['testInvoices'][$i]['documentType']='EXPENSE';
        $GLOBALS['testInvoices'][$i]['documentNumber']='E'.(string)$i;
        $GLOBALS['testInvoices'][$i]['documentNumberSuffix']=' Site A';
        $GLOBALS['testInvoices'][$i]['operationKind']='Sale';
    }
    $expenses=['document_type'=>'EXPENSE','document_ids'=>'6,5','numbers'=>'E6 Site A, E5 Site A','handover'=>'branch']+$sale;
    $exRows=AccountPanel::request('account_documents',$expenses)['items'];
    $check(count($exRows)===2 && !$exRows[1]['used'] && $exRows[1]['operation']==='Sale','Customer expense picker includes sales and keeps distinct IDs');
    $GLOBALS['transferBasis']=['ok'=>true,'status'=>'MATCHED','partnerShortName'=>'TEST','expenseId'=>5,'basis'=>'',
        'account'=>['partnerShortName'=>'TEST','documentType'=>'ACCOUNT','documentId'=>1,'documentDate'=>$today,
            'documentNumber'=>'11001','documentNumberSuffix'=>'/коп','source'=>'ARCHIVE_LEDGER','warehouseId'=>1]];
    $reject(fn()=>AccountPanel::request('account_invoices',$expenses),'Do not send expenses after the related invoice was shipped');
    $GLOBALS['transferBasis']['account']['documentId']=9000;
    $check(AccountPanel::request('account_invoices',['document_ids'=>'']+$expenses)['total']==='24.60','Manual numbers with spaces in suffixes');
    $exDraft=$bind(AccountPanel::request('account_draft_save',$expenses));
    $exOpen=AccountPanel::request('account_draft_open',$exDraft)['data'];
    $check($exOpen['document_type']==='EXPENSE' && $exOpen['document_ids']==='6,5','Expense draft keeps type and IDs');
    $reject(fn()=>AccountPanel::request('account_preview',['document_type'=>'ACCOUNT']+$exDraft+$expenses),'Draft cannot switch type');
    $exView=AccountPanel::request('account_preview',$exDraft+$expenses);
    $check($exView['total']==='24.60' && $exView['declared']===25 && $exView['document_type']==='EXPENSE' && count($writes)===14,'Expense preview only');
    $GLOBALS['testInvoices'][5]['totalAmount']='91.00';
    $reject(fn()=>$service->create($exView['token'],true),'Expense amount changed before create');
    $GLOBALS['testInvoices'][5]['totalAmount']='12.30';
    $exSale=$service->create($exView['token'],true);
    $check(count($writes)===16 && $writes[15]['Cost']===25 && $writes[15]['ServiceType']==='WarehouseWarehouse','Single TTN for multiple expenses');
    $exReg=$store->find($exSale['registry']);
    $check($exReg['direction']==='outgoing' && $exReg['purpose']==='sale' && (int)$exReg['revision']===4
        && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$oldPrefix}pnpm_registry_links WHERE registry_id=".(int)$exSale['registry']." AND role='sale_expense' AND active=1")===2,
        'Only selected sale expenses, no implicit basis links');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$oldPrefix}pnpm_courier_transfer_documents WHERE shipment_id=".(int)$exSale['id'])===2,'Expense claim per document');
    $reject(fn()=>AccountPanel::request('account_preview',$expenses),'No repeated shipment by expense');
    $reject(fn()=>TransferInvoices::checkAvailable([9000],true),'Cannot ship by the account after dispatching its expense');
    $check(!TransferInvoices::used([9000],true,true),'A different expense may have the same basis');
    $GLOBALS['testInvoices'][9000]=['documentId'=>9000,'documentNumber'=>'11900']+$GLOBALS['testInvoices'][1];
    $accountRows=AccountPanel::request('account_documents',$sale)['items'];
    $check(array_column($accountRows,'used','id')[9000],'The matched account is disabled in the list');
    unset($GLOBALS['testInvoices'][9000]);
    $check(AccountPanel::request('account_documents',$expenses)['items'][0]['used'],'Claimed expenses flagged');
    $_GET=['page'=>'pcoe-customers','customer_id'=>$client];
    ob_start(); AccountPanel::link(); $card=ob_get_clean();
    $_GET=$oldGet;
    $check(str_contains($card,$exSale['ttn']) && str_contains($card,$sent['ttn']),'Customer shortcut includes both types');
    unset($GLOBALS['transferBasis']);
    // Customer document COD is independent of the delivery payer, declared value and Woo.
    foreach ([11=>'20.11',12=>'4.18'] as $i=>$amount) {
        $GLOBALS['testInvoices'][$i]=['documentId'=>$i,'documentNumber'=>'F'.$i,'documentNumberSuffix'=>'',
            'totalAmount'=>$amount,'accounted'=>true,'linkedPayments'=>[],'allocations'=>[]]+$GLOBALS['testInvoices'][1];
    }
    $cod=['cod_enabled'=>'1','cod_amount'=>'24,29','cod_service'=>'payment_control','cod_fee_payer'=>'',
        'numbers'=>'F11, F12','document_type'=>'ACCOUNT','document_ids'=>'11,12','handover'=>'branch','dispatch_ref'=>$ref[4],
        'packages'=>'2.7 kg 38*48*7','boxes'=>[['weight'=>'2.7','length'=>'38','width'=>'48','height'=>'7']]]+$door;
    $before=count($writes);
    foreach ([['cod_enabled'=>'true'],['cod_amount'=>''],['cod_amount'=>'0'],['cod_amount'=>'-1'],['cod_amount'=>'1.222'],
        ['cod_amount'=>'24.30'],['cod_service'=>''],['cod_service'=>'money_transfer'],['cod_service'=>'other'],['cod_amount'=>[]]] as $bad) {
        $reject(fn()=>AccountPanel::request('account_preview',$bad+$cod),'Reject invalid COD');
    }
    $mode='sale_denied';
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'Payment control must be available to the sender');
    $mode='sale';
    $disableCod=static function() {
        $p=\Paint\NovaPoshta\Domain\DeliveryPolicy::defaults();
        foreach (array_keys($p['profiles']) as $key) $p['profiles'][$key]['cod']['single_shipment']='no';
        return $p;
    };
    add_filter('pre_option_pnpm_delivery_policy_v1',$disableCod);
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'Disabled by customer policy');
    remove_filter('pre_option_pnpm_delivery_policy_v1',$disableCod);
    $GLOBALS['testInvoices'][11]['linkedPayments']=null;
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'Missing payment information');
    $GLOBALS['testInvoices'][11]['linkedPayments']=[['amount'=>'-1']];
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'Ambiguous payment');
    $GLOBALS['testInvoices'][11]['linkedPayments']=[['amount'=>'20.11']];
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'Already paid goods');
    $check(AccountPanel::request('account_invoices',$cod)['collection_limit']==='4.18','Partial payment caps collection per document');
    $GLOBALS['testInvoices'][12]['linkedPayments']=[['amount'=>'4.18']];
    $reject(fn()=>AccountPanel::request('account_preview',['cod_amount'=>'0.01']+$cod),'No collection on settled accounts');
    $GLOBALS['testInvoices'][12]['linkedPayments']=[];
    $GLOBALS['testInvoices'][11]['linkedPayments']=[];
    $codDraft=$bind(AccountPanel::request('account_draft_save',$cod));
    $check(AccountPanel::request('account_draft_open',$codDraft)['data']['cod_amount']==='24,29','COD persists on draft open');
    $reject(fn()=>AccountPanel::request('account_preview',['cod_enabled'=>'0']+$codDraft+$cod),'Cannot silently drop COD from draft');
    $view=AccountPanel::request('account_preview',$codDraft+$cod);
    $check(str_contains($view['cod_summary'][0],'24.29') && $view['declared']===25 && $view['service']==='WarehouseDoors','One visible exact collection to door');
    $GLOBALS['testInvoices'][11]['linkedPayments']=[['amount'=>'1']];
    $reject(fn()=>$service->create($view['token'],true),'Payment arrived since preview');
    $GLOBALS['testInvoices'][11]['linkedPayments']=[];
    $mode='sale_denied';
    $reject(fn()=>$service->create($view['token'],true),'Sender eligibility changed before issuing');
    $mode='sale';
    $check(count($writes)===$before,'Failed checks did not write to carrier');
    $issued=$service->create($view['token'],true);
    $payload=end($writes);
    $check(count($writes)===$before+3 && $payload['ServiceType']==='WarehouseDoors' && $payload['PayerType']==='Recipient'
        && $payload['AfterpaymentOnGoodsCost']==='24.29' && !isset($payload['BackwardDeliveryData']) && $payload['Cost']===25
        && $payload['PaymentMethod']==='Cash' && $payload['SeatsAmount']===1,'One COD for two accounts, from branch to address');
    $snapshot=json_decode($service->row($issued['id'])['request_snapshot'],true);
    $check($snapshot['cod_settings']['service']==='payment_control' && $snapshot['cod_settings']['amount']==='24.29'
        && $issued['registry']>0 && !str_contains(wp_json_encode($snapshot),'linkedPayments'),'Saved instructions and registry links, no payment details');
    $reject(fn()=>$service->create($view['token'],true),'No COD double click');
    $reject(fn()=>AccountPanel::request('account_preview',$cod),'No COD duplicate by document');
    $GLOBALS['testInvoices'][13]=['documentId'=>13,'documentNumber'=>'E13','documentType'=>'EXPENSE',
        'linkedPayments'=>[['amount'=>'0.02']]]+$GLOBALS['testInvoices'][12];
    $transferCod=['document_type'=>'EXPENSE','numbers'=>'E13','document_ids'=>'13','cod_service'=>'money_transfer',
        'cod_fee_payer'=>'Sender','cod_amount'=>'4.16','handover'=>'doors','delivery'=>'branch',
        'point'=>$ref[16],'point_query'=>'1']+$cod;
    $preview=AccountPanel::request('account_preview',$transferCod);
    $service->create($preview['token'],true);
    $payload=end($writes);
    $check($payload['ServiceType']==='DoorsWarehouse' && $payload['PayerType']==='Recipient' && $payload['Cost']===5
        && !isset($payload['AfterpaymentOnGoodsCost']) && $payload['BackwardDeliveryData']===[
            ['PayerType'=>'Sender','CargoType'=>'Money','RedeliveryString'=>'4.16']],'One partial transfer for an expense, independent fee payer');
    $GLOBALS['testInvoices'][14]=['documentId'=>14,'documentNumber'=>'F14','totalAmount'=>'2429.00']+$GLOBALS['testInvoices'][11];
    $single=['numbers'=>'F14','document_ids'=>'14','cod_amount'=>'2429.00']+$cod;
    $one=AccountPanel::request('account_preview',$single);
    $service->create($one['token'],true);
    $payload=end($writes);
    $check($payload['AfterpaymentOnGoodsCost']==='2429.00' && $payload['Cost']===2429 && $payload['Weight']===2.7
        && $payload['ServiceType']==='WarehouseDoors' && $payload['SenderAddress']===$ref[4]
        && $payload['OptionsSeat'][0]['volumetricLength']===38 && $payload['OptionsSeat'][0]['volumetricWidth']===48
        && $payload['OptionsSeat'][0]['volumetricHeight']===7,'Single full collection for branch drop-off with door delivery');
    ob_start(); (new CourierPage())->render(); $html=ob_get_clean();
    $check(str_contains($html,'24.29') && str_contains($html,'4.16'),'COD shown in history');
    $check(str_contains($html,'pnpm-transfer-history') && !str_contains($html,'synthetic-test-key'),'History and safe HTML');
    if ($dir=getenv('PNPM_COURIER_FIXTURE_DIR')) {
        file_put_contents($dir.'/transfer.html','<!doctype html><meta charset="utf-8">'.$html.'<script>window.pnpmTransfer='.wp_json_encode(TransferPanel::labels()).'</script>');
    }
    $manager->allcaps=[];
    $reject(fn()=>$dispatch->request('remember',$from,$ref[13],1),'Shortcut role gate');
    $reject(fn()=>AccountPanel::request('account_documents',$expenses),'Customer list role gate');
    $reject(fn()=>AccountPanel::request('account_draft_save',$post),'Draft write role gate');
    $reject(fn()=>AccountDrafts::items(0),'Draft list role gate');
    $reject(fn()=>$service->row($created['id']),'Role gate');
    echo "Store transfers and draft import: $checks checks passed, synthetic requests only.\n";
} finally {
    if (isset($client)) {
        foreach (['_folio_partner_short_name'=>$oldPartner,$bookKey=>$oldBook] as $key=>$value) {
            if ($value==='') delete_user_meta($client,$key); else update_user_meta($client,$key,$value);
        }
    }
    foreach ($tokens as $token) delete_transient($token);
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($oldPrefix.'pnpm_').'%')) as $table) {
        if (str_starts_with($table,$oldPrefix.'pnpm_')) $wpdb->query("DROP TABLE $table");
    }
    $wpdb->prefix=$prefix;
    foreach ([$shortcutKey=>$oldShortcuts,'pnpm_folio_dispatch_drafts'=>$oldDispatchDrafts,'pnpm_courier_schema'=>$oldCourier,'pnpm_registry_schema'=>$oldRegistry] as $key=>$value) {
        if ($value===null) delete_option($key); else update_option($key,$value,false);
    }
    $GLOBALS['current_user']=$oldUser;
}
