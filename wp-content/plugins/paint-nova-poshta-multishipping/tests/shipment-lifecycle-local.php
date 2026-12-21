<?php
/** Local synthetic fixtures only. Every HTTP request and email is intercepted before transport. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='local') throw new RuntimeException('Local CLI only');
use Paint\NovaPoshta\Infrastructure\ManagerPreparation;
use Paint\NovaPoshta\Infrastructure\ShipmentLifecycle;
use Paint\NovaPoshta\Infrastructure\ShipmentRepository;
use Paint\NovaPoshta\Infrastructure\RecipientIdentity;
$checks=0;
$check=static function ($ok,$name) use (&$checks) { if (!$ok) throw new RuntimeException($name); $checks++; };
$reject=static function ($work,$name) use ($check) { try {$work();} catch (RuntimeException $e) {$check(true,$name);return;} throw new RuntimeException('Expected rejection: '.$name); };
$refs=[]; foreach (range(1,9) as $i) $refs[$i]=sprintf('00000000-0000-0000-0000-%012d',$i);
$terms=get_terms(['taxonomy'=>'location','hide_empty'=>false]);
if (is_wp_error($terms) || count($terms)<2) throw new RuntimeException('Two fixture locations required');
$locations=[(int)$terms[0]->term_id,(int)$terms[1]->term_id];
$mapping=['enabled'=>'yes','sender_type'=>'warehouse','city_ref'=>$refs[1],'counterparty_ref'=>$refs[2],
    'contact_ref'=>$refs[3],'sender_address_ref'=>$refs[4],'handover_warehouse_ref'=>$refs[4],
    'phone'=>'380000000000','customer_label'=>'Fixture warehouse','handover_warehouse_label'=>'Fixture origin'];
$enabled=true; $mode='success'; $writes=0; $mails=[]; $requests=[]; $pdfMode='pdf'; $lastPerson=[];
add_filter('pre_option_pnpm_location_mappings',static fn()=>array_fill_keys($locations,$mapping));
add_filter('pre_option_pnpm_settings',static function () use (&$enabled) {return ['writes_enabled'=>$enabled?'yes':'no'];});
if (!defined('PNPM_ALLOW_REAL_TTN')) define('PNPM_ALLOW_REAL_TTN',true);
if (!defined('PNPM_NOVA_POSHTA_API_KEY')) define('PNPM_NOVA_POSHTA_API_KEY','synthetic-test-key');
add_filter('pre_wp_mail',static function ($result,$args) use (&$mails) {$mails[]=$args;return true;},PHP_INT_MAX,2);
add_filter('pre_http_request',static function ($pre,$args,$url) use (&$writes,&$mode,&$requests,&$pdfMode,&$lastPerson,$refs) {
    if (str_starts_with($url,'https://my.novaposhta.ua/orders/')) {
        if (($args['redirection'] ?? null)!==0 || ($args['limit_response_size'] ?? 0)!==10485761) throw new RuntimeException('Unsafe PDF options');
        return ['response'=>['code'=>200],'headers'=>['content-type'=>$pdfMode==='pdf'?'application/pdf':'text/html'],'body'=>$pdfMode==='pdf'?"%PDF-1.4\nsynthetic fixture":'<html>invalid</html>'];
    }
    if ($url!=='https://api.novaposhta.ua/v2.0/json/') return new WP_Error('blocked','All non-NP HTTP blocked');
    $p=json_decode($args['body'],true); unset($p['apiKey']); $requests[]=$p;
    $m=$p['calledMethod']; $data=[];
    if ($m==='getWarehouses' && in_array($mode,['read_limited','read_limit_once'],true)) {
        if ($mode==='read_limit_once') $mode='success';
        return ['response'=>['code'=>200],'body'=>json_encode(['success'=>false,'errors'=>['To many requests'],'errorCodes'=>['20000401501']])];
    }
    if ($m==='getCounterparties') $data=$mode==='empty_sender_directory'?[]:[['Ref'=>$refs[2],'Description'=>'Fixture sender']];
    elseif ($m==='getCounterpartyAddresses') $data=[['Ref'=>$refs[4],'CityRef'=>$refs[1]]];
    elseif ($m==='getCounterpartyContactPersons') {
        if ($p['methodProperties']['Ref']===$refs[2]) $data=[['Ref'=>$mode==='stale_sender'?$refs[8]:$refs[3],'Phones'=>$mode==='stale_sender_phone'?'380000000001':'380000000000']];
        else {
            if ($mode==='contact_unavailable') return new WP_Error('timeout','Synthetic contact timeout');
            $person=$lastPerson;$person['Phones']=$person['Phone'];unset($person['Phone']);
            if ($mode==='identity_mismatch') $person['LastName']='Інший';
            if ($mode==='identity_missing') unset($person['Phones']);
            if ($mode==='phone_mismatch') $person['Phones']='380000000001';
            $data=[['Ref'=>$refs[7]]+$person];
            if ($mode==='contact_duplicate') $data[]=$data[0];
            if ($mode==='contact_absent') $data=[];
            if (in_array($mode,['contact_page_two','contact_page_limit'],true) && ($p['methodProperties']['Page']===1 || $mode==='contact_page_limit')) {
                $data=array_fill(0,100,['Ref'=>$refs[8]]+$person);
            }
        }
    }
    elseif ($m==='getWarehouses') {
        $ref=$p['methodProperties']['Ref'];
        $data=[['Ref'=>$ref,'CityRef'=>$refs[1],'Description'=>$ref===$refs[9]?'Other branch':($ref===$refs[4]?'Fixture origin':'Fixture locker'),'Number'=>'1',
            'CategoryOfWarehouse'=>in_array($ref,[$refs[4],$refs[9]],true)?'Branch':'Postomat','WarehouseStatus'=>'Working','PlaceMaxWeightAllowed'=>20,'TotalMaxWeightAllowed'=>20,
            'MaxDeclaredCost'=>29000,'ReceivingLimitationsOnDimensions'=>['Length'=>60,'Width'=>40,'Height'=>30],'SendingLimitationsOnDimensions'=>['Length'=>120,'Width'=>120,'Height'=>120]]];
    } elseif ($m==='getDocumentPrice') $data=[['Cost'=>'80.00']];
    elseif ($m==='save') {
        $writes++;
        if ($mode==='write_limited') return ['response'=>['code'=>429],'body'=>'{}'];
        if ($mode==='recipient_rejected' && $p['modelName']==='CounterpartyGeneral') {
            return ['response'=>['code'=>200],'body'=>json_encode(['success'=>false,'errors'=>['Phone is invalid: PRIVATE_DATA']])];
        }
        if ($p['modelName']==='CounterpartyGeneral') {
            if ($mode==='contact_rejected') return ['response'=>['code'=>200],'body'=>json_encode(['success'=>true,'data'=>[['Ref'=>$refs[6],'ContactPerson'=>[['success'=>false,'errors'=>['Phone is invalid: PRIVATE_DATA']]]]]])];
            $lastPerson=$p['methodProperties'];$person=$lastPerson;
            // Official save shape: no Phone/Phones. Verification must use the directory.
            unset($person['Phone']);
            $data=[['Ref'=>$refs[6],'ContactPerson'=>['success'=>true,'data'=>[['Ref'=>$refs[7]]+$person]]]];
        }
        elseif ($mode==='timeout') return new WP_Error('timeout','Synthetic timeout');
        elseif ($mode==='rejected') return ['response'=>['code'=>200],'body'=>json_encode(['success'=>false,'data'=>[],'errors'=>['ContactSender is not selected PRIVATE_DATA'],'errorCodes'=>['12345678901','bad-PRIVATE_DATA']])];
        else $data=[['Ref'=>sprintf('00000000-0000-0000-0000-%012d',100+$writes),'IntDocNumber'=>str_pad((string)(100+$writes),14,'2',STR_PAD_LEFT),'CostOnSite'=>'80','EstimatedDeliveryDate'=>'20.10.2026']];
    } else throw new RuntimeException('Unexpected carrier method: '.$m);
    return ['response'=>['code'=>200],'body'=>json_encode(['success'=>true,'data'=>$data,'errors'=>[],'warnings'=>$m==='save'?['synthetic warning']:[]])];
},PHP_INT_MAX,3);
$old=$GLOBALS['current_user']; $manager=new WP_User();$manager->ID=PHP_INT_MAX;$manager->allcaps=['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true,'manage_options'=>true];$GLOBALS['current_user']=$manager;
$noWait=new class extends Paint\NovaPoshta\Infrastructure\ApiRequestThrottle {
    public function run(string $key, callable $request) { return $request(); }
};
$orders=[]; $tokens=[]; $customerId=0; $service=new ShipmentLifecycle(new Paint\NovaPoshta\Infrastructure\ApiClient($noWait)); $prep=new ManagerPreparation();
$names=['FirstName'=>'Тест','LastName'=>'Приклад','MiddleName'=>'Тестович'];
$make=static function ($two=false, $cod=null, $payment='bacs', $discounted=false) use (&$orders,$locations,$refs,$prep) {
    $order=new WC_Order();$order->set_currency('UAH');$order->set_payment_method($payment);$order->set_billing_email('np-fixture@example.invalid');
    $order->set_shipping_first_name('Тест');$order->set_shipping_last_name('Приклад');$order->set_shipping_phone('380000000000');
    $order->update_meta_data('_pnpm_recipient',['city_ref'=>$refs[1],'city_label'=>'Fixture city','point_ref'=>$refs[5],'point_label'=>'Fixture locker','delivery_type'=>'parcel_locker']);
    $item=new WC_Order_Item_Product();$item->set_name('Fixture goods');$item->set_quantity($two?2:1);$item->set_subtotal($two?200:100);$item->set_total($discounted?'199.99':($two?200:100));
    $alloc=[$locations[0]=>['quantity_subtracted'=>1]];if($two)$alloc[$locations[1]]=['quantity_subtracted'=>1];$item->add_meta_data('_slw_data',$alloc);$order->add_item($item);$order->set_total($discounted?'199.99':($two?200:100));$order->save();$orders[]=$order;
    $order=wc_get_order($order->get_id());
    $context=$prep->context($order);$input=['revision'=>$context['revision'],'agreed'=>'1','recipient'=>$context['recipient'],'cod_settings'=>$cod ?? ['enabled'=>false],'groups'=>[]];
    foreach ($context['groups'] as $id=>$group)$input['groups'][$id]=['payer'=>'Recipient','boxes'=>[['weight'=>0.1,'length'=>18,'width'=>2,'height'=>3]]];
    $prep->save($order->get_id(),$input);
    return $order;
};
try {
    $withoutMiddle=['FirstName'=>'Тест','LastName'=>'Приклад','MiddleName'=>''];
    $check(RecipientIdentity::names($withoutMiddle)===$withoutMiddle,'Empty patronymic accepted');
    $check(RecipientIdentity::names(['FirstName'=>'Тест','LastName'=>'Приклад'])===$withoutMiddle,'Absent patronymic serialized empty');
    foreach (['', '   ', str_repeat('А',37), '<script>', []] as $bad) {
        $reject(fn()=>RecipientIdentity::names(['FirstName'=>$bad,'LastName'=>'Приклад']),'Invalid mandatory name');
    }
    $reject(fn()=>RecipientIdentity::names(['FirstName'=>'Тест','LastName'=>'Приклад','MiddleName'=>[]]),'Invalid optional value');
    $suggest=new WC_Order();$suggest->set_shipping_first_name('Тест');$suggest->set_shipping_last_name('Приклад');$suggest->set_shipping_phone('+38 (000) 000-00-00');
    $saved=['name'=>'Приклад Тест','phone'=>'380000000000'];
    $check(RecipientIdentity::defaults($suggest,$saved)===$withoutMiddle,'Structured order names with normalized phone, surname-first snapshot');
    $empty=['FirstName'=>'','LastName'=>'','MiddleName'=>''];
    $check(RecipientIdentity::defaults($suggest,['name'=>'Інший Тест','phone'=>$saved['phone']])===$empty,'Never replace different recipient');
    $check(RecipientIdentity::defaults($suggest,['name'=>$saved['name'],'phone'=>'380000000001'])===$empty,'Never fill on mismatched phone');
    $suggest->set_shipping_first_name('');$suggest->set_shipping_last_name('');
    $suggest->set_billing_first_name('Тест');$suggest->set_billing_last_name('Приклад');$suggest->set_billing_phone('0000000000');
    $check(RecipientIdentity::defaults($suggest,$saved)===$withoutMiddle,'Billing fallback with matching identity');
    $customer=new WC_Customer();$customer->set_username('np-identity-fixture-'.wp_generate_uuid4());
    $customer->set_email('np-identity-'.wp_generate_uuid4().'@example.invalid');
    $customer->set_billing_first_name('Тест');$customer->set_billing_last_name('Приклад');$customer->set_billing_phone($saved['phone']);
    $customerId=$customer->save();$suggest=new WC_Order();$suggest->set_customer_id($customerId);
    $check(RecipientIdentity::defaults($suggest,$saved)===$withoutMiddle,'Customer-card fallback');
    $check(RecipientIdentity::defaults($suggest,['name'=>'Інший Тест','phone'=>$saved['phone']])===$empty,'Customer card cannot override another recipient');
    $check((new WC_Customer($customerId))->get_billing_last_name()==='Приклад','Suggestions do not modify customer card');
    $order=$make(true);$rows=(new ShipmentRepository())->findByOrder($order->get_id());$id=(int)$rows[0]['id'];$oid=$order->get_id();
    ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render($order);$draftPanel=ob_get_clean();
    $check(str_contains($draftPanel,'data-person="FirstName" value="Тест"') && str_contains($draftPanel,'data-person="LastName" value="Приклад"'),'Rendered automatic suggestions');
    $reject(fn()=>$service->row($oid+100000,$id),'Cross-order access');
    $manager->allcaps=[];$reject(fn()=>$service->row($oid,$id),'Permission denied');$manager->allcaps=['manage_woocommerce'=>true,'manage_pnpm_shipments'=>true,'manage_options'=>true];
    $courierContext=$prep->context($order);
    $courierInput=['revision'=>$courierContext['revision'],'agreed'=>'1','recipient'=>$courierContext['recipient'],'cod_settings'=>['enabled'=>false],'groups'=>[]];
    foreach ($courierContext['groups'] as $loc=>$group) $courierInput['groups'][$loc]=['payer'=>$group['payer'],'boxes'=>$group['boxes'],'handover'=>'doors'];
    $courierContext=$prep->save($oid,$courierInput);
    $reject(fn()=>$service->preview($oid,$id,$withoutMiddle),'Courier drafts cannot create TTNs while courier API is unavailable');
    $check($writes===0,'Courier draft never triggers automatic address-origin pickup');
    $courierInput['revision']=$courierContext['revision'];
    foreach ($courierInput['groups'] as &$group) $group['handover']='warehouse'; unset($group);
    $first=(int)$rows[0]['location_id'];
    $other=(int)$rows[1]['location_id'];
    $courierInput['groups'][$first]['dispatch_ref']=$refs[7];
    $reject(fn()=>$prep->save($oid,$courierInput),'Locker cannot replace a dispatch branch');
    $courierInput['groups'][$first]['dispatch_ref']=$refs[9];
    $after=$prep->save($oid,$courierInput);
    $check($after['groups'][$first]['sender']['handover_warehouse_ref']===$refs[9]
        && $after['groups'][$other]['sender']['handover_warehouse_ref']===$refs[4],'Independent warehouse dispatch in saved drafts');
    $mode='empty_sender_directory';
    try { $service->preview($oid,$id,$withoutMiddle); throw new LogicException('Expected an empty sender directory'); }
    catch (Paint\NovaPoshta\Infrastructure\SenderContactMismatch $e) {
        $check($e->getMessage()===__('No sender was found for this Nova Poshta business account.','paint-nova-poshta-multishipping'),'No business sender distinguished from a missing contact');
    }
    foreach (['stale_sender','stale_sender_phone'] as $mode) {
        try { $service->preview($oid,$id,$withoutMiddle); throw new LogicException('Expected stale sender rejection'); }
        catch (Paint\NovaPoshta\Infrastructure\SenderContactMismatch $e) {
            $expected = $mode === 'stale_sender'
                ? __('The saved warehouse contact is missing from the Nova Poshta sender directory. Select the current contact in sender settings, verify the phone, save and check this shipment again.', 'paint-nova-poshta-multishipping')
                : __('The saved contact exists, but its Nova Poshta phone list does not contain the warehouse sender phone. Verify the contact and its phone in sender settings.', 'paint-nova-poshta-multishipping');
            $check($e->getMessage() === $expected, 'Actionable sender mismatch: ' . $mode);
        }
    }
    $check($writes===0 && $service->row($oid,$id)['status']==='manager_draft','Sender mismatch does not claim or write');
    $mode='success';
    $preview=$service->preview($oid,$id,$withoutMiddle);$tokens[]=$preview['token'];
    $check($preview['expires_in']>0 && $preview['expires_in']<=300,'Preview exposes bounded remaining lifetime');
    $check($writes===0,'Preview never mutates carrier');
    $check($preview['payload']['Cost']===100 && $preview['payload']['OptionsSeat'][0]['volumetricVolume']===0.000108,'Per-warehouse goods and cubic metres');
    $check($preview['estimate']===80.0,'Live estimate returned');
    $enabled=false;$reject(fn()=>$service->create($oid,$id,$preview['token']),'Write gate');$enabled=true;
    $beforeMail=count($mails);$result=$service->create($oid,$id,$preview['token']);
    $check(!empty($result['ttn']) && $writes===2,'One recipient write and one TTN write');
    $sentPerson=array_values(array_filter($requests,static fn($p)=>$p['modelName']==='CounterpartyGeneral' && $p['calledMethod']==='save'))[0]['methodProperties'];
    $firstDocument=array_values(array_filter($requests,static fn($p)=>isset($p['methodProperties']['SenderAddress']) && $p['calledMethod']==='save'))[0]['methodProperties'];
    $check($firstDocument['SenderAddress']===$refs[9],'Selected sender branch sent on the TTN');
    $check($sentPerson['MiddleName']==='','Blank patronymic reaches carrier unchanged');
    $check(count($mails)===$beforeMail,'Create does not notify');
    $check($service->create($oid,$id,$preview['token'])===$result && $writes===2,'Duplicate create returns saved result');
    $reject(fn()=>$prep->context(wc_get_order($oid)),'Preparation freezes after create');
    $check(str_starts_with($service->pdf($oid,$id,'a4'),'%PDF-'),'Server-side PDF');
    $check(str_starts_with($service->pdf($oid,$id,'document'),'%PDF-'),'Document PDF');
    $check(str_starts_with($service->pdf($oid,$id,'zebra'),'%PDF-'),'Zebra PDF');
    $pdfMode='html';$reject(fn()=>$service->pdf($oid,$id,'a4'),'Reject non-PDF');$pdfMode='pdf';
    $reject(fn()=>$service->pdf($oid,$id,'../../bad'),'Allowlisted format');
    $reject(fn()=>$service->email($oid,$id,hash('sha256','wrong@example.invalid')),'Stale notification destination');
    $hash=hash('sha256',$order->get_billing_email());
    $check($service->email($oid,$id,$hash)==='np_email_accepted','Mail acceptance persisted');
    $service->email($oid,$id,$hash);$check(count($mails)===$beforeMail+1,'Email deduplicated');
    $check(end($mails)['to']==='np-fixture@example.invalid' && str_contains(end($mails)['message'],$result['ttn']),'Mail to order customer with TTN');
    $second=(int)$rows[1]['id'];$p=$service->preview($oid,$second,$names);$tokens[]=$p['token'];$r=$service->create($oid,$second,$p['token']);
    $check(!empty($r['ttn']) && $r['ttn']!==$result['ttn'],'Second warehouse has separate TTN');
    $check(wc_get_order($oid)->get_status()==='pending','Order status not advanced');
    $mailOrder=$make();$mailId=(int)(new ShipmentRepository())->findByOrder($mailOrder->get_id())[0]['id'];
    $mp=$service->preview($mailOrder->get_id(),$mailId,$names);$tokens[]=$mp['token'];$service->create($mailOrder->get_id(),$mailId,$mp['token']);
    $failMail=static fn()=>false;add_filter('pre_wp_mail',$failMail,PHP_INT_MAX);
    try {
        $check($service->email($mailOrder->get_id(),$mailId,hash('sha256',$mailOrder->get_billing_email()))==='np_email_failed','Mail failure persisted');
        $sent=count($mails);$service->email($mailOrder->get_id(),$mailId,hash('sha256',$mailOrder->get_billing_email()));
        $check(count($mails)===$sent,'Failed email not retried');
    } finally {remove_filter('pre_wp_mail',$failMail,PHP_INT_MAX);}
    global $wpdb;
    // Both collection services use the exact saved amount; no payment or email is implied.
    foreach (['money_transfer','payment_control'] as $collectionService) {
        $settings=['enabled'=>true,'amount'=>'75.25','service'=>$collectionService,'fee_payer'=>'Sender'];
        $o=$make(false,$settings,'cod');$oid=$o->get_id();$row=(new ShipmentRepository())->findByOrder($oid)[0];$sid=(int)$row['id'];
        $p=$service->preview($oid,$sid,$names);$tokens[]=$p['token'];
        $check($p['cod_settings']['amount']==='75.25' && $p['payload']['Cost']===100,'COD and declared value stay separate');
        $codOrderId=$oid;$codPreview=$p;
        $beforeMail=count($mails);$beforeWrites=$writes;
        $service->create($oid,$sid,$p['token']);
        $sent=array_values(array_filter($requests,static fn($p)=>$p['modelName']==='InternetDocumentGeneral' && $p['calledMethod']==='save'));
        $payload=end($sent)['methodProperties'];
        if ($collectionService==='money_transfer') {
            $check($payload['BackwardDeliveryData']===[['PayerType'=>'Sender','CargoType'=>'Money','RedeliveryString'=>'75.25']] && !isset($payload['AfterpaymentOnGoodsCost']),'Money transfer contract and fee payer exactly saved');
        } else $check($payload['AfterpaymentOnGoodsCost']==='75.25' && !isset($payload['BackwardDeliveryData']),'Payment control never combined with money transfer');
        $check($writes===$beforeWrites+2 && count($mails)===$beforeMail && !wc_get_order($oid)->get_date_paid(),'COD create does not mark paid or notify');
        $saved=json_decode($service->row($oid,$sid)['request_snapshot'],true);
        $check($saved['carrier']===$payload && $saved['cod_settings']['amount']==='75.25','Immutable request retains exact COD');
        $check(str_starts_with($service->pdf($oid,$sid,'zebra'),'%PDF-') && str_starts_with($service->pdf($oid,$sid,'a4'),'%PDF-'),'Both label sizes available for COD TTN');
        ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render(wc_get_order($oid));$panel=ob_get_clean();
        $check(str_contains($panel,'75.25') && str_contains($panel,'pnpm_shipment_pdf'),'Created card shows saved collection and label actions');
    }
    // No real TTNs. An opt-in policy must result in two independent carrier payloads.
    $multiPolicy = static function () {
        $policy = \Paint\NovaPoshta\Domain\DeliveryPolicy::defaults();
        $policy['profiles']['retail']['cod']['multi_shipment'] = 'yes';
        return $policy;
    };
    $multiSettings = ['enabled'=>true, 'service'=>'money_transfer', 'amount'=>'199.99', 'fee_payer'=>'Recipient'];
    $reject(fn()=>$make(true, $multiSettings, 'cod', true), 'Multiple collections require the profile flag');
    add_filter('pre_option_pnpm_delivery_policy_v1', $multiPolicy);
    try {
        $reject(fn()=>$make(true, $multiSettings, 'bacs', true), 'No automatic collection for prepayment');
        $reject(fn()=>$make(true, ['amount'=>'199.98'] + $multiSettings, 'cod', true), 'Do not prorate an unexplained difference');
        foreach (['money_transfer','payment_control'] as $channel) {
            $o = $make(true, ['service'=>$channel] + $multiSettings, 'cod', true);
            $oid = $o->get_id();
            $multiRows = (new ShipmentRepository())->findByOrder($oid);
            $check(count($multiRows) === 2, 'One saved preparation per location');
            $review = $prep->context(wc_get_order($oid));
            $check($review['cod_settings']['amount'] === '199.99', 'Reopen with full balance, not first saved share');
            $check($review['parcel_amounts'] == [min($locations)=>10000, max($locations)=>9999], 'Stable cent tie-break');
            $total = 0;
            $numbers = [];
            foreach (array_reverse($multiRows) as $row) {
                $sid = (int)$row['id'];
                $expected = (int)$row['location_id'] === min($locations) ? '100.00' : '99.99';
                $preview = $service->preview($oid, $sid, $names);
                $tokens[] = $preview['token'];
                $check($preview['cod_settings']['amount'] === $expected, 'Manager reviews the specific parcel');
                $before = $writes;
                $created = $service->create($oid, $sid, $preview['token']);
                $check(!empty($created['ttn']) && !isset($numbers[$created['ttn']]), 'Independent synthetic TTN');
                $numbers[$created['ttn']] = true;
                $service->create($oid, $sid, $preview['token']);
                $check($writes === $before + 2, 'Repeated click does not reissue the TTN');
                $sent = array_values(array_filter($requests,static fn($p)=>$p['modelName']==='InternetDocumentGeneral' && $p['calledMethod']==='save'));
                $payload = end($sent)['methodProperties'];
                $charge = $payload['BackwardDeliveryData'][0]['RedeliveryString'] ?? $payload['AfterpaymentOnGoodsCost'] ?? null;
                $check($charge === $expected && isset($payload['BackwardDeliveryData']) === ($channel === 'money_transfer')
                    && isset($payload['AfterpaymentOnGoodsCost']) === ($channel === 'payment_control'), 'Only the reviewed share and one service in this TTN');
                $total += (int)round((float)$charge * 100);
                $service->email($oid, $sid, hash('sha256',$o->get_billing_email()));
                $check(str_contains(end($mails)['message'], $expected) && !str_contains(end($mails)['message'], '199.99'), 'Optional email states only this parcel charge');
            }
            $check($total === 19999 && !wc_get_order($oid)->get_date_paid(), 'Exactly the goods total and no implied payment');
        }
        $o = $make(true, $multiSettings, 'cod', true);
        $oid = $o->get_id();
        [$one,$two] = (new ShipmentRepository())->findByOrder($oid);
        $sid = (int)$one['id'];
        $preview = $service->preview($oid,$sid,$names);
        $tokens[] = $preview['token'];
        $before = $writes;
        $tampered = json_decode($two['request_snapshot'], true);
        $tampered['cod_settings']['amount'] = '199.99';
        $wpdb->update($wpdb->prefix.'pnpm_shipments', ['request_snapshot'=>wp_json_encode($tampered)], ['id'=>$two['id']]);
        $reject(fn()=>$service->preview($oid,$sid,$names),'A different parcel has an invalid share');
        $reject(fn()=>$service->create($oid,$sid,$preview['token']),'Changed sibling after preview');
        $check($writes === $before, 'No carrier write on mismatch');
        $wpdb->update($wpdb->prefix.'pnpm_shipments', ['request_snapshot'=>$two['request_snapshot']], ['id'=>$two['id']]);
    } finally { remove_filter('pre_option_pnpm_delivery_policy_v1', $multiPolicy); }
    $reject(fn()=>$service->preview($oid,$sid,$names),'Policy revoked before creation');
    $o=$make(false,['enabled'=>true,'amount'=>'75','service'=>'money_transfer','fee_payer'=>'Recipient'],'cod');
    $oid=$o->get_id();$sid=(int)(new ShipmentRepository())->findByOrder($oid)[0]['id'];
    $p=$service->preview($oid,$sid,$names);$tokens[]=$p['token'];$beforeWrites=$writes;
    $o->set_date_paid(time());$o->save();
    $reject(fn()=>$service->create($oid,$sid,$p['token']),'Payment received after preview stops collection');
    $check($writes===$beforeWrites,'Paid race never writes recipient or TTN');
    $o=$make();$oid=$o->get_id();$row=(new ShipmentRepository())->findByOrder($oid)[0];$sid=(int)$row['id'];
    $legacy=json_decode($row['request_snapshot'],true);unset($legacy['cod_settings']);
    $wpdb->update($wpdb->prefix.'pnpm_shipments',['request_snapshot'=>wp_json_encode($legacy)],['id'=>$sid]);
    $reject(fn()=>$service->preview($oid,$sid,$names),'Legacy preparation needs explicit COD review');
    foreach (['timeout','rejected','recipient_rejected','contact_rejected','write_limited'] as $next) {
    $o=$make();$row=(new ShipmentRepository())->findByOrder($o->get_id())[0];$sid=(int)$row['id'];$p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];$mode=$next;
        $expected = in_array($next, ['rejected','recipient_rejected'], true) ? 'rejected' : 'unknown';
        $check($service->create($o->get_id(),$sid,$p['token'])===[$expected=>true],$next.' fail closed');$n=$writes;
        $reject(fn()=>$service->create($o->get_id(),$sid,$p['token']),$next.' replay denied');
        $check($writes===$n,$next.' no retry');$mode='success';
        $locked=$service->row($o->get_id(),$sid);
        $stored = json_decode($locked['response_snapshot'], true);
        $failure = $stored['write_failure'];
        $check($locked['status']==='np_'.$expected && !str_contains($locked['response_snapshot'], 'PRIVATE_DATA'), 'Only safe diagnostics persisted');
        $check($failure['stage']===(in_array($next,['recipient_rejected','contact_rejected','write_limited'],true)?'recipient':'document'), 'Correct failure stage');
        $check($failure['reason']===match($next){'timeout'=>'connection','write_limited'=>'busy','contact_rejected'=>'contact_rejected',default=>'rejected'}, 'Correct cause');
        $message = Paint\NovaPoshta\Infrastructure\CarrierWriteFailure::message($failure);
        $check(str_contains(Paint\NovaPoshta\Admin\ShipmentLifecyclePanel::html($o),esc_html($message)), 'Reason visible after reload');
        if ($next==='rejected') {
            $check($failure['fields']===['ContactSender'] && $failure['codes']===['12345678901'] && $failure['validation']===['required'], 'Only reported field, reason and safe code retained');
            $check(isset($stored['recipient_refs']), 'Document rejection preserves recipient references');
        }
        $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,['Recipient'=>$refs[6],'ContactRecipient'=>$refs[7]],hash('sha256',wp_json_encode($locked)),true),'Unknown/rejected cannot be reconciled as recipient-only');
    }
    $rateOrder=$make();$rateId=(int)(new ShipmentRepository())->findByOrder($rateOrder->get_id())[0]['id'];
    $p=$service->preview($rateOrder->get_id(),$rateId,$names);$tokens[]=$p['token'];$before=$writes;$mode='read_limited';
    try { $service->create($rateOrder->get_id(),$rateId,$p['token']); throw new LogicException('Expected rate rejection'); }
    catch (RuntimeException $e) { $check($e->getMessage()===__('Nova Poshta is busy or has limited requests. No shipment creation was started. Wait 10 seconds, reload the order and check the saved shipment again.','paint-nova-poshta-multishipping'),'Actionable pre-claim rate message: '.$e->getMessage()); }
    $check($writes===$before && $service->row($rateOrder->get_id(),$rateId)['status']==='manager_draft','Rate failure leaves preparation unchanged without writes');
    $mode='read_limit_once';$p=$service->preview($rateOrder->get_id(),$rateId,$names);$tokens[]=$p['token'];
    $check($p['enabled'] && $writes===$before,'Single read rate retry recovers preview without writes');
    foreach (['identity_mismatch','identity_missing','phone_mismatch','contact_unavailable','contact_duplicate','contact_absent','contact_page_limit'] as $next) {
        $o=$make();$sid=(int)(new ShipmentRepository())->findByOrder($o->get_id())[0]['id'];
        $p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];$mode=$next;$before=$writes;
        $check($service->create($o->get_id(),$sid,$p['token'])===['recipient_mismatch'=>true],$next.' reported');
        $check($writes===$before+1 && $service->row($o->get_id(),$sid)['status']==='np_recipient_mismatch',$next.' no TTN write');
        $stopped=$service->row($o->get_id(),$sid);$record=json_decode($stopped['response_snapshot'],true);
        $check($record['recipient_refs']===['Recipient'=>$refs[6],'ContactRecipient'=>$refs[7]] && !empty($record['identity_issues']),$next.' refs and safe diagnostics retained');
        $reject(fn()=>$service->create($o->get_id(),$sid,$p['token']),$next.' no automatic retry');$mode='success';
        $hash=hash('sha256',wp_json_encode($stopped));$pair=$record['recipient_refs'];
        $mode='phone_mismatch';$check(!$service->recoverRecipient($o->get_id(),$sid,$pair,$hash,true)['eligible'],'Recovery mismatch cannot apply');$mode='success';
        $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,['Recipient'=>$refs[6],'ContactRecipient'=>$refs[8]],$hash,true),'Cannot replace persisted contact Ref');
        if ($next==='identity_missing') {
            // Older releases lost the response references; the exact read-verified pair is supplied by the operator.
            global $wpdb;
            $wpdb->update($wpdb->prefix.'pnpm_shipments',['response_snapshot'=>null],['id'=>$sid]);
            $stopped=$service->row($o->get_id(),$sid);$hash=hash('sha256',wp_json_encode($stopped));
            $wpdb->insert($wpdb->prefix.'pnpm_shipment_events',['shipment_id'=>$sid,'event_type'=>'np_creating','actor_id'=>get_current_user_id(),'correlation_id'=>wp_generate_uuid4(),'safe_context'=>wp_json_encode(['phase'=>'document']),'created_at'=>current_time('mysql',true)]);
            $testEvent=$wpdb->insert_id;
            $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,$pair,$hash,true),'Document-phase audit prevents recovery');
            $wpdb->delete($wpdb->prefix.'pnpm_shipment_events',['id'=>$testEvent]);
        }
        $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,$pair,'stale',true),'Recovery stale row rejected');
        $proof=$service->recoverRecipient($o->get_id(),$sid,$pair,$hash);
        $check($proof['eligible'] && !$proof['applied'] && $writes===$before+1,'Recovery preview no carrier writes');
        $reject(fn()=>$prep->context($o),'Blocked preparation cannot be edited');
        $manager->allcaps['manage_options']=false;
        $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,$pair,$hash,true),'Only administrator can reconcile');
        $manager->allcaps['manage_options']=true;
        $check($service->recoverRecipient($o->get_id(),$sid,$pair,$hash,true)['applied'],'Recovery applied without save');
        $check($service->row($o->get_id(),$sid)['status']==='np_recipient_ready' && $writes===$before+1,'Recovery never returns to mutable draft');
        $reject(fn()=>$prep->context($o),'Recovered preparation remains frozen');
        $reject(fn()=>$service->preview($o->get_id(),$sid,['FirstName'=>'Інший','LastName'=>$names['LastName'],'MiddleName'=>$names['MiddleName']]),'Recovered name cannot change');
        ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render($o);$recoveredHtml=ob_get_clean();
        $check(substr_count($recoveredHtml,' readonly')===3 && str_contains($recoveredHtml,'data-shipment-command="preview"'),'Recovered UI has immutable names and fresh preview');
        $reject(fn()=>$service->recoverRecipient($o->get_id(),$sid,$pair,$hash,true),'Recovery apply replay rejected');
        $p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];
        $check(!empty($service->create($o->get_id(),$sid,$p['token'])['ttn']) && $writes===$before+2,'Explicit resumed create writes document only');
        $n=$writes;$service->create($o->get_id(),$sid,$p['token']);$check($writes===$n,'Resumed TTN idempotent');
    }
    $o=$make();$sid=(int)(new ShipmentRepository())->findByOrder($o->get_id())[0]['id'];
    $p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];$mode='contact_page_two';
    $check(!empty($service->create($o->get_id(),$sid,$p['token'])['ttn']),'Exact contact on second directory page');$mode='success';
    $o=$make();$row=(new ShipmentRepository())->findByOrder($o->get_id())[0];$sid=(int)$row['id'];$p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];
    $o->set_total(101);$o->save();$n=$writes;$reject(fn()=>$service->create($o->get_id(),$sid,$p['token']),'Stale order');$check($writes===$n,'Stale order no writes');
    $o->set_payment_method('cod');$o->save();$reject(fn()=>$service->preview($o->get_id(),$sid,$names),'Changed payment method requires resaving collection settings');
    $o->set_payment_method('bacs');$o->set_total(100);$o->save();
    global $wpdb;
    $p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];
    $expired=get_transient('pnpm_create_'.$p['token']);$expired['expires']=time()-1;set_transient('pnpm_create_'.$p['token'],$expired,300);
    $reject(fn()=>$service->create($o->get_id(),$sid,$p['token']),'Expired preview');
    $p=$service->preview($o->get_id(),$sid,$names);$tokens[]=$p['token'];
    $break=static fn($q)=>str_starts_with($q,"INSERT INTO `{$wpdb->prefix}pnpm_shipment_events`")?'INVALID FIXTURE QUERY':$q;
    $suppress=$wpdb->suppress_errors(true);add_filter('query',$break);
    try {$reject(fn()=>$service->create($o->get_id(),$sid,$p['token']),'Claim audit failure');}finally{remove_filter('query',$break);$wpdb->suppress_errors($suppress);}
    $check($writes===$n,'No external write on failed durable claim');
    $check($service->row($o->get_id(),$sid)['status']==='manager_draft','Claim rolled back');
    $wpdb->update($wpdb->prefix.'pnpm_shipments',['source'=>'customer_external'],['id'=>$sid]);
    $reject(fn()=>$service->pdf($o->get_id(),$sid,'a4'),'No external TTN printing');
    $point=['selectable'=>true,'kind'=>'postomat'];
    $reject(fn()=>ShipmentLifecycle::checkPoint($point,[['weight'=>21,'length'=>18,'width'=>2,'height'=>3]],100,'receiving'),'Locker weight limit');
    $reject(fn()=>ShipmentLifecycle::checkPoint($point,[['weight'=>1,'length'=>61,'width'=>2,'height'=>3]],100,'receiving'),'Locker dimensions');
    $check(ShipmentLifecycle::createdDocument(['success'=>true,'data'=>[['Ref'=>$refs[8],'IntDocNumber'=>'not-ttn']]])===null,'Malformed success unknown');
    ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render(wc_get_order($codOrderId));$html=ob_get_clean();
    $check(str_contains($html,'pnpm_shipment_pdf') && str_contains($html,'data-shipment-command="email"') && !str_contains($html,'apiKey/'),'Manager controls without carrier secret URL');
    if ($dir=getenv('PNPM_LIFECYCLE_FIXTURE_DIR')) {
        if (!is_dir($dir) || !str_starts_with(realpath($dir),'/private/tmp/')) throw new RuntimeException('Fixture directory must be under /private/tmp');
        switch_to_locale('uk');
        ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render(wc_get_order($codOrderId));$created=ob_get_clean();
        $draft=$make();
        ob_start();(new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel())->render($draft);$draftHtml=ob_get_clean();
        $page='<!doctype html><html lang="uk"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>НП — синтетична локальна перевірка</title><style>body{font:16px/1.5 system-ui;max-width:1050px;margin:24px auto;padding:16px}*{box-sizing:border-box}input,button{font:inherit;padding:8px;max-width:100%}.pnpm-legal-name{display:flex;gap:12px;flex-wrap:wrap}.pnpm-legal-name label{display:flex;flex-direction:column;flex:1;min-width:200px}.pcoe-card{border:1px solid #ddd;border-radius:8px;padding:18px;margin:20px 0}.pnpm-shipment{border-top:1px solid #ddd;padding:16px 0}button{cursor:pointer}button:disabled{cursor:not-allowed;color:#777}details{background:#f5f5f5;padding:10px}h2{font-size:23px}</style><h1>НП — синтетична локальна перевірка</h1><p>Жодної реальної ТТН чи повідомлення. Кнопки транспорту в цьому статичному прикладі не виконують запити.</p>'.$draftHtml.$created.'<script>document.querySelectorAll("form").forEach(function(f){f.addEventListener("submit",function(e){e.preventDefault()})});</script></html>';
        $panel=new Paint\NovaPoshta\Admin\ShipmentLifecyclePanel();
        $previous_get=$_GET;$_GET=['page'=>'pcoe-customers','order_id'=>$draft->get_id()];$panel->assets();$_GET=$previous_get;
        $config=wp_scripts()->get_data('pnpm-lifecycle','data');
        $uiPreview=$codPreview;$uiPreview['enabled']=true;
        $scripts='<script>'.file_get_contents(ABSPATH.'wp-includes/js/jquery/jquery.min.js').'</script><script>'.$config.';jQuery.post=function(){var d=jQuery.Deferred();setTimeout(function(){d.resolve({success:true,data:{preview:'.wp_json_encode($uiPreview).'}})},50);return d.promise()};</script><script>'.file_get_contents(PNPM_DIR.'assets/shipment-lifecycle.js').'</script>';
        $page=str_replace('</html>',$scripts.'</html>',$page);
        // Exercise the read-only recovered-state layout at desktop and narrow widths too.
        $page=str_replace($draftHtml.$created,$draftHtml.$recoveredHtml.$created,$page);
        file_put_contents($dir.'/lifecycle.html',$page);
        file_put_contents($dir.'/lifecycle-mobile.html',str_replace('max-width:1050px','max-width:390px',$page));
        restore_previous_locale();
    }
    require __DIR__.'/split-shipment-cases.php';
    echo "Shipment lifecycle: {$checks} checks passed. All HTTP/mail intercepted; synthetic fixtures cleaned.\n";
} finally {
    global $wpdb;
    foreach ($orders as $order) {
        foreach ((new ShipmentRepository())->findByOrder($order->get_id()) as $row) {
            foreach(['pnpm_shipment_items','pnpm_shipment_events'] as $table)$wpdb->delete($wpdb->prefix.$table,['shipment_id'=>$row['id']]);
            $wpdb->delete($wpdb->prefix.'pnpm_shipments',['id'=>$row['id']]);
        }
        $order->delete(true);
    }
    foreach($tokens as $token)delete_transient('pnpm_create_'.$token);
    delete_transient('pnpm_sender_directory_v1');
    if ($customerId) { require_once ABSPATH.'wp-admin/includes/user.php'; wp_delete_user($customerId); }
    $GLOBALS['current_user']=$old;
}
