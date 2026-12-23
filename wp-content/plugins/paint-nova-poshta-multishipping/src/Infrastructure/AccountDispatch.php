<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Domain\{CashOnDelivery,DeliveryPolicy};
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

    public static function catalogue(array $input): array
    {
        self::customer($input);
        $items=(new TransferInvoices())->listing($input,true,true);
        $used=TransferInvoices::used(array_column($items,'id'),TransferInvoices::type($input,true)==='ACCOUNT');
        foreach ($items as &$row) {
            $row['used']=isset($used[$row['id']]);
            $row['amount']=DocumentValues::money($row['amount']);
            unset($row['partner'],$row['partner_name']);
        }
        unset($row);
        usort($items,static fn($a,$b)=>[$b['date'],$b['id']]<=>[$a['date'],$a['id']]);
        return $items;
    }

    /** Pin list selections to IDs. Old drafts and manual entry still use printed numbers. */
    private static function selection(array $input,array $items): array
    {
        $ids=$input['document_ids'] ?? '';
        $text=trim($input['numbers'] ?? '');
        if ($ids!=='') {
            if (!is_string($ids) || !preg_match('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9}){0,19}$/D',$ids)) self::badNumbers();
            $index=array_column($items,null,'id');
            $chosen=[];
            foreach (explode(',',$ids) as $id) {
                if (!isset($index[$id]) || isset($chosen[$id])) self::badNumbers();
                $chosen[$id]=$index[$id];
            }
            if (implode(', ',array_column($chosen,'number'))!==$text) self::badNumbers();
            return $chosen;
        }
        $numbers=[];
        $printed=array_column($items,'number');
        foreach (preg_split('/[,;]+/u',$text,-1,PREG_SPLIT_NO_EMPTY) as $part) {
            $part=trim($part);
            // A suffix can itself contain spaces. Preserve exact matches before legacy whitespace splitting.
            if (in_array($part,$printed,true)) $numbers[]=$part;
            else array_push($numbers,...preg_split('/\s+/u',$part,-1,PREG_SPLIT_NO_EMPTY));
        }
        if (!$numbers || count($numbers)>20) self::badNumbers();
        $chosen=[];
        foreach ($numbers as $number) {
            $matches=array_filter($items,static function($row) use ($number) {
                if ($row['number']===$number) return true;
                return ctype_digit($number) && preg_match('/^(\d+)/D',$row['number'],$m) && $m[1]===$number;
            });
            if (count($matches)!==1) self::badNumbers();
            $item=reset($matches);
            if (isset($chosen[$item['id']])) self::badNumbers();
            $chosen[$item['id']]=$item;
        }
        return $chosen;
    }

    public static function invoices(array $input): array
    {
        $partner=self::customer($input);
        $type=TransferInvoices::type($input,true);
        $accounts=$type==='ACCOUNT';
        $chosen=self::selection($input,(new TransferInvoices())->listing($input,true));
        TransferInvoices::checkAvailable(array_keys($chosen),$accounts);
        $enabled=$input['cod_enabled'] ?? '0';
        if (!in_array($enabled,['0','1'],true)) throw new \InvalidArgumentException('Invalid preparation request.');
        $docs=[];
        $total=0;
        $folio=new Folio();
        foreach ($chosen as $item) {
            $doc=$folio->preview(['type'=>$type,'role'=>$accounts?'sale_account':'sale_expense',
                'verification'=>'api','document_id'=>$item['id']]+$item,
                ['partner_code'=>$partner,'direction'=>'outgoing'],$enabled==='1');
            $amount=$doc['values']['document_amount'];
            if ($amount===null || $amount!==DocumentValues::money($item['amount']) || (float)$amount<=0
                || ($doc['api_snapshot']['accounted'] ?? null)===false) self::badNumbers();
            $total+=(int)str_replace('.','',$amount);
            // Matching an account is a duplicate check, not consent to attach another document.
            if (isset($doc['related_account'])) {
                $doc['dispatch_basis_id']=$doc['related_account']['id'];
                unset($doc['related_account']);
            }
            $docs[]=$doc;
        }
        TransferInvoices::checkAvailable(array_column($docs,'dispatch_basis_id'),true,true);
        return ['documents'=>$docs,'total'=>number_format($total/100,2,'.',''),'declared'=>intdiv($total+99,100)];
    }

    /** One shipment, possibly several documents. Never take amounts from a Woo order or rounded Cost. */
    public static function collection(array $input,array $invoices): array
    {
        $policy=DeliveryPolicy::load();
        $role=get_userdata((int)$input['customer'])->roles[0] ?? 'customer';
        $profile=($policy['role_segments'][$role] ?? 'retail')==='partner'?'partner':'retail';
        $limit=array_sum(array_column($invoices['documents'],'collection_limit'));
        $cod=CashOnDelivery::review([
            'enabled'=>'1','amount'=>$input['cod_amount'] ?? '','service'=>$input['cod_service'] ?? '',
            'fee_payer'=>$input['cod_fee_payer'] ?? '',
        ],[
            'payment'=>'cod','total'=>$invoices['total'],'paid'=>false,
            'groups'=>[$input['origin']=>[]],'profile'=>$policy['profiles'][$profile],
        ]);
        if ((int)str_replace('.','',$cod['amount'])>$limit) {
            throw new \RuntimeException(sprintf(__('Check advances and payments. The maximum collection for the selected documents is %s UAH.','paint-nova-poshta-multishipping'),number_format($limit/100,2,'.','')));
        }
        return $cod;
    }

    private static function badNumbers(): never
    {
        throw new \RuntimeException(__('Select 1–20 current documents of one type for this customer and dispatch location. Check dates, numbers and suffixes.','paint-nova-poshta-multishipping'));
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
            $ref=(new DispatchPoints($this->api))->forShipment($sender,$input,$boxes,$declared);
            $label=$sender['handover_warehouse_label'];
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
