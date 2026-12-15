<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Registry\{DocumentValues,Folio,Service};
defined('ABSPATH') || exit;

/** A complete customer dispatch from one physical origin. Never creates a Woo order. */
final class AccountDispatch
{
    public function __construct(private readonly ApiClient $api) {}

    public static function customer(array $input): string
    {
        Service::authorize();
        $id=(int)($input['customer'] ?? 0);
        $partner=trim((string)get_user_meta($id,'_folio_partner_short_name',true));
        if (!$id || !$partner || $partner!==($input['partner'] ?? '') || !get_userdata($id)) {
            throw new \RuntimeException(__('Choose a customer linked to this Folio partner.','paint-nova-poshta-multishipping'));
        }
        return $partner;
    }

    /** Printed base numbers are convenient, but two matches must never pick the first one. */
    public static function invoices(array $input): array
    {
        $partner=self::customer($input);
        $numbers=preg_split('/[\s,;]+/u',trim($input['numbers'] ?? ''),-1,PREG_SPLIT_NO_EMPTY);
        if (!$numbers || count($numbers)>20 || count(array_unique($numbers))!==count($numbers)) self::badNumbers();
        $items=(new TransferInvoices())->listing($input,true);
        $docs=[];
        $total=0;
        foreach ($numbers as $number) {
            $matches=array_filter($items,static function($row) use ($number) {
                if ($row['number']===$number) return true;
                return ctype_digit($number) && preg_match('/^(\d+)/D',$row['number'],$m) && $m[1]===$number;
            });
            if (count($matches)!==1) self::badNumbers();
            $item=reset($matches);
            $id=$item['id'];
            if (isset($docs[$id])) self::badNumbers();
            $doc=(new Folio())->preview(['type'=>'ACCOUNT','role'=>'sale_account','verification'=>'api','document_id'=>$id]+$item,
                ['partner_code'=>$partner,'direction'=>'outgoing']);
            $amount=$doc['values']['document_amount'];
            if ($amount===null || $amount!==DocumentValues::money($item['amount']) || (float)$amount<=0
                || ($doc['api_snapshot']['accounted'] ?? null)===false) self::badNumbers();
            $total+=(int)str_replace('.','',$amount);
            $docs[$id]=$doc;
        }
        TransferInvoices::checkAvailable(array_keys($docs),true);
        return ['documents'=>array_values($docs),'total'=>number_format($total/100,2,'.',''),'declared'=>intdiv($total+99,100)];
    }

    private static function badNumbers(): never
    {
        throw new \RuntimeException(__('Check 1–20 unique invoice numbers, customer, dates and dispatch location. Include the suffix if the number is ambiguous.','paint-nova-poshta-multishipping'));
    }

    private static function badAddress(): never
    {
        throw new \RuntimeException(__('Check the recipient, city and branch or street, house and office. Select current directory entries.','paint-nova-poshta-multishipping'));
    }

    public function points(array $input): array
    {
        $city=$input['city'] ?? '';
        $q=trim($input['point_query'] ?? '');
        if (!ShipmentLifecycle::ref($city) || $q==='') self::badAddress();
        if (($input['delivery'] ?? '')==='branch') {
            $rows=(new WarehouseDirectory($this->api))->search($city,$q);
            if (is_wp_error($rows)) self::badAddress();
            return array_values(array_filter($rows,static fn($r)=>$r['kind']==='branch'));
        }
        if (($input['delivery'] ?? '')!=='address' || mb_strlen($q)<2) self::badAddress();
        $result=$this->api->call('Address','getStreet',['CityRef'=>$city,'FindByString'=>$q,'Page'=>1,'Limit'=>50]);
        if (is_wp_error($result) || ($result['success'] ?? false)!==true || !is_array($result['data'] ?? null)) self::badAddress();
        $options=[];
        foreach ($result['data'] as $row) {
            if (!ShipmentLifecycle::ref($row['Ref'] ?? null) || empty($row['Description']) || ($row['CityRef'] ?? $city)!==$city) continue;
            $options[]=['ref'=>$row['Ref'],'label'=>trim(($row['StreetsType'] ?? '').' '.$row['Description'])];
        }
        return $options;
    }

