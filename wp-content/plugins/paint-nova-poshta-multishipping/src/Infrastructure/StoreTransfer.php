<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Domain\CashOnDelivery;
use Paint\NovaPoshta\Registry\{Service,Schema,Store};
defined('ABSPATH') || exit;

/** Shared reservation, creation, registry repair and printing for shipments without Woo orders. */
final class StoreTransfer
{
    public function __construct(private readonly ApiClient $api = new ApiClient()) {}

    private static function fail(): never
    {
        throw new \RuntimeException(__('Check the route, documents, payment and packed boxes. Request a fresh transfer preview.','paint-nova-poshta-multishipping'));
    }

    private static function access(): void
    {
        Service::authorize();
        if (!CourierStorage::transfersReady() || !Schema::ready()) {
            throw new \RuntimeException(__('Initialize courier storage and the shipment registry to create transfers.','paint-nova-poshta-multishipping'));
        }
    }

    public function choices(array $input): array
    {
        self::access();
        $route=(new BusinessDirectory($this->api))->route((int)$input['origin'],(int)$input['destination'],true);
        $choices=['addresses'=>[],'contacts'=>[],'company'=>$route['company']];
        if (!$route['sender_contact']) $choices['warning']=BusinessDirectory::senderWarning();
        foreach ($route['addresses'] as $key=>$a) $choices['addresses'][$key]=$a['description'];
        foreach ($route['contacts'] as $key=>$c) $choices['contacts'][$key]=$c['name'].' · '.$c['phone'];
        return $choices;
    }

    private static function boxes($input): array
    {
        if (!is_array($input) || !$input || count($input)>20) self::fail();
        $boxes=$seats=[];
        foreach ($input as $row) {
            $box=[];
            foreach (['weight','length','width','height'] as $key) {
                $value=str_replace(',','.',(string)($row[$key] ?? ''));
                if (!preg_match('/^\d{1,5}(?:\.\d{1,3})?$/D',$value) || (float)$value<0.1 || (float)$value>10000) self::fail();
                $box[$key]=(float)$value;
            }
            $boxes[]=$box;
            $seats[]=['weight'=>$box['weight'],'volumetricLength'=>$box['length'],'volumetricWidth'=>$box['width'],
                'volumetricHeight'=>$box['height'],'volumetricVolume'=>$box['length']*$box['width']*$box['height']/1000000];
        }
        return [$boxes,$seats];
    }

    private function storeRoute(array $input,array $boxes,int $declared): array
    {
        $origin=(int)$input['origin'];
        $destination=(int)($input['destination'] ?? 0);
        $handover=$input['handover'];
        $route=(new BusinessDirectory($this->api))->route($origin,$destination);
        $sender=$route['origin'];
        $sender['sender_type']=$handover;
        $sender['phone']=$route['sender_contact']['phone'];
        $address=$route['addresses'][$input['address'] ?? ''] ?? null;
        $contact=$route['contacts'][$input['contact'] ?? ''] ?? null;
        if (!$address || !$contact) BusinessDirectory::fail();
        $recipient=['name'=>$contact['name'],'phone'=>$contact['phone'],'city_label'=>$address['cityDescription'] ?: $route['destination']['name'],
            'address'=>$address['description'],'company'=>$route['company']];
        if ($handover==='doors') {
            (new CourierPickup($this->api))->requireEnrollment($sender['counterparty_ref']);
            $pickup=$route['pickup'];
            if (!$pickup || $pickup['cityRef']!==$sender['city_ref'] || $pickup['ref']===$address['ref']) BusinessDirectory::fail();
            $label=$pickup['description'];
            $ref=$pickup['ref'];
        } else {
            $ref=(new DispatchPoints($this->api))->forShipment($sender,$input,$boxes,$declared);
            $label=$sender['handover_warehouse_label'];
        }
        return ['destination'=>$destination,'to'=>$route['destination']['name'],'sender'=>$sender,
            'sender_name'=>$route['sender_contact']['name'],'recipient'=>$recipient,'courier_origin_label'=>$label,
            'carrier'=>['PayerType'=>'Sender','ServiceType'=>$handover==='doors'?'DoorsDoors':'WarehouseDoors',
                'SenderAddress'=>$ref,'CityRecipient'=>$address['cityRef'],'Recipient'=>$route['recipient_ref'],
                'ContactRecipient'=>$contact['ref'],'RecipientAddress'=>$address['ref'],'RecipientsPhone'=>$contact['phone']]];
    }

