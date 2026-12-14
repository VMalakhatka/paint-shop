<?php
namespace Paint\NovaPoshta\Infrastructure;
use Paint\NovaPoshta\Domain\FolioWarehouseLocations;
use Paint\NovaPoshta\Registry\{Catalog,DocumentValues,Folio,Record,Service};
defined('ABSPATH') || exit;

final class TransferInvoices
{
    /** Filter at the physical origin, including every accounting warehouse assigned to it. */
    public function listing(array $input,bool $accounts=false): array
    {
        Service::authorize();
        $origin=(int)($input['origin'] ?? 0);
        $warehouses=array_keys(FolioWarehouseLocations::byWarehouse(),$origin,true);
        if (!$origin || !isset(BusinessDirectory::locations()[$origin]) || !$warehouses) {
            throw new \RuntimeException(__('Check Folio warehouse assignments for the dispatch location.','paint-nova-poshta-multishipping'));
        }
        $query=['type'=>$accounts?'ACCOUNT':'EXPENSE','warehouses'=>implode(',',$warehouses),'date_from'=>$input['date_from'] ?? '',
            'date_to'=>$input['date_to'] ?? '','cursor'=>''];
        $partner=Record::text($input['partner'] ?? '',32);
        $catalog=new Catalog();
        $items=[];
        for ($i=0;$i<10;$i++) {
            $page=$catalog->documents($query,['partner_code'=>$partner]);
            foreach ($page['items'] as $row) {
                if (!$accounts && !preg_match('/^\s*\*?\s*перем[еі]щ/iu',$row['operation'])) continue;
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
        throw new \RuntimeException(__('Select 1–20 current transfer invoices with positive amounts from the dispatch location.','paint-nova-poshta-multishipping'));
    }

    public static function checkAvailable(array $ids,bool $accounts=false): void
    {
        global $wpdb;
        $table=$accounts?'account_documents':'transfer_documents';
        $type=$accounts?'ACCOUNT':'EXPENSE';
        $list=implode(',',array_map('absint',$ids));
        $exists=$wpdb->get_var("SELECT document_id FROM {$wpdb->prefix}pnpm_courier_{$table} WHERE document_id IN ($list) LIMIT 1");
        if ($wpdb->last_error) CourierStorage::fail();
        $linked=$wpdb->get_var("SELECT id FROM {$wpdb->prefix}pnpm_registry_links WHERE active=1 AND document_type='$type' AND document_id IN ('".implode("','",array_map('absint',$ids))."') LIMIT 1");
        if ($wpdb->last_error) CourierStorage::fail();
        if (($exists || $linked) && $accounts) throw new \RuntimeException(__('An invoice has already been used. Check the registry and shipment history.','paint-nova-poshta-multishipping'));
        if ($exists || $linked) throw new \RuntimeException(__('An invoice already belongs to a shipment. Check the registry and transfer history.','paint-nova-poshta-multishipping'));
    }

    public function verified(array $input): array
    {
        $ids=$input['documents'] ?? [];
        if (!is_array($ids) || !$ids || count($ids)>20) self::fail();
        foreach ($ids as $id) if (!is_string($id) || !preg_match('/^[1-9]\d{0,9}$/D',$id)) self::fail();
        if (count(array_unique($ids))!==count($ids)) self::fail();
        sort($ids,SORT_NUMERIC);
        self::checkAvailable($ids);
        $rows=array_column($this->listing($input),null,'id');
        $documents=[];
        $total=0;
        $folio=new Folio();
        foreach ($ids as $id) {
            if (!isset($rows[$id])) self::fail();
            $row=$rows[$id];
            $doc=$folio->preview(['type'=>'EXPENSE','role'=>'other','verification'=>'api','document_id'=>$id]+$row,
                ['partner_code'=>$row['partner'],'direction'=>'internal']);
            $amount=$doc['values']['document_amount'];
            if ($amount===null || $amount!==DocumentValues::money($row['amount']) || (float)$amount<=0) self::fail();
            $total+=(int)str_replace('.','',$amount);
            $doc['transfer']=array_intersect_key($row,array_flip(['operation','source_info','additional_info']));
            $documents[]=$doc;
        }
        return ['documents'=>$documents,'total'=>number_format($total/100,2,'.',''),'declared'=>intdiv($total+99,100)];
    }
}