    public function destination(array $input): array
    {
        $error=RecipientIdentity::phoneError($input['phone'] ?? '');
        if ($error) throw new \RuntimeException($error);
        $person=RecipientIdentity::names($input)+['Phone'=>RecipientIdentity::phone($input['phone']),
            'CounterpartyType'=>'PrivatePerson','CounterpartyProperty'=>'Recipient'];
        $city=$input['city'] ?? '';
        $point=$input['point'] ?? '';
        if (!ShipmentLifecycle::ref($city) || !ShipmentLifecycle::ref($point)) self::badAddress();
        $cities=(new RecipientDirectory($this->api))->searchCities($input['city_query'] ?? '');
        if (is_wp_error($cities) || !isset(array_column($cities,null,'ref')[$city])) self::badAddress();
        $cityLabel=array_column($cities,'label','ref')[$city];
        $address=[];
        if (($input['delivery'] ?? '')==='branch') {
            $branch=(new WarehouseDirectory($this->api))->find($city,$point);
            if (is_wp_error($branch) || !$branch['selectable'] || $branch['kind']!=='branch') self::badAddress();
            $label=$branch['label'];
        } else {
            $street=array_column($this->points($input),'label','ref')[$point] ?? '';
            $house=trim($input['house'] ?? '');
            $flat=trim($input['flat'] ?? '');
            $note=trim($input['note'] ?? '');
            if (!$street || !preg_match('/^\d[\pL\d .\/-]{0,19}$/uD',$house) || mb_strlen($flat)>20 || mb_strlen($note)>100) self::badAddress();
            $address=['StreetRef'=>$point,'BuildingNumber'=>$house,'Flat'=>$flat,'Note'=>$note];
            $label=implode(', ',array_filter([$street,$house,$flat,$note],'strlen'));
        }
        return ['person'=>$person,'address_request'=>$address,'branch'=>$branch ?? null,
            'recipient'=>['name'=>trim($person['LastName'].' '.$person['FirstName'].' '.$person['MiddleName']),
                'phone'=>$person['Phone'],'city_label'=>$cityLabel,'address'=>$label,'company'=>'']];
    }

    public function route(array $input,array $boxes,int $declared): array
    {
        $customer=(int)$input['customer'];
        $origin=(int)$input['origin'];
        $sender=BusinessDirectory::locations()[$origin] ?? [];
        if (!$sender || !in_array($input['payer'] ?? '',['Recipient','Sender'],true)) self::badAddress();
        $business=(new BusinessDirectory($this->api))->senders()[$sender['counterparty_ref']] ?? [];
        $contact=$business['contacts'][($sender['contact_ref'] ?? '').'|'.RecipientIdentity::phone($sender['phone'] ?? '')] ?? null;
        if (!$contact) throw new SenderContactMismatch(BusinessDirectory::senderWarning());
        $sender['phone']=$contact['phone'];
        $sender['sender_type']=$input['handover'];
        $doors=$input['handover']==='doors';
        if ($doors) {
            (new CourierPickup($this->api))->requireEnrollment($sender['counterparty_ref']);
            $pickup=$business['addresses'][$sender['sender_address_ref'] ?? ''] ?? null;
            if (!$pickup || $pickup['cityRef']!==$sender['city_ref']) BusinessDirectory::fail();
            $ref=$pickup['ref'];
            $label=$pickup['description'];
        } else {
            $ref=$sender['handover_warehouse_ref'] ?? '';
            $point=(new WarehouseDirectory($this->api))->find($sender['city_ref'],$ref);
            if (is_wp_error($point) || $point['kind']!=='branch') BusinessDirectory::fail();
            ShipmentLifecycle::checkPoint($point,$boxes,$declared,'sending');
            $label=$point['label'];
        }
        $target=$this->destination($input);
        $service=$doors?'Doors':'Warehouse';
        $carrier=['CityRecipient'=>$input['city'],'RecipientsPhone'=>$target['person']['Phone']];
        if ($target['branch']) {
            ShipmentLifecycle::checkPoint($target['branch'],$boxes,$declared,'receiving');
            $carrier['RecipientAddress']=$input['point'];
            $service.='Warehouse';
        } else $service.='Doors';
        unset($target['branch']);
        return $target+['customer'=>$customer,'to'=>$target['recipient']['city_label'],'sender'=>$sender,
            'sender_name'=>$contact['name'],'courier_origin_label'=>$label,
            'carrier'=>$carrier+['SenderAddress'=>$ref,'ServiceType'=>$service,'PayerType'=>$input['payer']]];
    }

    /** The caller already committed the shipment reservation. No mutation is retried. */
    public function completeRecipient(array $plan,callable $checkpoint): array
    {
        $response=$this->api->call('CounterpartyGeneral','save',$plan['person'],true);
        $refs=ShipmentLifecycle::recipientRefs($response);
        if (!$refs) self::badAddress();
        $plan['carrier']+=$refs;
        $checkpoint($plan);
        if (RecipientIdentity::verify($this->api,$refs,$plan['person'])) self::badAddress();
        if ($plan['address_request']) {
            $result=$this->api->call('Address','save',['CounterpartyRef'=>$refs['Recipient']]+$plan['address_request'],true);
            if (is_wp_error($result) || ($result['success'] ?? false)!==true || !empty($result['errors']) ||
                !is_array($result['data'] ?? null) || count($result['data'])!==1 ||
                !ShipmentLifecycle::ref($result['data'][0]['Ref'] ?? null)) self::badAddress();
            $plan['carrier']['RecipientAddress']=$result['data'][0]['Ref'];
            $checkpoint($plan);
        }
        return $plan;
    }
}
