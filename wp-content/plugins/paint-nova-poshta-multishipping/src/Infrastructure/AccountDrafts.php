<?php
namespace Paint\NovaPoshta\Infrastructure;

use Paint\NovaPoshta\Registry\Service;

defined('ABSPATH') || exit;

/** Shared by shipment managers on this site. No reservations, API credentials or preview tokens. */
final class AccountDrafts
{
    private const OPTION = 'pnpm_folio_dispatch_drafts';

    private static function read(): array
    {
        Service::authorize();
        return get_option(self::OPTION, []);
    }

    private static function write(array $rows): void
    {
        if (!update_option(self::OPTION, $rows, false)) {
            throw new \RuntimeException('Could not save the shipment drafts. Keep this page open and try again.');
        }
    }

    private static function summary(string $key, array $row): array
    {
        $data = $row['data'];
        $label = implode(' · ', array_filter([
            $data['partner'].' #'.$data['customer'],
            ($data['document_type'] ?? '')==='EXPENSE' ? __('Expense document','paint-nova-poshta-multishipping') : '',
            $data['numbers'] ?? '', $data['city_query'] ?? '',
            wp_date('d.m.Y H:i', $row['time']),
        ]));
        return ['ref'=>$key, 'label'=>$label, 'revision'=>$row['revision']];
    }

    public static function items(int $customer): array
    {
        $items = [];
        foreach (self::read() as $key=>$row) {
            $id = (int)$row['data']['customer'];
            if ($customer && $id !== $customer) continue;
            if (trim((string)get_user_meta($id,'_folio_partner_short_name',true)) !== $row['data']['partner']) continue;
            $items[] = self::summary($key, $row);
        }
        return $items;
    }

    private static function conflict(): never
    {
        throw new \RuntimeException('This draft changed or was removed. Reopen it before continuing.');
    }

    private static function current(array $rows, string $key, string $revision): array
    {
        if (!isset($rows[$key]) || (string)$rows[$key]['revision'] !== $revision) self::conflict();
        $data = $rows[$key]['data'];
        AccountDispatch::customer($data);
        return $data;
    }

    public static function open(string $key, int $customer): array
    {
        $rows = self::read();
        if (!isset($rows[$key])) self::conflict();
        $row = $rows[$key];
        $data = self::current($rows, $key, (string)$row['revision']);
        if ($customer && (int)$data['customer'] !== $customer) self::conflict();
        return self::summary($key, $row) + ['data'=>$data];
    }

    /** The same lock guards shipment creation. An old tab cannot overwrite or revive a consumed draft. */
    public static function save(string $key, string $revision, array $data): array
    {
        return (new CourierPickup())->locked(static function () use ($key,$revision,$data) {
            AccountDispatch::customer($data);
            $rows = self::read();
            if ($key === '') {
                if ($revision !== '') self::conflict();
                if (count($rows) >= 100) throw new \RuntimeException('There are 100 drafts. Delete an unused draft first.');
                $key = wp_generate_uuid4();
            } else {
                $old = self::current($rows, $key, $revision);
                if ($old['customer'] !== $data['customer'] || $old['partner'] !== $data['partner']) self::conflict();
                if ($old === $data) return self::summary($key, $rows[$key]);
            }
            $row = ['revision'=>(int)$revision+1, 'time'=>time(), 'data'=>$data];
            self::write([$key=>$row] + $rows);
            return self::summary($key, $row);
        });
    }

    public static function remove(string $key, string $revision, int $customer): void
    {
        (new CourierPickup())->locked(static function () use ($key,$revision,$customer) {
            $rows = self::read();
            $data = self::current($rows, $key, $revision);
            if ($customer && (int)$data['customer'] !== $customer) self::conflict();
            unset($rows[$key]);
            self::write($rows);
        });
    }

    /** Re-check under the create lock, before the first reservation or carrier write. */
    public static function check(array $input): void
    {
        $data = self::current(self::read(), $input['draft'], $input['revision']);
        $defaults=['document_type'=>'ACCOUNT','document_ids'=>'','cod_enabled'=>'0','cod_amount'=>'','cod_service'=>'','cod_fee_payer'=>''];
        foreach ($data+$defaults as $field=>$value) {
            if (($input[$field] ?? $defaults[$field] ?? '') !== $value) self::conflict();
        }
    }

    /** Called under the create lock only after a confirmed TTN is durable. */
    public static function complete(array $input): void
    {
        $rows = self::read();
        $key = $input['draft'];
        if (!isset($rows[$key]) || (string)$rows[$key]['revision'] !== $input['revision']) return;
        unset($rows[$key]);
        self::write($rows);
    }
}
