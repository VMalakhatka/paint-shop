<?php
/** Local disposable fixtures; mail/HTTP/cron delivery fully intercepted. */
use PaintCore\PCOE\Broadcasts as Mailings;
use PaintCore\PCOE\BroadcastStore as Store;
use PaintCore\PCOE\BroadcastPricing as Pricing;
use PaintCore\PCOE\BroadcastSources as Sources;
use PaintCore\PCOE\BroadcastUi as Ui;
use PaintCore\PCOE\BroadcastRecovery as Recovery;
use PaintCore\PCOE\BroadcastFailure as Failure;
use PaintCore\PCOE\PriceList;
use PaintCore\PCOE\CommercialOffer;
use PhpOffice\PhpSpreadsheet\IOFactory;
if(!defined('WP_CLI') || !WP_CLI || wp_parse_url(home_url(),PHP_URL_HOST)!=='paint.local')throw new RuntimeException('Local only');
$users=[];$products=[];$campaigns=[];$mails=[];$mode='ok';$checks=0;$original=get_current_user_id();$quota=get_option('_pcoe_broadcast_quota',null);$prefix='Mailing-test-'.wp_generate_uuid4();$skus=[];$sourceMode='ok';$packReads=0;
$check=static function($ok,$message)use(&$checks){if(!$ok)throw new RuntimeException($message);$checks++;};
$deny=static function($fn)use($check){try{$fn();}catch(Throwable $e){$check(true,'Rejected');return;}throw new RuntimeException('Expected rejection');};
add_filter('pre_schedule_event',static fn($pre,$event)=>$event->hook===Mailings::HOOK?false:$pre,PHP_INT_MAX,2);
add_filter('pre_http_request',static function($pre,$args,$url)use(&$skus,&$sourceMode,&$packReads){
    if($url==='https://example.invalid/offer-test.png'){
        $image=imagecreatetruecolor(120,80);imagefill($image,0,0,imagecolorallocate($image,173,89,67));ob_start();imagepng($image);$body=ob_get_clean();imagedestroy($image);return ['response'=>['code'=>200],'body'=>$body];
    }
    if(str_contains($url,'/admin/folio/product-packaging') && $sourceMode==='packing-failed')return new WP_Error('fixture','Unavailable');
    if(str_contains($url,'/admin/folio/product-packaging'))$packReads++;
    if(str_contains($url,'/admin/folio/product-packaging'))return ['response'=>['code'=>200],'body'=>wp_json_encode(array_map(static fn($sku)=>['sku'=>$sku,'unitsPerPack'=>5],json_decode($args['body'],true)['skus']))];
    if(str_contains($url,'/ref/warehouses'))return ['response'=>['code'=>200],'body'=>wp_json_encode([['code'=>'7','name'=>'Fixture warehouse']])];
    parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$query);
    if(str_contains($url,'/admin/folio/receipt-catalogue/9001/skus'))return ['response'=>['code'=>200],'body'=>wp_json_encode(['ok'=>true,'documentId'=>9001,'warehouseId'=>7,'date'=>'2026-10-05','documentType'=>$sourceMode==='mismatch'?'receipt':($query['documentType']??'receipt'),'documentTypes'=>$sourceMode==='old'?['receipt']:['receipt','invoice'],'skus'=>[$skus[0],$skus[0],'MISSING-TEST-SKU']])];
    return new WP_Error('blocked','External HTTP blocked');
},PHP_INT_MAX,3);
add_filter('pre_wp_mail',static function($pre,$args)use(&$mails,&$mode,$check){
    $check(is_string($args['to']) && !str_contains($args['to'],','),'One private recipient per email');
    $file=[];
    foreach($args['attachments'] as $name=>$path){
        $check(str_ends_with($name,'.xlsx') && is_file($path),'Named XLSX attachment exists during delivery');
        $book=IOFactory::load($path);$rows=$book->getActiveSheet()->toArray();$file=['sha'=>hash_file('sha256',$path),'rows'=>$rows,'path'=>$path];$book->disconnectWorksheets();
    }
    $mails[]=array_merge($args,['file'=>$file]);
    if($mode==='unknown')throw new RuntimeException('Interrupted transport');
    return $mode!=='failed';
},PHP_INT_MAX,2);
$create=static function($input)use(&$campaigns){$id=Mailings::create($input);$campaigns[]=$id;return $id;};
try{
    foreach(['shop_manager','opt','opt','partner','opt','opt','opt'] as $i=>$role){
        $id=wp_insert_user(['user_login'=>$prefix.'-'.$i,'display_name'=>$prefix.' '.$i,'user_email'=>'mailing-'.wp_generate_uuid4().'@example.invalid','user_pass'=>wp_generate_password(30),'role'=>$role]);
        if(is_wp_error($id))throw new RuntimeException('Fixture');$users[]=$id;update_user_meta($id,'locale','uk');update_user_meta($id,'billing_city','Test mailing city');
    }
    [$manager,$a,$b,$partner]=$users;wp_set_current_user($manager);
    $locations=PriceList::location_ids();$check(count($locations)===2,'Selling warehouses mapped');
    for($i=0;$i<2;$i++){
        $p=new WC_Product_Simple();$p->set_name($i?'Not in receipt':'=TEST receipt product');$p->set_sku('000-BROADCAST-'.wp_generate_uuid4());$p->set_status('publish');$p->set_regular_price('100');$p->update_meta_data('_wpc_price_role_opt','80');$p->update_meta_data('_wpc_price_role_partner','70');
        foreach($locations as $loc)$p->update_meta_data('_stock_at_'.$loc,4);$p->save();$products[]=$p;$skus[]=$p->get_sku();
    }
    $check(Pricing::group($a)===Pricing::group($b) && Pricing::group($a)!==Pricing::group($partner),'Role price conditions share one group, other prices separate');
    // The audited Woo sale window is product-wide. Do not reinterpret older per-user keys.
    $scheduleHook=['Automattic\\WooCommerce\\Internal\\ScheduledSalePriceReconciler','reconcile_price'];
    add_filter('woocommerce_product_get_price',$scheduleHook,99,2);
    $check(Pricing::group($a)===Pricing::group($b) && Pricing::group($a,false)!==Pricing::group($b,false),'Woo sale schedule is shared only on new campaigns');
    remove_filter('woocommerce_product_get_price',$scheduleHook,99);
    $custom=static fn($price,$product)=>get_current_user_id()===$a?'63':$price;
    add_filter('woocommerce_product_get_price',$custom,1200,2);
    $check(Pricing::group($a)!==Pricing::group($b),'Unknown individual pricing provider isolates each customer');
    remove_filter('woocommerce_product_get_price',$custom,1200);
    add_filter('woocommerce_calc_tax',$custom,1200,2);
    $check(Pricing::group($a)!==Pricing::group($b),'Unknown tax adjustment cannot share a price file');
    remove_filter('woocommerce_calc_tax',$custom,1200);
    $check(Sources::request('/warehouses')['warehouses'][0]['code']==='7','Warehouse picker uses established reference service');
    $deny(fn()=>Sources::document_type(['document_type'=>'payment']));
    $invoiceInput=['warehouse'=>7,'date'=>'2026-10-05','document'=>9001,'document_type'=>'invoice'];
    $invoice=Sources::products('arrival',$invoiceInput);
    $check($invoice['ids']===[$products[0]->get_id()] && $invoice['source']['document_type']==='invoice','Invoice products use the same site catalogue and persist the selected type');
    $sourceMode='old';$deny(fn()=>Sources::products('arrival',$invoiceInput));
    $sourceMode='mismatch';$deny(fn()=>Sources::products('arrival',$invoiceInput));$sourceMode='ok';
    $base=['request_key'=>wp_generate_uuid4(),'search'=>$prefix,'role'=>'','city'=>'','users'=>[$a,$b,$partner],'kind'=>'arrival','subject'=>'Fixture arrival','message'=>"First line\nSecond line",'warehouse'=>7,'date'=>'2026-10-05','document'=>9001,'document_type'=>'all'];
    $automatic = ['kind'=>'price','format'=>'price','auto_send'=>'1','request_key'=>wp_generate_uuid4()] + $base;
    foreach ([['kind'=>'text'], ['kind'=>'arrival'], ['format'=>'offer'], ['auto_send'=>['1']]] as $bad) {
        $deny(fn() => $create($bad + $automatic));
    }
    $autoId=$create($automatic);
    $check($autoId===Mailings::create($automatic) && !count($mails),'Automatic request idempotent and POST never sends');
    $frozen=Store::get($autoId);
    $check(count($frozen['groups'])===2 && $frozen['auto_send']===true,'Equal conditions share one group');
    // Simulate a worker restart after the single stock read and a concurrent catalogue sync.
    $frozen['stock_snapshot']=\PaintCore\PCOE\BroadcastStock::capture($frozen['ids']);
    $frozen['stock_at']=$frozen['stock_snapshot']['at'];
    Store::save($autoId,$frozen);
    $metaKey='_stock_at_'.$locations[0];
    update_post_meta($products[0]->get_id(),$metaKey,91);
    Mailings::tick($autoId,true);Mailings::tick($autoId,true);
    $autoData=Store::get($autoId);
    $check($autoData['status']==='running' && !count($mails) && isset($autoData['auto_started_at']) && !isset($autoData['stock_snapshot']),'Only complete files arm a separate delivery tick');
    $check(count(Ui::split_reasons($autoData['groups']))>=1,'Different prices explained');
    Mailings::control($autoId,'pause');Mailings::tick($autoId);
    $check(!count($mails),'Automatic delivery respects pause');
    Mailings::control($autoId,'resume');
    update_user_meta($b,Mailings::OPT_OUT,'1');
    delete_option('_pcoe_broadcast_quota');
    Mailings::tick($autoId);Mailings::tick($autoId);
    delete_user_meta($b,Mailings::OPT_OUT);
    $check(count($mails)===2 && Store::get($autoId)['recipients'][$b]['status']==='skipped','No repeated mail and last-minute opt-out respected');
    foreach ($mails as $mail) {
        $match=array_values(array_filter($mail['file']['rows'],static fn($r)=>$r[0]===$skus[0]));
        $check(count($match)===1 && (float)$match[0][5]===8.0,'Both price groups use the same pre-sync quantities after restart');
    }
    $check(PriceList::stock(wc_get_product($products[0]->get_id()),$locations)===95.0,'Account export still sees live stock');
    update_post_meta($products[0]->get_id(),$metaKey,4);
    $mails=[];
    $late=$create(['request_key'=>wp_generate_uuid4()]+$automatic);
    $prior=Store::get($late);$prior['created_at']-=DAY_IN_SECONDS+5;Store::save($late,$prior);
    Mailings::tick($late);Mailings::tick($late);
    $check(Store::get($late)['status']==='ready' && !count($mails),'Expired automatic intent requires review');
    $stopped=$create(['request_key'=>wp_generate_uuid4()]+$automatic);
    Mailings::control($stopped,'cancel');Mailings::tick($stopped);
    $check(Store::get($stopped)['status']==='cancelled' && !count($mails),'Cancelled auto mailing never starts');
    $badAuto=$create(['request_key'=>wp_generate_uuid4()]+$automatic);
    $prior=Store::get($badAuto);$prior['groups'][array_key_first($prior['groups'])]['building']=true;Store::save($badAuto,$prior);
    Mailings::tick($badAuto);Mailings::tick($badAuto);
    $check(Store::get($badAuto)['status']==='error' && !count($mails),'An interrupted workbook cannot start delivery');
    $failed=Store::get($badAuto);
    $check(Recovery::can_retry($failed),'An interrupted preparation can be retried');
    $failed['error']=__('File preparation was interrupted. Create a new mailing.','pc-order-import-export');
    Store::save($badAuto,$failed);
    if($dir=getenv('PCOE_BROADCAST_PREVIEW')){
        $_GET=['mailing'=>$badAuto];ob_start();Ui::render();file_put_contents($dir.'/interrupted.html','<meta charset="utf-8">'.ob_get_clean());
    }
    foreach(['sending','accepted','failed','unknown','skipped','pending'] as $attempt){
        $unsafe=$failed;
        $first=array_key_first($unsafe['recipients']);
        $unsafe['recipients'][$first]['status']=$attempt;
        if($attempt==='pending')$unsafe['recipients'][$first]['at']=time();
        $check(!Recovery::can_retry($unsafe),'No recovery after a delivery attempt');
    }
    $check(!Recovery::can_retry(['ready_at'=>time()]+$failed) && !Recovery::can_retry(['auto_started_at'=>time()]+$failed),'Already released files cannot be retried');
    update_option('_pcoe_preparation_failure_'.$badAuto,['revision'=>0,'stage'=>'excel','seconds'=>90],false);
    $check(str_contains(Failure::diagnostic($badAuto,0),'90') && Failure::diagnostic($badAuto,1)==='','Time limit diagnostic applies only to the failed revision');
    wp_set_current_user($a);$deny(fn()=>Recovery::retry($badAuto,0));wp_set_current_user($manager);
    $deny(fn()=>Recovery::retry($badAuto,3));
    Recovery::retry($badAuto,0);
    $deny(fn()=>Recovery::retry($badAuto,0));
    $queued=Store::get($badAuto);
    $check($queued['status']==='preparing' && $queued['preparation_revision']===1 && !$queued['auto_send'] && empty($queued['error'])
        && !isset($queued['stock_snapshot']) && !array_filter(array_column($queued['groups'],'building'))
        && $queued['message']===$failed['message'] && $queued['recipients']===$failed['recipients']
        && wp_next_scheduled(Mailings::PREPARE_HOOK,[$badAuto]) && Failure::diagnostic($badAuto,0)==='','Retry resets failure, keeps audience and queues only preparation');
    Mailings::tick($badAuto,true);Mailings::tick($badAuto);
    $check(Store::get($badAuto)['status']==='ready' && !count($mails),'Retrying an automatic mailing always stops for review');
    $deny(fn()=>Recovery::retry($badAuto,1));
    // Let the first file finish, then simulate an interruption on the next price group.
    $partial=$create(['request_key'=>wp_generate_uuid4()]+$automatic);
    $prior=Store::get($partial);
    [$done,$unfinished]=array_keys($prior['groups']);
    $prior['groups'][$unfinished]['building']=true;Store::save($partial,$prior);
    Mailings::tick($partial);
    $saved=Store::get($partial);
    $check(Recovery::can_retry($saved) && $saved['groups'][$done]['ready'] && isset($saved['stock_snapshot']),'Partial preparation keeps completed files');
    $hash=Store::file($partial,$done)['sha256'];
    update_post_meta($products[0]->get_id(),$metaKey,91);
    Recovery::retry($partial,0);
    $check(Store::get($partial)['stock_snapshot']===$saved['stock_snapshot'],'Retry uses the same stock as the first file');
    Mailings::tick($partial,true);Mailings::tick($partial);
    $check(Store::get($partial)['status']==='ready' && !count($mails) && Store::file($partial,$done)['sha256']===$hash
        && Store::get($partial)['groups'][$done]===$saved['groups'][$done],'Retry keeps the finished file and requires confirmation');
    update_post_meta($products[0]->get_id(),$metaKey,4);
    $id=$create($base);$check(Mailings::create($base)===$id,'Repeated preparation request is idempotent');
    $data=Store::get($id);$check($data['ids']===[$products[0]->get_id()] && count($data['missing'])===1,'Only receipt SKUs selected; missing item is shown, duplicate removed');
    $check(count($data['groups'])===2 && count($mails)===0,'Two files for three recipients; preview sends no emails');
    Mailings::tick($id);Mailings::tick($id);$data=Store::get($id);
    $check($data['status']==='ready' && count($mails)===0,'Files prepared without delivery');
    foreach($data['groups'] as $group=>$g){$check($g['products']===1,'Mini price contains only one product');$check(Store::bytes(Store::file($id,$group))!=='','Private file checksum valid');}
    $check(get_current_user_id()===$manager,'Price scope restores manager identity');
    global $wpdb;
    foreach(array_keys($data['groups']) as $group){
        $autoload=$wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s",'_pcoe_mail_file_'.$id.'_'.$group));
        $check(in_array($autoload,['no','off','auto-off'],true),'Prepared files never autoload on unrelated page requests');
    }
    if($dir=getenv('PCOE_BROADCAST_PREVIEW')){
        $_GET=['mailing'=>$id];ob_start();Ui::render();file_put_contents($dir.'/review.html','<meta charset="utf-8">'.ob_get_clean());
        $_GET=['search'=>$prefix];ob_start();Ui::render();file_put_contents($dir.'/compose.html','<meta charset="utf-8">'.ob_get_clean());
    }
    delete_option('_pcoe_broadcast_quota');Mailings::control($id,'start');Mailings::tick($id);Mailings::tick($id);
    $check(count($mails)===3 && Store::get($id)['status']==='finished','Exactly one email per recipient across repeated worker calls');
    $by=[];foreach($mails as $mail)$by[$mail['to']]=$mail;
    $check($by[get_userdata($a)->user_email]['file']['sha']===$by[get_userdata($b)->user_email]['file']['sha'],'Same-role recipients get byte-identical copies of one generated file');
    foreach([$a=>80,$b=>80,$partner=>70] as $user=>$price){
        $mail=$by[get_userdata($user)->user_email];$rows=array_values(array_filter($mail['file']['rows'],static fn($r)=>$r[0]===$skus[0]));
        $expected=Pricing::scope($user,fn()=>wc_get_price_to_display(wc_get_product($products[0]->get_id())));
        $check(count($rows)===1 && (float)$rows[0][4]===(float)$expected,'Each recipient gets their site price: '.json_encode([$rows,$expected]));
        $check(Pricing::scope($user,fn()=>(float)wc_get_product($products[0]->get_id())->get_price())===(float)$price,'Role price correct');
        $check(!str_contains(json_encode($mail['file']['rows']),$skus[1]),'Unrelated product absent from mini price');
        $check(!is_file($mail['file']['path']),'Temporary email copy deleted');
        $check(in_array('Reply-To: '.get_userdata($manager)->user_email,$mail['headers'],true),'Replies return to sending manager');
    }
    $base['kind']='text';$base['users']=[$a];$base['request_key']=wp_generate_uuid4();$text=$create($base);$mode='failed';delete_option('_pcoe_broadcast_quota');
    Mailings::control($text,'start');Mailings::tick($text);$check(Store::get($text)['recipients'][$a]['status']==='failed','Known failure recorded');
    $count=count($mails);Mailings::tick($text);$check(count($mails)===$count,'Known failure is not retried automatically');
    $mode='ok';Mailings::control($text,'retry');Mailings::tick($text);$check(count($mails)===$count+1 && end($mails)['attachments']===[],'Explicit retry only, text-only mail has no file');
    $base['request_key']=wp_generate_uuid4();$unknown=$create($base);$mode='unknown';Mailings::control($unknown,'start');Mailings::tick($unknown);$mode='ok';
    $count=count($mails);Mailings::control($unknown,'retry');Mailings::tick($unknown);$check(count($mails)===$count && Store::get($unknown)['recipients'][$a]['status']==='unknown','Unknown outcome cannot be resent through failed-email retry');
    $base['request_key']=wp_generate_uuid4();$stop=$create($base);Mailings::control($stop,'start');Mailings::control($stop,'pause');Mailings::tick($stop);$check(count($mails)===$count,'Pause stops delivery');
    update_user_meta($a,Mailings::OPT_OUT,'1');Mailings::control($stop,'resume');Mailings::tick($stop);$check(Store::get($stop)['recipients'][$a]['status']==='skipped','Unsubscribe rechecked immediately before sending');delete_user_meta($a,Mailings::OPT_OUT);
    $base['users']=array_slice($users,1);$base['request_key']=wp_generate_uuid4();$batch=$create($base);delete_option('_pcoe_broadcast_quota');Mailings::control($batch,'start');$count=count($mails);Mailings::tick($batch);
    $check(count($mails)===$count+5 && Store::get($batch)['status']==='running','Global queue sends at most five emails per minute');Mailings::tick($batch);$check(count($mails)===$count+5,'Repeated tick cannot exceed quota');delete_option('_pcoe_broadcast_quota');Mailings::tick($batch);$check(count($mails)===$count+6,'Next batch completes remaining recipients');
    $base['users']=[$a];$base['request_key']=wp_generate_uuid4();$stuck=$create($base);$d=Store::get($stuck);$d['status']='running';$d['recipients'][$a]['status']='sending';Store::save($stuck,$d);$count=count($mails);Mailings::tick($stuck);$check(Store::get($stuck)['recipients'][$a]['status']==='unknown' && count($mails)===$count,'Interrupted sending claim becomes unknown, never resent');
    $base['request_key']=wp_generate_uuid4();$busy=$create($base);Mailings::control($busy,'start');$otherDb=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);global $wpdb;$lock='pcoe-mailings:'.substr(hash('sha256',DB_NAME.$wpdb->prefix),0,35);
    try{
        $check((string)$otherDb->get_var($otherDb->prepare('SELECT GET_LOCK(%s,0)',$lock))==='1','Second worker owns mutex');
        $count=count($mails);Mailings::tick($busy);
        $check(Store::get($busy)['status']==='running' && count($mails)===$count,'Concurrent worker leaves running state untouched and sends nothing');
    }finally{$otherDb->get_var($otherDb->prepare('SELECT RELEASE_LOCK(%s)',$lock));$otherDb->close();}
    Mailings::control($busy,'cancel');
    $base['request_key']=wp_generate_uuid4();$expired=$create($base);$d=Store::get($expired);$d['ready_at']=time()-DAY_IN_SECONDS-1;Store::save($expired,$d);$deny(fn()=>Mailings::control($expired,'start'));
    $base['request_key']=wp_generate_uuid4();$changed=$create($base);$d=Store::get($changed);$d['kind']='price';$d['recipients'][$a]['group']=Pricing::group($a);unset($d['recipients'][$a]['pricing_context']);Store::save($changed,$d);Mailings::control($changed,'start');
    $customer=new WP_User($a);$customer->set_role('partner');$count=count($mails);delete_option('_pcoe_broadcast_quota');Mailings::tick($changed);
    $check(Store::get($changed)['recipients'][$a]['status']==='skipped' && count($mails)===$count,'Changed price role is skipped before attachment access');$customer->set_role('opt');
    $base['kind']='arrival';$base['request_key']=wp_generate_uuid4();$broken=$create($base);$d=Store::get($broken);$key=array_key_first($d['groups']);$d['groups'][$key]['building']=true;Store::save($broken,$d);Mailings::tick($broken);
    $check(Store::get($broken)['status']==='error' && count($mails)===$count,'Interrupted preparation stops with a visible error and sends nothing');
    $base['kind']='text';$base['request_key']=wp_generate_uuid4();$cancelled=$create($base);Mailings::control($cancelled,'cancel');Mailings::tick($cancelled);$deny(fn()=>Mailings::control($cancelled,'start'));
    $check(count($mails)===$count,'Cancelled mailing cannot send');
    $deny(fn()=>CommercialOffer::options(['format'=>'bad']));$deny(fn()=>CommercialOffer::options(['quantity'=>'document']));
    $check(CommercialOffer::options([])===['format'=>'price','quantity'=>'one'],'Old campaigns retain standard price format');
    $p=$products[0];$p->update_meta_data('_edin_izmer','50 мл');$p->set_description('<p>Product description</p><p>Second line</p>');$p->update_meta_data('_wc_gtin_code','012345678905');$p->save();
    $photoFilter=static fn($image,$attachment)=>$attachment===$products[1]->get_id()?['https://example.invalid/offer-test.png',1,1,false]:$image;
    add_filter('wp_get_attachment_image_src',$photoFilter,10,2);
    $imageIdFilter=static fn($image,$product)=>$product->get_id()===$products[0]->get_id()?$products[1]->get_id():$image;
    add_filter('woocommerce_product_get_image_id',$imageIdFilter,10,2);
    foreach(['one'=>1,'stock'=>8] as $quantity=>$expectedQuantity){
        $base['kind']='arrival';$base['users']=[$a,$b,$partner];$base['format']='offer';$base['quantity']=$quantity;$base['request_key']=wp_generate_uuid4();$offer=$create($base);
        Mailings::tick($offer);Mailings::tick($offer);$d=Store::get($offer);
        $check($d['status']==='ready' && $d['quantity']===$quantity && count($d['groups'])===2,'Offer format/options persisted and same-price customers share files');
        foreach($d['groups'] as $key=>$g){
            $path=Store::temporary_file();file_put_contents($path,Store::bytes(Store::file($offer,$key)));$book=IOFactory::load($path);$sheet=$book->getActiveSheet();
            $productRow=0;for($n=2;$n<=$sheet->getHighestRow();$n++)if($sheet->getCell('A'.$n)->getValue()===$skus[0])$productRow=$n;
            $check($productRow>2 && $sheet->getHighestRow()===$productRow+2,'Offer includes category headings and footer after product');
            $check($sheet->getCell('A2')->getValue()===null && $sheet->getCell('A'.$sheet->getHighestRow())->getValue()===null,'Headings and footer have no importable SKU');
            $check($sheet->getCell('C'.$productRow)->getDataType()==='s' && str_starts_with($sheet->getCell('C'.$productRow)->getValue(),'=TEST'),'Product text cannot become a formula');
            $check($sheet->getCell('B'.$productRow)->getValue()==='012345678905' && $sheet->getCell('B'.$productRow)->getDataType()==='s','Barcode leading zero preserved as text');
            [$map,$start]=\PaintCore\PCOE\Helpers::detect_colmap_and_start($sheet->toArray());
            $check($start===1 && $map['sku']===0 && $map['qty']===5 && $map['price']===null && $map['price_list'],'Offer re-import uses quantities and site prices, not attachment prices');
            $check(str_contains($sheet->getCell('D'.$productRow)->getValue(),'Product description') && !str_contains($sheet->getCell('D'.$productRow)->getValue(),'<p>'),'Plain description included');
            $expected=Pricing::scope($g['user'],fn()=>wc_get_price_to_display(wc_get_product($p->get_id())));
            $check((float)$sheet->getCell('E'.$productRow)->getValue()===(float)$expected && $sheet->getCell('F'.$productRow)->getValue()===null && (float)$sheet->getCell('K'.$productRow)->getValue()===8.0 && (float)$sheet->getCell('H'.$productRow)->getValue()===100.0 && $sheet->getCell('I'.$productRow)->getValue()==='50 мл' && (float)$sheet->getCell('J'.$productRow)->getValue()===5.0,'Offer separates retail/customer prices, units, stock and blank order quantity');
            $check(count($sheet->getDrawingCollection())===1 && $g['photos']===1,'Photo embedded in XLSX and counted in preview');
            $check($sheet->getRowDimension($productRow)->getOutlineLevel()>0 && $sheet->getAutoFilter()->getRange()==='A1:M'.$productRow,'Offer retains hierarchy and excludes footer from filters');
            if($dir=getenv('PCOE_BROADCAST_PREVIEW'))copy($path,$dir.'/offer-'.$quantity.'.xlsx');
            $book->disconnectWorksheets();unlink($path);
        }
        delete_option('_pcoe_broadcast_quota');$before=count($mails);Mailings::control($offer,'start');Mailings::tick($offer);
        $check(count($mails)===$before+3 && str_starts_with(array_key_first(end($mails)['attachments']),'commercial-offer-'),'Offer delivered privately with correct filename');
        $check($mails[$before]['file']['sha']===$mails[$before+1]['file']['sha'],'Same-price offer copies are byte-identical');
    }
    remove_filter('wp_get_attachment_image_src',$photoFilter,10);
    remove_filter('woocommerce_product_get_image_id',$imageIdFilter,10);
    $p->set_image_id(0);$p->update_meta_data('_razm_izmer','=20 x 30 см');$p->save();foreach($locations as $loc)delete_post_meta($p->get_id(),'_stock_at_'.$loc);
    $fallback=Pricing::file($a,[$p->get_id()],['format'=>'offer','quantity'=>'stock']);$path=Store::temporary_file();file_put_contents($path,Store::bytes($fallback));$book=IOFactory::load($path);$sheet=$book->getActiveSheet();$productRow=0;for($n=2;$n<=$sheet->getHighestRow();$n++)if($sheet->getCell('A'.$n)->getValue()===$skus[0])$productRow=$n;
    $check($sheet->getCell('K'.$productRow)->getValue()===null && $sheet->getCell('F'.$productRow)->getValue()===null && $sheet->getCell('G'.$productRow)->getHyperlink()->getUrl()!=='','Unknown stock remains blank and missing photo links to product');
    $check((float)$sheet->getCell('J'.$productRow)->getValue()===5.0,'Pack quantity is independent of dimensions and unit volume');
    $book->disconnectWorksheets();unlink($path);
    Pricing::scope($a,static function()use($p,$locations,$check){
        $entries=iterator_to_array(PriceList::catalogue_rows([$p],$locations),false);
        $product=array_values(array_filter($entries,static fn($e)=>isset($e['values'])))[0];$product['depth']=2;
        $offer=CommercialOffer::workbook([['heading'=>'Group','depth'=>0],['heading'=>'Subgroup','depth'=>1],$product],'one');
        $book=$offer['book'];$sheet=$book->getActiveSheet();
        $check($sheet->getCell('L4')->getValue()==='Group' && $sheet->getCell('M4')->getValue()==='Subgroup' && $sheet->getCell('M4')->getDataType()==='s','Group and subgroup repeat as text in product columns');
        $check($sheet->getCell('C2')->getValue()==='Group' && $sheet->getCell('C3')->getValue()==='Subgroup' && $sheet->getRowDimension(4)->getOutlineLevel()===2,'Offer preserves parent and subgroup hierarchy');
        $check(str_contains($sheet->getCell('C6')->getValue(),'XML') && $sheet->getCell('A6')->getValue()===null,'Localized footer offers XML and cannot become an order line');
        $sheet->setCellValue('F4',2);[$map,$start]=\PaintCore\PCOE\Helpers::detect_colmap_and_start($sheet->toArray());
        $lines=array_filter(array_slice($sheet->toArray(),$start),static fn($r)=>!empty($r[$map['sku']]) && ($r[$map['qty']]??0)>0);
        $check(count($lines)===1,'Only the filled product row is importable, not headings or footer');
        if($dir=getenv('PCOE_BROADCAST_PREVIEW'))(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($dir.'/offer-grouped.xlsx');
        $book->disconnectWorksheets();
        $offer=CommercialOffer::workbook([['heading'=>'Root / name','depth'=>0],['heading'=>'Child','depth'=>1],['heading'=>'=Leaf','depth'=>2],$product,['heading'=>'Other root','depth'=>0],$product],'one');
        $sheet=$offer['book']->getActiveSheet();
        $check($sheet->getCell('L5')->getValue()==='Root / name' && $sheet->getCell('M5')->getValue()==='Child / =Leaf','Nested subgroup path preserved without splitting category names');
        $check($sheet->getCell('L7')->getValue()==='Other root' && $sheet->getCell('M7')->getValue()==='' && $sheet->getCell('M5')->getDataType()==='s','Root changes clear subgroup and category data remains formula-safe');
        $offer['book']->disconnectWorksheets();
    });
    $sourceMode='packing-failed';$deny(fn()=>Pricing::file($a,[$p->get_id()],['format'=>'offer']));$sourceMode='ok';
    // An unknown extension with equal effective prices must not generate one workbook per user.
    $neutral=static fn($price,$product)=>$price;add_filter('woocommerce_product_get_price',$neutral,1200,2);
    foreach(['price','offer'] as $format){
        $same=$base;$same['format']=$format;$same['users']=[$a,$b];$same['request_key']=wp_generate_uuid4();
        $shared=$create($same);$check(count(Store::get($shared)['groups'])===2,'Unknown hooks initially retain separate customer contexts');
        $before=$packReads;Mailings::tick($shared);Mailings::tick($shared);$sharedData=Store::get($shared);
        $check($sharedData['status']==='ready' && count($sharedData['groups'])===1 && reset($sharedData['groups'])['count']===2,'Equal actual output merges into one prepared group');
        $check($sharedData['recipients'][$a]['group']===$sharedData['recipients'][$b]['group'] && $sharedData['recipients'][$a]['pricing_context']!==$sharedData['recipients'][$b]['pricing_context'],'Shared file retains separate pre-send customer contexts');
        if($format==='offer')$check($packReads===$before+1,'Duplicate offer is not rendered or fetched from Folio twice');
        delete_option('_pcoe_broadcast_quota');$before=count($mails);Mailings::control($shared,'start');Mailings::tick($shared);
        $check(count($mails)===$before+2 && $mails[$before]['file']['sha']===$mails[$before+1]['file']['sha'],'Both recipients receive byte-identical shared attachment');
    }
    $same['request_key']=wp_generate_uuid4();$guarded=$create($same);Mailings::tick($guarded);Mailings::tick($guarded);
    $customer=new WP_User($b);$customer->set_role('partner');
    delete_option('_pcoe_broadcast_quota');$before=count($mails);Mailings::control($guarded,'start');Mailings::tick($guarded);
    $check(count($mails)===$before+1 && Store::get($guarded)['recipients'][$b]['status']==='skipped','Merged recipient with changed pricing context is skipped independently');
    $customer->set_role('opt');
    remove_filter('woocommerce_product_get_price',$neutral,1200);
    add_filter('woocommerce_product_get_price',$custom,1200,2);
    $different=$base;$different['users']=[$a,$b];$different['request_key']=wp_generate_uuid4();
    $split=$create($different);Mailings::tick($split);Mailings::tick($split);$splitData=Store::get($split);
    $check($splitData['status']==='ready' && count($splitData['groups'])===2,'Different individual prices cannot merge despite identical roles');
    $check(Ui::split_reasons($splitData['groups'])===[__('Different customer prices for the same products','pc-order-import-export')],'Individual prices explained even when role labels match');
    $facts=array_values($splitData['groups']);
    $facts[1]['comparison']['products']='different';
    $check(Ui::split_reasons($facts)===[__('Different product selections, including customer interests','pc-order-import-export')],'Different selections alone never imply different prices');
    $check(count(Ui::split_reasons([[],[]]))===1 && Ui::split_reasons([[]])===[],'Legacy comparisons and single group');
    remove_filter('woocommerce_product_get_price',$custom,1200);
    wp_set_current_user($a);$deny(fn()=>Mailings::create($base));$deny(fn()=>Mailings::control($id,'retry'));$deny(fn()=>Sources::request('/warehouses'));wp_set_current_user($manager);
    $check(!wp_next_scheduled(Mailings::HOOK,[$id]),'Test fixtures never schedule a real delivery');
    echo "PASS: $checks mailing checks; separate role prices, grouped files, receipt SKU isolation, queue/idempotence/privacy, HTTP and mail mocked.\n";
}finally{
    foreach($campaigns as $id){wp_clear_scheduled_hook(Mailings::HOOK,[$id]);wp_clear_scheduled_hook(Mailings::PREPARE_HOOK,[$id]);wp_delete_post($id,true);}
    foreach($products as $p)$p->delete(true);
    wp_set_current_user($original);require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $u)wp_delete_user($u);
    if($quota===null)delete_option('_pcoe_broadcast_quota');else update_option('_pcoe_broadcast_quota',$quota,false);
}
