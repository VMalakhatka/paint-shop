<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Domain\FolioWarehouseLocations;
use Paint\NovaPoshta\Registry\{Catalog,DocumentValues,Folio,Record,Service};
defined('ABSPATH') || exit;

final class TransferInvoices
{
    /** Older transfer forms only supported EXPENSE. Older customer forms only supported ACCOUNT. */
    public static function type(array $input,bool $customer=false): string
    {
        $type=$input['document_type'] ?? ($customer?'ACCOUNT':'EXPENSE');
        if (!in_array($type,['EXPENSE','ACCOUNT'],true)) throw new \InvalidArgumentException('Invalid document selection.');
        if ($type==='ACCOUNT' && !CourierStorage::accountsReady()) throw new \RuntimeException('Initialize courier storage before continuing.');
        return $type;
    }

    /** Filter at the physical origin, including every accounting warehouse assigned to it. */
    public function listing(array $input,bool $customer=false,bool $browse=false): array
    {
        Service::authorize();
        $type=self::type($input,$customer);
        $locations=BusinessDirectory::locations();
        $map=FolioWarehouseLocations::byWarehouse();
        $origin=(int)($input['origin'] ?? 0);
        // Only a customer catalogue may span multiple physical dispatch locations.
        $all=$customer && $browse && ($input['origin'] ?? '')==='';
        $warehouses=array_keys(array_filter($map,static fn($id)=>$id && isset($locations[$id]) && ($all || $id===$origin)));
        if (!$warehouses) {
            throw new \RuntimeException(__('Check Folio warehouse assignments for the dispatch location.','paint-nova-poshta-multishipping'));
        }
        $query=['type'=>$type,'warehouses'=>implode(',',$warehouses),'date_from'=>$input['date_from'] ?? '',
            'date_to'=>$input['date_to'] ?? '','cursor'=>''];
        $partner=Record::text($input['partner'] ?? '',32);
        $catalog=new Catalog();
        $items=[];
        for ($i=0;$i<10;$i++) {
            $page=$catalog->documents($query,['partner_code'=>$partner]);
            foreach ($page['items'] as $row) {
                if (!$customer && !preg_match('/^\s*\*?\s*перем[еі]щ/iu',$row['operation'])) continue;
                if ($customer) {
                    $row['origin']=(string)$map[$row['warehouse']];
                    $row['location']=$locations[$row['origin']]['name'];
                }
                if (isset($items[$row['id']])) self::fail();
                $items[$row['id']]=$row;
            }
            if ($page['cursor']==='') return array_values($items);
            $query['cursor']=$page['cursor'];
        }
        throw new \RuntimeException(__('Too many documents. Shorten the date range.','paint-nova-poshta-multishipping'));
    }

    private static function fail(): never
    {
        throw new \RuntimeException(__('Select 1–20 current transfer documents of one type with positive amounts from the dispatch location.','paint-nova-poshta-multishipping'));
    }

    /** Both the picker and the final locked reservation consult the same exclusions. */
    public static function used(array $ids,bool $accounts,bool $asBasis=false): array
    {
        if (!$ids) return [];
        global $wpdb;
        $table=$accounts?'account_documents':'transfer_documents';
        $type=$accounts?'ACCOUNT':'EXPENSE';
        $numbers=array_map('absint',$ids);
        $list=implode(',',$numbers);
        $quoted=implode("','",$numbers);
        // An expense reserves its basis against dispatch by account, not against other distinct expenses.
        $directOnly=$accounts && $asBasis ? " AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->prefix}pnpm_courier_transfer_documents e WHERE e.shipment_id=d.shipment_id)" : '';
        $used=$wpdb->get_col("SELECT d.document_id FROM {$wpdb->prefix}pnpm_courier_{$table} d WHERE d.document_id IN ($list)$directOnly
            UNION ALL SELECT document_id FROM {$wpdb->prefix}pnpm_registry_links
            WHERE active=1 AND document_type='$type' AND document_id IN ('$quoted')");
        if ($wpdb->last_error) CourierStorage::fail();
        return array_fill_keys($used,true);
    }

    public static function checkAvailable(array $ids,bool $accounts=false,bool $asBasis=false): void
    {
        if (!self::used($ids,$accounts,$asBasis)) return;
        throw new \RuntimeException(__('A document is already linked or reserved. Check the registry and shipment history.','paint-nova-poshta-multishipping'));
    }

    public function verified(array $input): array
    {
        Service::authorize();
        $type=self::type($input);
        $ids=$input['documents'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids)>20) self::fail();
        foreach ($ids as $id) if (!is_string($id) || !preg_match('/^[1-9]\d{0,9}$/D',$id)) self::fail();
        if (count(array_unique($ids))!==count($ids)) self::fail();
        sort($ids,SORT_NUMERIC);
        self::checkAvailable($ids,$type==='ACCOUNT');
        $rows=array_column($this->listing($input),null,'id');
        $documents=[];
        $total=0;
        $folio=new Folio();
        $basisIds=[];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) self::fail();
            $row=$rows[$id];
            $doc=$folio->preview(['type'=>$type,'role'=>'other','verification'=>'api','document_id'=>$id]+$row,
                ['partner_code'=>$row['partner'],'direction'=>'internal']);
            $amount=$doc['values']['document_amount'];
            if ($amount===null || $amount!==DocumentValues::money($row['amount']) || (float)$amount<=0) self::fail();
            if ($type==='ACCOUNT' && ($doc['api_snapshot']['accounted'] ?? null)===false) self::fail();
            // The account may have moved to the archive. A match is a duplicate check only,
            // never a request to add a second document or a sale to an internal transfer.
            if ($type==='EXPENSE' && CourierStorage::accountsReady()) {
                $basis=$folio->matchedBasisAccount($doc);
                if ($basis) $basisIds[]=$basis['id'];
            }
            $total+=(int)str_replace('.','',$amount);
            $doc['transfer']=array_intersect_key($row,array_flip(['operation','source_info','additional_info']));
            $documents[]=$doc;
        }
        if ($basisIds) self::checkAvailable(array_unique($basisIds),true);
        return ['documents'=>$documents,'total'=>number_format($total/100,2,'.',''),'declared'=>intdiv($total+99,100)];
    }
}
