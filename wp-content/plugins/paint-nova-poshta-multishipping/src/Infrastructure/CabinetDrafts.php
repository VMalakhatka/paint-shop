<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Registry\{Service,Schema,Store};
defined('ABSPATH') || exit;

/** A draft list is a separate source from shipment history and the tracking API. */
final class CabinetDrafts
{
    public function __construct(private readonly ApiClient $api) {}

    private static function fail(): never
    {
        throw new \RuntimeException(__('Refresh Nova Poshta drafts. The list is incomplete or a selected TTN has changed or is no longer available for pickup.','paint-nova-poshta-multishipping'));
    }

    private function read(): array
    {
        $all=[];
        $total=null;
        for ($page=1;$page<=51;$page++) {
            $r=$this->api->call('InternetDocumentGeneral','getEWTemplateList',['Page'=>(string)$page,'Limit'=>'100']);
            if (is_wp_error($r) || ($r['success'] ?? false)!==true || !empty($r['errors']) || !empty($r['warnings'])
                || !is_array($r['data'] ?? null) || !array_is_list($r['data'])) self::fail();
            $count=$r['info']['totalCount'] ?? null;
            if ($count!==null) {
                if (!ctype_digit((string)$count) || ($total!==null && $total!==(int)$count)) self::fail();
                $total=(int)$count;
            }
            if (!$r['data']) {
                if ($total!==null && $total!==count($all)) self::fail();
                return $all;
            }
            foreach ($r['data'] as $d) {
                $ttn=$d['IntDocNumber'] ?? '';
                if (!is_string($ttn) || !preg_match('/^\d{14}$/D',$ttn) || isset($all[$ttn])) self::fail();
                $all[$ttn]=$d;
            }
        }
        self::fail();
    }

    private function project(array $d,array $senders,array $locations): ?array
    {
        if (($d['CanCourierCall'] ?? null)!==true || (string)($d['StateId'] ?? '')!=='1'
            || !in_array($d['DeletionMark'] ?? null,[false,0,'0'],true) || !empty($d['Posted'])
            || !empty($d['PickupNumber']) || !empty($d['CarCall']) || !ShipmentLifecycle::ref($d['Ref'] ?? null)
            || !in_array($d['ServiceType'] ?? '',['DoorsDoors','DoorsWarehouse'],true)
            || !preg_match('/^[1-9]\d{0,3}$/D',(string)($d['SeatsAmount'] ?? ''))
            || !is_numeric($d['Weight'] ?? null) || (float)$d['Weight']<=0 || (float)$d['Weight']>100000) return null;
        $business=$senders[$d['Sender'] ?? ''] ?? [];
        $phone=ltrim((string)($d['SendersPhone'] ?? ''),'+');
        $contact=$business['contacts'][($d['ContactSender'] ?? '').'|'.$phone] ?? null;
        $address=$business['addresses'][$d['SenderAddress'] ?? ''] ?? null;
        if (!$contact || !$address || $address['cityRef']!==($d['CitySender'] ?? null)) return null;
        foreach ($locations as $id=>$mapping) {
            if ($mapping['city_ref']!==$d['CitySender'] || $mapping['counterparty_ref']!==$d['Sender']) continue;
            $sender=['sender_type'=>'doors','enabled'=>'yes','phone'=>$phone,'sender_address_label'=>$address['description'],
                'customer_label'=>$mapping['name'].' · '.$contact['name'],
                'counterparty_ref'=>$d['Sender'],'city_ref'=>$d['CitySender'],'contact_ref'=>$contact['ref'],'sender_address_ref'=>$address['ref']];
            $carrier=array_intersect_key($d,array_flip(['Sender','CitySender','SenderAddress','ContactSender','SendersPhone',
                'ServiceType','SeatsAmount','Weight','DateTime','Recipient','CityRecipient','RecipientAddress','ContactRecipient','Cost','OptionsSeat']));
            ksort($carrier);
            $recipient=['name'=>sanitize_text_field(($d['RecipientContactPerson'] ?? '') ?: ($d['RecipientDescription'] ?? '')),
                'city_label'=>sanitize_text_field($d['CityRecipientDescription'] ?? '')];
            return ['location_id'=>$id,'np_ref'=>$d['Ref'],'sender_snapshot'=>wp_json_encode($sender),
                'recipient_snapshot'=>wp_json_encode($recipient),'request_snapshot'=>wp_json_encode(['carrier'=>$carrier,
                    'courier_account'=>$this->api->accountFingerprint(),'courier_origin_label'=>$address['description']])];
        }
        return null;
    }

