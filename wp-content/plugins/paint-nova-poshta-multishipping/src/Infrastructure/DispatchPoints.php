<?php
namespace Paint\NovaPoshta\Infrastructure;
defined('ABSPATH') || exit;

/** A warehouse's default lives in the sender mapping. Shortcuts never modify that mapping. */
final class DispatchPoints
{
    private const PREFIX = 'pnpm_dispatch_points_';

    public function __construct(private readonly ApiClient $api = new ApiClient()) {}

    public static function choices(int $location, array $sender): array
    {
        $items = [];
        $default = $sender['handover_warehouse_ref'] ?? '';
        if (ShipmentLifecycle::ref($default)) {
            $items[$default] = ['ref'=>$default, 'label'=>($sender['handover_warehouse_label'] ?? '') ?: $default, 'primary'=>true];
        }
        foreach ((array)get_option(self::PREFIX.$location, []) as $ref=>$entry) {
            if (ShipmentLifecycle::ref($ref) && $ref !== $default && ($entry['city_ref'] ?? '') === $sender['city_ref']
                && !empty($entry['label']) && is_string($entry['label'])) {
                $items[$ref] = ['ref'=>$ref, 'label'=>$entry['label'], 'primary'=>false];
            }
        }
        return array_values($items);
    }

    private static function invalid(): never
    {
        throw new \RuntimeException(__('Choose an active sender branch in the dispatch city. Check the branch number and try again.', 'paint-nova-poshta-multishipping'));
    }

    public function resolve(array $sender, mixed $ref): array
    {
        if (!ShipmentLifecycle::ref($ref) || !ShipmentLifecycle::ref($sender['city_ref'] ?? null)) self::invalid();
        $point = (new WarehouseDirectory($this->api))->find($sender['city_ref'], $ref);
        if (is_wp_error($point) || $point['kind'] !== 'branch' || !$point['selectable'] || $point['label'] === '') self::invalid();
        return $point;
    }

    /** Resolve at both preview and submission, even when a shortcut is saved. */
    public function forShipment(array &$sender, array $input, array $boxes, int $declared): string
    {
        $ref = $input['dispatch_ref'] ?? '';
        $point = $this->resolve($sender, $ref === '' ? ($sender['handover_warehouse_ref'] ?? '') : $ref);
        ShipmentLifecycle::checkPoint($point, $boxes, $declared, 'sending');
        $sender['handover_warehouse_label'] = $point['label'];
        $sender['handover_warehouse_ref'] = $point['ref'];
        return $point['ref'];
    }

    public function request(string $command, int $id, string $query, int $page): array
    {
        if (!ManagerPreparation::allowed()) self::invalid();
        $sender = BusinessDirectory::locations()[$id] ?? null;
        if (!$sender || $query === '') self::invalid();
        if ($command === 'search') {
            $response = (new WarehouseDirectory($this->api))->searchPage($sender['city_ref'], $query, $page, 'branch');
            if (is_wp_error($response)) self::invalid();
            $exact = $others = [];
            foreach ($response['items'] as $point) {
                if (!$point['selectable'] || !ShipmentLifecycle::ref($point['ref']) || !$point['label']) continue;
                $choice = ['ref'=>$point['ref'], 'label'=>$point['label']];
                if ($point['number'] === $query) $exact[] = $choice;
                else $others[] = $choice;
            }
            return ['items'=>array_merge($exact, $others), 'nextPage'=>$response['nextPage']];
        }
        if (!in_array($command, ['lookup','remember','forget'], true) || !ShipmentLifecycle::ref($query)) self::invalid();
        $point = $command === 'forget' ? null : $this->resolve($sender, $query);
        if ($command === 'lookup') return ['ref'=>$point['ref'], 'label'=>$point['label']];
        return (new CourierPickup($this->api))->locked(function () use ($sender, $id, $query, $point) {
            $current = BusinessDirectory::locations()[$id] ?? null;
            if (!$current || $current['city_ref'] !== $sender['city_ref'] || $query === ($current['handover_warehouse_ref'] ?? '')) self::invalid();
            $key = self::PREFIX.$id;
            $entries = (array)get_option($key, []);
            if ($point) $entries[$query] = ['city_ref'=>$sender['city_ref'], 'label'=>$point['label']];
            else unset($entries[$query]);
            if (!update_option($key, $entries, false) && (array)get_option($key, []) !== $entries) self::invalid();
            return ['items'=>self::choices($id, $current)];
        });
    }
}
