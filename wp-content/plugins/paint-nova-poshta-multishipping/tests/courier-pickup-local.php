<?php
/** Synthetic local fixtures; bootstrap blocks all HTTP/mail before WordPress loads. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='local' || PNPM_NOVA_POSHTA_API_KEY!=='synthetic-test-key') throw new RuntimeException('Intercepted local CLI only');
use Paint\NovaPoshta\Infrastructure\{ApiClient,ApiRequestThrottle,CourierPickup,CourierStorage,CourierQueue,ManagerPreparation,ShipmentLifecycle,ShipmentRepository};
$checks=0;
$check=static function($ok,$name) use (&$checks) { if (!$ok) throw new RuntimeException($name); ++$checks; };
$reject=static function($fn,$name) use ($check) { try { $fn(); } catch (RuntimeException $e) { $check(true,$name); return; } throw new RuntimeException('Expected rejection: '.$name); };
$refs=[]; foreach(range(1,9) as $n) $refs[$n]=sprintf('00000000-0000-0000-0000-%012d',$n);
$terms=get_terms(['taxonomy'=>'location','hide_empty'=>false]); if (is_wp_error($terms) || !$terms) throw new RuntimeException('Fixture location needed');
$location=(int)$terms[0]->term_id;
$mapping=['enabled'=>'yes','sender_type'=>'doors','city_ref'=>$refs[1],'counterparty_ref'=>$refs[2],'contact_ref'=>$refs[3],'sender_address_ref'=>$refs[4],'phone'=>'380000000000','customer_label'=>'Synthetic pickup','sender_address_label'=>'Fixture pickup address'];
add_filter('pre_option_pnpm_location_mappings',static fn()=>[$location=>$mapping]);
$writeEnabled=true; add_filter('pre_option_pnpm_settings',static function() use (&$writeEnabled) { return ['writes_enabled'=>$writeEnabled?'yes':'no']; });
$enrolled=false; $noWait=new class extends ApiRequestThrottle { public function run(string $key,callable $request) { return $request(); } };
$api=new ApiClient($noWait); $s=new CourierPickup($api); $lifecycle=new ShipmentLifecycle($api); $prep=new ManagerPreparation();
add_filter('pre_option_pnpm_courier_enrollment',static function() use (&$enrolled,$api,$refs) { return $enrolled?[$refs[2]=>['account'=>$api->accountFingerprint()]]:[]; });
$old=$GLOBALS['current_user']; $manager=new WP_User();$manager->ID=PHP_INT_MAX;$manager->allcaps=['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true,'manage_options'=>true];$GLOBALS['current_user']=$manager;
$mode='ok';$writes=[];$calls=[];$person=[];$ttn=22000000000100;$callNo=100;$attached=[];$addressValid=true;
add_filter('pre_http_request',static function($pre,$args,$url) use (&$mode,&$writes,&$calls,&$person,&$ttn,&$callNo,&$attached,&$addressValid,$refs) {
    if ($url!=='https://api.novaposhta.ua/v2.0/json/') return new WP_Error('fixture_blocked','All other HTTP blocked');
    $p=json_decode($args['body'],true);unset($p['apiKey']);$calls[]=$p;$m=$p['calledMethod'];$prop=$p['methodProperties'];$data=[];
    if (in_array($m,['save','saveCourierCall','insertDocuments'],true)) $writes[]=$p;
    if ($m==='getCounterparties') $data=[['Ref'=>$refs[2],'Description'=>'Synthetic sender']];
    elseif ($m==='getCounterpartyAddresses') $data=$addressValid?[['Ref'=>$refs[4],'CityRef'=>$refs[1],'Description'=>'Fixture pickup address']]:[];
    elseif ($m==='getCounterpartyContactPersons') $data=$prop['Ref']===$refs[2]?[['Ref'=>$refs[3],'Phones'=>'380000000000']]:[['Ref'=>$refs[7],'Phones'=>$person['Phone']]+$person];
    elseif ($m==='getWarehouses') $data=[['Ref'=>$refs[5],'CityRef'=>$refs[1],'Description'=>'Fixture destination','Number'=>'1','CategoryOfWarehouse'=>'Branch','WarehouseStatus'=>'Working','PlaceMaxWeightAllowed'=>30,'TotalMaxWeightAllowed'=>30]];
    elseif ($m==='getDocumentPrice') $data=[['Cost'=>100]];
    elseif ($m==='save' && $p['modelName']==='CounterpartyGeneral') { $person=$prop;$data=[['Ref'=>$refs[6],'ContactPerson'=>['success'=>true,'data'=>[['Ref'=>$refs[7]]+$person]]]]; }
    elseif ($m==='save') $data=[['Ref'=>sprintf('00000000-0000-0000-0000-%012d',++$ttn - 22000000000000),'IntDocNumber'=>(string)$ttn,'CostOnSite'=>100]];
    elseif ($m==='getPickupTimeIntervals') $data=$mode==='no_slots'?[]:[['Number'=>'CityPickingTimeInterval3','Start'=>'08:00','End'=>'18:00','BoundaryTime'=>'15:00']];
    elseif ($m==='saveCourierCall') {
        if ($mode==='create_timeout') return new WP_Error('timeout','Synthetic timeout');
        if ($mode==='create_reject') return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>false,'errors'=>['Synthetic rejection'],'data'=>[]])];
        $data=[['Barcode'=>'102-'.str_pad((string)++$callNo,8,'0',STR_PAD_LEFT)]];
        if ($mode==='create_warning') return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>true,'warnings'=>['Synthetic ambiguous result'],'data'=>$data])];
    } elseif ($m==='insertDocuments') {
        $attached[$prop['Number']]=$prop['LinkedDocuments'];
        if ($mode==='insert_timeout') return new WP_Error('timeout','Synthetic timeout after write');
        if ($mode==='partial') $attached[$prop['Number']]=array_slice($prop['LinkedDocuments'],0,1);
        $data=[['Barcode'=>$prop['Number'],'succeeded'=>$attached[$prop['Number']]]];
    } elseif ($m==='getOrdersListCourierCall') {
        // Associative decoding loses the distinction between [] and {}.
        $props=json_decode($args['body'])->methodProperties ?? null;
        if (!is_object($props) || (array)$props!==[]) throw new LogicException('Expected an empty JSON object for courier history');
        if ($mode==='bad_properties') return ['response'=>['code'=>200],'body'=>wp_json_encode(['success'=>false,'warnings'=>['Invalid method properties'],'data'=>[]])];
        foreach($attached as $number=>$docs) $data[]=['Number'=>$number,'Status'=>'ReadyToDone','StatusDescription'=>'Готово до виконання',
            'PreferredDeliveryDate'=>'15.12.2026','TimeIntervalDescription'=>'15:00 - 17:00','Ref'=>$refs[9]];
        if ($mode==='old_list') $data=[];
        if ($mode==='duplicate_call') $data[]=$data[0];
        $total=count($data);
    } elseif ($m==='getEWTemplateList') {
        if ($prop['Page']==='1') foreach($attached[$prop['PickupNumber']] ?? [] as $number) $data[]=['IntDocNumber'=>$number];
        $total=count($attached[$prop['PickupNumber']]);
        if ($mode==='foreign_pickup' && $data) $data[0]['PickupNumber']='102-99999';
        if ($mode==='short_list' || ($mode==='changed_total' && $prop['Page']==='2')) ++$total;
        if ($mode==='repeat_page') $data=[['IntDocNumber'=>$attached[$prop['PickupNumber']][0]]];
    } else throw new RuntimeException('Unexpected method: '.$m);
    $response=['success'=>true,'data'=>$data,'errors'=>[],'warnings'=>[]];
    if (isset($total)) $response['info']=['totalCount'=>$total];
    if ($mode==='call_warning') $response['warnings'][]='Partial results';
    return ['response'=>['code'=>200],'body'=>wp_json_encode($response)];
},PHP_INT_MAX,3);
$orders=[];$callIds=[];$tokens=[];$shipments=[];
$names=['FirstName'=>'Тест','LastName'=>'Кур’єр','MiddleName'=>''];
$make=static function() use (&$orders,&$shipments,$location,$refs,$prep,$lifecycle,$names,&$tokens) {
    $o=new WC_Order();$o->set_currency('UAH');$o->set_shipping_first_name($names['FirstName']);$o->set_shipping_last_name($names['LastName']);$o->set_shipping_phone('380000000000');
    $o->update_meta_data('_pnpm_recipient',['city_ref'=>$refs[1],'city_label'=>'Fixture city','point_ref'=>$refs[5],'point_label'=>'Fixture destination','delivery_type'=>'branch']);
    $item=new WC_Order_Item_Product();$item->set_name('Courier fixture goods');$item->set_quantity(1);$item->set_subtotal(100);$item->set_total(100);$item->add_meta_data('_slw_data',[$location=>['quantity_subtracted'=>1]]);$o->add_item($item);$o->set_total(100);$o->save();$orders[]=$o;
    // Classic Woo assigns the modification timestamp only on reload.
    $ctx=$prep->context(wc_get_order($o->get_id()));$prep->save($o->get_id(),['revision'=>$ctx['revision'],'agreed'=>'1','recipient'=>$ctx['recipient'],'cod_settings'=>['enabled'=>false],'groups'=>[$location=>['handover'=>'doors','payer'=>'Recipient','boxes'=>[['weight'=>1.5,'length'=>20,'width'=>15,'height'=>10]]]]]);
    $row=(new ShipmentRepository())->findByOrder($o->get_id())[0];$shipments[]=(int)$row['id'];
    return [$o,(int)$row['id']];
};
$createShipment=static function() use ($make,$lifecycle,$names,&$tokens,$check) {
    [$o,$id]=$make();$p=$lifecycle->preview($o->get_id(),$id,$names);$tokens[]='pnpm_create_'.$p['token'];
    $lifecycle->create($o->get_id(),$id,$p['token']);
    return $id;
};
$tomorrow=wp_date('Y-m-d',time()+86400,new DateTimeZone('Europe/Kyiv'));
$preview=static function($ids,$offset=0) use ($s,$tomorrow,&$tokens) {
    $date=(new DateTimeImmutable($tomorrow))->modify('+'.$offset.' days')->format('Y-m-d');
    $p=$s->preview($ids,$date,'CityPickingTimeInterval3',(string)(count($ids)*1.5));$tokens[]='pnpm_pickup_'.$p['token'];return $p;
};
try {
    CourierStorage::install();$check(CourierStorage::ready(),'Schema ready');
    [$o,$id]=$make();$reject(fn()=>$lifecycle->preview($o->get_id(),$id,$names),'Missing enrollment blocks address TTN');
    $check(!$writes,'No calls without enrollment');$enrolled=true;
    $addressValid=false;$reject(fn()=>$lifecycle->preview($o->get_id(),$id,$names),'Unowned address rejected');$addressValid=true;
    $p=$lifecycle->preview($o->get_id(),$id,$names);$tokens[]='pnpm_create_'.$p['token'];$lifecycle->create($o->get_id(),$id,$p['token']);
    $carrier=end($writes);$check($carrier['calledMethod']==='save' && $carrier['methodProperties']['ServiceType']==='DoorsWarehouse' && $carrier['methodProperties']['SenderAddress']===$refs[4],'Address-origin TTN payload');
    $check(count($writes)===2,'Creating TTN does not call courier');
    $id2=$createShipment();$ids=[$id,$id2];
    $check(count($s->selection($ids)['ttns'])===2,'Two created TTNs eligible');
    $slots=$s->intervals($ids,$tomorrow);$check(count($slots)===1 && $slots[0]['number']==='CityPickingTimeInterval3','Official interval contract');
    $reject(fn()=>$s->preview($ids,$tomorrow,'invented','3'),'Unlisted interval rejected');
    $reject(fn()=>$s->preview($ids,$tomorrow,'CityPickingTimeInterval3','2'),'Underweight rejected');
    $reject(fn()=>$s->preview($ids,'2000-01-01','CityPickingTimeInterval3','3'),'Past date rejected');
    $p=$preview($ids);$before=count($writes);$writeEnabled=false;$reject(fn()=>$s->create($p['token']),'Write-disabled create blocked');$writeEnabled=true;
    $check(count($writes)===$before,'Gate blocks remote calls');
    $expired=$preview($ids);$cache=get_transient('pnpm_pickup_'.$expired['token']);$cache['expires']=time()-1;set_transient('pnpm_pickup_'.$expired['token'],$cache,300);
    $reject(fn()=>$s->create($expired['token']),'Expired preview rejected');
    $changed=$preview($ids);$cache=get_transient('pnpm_pickup_'.$changed['token']);$cache['selection']['hash']=str_repeat('0',64);set_transient('pnpm_pickup_'.$changed['token'],$cache,300);
    $reject(fn()=>$s->create($changed['token']),'Changed shipment snapshot rejected');
    $foreign=$preview($ids);$cache=get_transient('pnpm_pickup_'.$foreign['token']);$cache['account']=str_repeat('0',64);set_transient('pnpm_pickup_'.$foreign['token'],$cache,300);
    $reject(fn()=>$s->create($foreign['token']),'Changed API account rejected');
    $check(count($writes)===$before,'Invalid previews make no writes');
    $row=$s->create($p['token']);$callIds[]=(int)$row['id'];$check($row['status']==='documents_added','Call plus all documents confirmed');
    $check(count($writes)===$before+2,'Exactly two pickup writes');
    $last=array_slice($writes,-2);$check(array_keys($last[0]['methodProperties'])===['ContactSenderRef','PreferredDeliveryDate','PlanedWeight','TimeInterval','CounterpartySender','AddressSenderRef'],'Exact create contract fields');
    $check(count($last[1]['methodProperties']['LinkedDocuments'])===2 && $last[1]['methodProperties']['Number']===$row['barcode'],'TTN numbers added as one batch');
    $s->create($p['token']);$check(count($writes)===$before+2,'Double submit idempotent');
    $reject(fn()=>$preview($ids),'Members cannot join another call');
    $new=$createShipment();$reject(fn()=>$preview([$new]),'Same address interval with different TTNs rejected');
    $checked=$s->refresh((int)$row['id']);$r=json_decode($checked['response_snapshot'],true);$check($r['read']['matches']===true && $r['read']['call']['Status']==='ReadyToDone','Fresh carrier membership and status');
    $history=new ReflectionMethod(Paint\NovaPoshta\Admin\CourierPage::class,'historyResult');
    $planned=$history->invoke(null,$row);
    $reported=$history->invoke(null,$checked);
    $check(str_ends_with($planned['pickup'],(new DateTimeImmutable($tomorrow))->format('d.m.Y').' · 08:00–18:00'),'Requested local window before verification');
    $check(str_ends_with($reported['pickup'],'15.12.2026 · 15:00–17:00') && in_array($planned['pickup'],$reported['lines'],true),'Changed carrier window and original booking both visible');
    $same=$r;
    $same['read']['call']['PreferredDeliveryDate']=(new DateTimeImmutable($tomorrow))->format('d.m.Y');
    $same['read']['call']['TimeIntervalDescription']='08:00 - 18:00';
    $equal=$history->invoke(null,['response_snapshot'=>wp_json_encode($same)]+$checked);
    $check(!in_array($planned['pickup'],$equal['lines'],true) && $equal['pickup']!==$planned['pickup'],'Matching interval displayed once with carrier attribution');
    foreach (['','09:00 - 26:00','<script>','17:00 - 15:00',null] as $invalid) {
        $partial=$r;
        $partial['read']['call']['TimeIntervalDescription']=$invalid;
        $fallback=$history->invoke(null,['response_snapshot'=>wp_json_encode($partial)]+$checked);
        $check($fallback['pickup']===$planned['pickup'],'Incomplete response keeps original date and time together');
    }
    $writesBeforeRefresh=count($writes);
    foreach (['bad_properties'=>false,'call_warning'=>false,'duplicate_call'=>false,
              'short_list'=>true,'repeat_page'=>true,'foreign_pickup'=>true,'changed_total'=>true] as $mode=>$docsFailed) {
        try {
            $s->refresh((int)$row['id']);
            throw new LogicException('Incomplete refresh accepted for '.$mode);
        } catch (RuntimeException $error) {
            $message=$docsFailed?'Could not verify the full TTN list. Check again later. Do not book a second pickup.'
                :'Could not verify the pickup status. Check again later. Do not book a second pickup.';
            $check($error->getMessage()===__($message,'paint-nova-poshta-multishipping'),'Specific refresh error for '.$mode);
        }
        $check(CourierStorage::record((int)$row['id'])['response_snapshot']===$checked['response_snapshot']
            && count($writes)===$writesBeforeRefresh,'Keep last check and never rebook for '.$mode);
    }
    $mode='old_list';$checked=$s->refresh((int)$row['id']);$r=json_decode($checked['response_snapshot'],true);$check($r['read']['call']===null && $r['read']['matches'],'Missing seven-day list does not erase membership');$mode='ok';
    $check($history->invoke(null,$checked)['pickup']===$planned['pickup'],'Seven-day list gap retains labelled booking window');
    foreach(['create_timeout','create_reject','insert_timeout','partial','create_warning'] as $i=>$failure) {
        $a=$createShipment();$b=$createShipment();$p=$preview([$a,$b],$i+1);$mode=$failure;$before=count($writes);
        $row=$s->create($p['token']);$callIds[]=(int)$row['id'];$check($row['status']!=='documents_added',$failure.' is not success');
        if ($failure==='create_warning') $check(CourierPickup::number($row['barcode']),'Ambiguous create preserves number for reconciliation');
        $s->create($p['token']);$check(count($writes)===$before+(str_starts_with($failure,'create_')?1:2),$failure.' not retried');
        $reject(fn()=>$preview([$a,$b],$i+7),$failure.' reserves members');
        if ($failure==='insert_timeout' || $failure==='partial') {
            $mode='ok';$checked=$s->refresh((int)$row['id']);$r=json_decode($checked['response_snapshot'],true);
            $check($r['read']['matches']===($failure==='insert_timeout'),'Read reconciles '.$failure);
        }
        $mode='ok';
    }
    $manager->allcaps=[];$reject(fn()=>$s->intervals([$new],$tomorrow),'Capability checks');$manager->allcaps=['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true,'manage_options'=>true];
    $before=count($writes);foreach(['saveCourierCall','insertDocuments','updateCourierCall','deleteCourierCall','removeDocuments','unknownFutureMutation'] as $method) $check(is_wp_error($api->call('CarCallGeneral',$method,[])),'Fail-closed write gate '.$method);
    $check(count($writes)===$before,'No write bypass');
    $check(!CourierPickup::insertConfirmed(['success'=>true,'data'=>[['Barcode'=>'102-1','succeeded'=>['22000000000001']]]],'102-2',['22000000000001']),'Wrong barcode blocked');
    $check(!CourierPickup::insertConfirmed(['success'=>true,'data'=>[['Barcode'=>'102-1','succeeded'=>['22000000000001','22000000000001']]]],'102-1',['22000000000001']),'Duplicate success rows blocked');
    if ($dir=getenv('PNPM_COURIER_FIXTURE_DIR')) {
        if (!is_dir($dir)) mkdir($dir,0700,true);
        switch_to_locale('uk');load_textdomain('paint-nova-poshta-multishipping',dirname(__DIR__).'/languages/paint-nova-poshta-multishipping-uk.mo');
        ob_start();(new Paint\NovaPoshta\Admin\CourierPage())->render();$html=ob_get_clean();restore_previous_locale();
        file_put_contents($dir.'/courier-full.html','<!doctype html><html lang="uk"><meta charset="utf-8"><style>body{font:16px/1.5 system-ui;background:#f0f0f1;margin:24px}.card{background:white;border:1px solid #ccc;padding:20px;margin:16px 0}table{width:100%;text-align:left}th,td{padding:10px}button,input,select{font:inherit;padding:6px}a{color:#3858e9}</style>'.$html.'</html>');
        $check(str_contains($html,'class="pnpm-courier-time"') && str_contains($html,'15.12.2026 · 15:00–17:00')
            && str_contains($html,'08:00–18:00'),'Both pickup sources rendered in history');
        $check(str_contains($html,'pnpm-courier-select') && str_contains($html,'data-courier-command="refresh"'),'Ready selection and durable history rendered');
    }
    echo "Courier pickup: $checks checks passed; no real HTTP/mail\n";
} finally {
    global $wpdb;
    foreach($tokens as $token) delete_transient($token);
    foreach($callIds as $id) foreach(['events','members','calls'] as $suffix) $wpdb->delete($wpdb->prefix.'pnpm_courier_'.$suffix,[$suffix==='calls'?'id':'call_id'=>$id]);
    foreach($shipments as $id) foreach(['pnpm_shipment_events','pnpm_shipment_items','pnpm_shipments'] as $table) $wpdb->delete($wpdb->prefix.$table,[$table==='pnpm_shipments'?'id':'shipment_id'=>$id]);
    foreach($orders as $o) $o->delete(true);
    delete_transient('pnpm_sender_directory_v1');$GLOBALS['current_user']=$old;
}