    public function sync(): array
    {
        Service::authorize();
        CourierStorage::checkShipments();
        $all=$this->read();
        $locations=BusinessDirectory::locations();
        $senders=(new BusinessDirectory($this->api))->senders();
        return CourierStorage::transaction(function () use ($all,$locations,$senders) {
            global $wpdb;
            $table=$wpdb->prefix.'pnpm_shipments';
            $members=$wpdb->prefix.'pnpm_courier_members';
            $registry=new Store();
            $now=gmdate('Y-m-d H:i:s');
            $counts=['added'=>0,'updated'=>0,'skipped'=>0];
            // Only a complete successful read can retire stale unclaimed imports.
            if ($wpdb->query("UPDATE $table s LEFT JOIN $members m ON m.shipment_id=s.id SET s.status='np_unavailable'
                WHERE s.source='np_cabinet' AND s.status='np_created' AND m.shipment_id IS NULL")===false) CourierStorage::fail();
            foreach ($all as $number=>$d) {
                $ttn=(string)$number;
                $data=$this->project($d,$senders,$locations);
                if (!$data) { ++$counts['skipped']; continue; }
                $row=$wpdb->get_row($wpdb->prepare("SELECT s.id,s.source,s.np_ref,m.call_id FROM $table s LEFT JOIN $members m ON m.shipment_id=s.id WHERE s.ttn_number=%s FOR UPDATE",$ttn),ARRAY_A);
                if ($wpdb->last_error) CourierStorage::fail();
                if ($row && ($row['source']!=='np_cabinet' || $row['call_id'] || $row['np_ref']!==$data['np_ref'])) {
                    ++$counts['skipped'];
                    continue;
                }
                $data+=['updated_at'=>$now,'status'=>'np_created'];
                if ($row) {
                    if ($wpdb->update($table,$data,['id'=>$row['id']])===false) CourierStorage::fail();
                    ++$counts['updated'];
                } else {
                    if ($wpdb->insert($table,$data+['order_id'=>0,'shipment_uuid'=>wp_generate_uuid4(),'ttn_number'=>$ttn,
                        'source'=>'np_cabinet','created_at'=>$now,'submitted_by'=>get_current_user_id(),
                        'idempotency_key'=>hash('sha256','np_cabinet|'.$ttn)])!==1) CourierStorage::fail();
                    ++$counts['added'];
                }
                if (Schema::ready()) $registry->observe($ttn,'np_documents',$d,$now);
            }
            CourierStorage::event(0,'cabinet_sync',$counts);
            return $counts;
        });
    }

    public function verifySelection(array $ids): void
    {
        Service::authorize();
        global $wpdb;
        $rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}pnpm_shipments WHERE source='np_cabinet' AND id IN (".implode(',',array_map('absint',$ids)).')',ARRAY_A);
        if ($wpdb->last_error) self::fail();
        if (!$rows) return;
        $locations=BusinessDirectory::locations();
        $senders=(new BusinessDirectory($this->api))->senders();
        $all=$this->read();
        foreach ($rows as $row) {
            $d=$all[$row['ttn_number']] ?? null;
            $data=$d ? $this->project($d,$senders,$locations) : null;
            if (!$data || array_diff_assoc($data,$row)) self::fail();
        }
    }
}
