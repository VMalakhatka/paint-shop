<?php
namespace Paint\NovaPoshta\Infrastructure;
defined('ABSPATH') || exit;

/** Only verified business directory entries may supply NP references. */
final class BusinessDirectory
{
    public function __construct(private readonly ApiClient $api) {}

    public static function locations(): array
    {
        $locations = [];
        foreach ((array)get_option('pnpm_location_mappings',[]) as $id=>$row) {
            if (($row['enabled'] ?? '') !== 'yes' || !ShipmentLifecycle::ref($row['counterparty_ref'] ?? null)
                || !ShipmentLifecycle::ref($row['city_ref'] ?? null)) continue;
            $term = get_term((int)$id,'location');
            if ($term && !is_wp_error($term)) $locations[$id] = ['name'=>$term->name] + $row;
        }
        return $locations;
    }

    private function read(string $method,array $params): array
    {
        $response = $this->api->call('Counterparty',$method,$params);
        if (is_wp_error($response) || ($response['success'] ?? false)!==true || !empty($response['errors'])
            || !is_array($response['data'] ?? null)) self::fail();
        return $response['data'];
    }

    public static function fail(): never
    {
        throw new \RuntimeException(__('Check the business, city, address and contact in the Nova Poshta directory.','paint-nova-poshta-multishipping'));
    }

    private function details(string $ref,string $role): array
    {
        $directory = new SenderDirectory($this->api);
        $addresses = $directory->normalizeAddresses($this->read('getCounterpartyAddresses',['Ref'=>$ref,'CounterpartyProperty'=>$role]));
        $contacts = $directory->normalizeContacts($this->read('getCounterpartyContactPersons',['Ref'=>$ref,'Page'=>1]));
        $result = ['addresses'=>[], 'contacts'=>[]];
        foreach ($addresses as $address) {
            if (ShipmentLifecycle::ref($address['ref']) && $address['description']!=='') $result['addresses'][$address['ref']]=$address;
        }
        foreach ($contacts as $person) {
            if (!ShipmentLifecycle::ref($person['ref']) || $person['description']==='') continue;
            foreach (preg_split('/[,;]/',$person['phones']) as $value) {
                $phone=preg_replace('/\D/','',$value);
                if (preg_match('/^380\d{9}$/D',$phone)) {
                    $result['contacts'][$person['ref'].'|'.$phone]=['ref'=>$person['ref'],'phone'=>$phone,'name'=>$person['description']];
                }
            }
        }
        return $result;
    }

    public function senders(): array
    {
        \Paint\NovaPoshta\Registry\Service::authorize();
        $senders=[];
        $known=array_column(self::locations(),'counterparty_ref');
        foreach ($this->read('getCounterparties',['CounterpartyProperty'=>'Sender','Page'=>1]) as $row) {
            $ref=$row['Ref'] ?? '';
            if (in_array($ref,$known,true)) $senders[$ref]=$this->details($ref,'Sender') + ['company'=>$row];
        }
        if (!$senders) self::fail();
        return $senders;
    }

    public function route(int $origin,int $destination): array
    {
        $locations=self::locations();
        $from=$locations[$origin] ?? [];
        $to=$locations[$destination] ?? [];
        if (!$from || !$to || $origin===$destination || $from['counterparty_ref']!==$to['counterparty_ref']) self::fail();
        $business=$this->senders()[$from['counterparty_ref']] ?? [];
        $company=$business['company'] ?? [];
        $code=trim((string)($company['EDRPOU'] ?? ''));
        $name=trim((string)($company['Description'] ?? ''));
        $contact=$business['contacts'][($from['contact_ref'] ?? '').'|'.ltrim($from['phone'] ?? '','+')] ?? [];
        if (!$contact || !preg_match('/^(?:\d{8}|\d{10})$/D',$code) || $name==='') self::fail();

        // Sender and Recipient have distinct NP references, even for the same proprietor.
        $matches=[];
        foreach ($this->read('getCounterparties',['CounterpartyProperty'=>'Recipient','FindByString'=>$name,'Page'=>1]) as $candidate) {
            if (trim((string)($candidate['EDRPOU'] ?? ''))===$code && ShipmentLifecycle::ref($candidate['Ref'] ?? null)) $matches[]=$candidate;
        }
        if (count($matches)!==1) self::fail();
        $recipient=$this->details($matches[0]['Ref'],'Recipient');
        $addresses=array_filter($recipient['addresses'],static fn($a)=>$a['cityRef']===$to['city_ref']);
        if (!$addresses || !$recipient['contacts']) self::fail();
        $pickup=$business['addresses'][$from['sender_address_ref'] ?? ''] ?? null;
        return ['origin'=>$from,'destination'=>$to,'sender_contact'=>$contact,'pickup'=>$pickup,
            'recipient_ref'=>$matches[0]['Ref'],'company'=>$name,'addresses'=>$addresses,'contacts'=>$recipient['contacts']];
    }
}