    private function compile(array $input): array
    {
        self::access();
        $customer=($input['kind'] ?? '')==='customer';
        if ($customer && !CourierStorage::accountsReady()) self::fail();
        $accounts=$customer || TransferInvoices::type($input)==='ACCOUNT';
        CourierStorage::engine(true,$accounts);
        CourierStorage::checkShipments();
        [$boxes,$seats]=self::boxes($input['boxes'] ?? []);
        $origin=(int)($input['origin'] ?? 0);
        $handover=$input['handover'] ?? '';
        $payment=$customer?'Cash':($input['payment'] ?? '');
        if (!in_array($handover,['doors','branch'],true) || !in_array($payment,['Cash','NonCash'],true)) self::fail();
        if ($customer) {
            $invoices=AccountDispatch::invoices($input);
            $cod=($input['cod_enabled'] ?? '0')==='1' ? AccountDispatch::collection($input,$invoices) : ['enabled'=>false];
            $route=(new AccountDispatch($this->api))->route($input,$boxes,$invoices['declared']);
            if (($cod['service'] ?? '')==='payment_control') {
                $options=$this->api->call('Counterparty','getCounterpartyOptions',['Ref'=>$route['sender']['counterparty_ref']]);
                if (is_wp_error($options) || ($options['success'] ?? false)!==true || !empty($options['errors'])
                    || !is_array($options['data'] ?? null) || count($options['data'])!==1
                    || !in_array($options['data'][0]['CanAfterpaymentOnGoodsCost'] ?? null,[true,1,'1'],true)) {
                    throw new \RuntimeException(__('Nova Poshta did not confirm payment control for this sender. Check the NovaPay agreement and sender settings.','paint-nova-poshta-multishipping'));
                }
            }
            $route['cod_settings']=$cod;
            $route['carrier']+=CashOnDelivery::carrier($cod);
        } else {
            $invoices=(new TransferInvoices())->verified($input);
            $route=$this->storeRoute($input,$boxes,$invoices['declared']);
        }
        $sender=$route['sender'];
        $payload=$route['carrier']+['PaymentMethod'=>$payment,'DateTime'=>wp_date('d.m.Y',null,new \DateTimeZone('Europe/Kyiv')),
            'CargoType'=>'Cargo','Weight'=>round(array_sum(array_column($boxes,'weight')),3),'SeatsAmount'=>count($boxes),
            'Description'=>'Художні матеріали','Cost'=>$invoices['declared'],'OptionsSeat'=>$seats,
            'Sender'=>$sender['counterparty_ref'],'ContactSender'=>$sender['contact_ref'],'CitySender'=>$sender['city_ref'],'SendersPhone'=>$sender['phone']];
        $quote=$this->api->call('InternetDocument','getDocumentPrice',array_intersect_key($payload,array_flip([
            'CitySender','CityRecipient','Weight','ServiceType','Cost','CargoType','SeatsAmount','OptionsSeat'])));
        if (is_wp_error($quote) || ($quote['success'] ?? false)!==true || !is_numeric($quote['data'][0]['Cost'] ?? null)
            || (float)$quote['data'][0]['Cost']<0) self::fail();
        return ['origin'=>$origin,'from'=>$sender['name'],'estimate'=>(string)$quote['data'][0]['Cost'],
            'boxes'=>$boxes,'carrier'=>$payload,'courier_account'=>$this->api->accountFingerprint()]+$route+$invoices;
    }

    private static function fingerprint(array $plan): string
    {
        foreach ($plan['documents'] as &$doc) unset($doc['values']['captured_at_utc']);
        return hash('sha256',wp_json_encode($plan,JSON_THROW_ON_ERROR));
    }

    public function preview(array $input): array
    {
        $plan=$this->compile($input);
        $token=bin2hex(random_bytes(24));
        $cache=['user'=>get_current_user_id(),'expires'=>time()+300,'input'=>$input,'hash'=>self::fingerprint($plan)];
        if (!set_transient('pnpm_transfer_'.$token,$cache,300)) self::fail();
        $amounts=[];
        foreach ($plan['documents'] as $document) {
            $amounts[]=['number'=>$document['number'],'warehouse'=>$document['warehouse'],'date'=>$document['date'],'amount'=>$document['values']['document_amount']];
        }
        return ['cod_summary'=>isset($plan['cod_settings']) ? CashOnDelivery::summary($plan['cod_settings']) : [],
            'document_type'=>$plan['documents'][0]['type'],'invoices'=>$amounts,'token'=>$token,'enabled'=>$this->api->writesEnabled(),'pickup'=>$plan['courier_origin_label'],'sender'=>$plan['sender_name'],
            'phone'=>$plan['sender']['phone'],'weight'=>$plan['carrier']['Weight'],'service'=>$plan['carrier']['ServiceType'],
            'payer'=>$plan['carrier']['PayerType'],'payment'=>$plan['carrier']['PaymentMethod'],'numbers'=>array_column($plan['documents'],'number')]
            +array_intersect_key($plan,array_flip(['recipient','from','to','estimate','boxes','total','declared']));
    }

