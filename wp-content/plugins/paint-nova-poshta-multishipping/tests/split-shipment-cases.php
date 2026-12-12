<?php
/** Included by the local lifecycle fixture with intercepted HTTP, mail and cleanup. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' || !isset($prep,$service,$check,$orders)) throw new RuntimeException('Run the local lifecycle suite.');

$warehouseMetadata = static function ($value, $termId, $key) use ($locations) {
    if ($key !== 'lavka_folio_warehouses') return $value;
    if ((int)$termId === $locations[0]) return [[['id'=>'1'], ['id'=>'7']]];
    if ((int)$termId === $locations[1]) return [[['id'=>'5']]];
    return [[]];
};
add_filter('get_term_metadata', $warehouseMetadata, 10, 3);
try {
    $root = new WC_Order();
    $root->set_status('pc-draft');
    $root->set_currency('UAH');
    $root->set_billing_email('split@example.invalid');
    $root->set_shipping_first_name('Тест');
    $root->set_shipping_last_name('Приклад');
    $root->set_shipping_phone('380000000000');
    $root->update_meta_data('_pnpm_recipient', ['city_ref'=>$refs[1],'city_label'=>'Fixture city',
        'point_ref'=>$refs[5],'point_label'=>'Fixture locker','delivery_type'=>'parcel_locker']);
    $original = new WC_Order_Item_Product();
    $original->set_name('Shared SKU');
    $original->set_quantity(5);
    $original->set_total(500);
    $original->set_subtotal(500);
    $root->add_item($original);
    $root->set_total(500);
    $root->save();
    $orders[] = $root;
    $check($root->has_status('pc-draft'),'Technical draft fixture');
    $reject(fn()=>$prep->context($root),'Ordinary draft cannot ship');

    $children = [];
    foreach (['7','1','5','1','5'] as $index=>$warehouse) {
        $child = new WC_Order();
        $child->set_parent_id($root->get_id());
        $child->update_meta_data('_folio_parent_order_id',$root->get_id());
        $child->update_meta_data('_folio_split_document_kind',['account','account','account','missing_stock','awaiting_transfer'][$index]);
        $child->set_billing_email($root->get_billing_email());
        $child->set_status('processing');
        $child->set_currency('UAH');
        $item = new WC_Order_Item_Product();
        $item->set_name($original->get_name());
        $item->set_quantity(1);
        $item->set_total(100);
        $item->set_subtotal(100);
        $item->update_meta_data('_folio_source_order_item_id',$original->get_id());
        $item->update_meta_data('_folio_warehouse_id',$warehouse);
        $child->add_item($item);
        $child->set_total(100);
        $child->save();
        $orders[] = $child;
        $children[] = $child->get_id();
    }
    $root->update_meta_data('_folio_split_status','split_created');
    $root->update_meta_data('_folio_child_order_ids',array_slice($children,0,2));
    $root->save();
    $ctx = $prep->context($root);
    $kyiv = $ctx['groups'][$locations[0]];
    $check(count($ctx['groups'])===1 && $kyiv['child_order_ids']===array_slice($children,0,2)
        && count($kyiv['items'])===1 && $kyiv['items'][0]['quantity']===2.0 && $kyiv['items'][0]['line_total']===200.0,'Two Kyiv invoices from one original line form one parcel');

    $job = ['flow'=>'direct_children','status'=>'complete','children'=>array_slice($children,0,2)];
    $root->update_meta_data('_pcoe_quick_order',$job);
    $check($prep->context($root)['groups'] === $ctx['groups'], 'Direct manager split produces the same physical groups');
    $job['status'] = 'running';
    $root->update_meta_data('_pcoe_quick_order',$job);
    $reject(fn()=>$prep->context($root),'Unfinished direct manager split cannot ship');
    $root->delete_meta_data('_pcoe_quick_order');
    $root->update_meta_data('_folio_child_order_ids',[$children[0],$children[0]]);
    $reject(fn()=>$prep->context($root),'One invoice cannot be counted twice');
    $root->update_meta_data('_folio_child_order_ids',$children);
    $root->save();
    $root = wc_get_order($root->get_id());
    $ctx = $prep->context($root);
    $check(count($ctx['groups'])===2 && $ctx['groups'][$locations[1]]['quantity']===1.0 && $ctx['skipped_children']===array_slice($children,3),'Odesa separate; shortage and pending transfer excluded');
    $reject(fn()=>$prep->context(wc_get_order($children[0])),'Split child has no separate preparation');
    $input = ['revision'=>$ctx['revision'],'recipient'=>$ctx['recipient'],'agreed'=>'1','cod_settings'=>['enabled'=>false]];
    foreach ($locations as $loc) $input['groups'][$loc]=['payer'=>'Recipient','boxes'=>[['weight'=>1,'length'=>10,'width'=>10,'height'=>10]]];
    $ctx = $prep->save($root->get_id(),$input);
    $input['revision'] = $ctx['revision'];
    $prep->save($root->get_id(),$input);
    $rows = (new \Paint\NovaPoshta\Infrastructure\ShipmentRepository())->findByOrder($root->get_id());
    $check(count($rows)===2,'Repeated preparation preserves one row per physical origin');
    $updatedChild=wc_get_order($children[1]);
    $updatedItem=array_values($updatedChild->get_items())[0];
    $updatedItem->set_total(90); $updatedItem->save();
    $reject(fn()=>$service->preview($root->get_id(),(int)$rows[0]['id'],$names),'Changed invoice invalidates saved preparation');
    $updatedItem->set_total(100); $updatedItem->save();
    $mode='success';
    usort($rows, static fn($a,$b)=>array_search((int)$a['location_id'],$locations,true) <=> array_search((int)$b['location_id'],$locations,true));
    foreach ($rows as $row) {
        $preview=$service->preview($root->get_id(),(int)$row['id'],$names);
        $tokens[]=$preview['token'];
        $expected=(int)$row['location_id']===$locations[0]?200:100;
        $check($preview['payload']['Cost']===$expected,'Declared value contains only this dispatch group');
        $result=$service->create($root->get_id(),(int)$row['id'],$preview['token']);
        $check(!empty($result['ttn']),'One intercepted TTN created per dispatch group');
        $writeCount=$writes;
        $service->create($root->get_id(),(int)$row['id'],$preview['token']);
        $check($writeCount===$writes,'Replay cannot duplicate a grouped shipment');
        if ((int)$row['location_id'] === $locations[0]) {
            foreach (array_slice($children, 0, 2) as $id) wc_get_order($id)->update_status('completed');
            $stillPrepared = $prep->context($root, true);
            $check(count($stillPrepared['groups']) === 2, 'Completing issued Kyiv invoices preserves the Odesa shipment');
        }
    }
} finally {
    remove_filter('get_term_metadata',$warehouseMetadata,10);
}
