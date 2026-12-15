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

    private function read(string $method,array $params,?bool &$complete=null): array
    {
        $response = $this->api->call('Counterparty',$method,$params);
        if (is_wp_error($response)) throw new \RuntimeException($response->get_error_message());
        if (($response['success'] ?? false)!==true || !empty($response['errors']) || !is_array($response['data'] ?? null)) {
            throw new \RuntimeException(__('Could not read the Nova Poshta directory. Load the addresses and contacts again.','paint-nova-poshta-multishipping'));
        }
        if ($method==='getCounterpartyContactPersons') {
            $count=count($response['data']);
            $total=$response['info']['totalCount'] ?? null;
            $complete=empty($response['warnings']) && ($total===null ? $count<100 : ctype_digit((string)$total) && (int)$total===$count);
        }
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
        $raw=$this->read('getCounterpartyContactPersons',['Ref'=>$ref,'Page'=>1],$complete);
        $contacts=$directory->normalizeContacts($raw);
        $result = ['addresses'=>[], 'contacts'=>[]];
        // A missing name or unusable phone does not establish that an old Ref disappeared.
        if ($role==='Sender') {
            $result['contact_refs']=array_column($contacts,'ref');
            $result['contacts_complete']=$complete && count($raw)===count($contacts);
        }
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

    public static function senderWarning(): string
    {
        return __('The warehouse sender contact no longer matches the Nova Poshta directory. Ask an administrator to check the contact and phone in sender settings. No TTN creation was started.','paint-nova-poshta-multishipping');
    }

    public static function pickupWarning(): string
    {
        return __('The pickup contact could not be verified. Check the sender name and phone in Nova Poshta and in the warehouse settings. No pickup was booked.','paint-nova-poshta-multishipping');
    }

    /** Follow a changed reference only for a pickup, never rewrite a TTN or a mapping. */
    public function verifyPickupContact(array $sender,string $name,array $previous): void
    {
        $business=$this->senders()[$sender['counterparty_ref']] ?? [];
        $address=$business['addresses'][$sender['sender_address_ref']] ?? [];
        $phone=ltrim($sender['phone'],'+');
        $contact=$business['contacts'][$sender['contact_ref'].'|'.$phone] ?? [];
        if (($address['cityRef'] ?? '')!==$sender['city_ref'] || ($contact['name'] ?? '')!==$name) {
            throw new SenderContactMismatch(self::pickupWarning());
        }
        if (!$previous) return;
        $matches=array_filter($business['contacts'],static fn($person)=>$person['phone']===$phone);
        if (!$business['contacts_complete'] || count($matches)!==1 || array_intersect($previous,$business['contact_refs'])) {
            throw new SenderContactMismatch(self::pickupWarning());
        }
    }

    public function route(int $origin,int $destination,bool $choicesOnly=false): array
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
        // A missing dispatch contact must not hide the receiving store's directory.
        if (!$contact && !$choicesOnly) throw new SenderContactMismatch(self::senderWarning());
        if (!preg_match('/^(?:\d{8}|\d{10})$/D',$code) || $name==='') self::fail();

        // Sender and Recipient have distinct NP references, even for the same proprietor.
        $matches=[];
        foreach ($this->read('getCounterparties',['CounterpartyProperty'=>'Recipient','FindByString'=>$name,'Page'=>1]) as $candidate) {
            if (trim((string)($candidate['EDRPOU'] ?? ''))===$code && ShipmentLifecycle::ref($candidate['Ref'] ?? null)) $matches[]=$candidate;
        }
        if (count($matches)!==1) throw new \RuntimeException(__('No unique recipient business matches the sender in Nova Poshta. Check the recipient directory.','paint-nova-poshta-multishipping'));
        $recipient=$this->details($matches[0]['Ref'],'Recipient');
        $addresses=array_filter($recipient['addresses'],static fn($a)=>$a['cityRef']===$to['city_ref']);
        if (!$addresses) throw new \RuntimeException(__('Nova Poshta has no receiving address for this business in the selected store city.','paint-nova-poshta-multishipping'));
        if (!$recipient['contacts']) throw new \RuntimeException(__('Nova Poshta has no recipient contact with a valid phone for this business.','paint-nova-poshta-multishipping'));
        $pickup=$business['addresses'][$from['sender_address_ref'] ?? ''] ?? null;
        return ['origin'=>$from,'destination'=>$to,'sender_contact'=>$contact,'pickup'=>$pickup,
            'recipient_ref'=>$matches[0]['Ref'],'company'=>$name,'addresses'=>$addresses,'contacts'=>$recipient['contacts']];
    }
}