    private function claim(array $plan,string $token): int
    {
        global $wpdb;
        return CourierStorage::transaction(function () use ($wpdb,$plan,$token) {
            $ids=array_column($plan['documents'],'id');
            $customer=isset($plan['customer']);
            // Registry direction depends on the route. The reservation key depends on the Folio type.
            $accounts=$plan['documents'][0]['type']==='ACCOUNT';
            TransferInvoices::checkAvailable($ids,$accounts);
            $bases=$customer && !$accounts ? array_unique(array_column($plan['documents'],'dispatch_basis_id')) : [];
            TransferInvoices::checkAvailable($bases,true,true);
            $newBases=array_diff($bases,array_keys(TransferInvoices::used($bases,true)));
            $now=gmdate('Y-m-d H:i:s');
            if ($wpdb->insert($wpdb->prefix.'pnpm_shipments',[
                'shipment_uuid'=>wp_generate_uuid4(),'order_id'=>0,'location_id'=>$plan['origin'],'source'=>$customer?'folio_account':'store_transfer',
                'status'=>'np_creating','idempotency_key'=>hash('sha256','transfer|'.$token),
                'sender_snapshot'=>wp_json_encode($plan['sender']),'recipient_snapshot'=>wp_json_encode($plan['recipient']),
                'request_snapshot'=>wp_json_encode($plan,JSON_THROW_ON_ERROR),'submitted_by'=>get_current_user_id(),
                'submitted_at'=>$now,'created_at'=>$now,'updated_at'=>$now])!==1) CourierStorage::fail();
            $id=(int)$wpdb->insert_id;
            foreach ($ids as $doc) {
                $claim=['shipment_id'=>$id,'document_id'=>$doc];
                if ($accounts) $claim['customer_id']=$plan['customer'] ?? 0;
                $table=$accounts?'pnpm_courier_account_documents':'pnpm_courier_transfer_documents';
                if ($wpdb->insert($wpdb->prefix.$table,$claim)!==1) CourierStorage::fail();
            }
            // Reserve a verified basis once, without attaching it to the registry or adding its value.
            foreach ($newBases as $basis) {
                if ($wpdb->insert($wpdb->prefix.'pnpm_courier_account_documents',[
                    'shipment_id'=>$id,'document_id'=>$basis,'customer_id'=>$plan['customer']])!==1) CourierStorage::fail();
            }
            CourierStorage::event(0,$customer?'account_claimed':'transfer_claimed',['shipment_id'=>$id,'document_type'=>$plan['documents'][0]['type'],'documents'=>$ids]);
            return $id;
        });
    }

    public function create(string $token,bool $customer=false): array
    {
        self::access();
        return (new CourierPickup($this->api))->locked(function () use ($token,$customer) {
            global $wpdb;
            if (!preg_match('/^[a-f0-9]{48}$/D',$token) || !$this->api->writesEnabled()) self::fail();
            $cache=get_transient('pnpm_transfer_'.$token);
            if (!$cache || $cache['user']!==get_current_user_id() || $cache['expires']<time()) self::fail();
            if ($customer!== (($cache['input']['kind'] ?? '')==='customer')) self::fail();
            $plan=$this->compile($cache['input']);
            if ($cache['expires']<time() || !hash_equals($cache['hash'],self::fingerprint($plan))) self::fail();
            $hasDraft=$customer && !empty($cache['input']['draft']);
            if ($hasDraft) AccountDrafts::check($cache['input']);
            $id=$this->claim($plan,$token);
            delete_transient('pnpm_transfer_'.$token);
            if ($customer) {
                try {
                    $plan=(new AccountDispatch($this->api))->completeRecipient($plan,static function($snapshot) use ($wpdb,$id) {
                        if ($wpdb->update($wpdb->prefix.'pnpm_shipments',['request_snapshot'=>wp_json_encode($snapshot,JSON_THROW_ON_ERROR),
                            'updated_at'=>gmdate('Y-m-d H:i:s')],['id'=>$id,'status'=>'np_creating'])!==1) CourierStorage::fail();
                    });
                } catch (\Throwable $e) {
                    if ($wpdb->update($wpdb->prefix.'pnpm_shipments',['status'=>'np_recipient_mismatch',
                        'updated_at'=>gmdate('Y-m-d H:i:s')],['id'=>$id,'status'=>'np_creating'])!==1) CourierStorage::fail();
                    throw new \RuntimeException(__('Recipient or address verification failed before TTN creation. Check Nova Poshta and shipment history.','paint-nova-poshta-multishipping'));
                }
            }
            // The durable claim survives process failure and ambiguous carrier replies.
            $response=$this->api->call('InternetDocumentGeneral','save',$plan['carrier'],true);
            $created=ShipmentLifecycle::createdDocument($response);
            if (!$created) {
                $failure=CarrierWriteFailure::capture('document',$response);
                if ($wpdb->update($wpdb->prefix.'pnpm_shipments',['status'=>'np_unknown','response_snapshot'=>wp_json_encode($failure),
                    'updated_at'=>gmdate('Y-m-d H:i:s')],['id'=>$id,'status'=>'np_creating'])!==1) CourierStorage::fail();
                throw new \RuntimeException(CarrierWriteFailure::message($failure));
            }
            // Keep printing available even if registry persistence fails later.
            if ($wpdb->update($wpdb->prefix.'pnpm_shipments',['status'=>'np_created','np_ref'=>$created['Ref'],
                'ttn_number'=>$created['IntDocNumber'],'response_snapshot'=>wp_json_encode($created),'updated_at'=>gmdate('Y-m-d H:i:s')],
                ['id'=>$id,'status'=>'np_creating'])!==1) CourierStorage::fail();
            // Never report a failed shipment when only draft cleanup failed.
            if ($hasDraft) {
                try { AccountDrafts::complete($cache['input']); } catch (\Throwable $e) { /* Invoice claims still prevent a duplicate. */ }
            }
            $registry=0;
            try { $registry=$this->register($id); } catch (\Throwable $e) { /* Local-only repair is available in history. */ }
            return ['id'=>$id,'ttn'=>$created['IntDocNumber'],'registry'=>$registry];
        });
    }

    public function row(int $id,bool $lock=false): array
    {
        global $wpdb;
        Service::authorize();
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}pnpm_shipments WHERE source IN ('store_transfer','folio_account') AND order_id=0 AND id=%d".($lock?' FOR UPDATE':''),$id),ARRAY_A);
        if (!$row || $row['status']!=='np_created') self::fail();
        $snapshot=json_decode($row['request_snapshot'],true);
        if (($snapshot['courier_account'] ?? '')!==$this->api->accountFingerprint()) self::fail();
        return $row;
    }

    /** Retry only the local classification and links, never the carrier operation. */
    public function register(int $id): int
    {
        self::access();
        global $wpdb;
        $store=new Store();
        return $store->transaction(function () use ($id,$store,$wpdb) {
            $row=$this->row($id,true);
            $response=json_decode($row['response_snapshot'],true);
            if (!empty($response['registry_id'])) return (int)$response['registry_id'];
            $plan=json_decode($row['request_snapshot'],true);
            $snapshot=array_intersect_key($plan['carrier'],array_flip(['Cost','DateTime','Weight','SeatsAmount','PayerType','ServiceType','AfterpaymentOnGoodsCost','BackwardDeliveryData']));
            $snapshot+=['RecipientDescription'=>$plan['recipient']['company'],'RecipientContactPerson'=>$plan['recipient']['name'],
                'CityRecipientDescription'=>$plan['recipient']['city_label'],'RecipientAddressDescription'=>$plan['recipient']['address']];
            if (isset($response['CostOnSite'])) $snapshot['CostOnSite']=$response['CostOnSite'];
            $result=$store->registerTransfer($row['ttn_number'],$snapshot,$plan['documents'],$row['source']==='folio_account');
            $response['registry_id']=$result;
            if ($wpdb->update($wpdb->prefix.'pnpm_shipments',['response_snapshot'=>wp_json_encode($response)],['id'=>$id])!==1) CourierStorage::fail();
            return $result;
        });
    }
}
