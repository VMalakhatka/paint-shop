<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/purchase-stock-report.php';

function lps_purchase_number($value, float $min = 0, float $max = 1000000000): ?float {
    if ($value === null || $value === '' || !is_numeric($value)) return null;
    $number = (float)$value;
    return is_finite($number) && $number >= $min && $number <= $max ? $number : null;
}

function lps_purchase_transit_warehouses(): array {
    return function_exists('lavka_get_transit_warehouse_ids') ? lavka_get_transit_warehouse_ids() : [9];
}

function lps_transit_configuration(): array {
    $ids = lps_purchase_transit_warehouses();
    return ['warehouseIds' => $ids, 'configurationRevision' => hash('sha256', json_encode(array_values($ids)))];
}

function lps_transit_matches(array $value, array $ids): bool {
    return ($value['warehouseIds'] ?? null) === $ids
        && ($value['configurationRevision'] ?? '') === hash('sha256', json_encode(array_values($ids)));
}

function lps_purchase_transit(array $transit, array $warehouse_ids, array $capture = []): array {
    $version = (int)($transit['calculationVersion'] ?? 0);
    if ($version === 4) {
        $unknown = ['quantity' => null, 'status' => 'CURRENT_NETWORK_STOCK_NOT_READY', 'issue' => 'NETWORK_TRANSIT_NOT_READY'];
        if (!lps_transit_matches($transit, $warehouse_ids)) return ['quantity' => null, 'status' => 'TRANSIT_SOURCE_MISMATCH', 'issue' => 'TRANSIT_SOURCE_MISMATCH'];
        if (empty($capture['captureId']) || ($capture['method'] ?? '') !== 'FOLIO_SERIALIZABLE_READ'
            || ($transit['captureId'] ?? null) !== $capture['captureId'] || ($transit['networkSnapshotConsistency']['captureId'] ?? null) !== $capture['captureId']
            || ($transit['networkSnapshotConsistency']['confirmed'] ?? null) !== true || ($transit['networkPlanningReady'] ?? null) !== true) return $unknown;
        $ids = array_column($transit['sources'] ?? [], 'warehouseId'); sort($ids, SORT_NUMERIC);
        if ($ids !== $warehouse_ids) return $unknown;
        $sum = 0.0;
        foreach ($transit['sources'] as $source) {
            $quantity = lps_purchase_number($source['availableForNetworkPlanningQuantity'] ?? null);
            if (($source['captureId'] ?? null) !== $capture['captureId'] || ($source['status'] ?? '') !== 'CAPTURED' || $quantity === null) return $unknown;
            $sum += $quantity;
        }
        $quantity = lps_purchase_number($transit['availableForNetworkPlanningQuantity'] ?? null);
        if ($quantity === null || abs($sum - $quantity) > 0.000001) return $unknown;
        return ['quantity' => $quantity, 'status' => 'CURRENT_NETWORK_STOCK_CAPTURED', 'issue' => null];
    }
    if ($version === 3) {
        $status = (string)($transit['networkPlanningStatus'] ?? $transit['status'] ?? 'INCOMPLETE_TRANSIT_DATA');
        $unknown = ['quantity' => null, 'status' => $status, 'issue' => 'NETWORK_TRANSIT_NOT_READY'];
        if (!lps_transit_matches($transit, $warehouse_ids)) return ['quantity' => null, 'status' => 'TRANSIT_SOURCE_MISMATCH', 'issue' => 'TRANSIT_SOURCE_MISMATCH'];
        if (!$warehouse_ids) return ($transit['enabled'] ?? null) === false && ($transit['status'] ?? '') === 'DISABLED'
            ? ['quantity' => 0.0, 'status' => 'DISABLED', 'issue' => null] : $unknown;
        if (($transit['enabled'] ?? null) !== true || ($transit['networkPlanningReady'] ?? null) !== true
            || ($transit['networkSnapshotConsistency']['confirmed'] ?? null) !== true) return $unknown;
        $sources = $transit['sources'] ?? [];
        $ids = array_column($sources, 'warehouseId'); sort($ids, SORT_NUMERIC);
        if ($ids !== $warehouse_ids) return $unknown;
        $sum = 0.0;
        foreach ($sources as $source) {
            $source_quantity = lps_purchase_number($source['availableForNetworkPlanningQuantity'] ?? null);
            if ($source_quantity === null || !in_array($source['status'] ?? '', ['AVAILABLE_PHYSICAL_STOCK', 'NO_AVAILABLE_TRANSIT_STOCK'], true)
                || (int)($source['generationId'] ?? 0) < 1) return $unknown;
            $sum += $source_quantity;
        }
        $quantity = lps_purchase_number($transit['availableForNetworkPlanningQuantity'] ?? null);
        if ($quantity === null || abs($quantity - $sum) > 0.000001) return $unknown;
        return ['quantity' => $quantity, 'status' => $status, 'issue' => null];
    }
    if ($version > 0) return ['quantity' => null, 'status' => 'TRANSIT_CONTRACT_OUTDATED', 'issue' => 'TRANSIT_CONTRACT_OUTDATED'];
    if (!$warehouse_ids) return ['quantity' => 0.0, 'status' => 'TRANSIT_DISABLED', 'issue' => null];
    // The current contract has one source. Never silently accept a partial source set.
    if (count($warehouse_ids) !== 1 || (int)($transit['warehouseId'] ?? 0) !== $warehouse_ids[0]) {
        return ['quantity' => null, 'status' => 'TRANSIT_SOURCE_MISMATCH', 'issue' => 'TRANSIT_SOURCE_MISMATCH'];
    }
    $status = (string)($transit['status'] ?? 'UNKNOWN');
    $quantity = null;
    if ((int)($transit['generationId'] ?? 0) > 0) {
        if ($status === 'NO_IN_TRANSIT_STOCK') $quantity = 0.0;
        elseif ($status === 'CONFIRMED_SUPPLIER_ORIGIN' && ($transit['supplierOriginConfirmed'] ?? null) === true) {
            $quantity = lps_purchase_number($transit['availableForPlanningQuantity'] ?? null);
        }
    }
    return ['quantity' => $quantity, 'status' => $status, 'issue' => $quantity === null ? 'TRANSIT_NOT_CONFIRMED' : null];
}

function lps_purchase_pack_mode(array $input, string $fallback = 'UP'): string {
    if (isset($input['packRounding'])) {
        if (!in_array($input['packRounding'], ['NONE', 'UP', 'DOWN'], true)) {
            throw new InvalidArgumentException(__('Select a valid pack rounding mode.', 'lavka-price-sync'));
        }
        return $input['packRounding'];
    }
    return array_key_exists('respectPack', $input) ? ($input['respectPack'] === false ? 'NONE' : 'UP') : $fallback;
}

function lps_purchase_rounded_quantity(float $need, float $moq, ?float $pack, string $mode): float {
    $units = round(max(0, $need), 0, PHP_ROUND_HALF_DOWN);
    if ($units <= 0) return 0.0;
    $units = max($units, $moq);
    if ($mode === 'NONE') return ceil($units);
    $packs = $units / $pack;
    return round(($mode === 'DOWN' ? floor($packs + 0.0000001) : ceil($packs - 0.0000001)) * $pack, 6);
}

function lps_analytics_stock_only_ids(array $calculation, array $scope): array {
    $values = $calculation['stockOnlyWarehouseIds'] ?? [];
    if (!is_array($values)) throw new InvalidArgumentException(__('Invalid stock-only warehouse selection.', 'lavka-price-sync'));
    $ids = [];
    foreach ($values as $value) {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)
            || !in_array((int)$value, array_map('intval', $scope), true)) {
            throw new InvalidArgumentException(__('Stock-only warehouses must belong to the scenario.', 'lavka-price-sync'));
        }
        $ids[] = (int)$value;
    }
    $ids = array_values(array_unique($ids)); sort($ids, SORT_NUMERIC);
    return $ids;
}

function lps_purchase_availability(array $group, array $row): array {
    $unknown = ['status' => 'HISTORY_NOT_READY', 'availableDays' => null, 'stockoutDays' => null];
    $expected = array_map('intval', $group['demandWarehouseIds'] ?? $group['warehouseIds']);
    sort($expected);
    foreach ((array)($row['warehouseGroupBreakdown'] ?? []) as $source) {
        $ids = array_map('intval', (array)($source['warehouseIds'] ?? []));
        sort($ids);
        if (($source['code'] ?? '') !== $group['code'] || $ids !== $expected) continue;
        $history = $source['availability'] ?? [];
        if (($history['status'] ?? '') !== 'MEASURED') return $unknown;
        $available = lps_purchase_number($history['availableDays'] ?? null);
        $stockout = lps_purchase_number($history['stockoutDays'] ?? null);
        if ($available === null || $stockout === null) return $unknown;
        return ['status' => 'MEASURED', 'availableDays' => $available, 'stockoutDays' => $stockout];
    }
    return $unknown;
}

// Java keeps eligible regular demand (including selected consumables) and one-off financial sales disjoint.
function lps_purchase_forecast_sales(array $metrics, array $group): ?float {
    $regular = lps_purchase_number($metrics['regularSoldUnits'] ?? null);
    if ($regular === null || empty($group['includeOneOffSales'])) return $regular;
    $extra = lps_purchase_number($metrics['oneOffSoldUnits'] ?? null);
    return $extra === null ? null : $regular + $extra;
}

function lps_purchase_demand(float $sales, array $group, array $row): array {
    $enabled = !empty($group['stockoutCorrectionEnabled']);
    $multiplier = (float)($group['maxDemandMultiplier'] ?? 1.1);
    $base = ['enabled' => $enabled, 'maxDemandMultiplier' => $multiplier, 'estimatedLostSales' => null,
        'appliedLostSales' => 0.0, 'adjustedSales' => $sales, 'status' => 'DISABLED'];
    if (!$enabled) return $base;
    if ($multiplier == 1 || $sales == 0) return array_merge($base, ['status' => 'CAP_ZERO']);
    foreach ((array)($row['warehouseGroupBreakdown'] ?? []) as $source) {
        $ids = array_map('intval', (array)($source['warehouseIds'] ?? [])); sort($ids);
        $expected = $group['demandWarehouseIds'] ?? $group['warehouseIds']; sort($expected);
        if (($source['code'] ?? '') !== $group['code'] || $ids !== $expected) continue;
        $estimate = $source['stockoutDemand'] ?? [];
        $lost = lps_purchase_number($estimate['estimatedLostSales'] ?? null);
        if (($source['availability']['status'] ?? '') !== 'MEASURED'
            || ($estimate['status'] ?? '') !== 'ESTIMATED'
            || ($estimate['method'] ?? '') !== 'SALES_ON_AVAILABLE_END_OF_DAY_DAYS_V1' || $lost === null) break;
        $applied = min($lost, max(0, $sales * ($multiplier - 1)));
        return array_merge($base, ['estimatedLostSales' => $lost, 'appliedLostSales' => $applied,
            'adjustedSales' => $sales + $applied, 'status' => 'APPLIED']);
    }
    if (!empty($group['allowActualSalesWithoutAvailability']))
        return array_merge($base, ['status' => 'ACTUAL_SALES_ONLY', 'appliedLostSales' => null, 'adjustedSales' => $sales]);
    return array_merge($base, ['status' => 'HISTORY_NOT_READY', 'appliedLostSales' => null, 'adjustedSales' => null]);
}

// Java identifies internal accounts; restore their reserve at the account warehouse only.
function lps_purchase_internal_stock(array $row, array $groups): array {
    $out = ['groups' => [], 'issues' => [], 'accounts' => [], 'restoredByWarehouse' => []]; $warehouse_groups = [];
    foreach ($groups as $group) {
        $out['groups'][$group['code']] = ['internalReserved' => 0.0, 'internalRestored' => 0.0];
        foreach ($group['warehouseIds'] as $id) $warehouse_groups[$id] = $group['code'];
    }
    $source = $row['internalTransferReservations'] ?? [];
    $current = ($source['calculationVersion'] ?? 0) === 2 && !empty($row['currentStockCapture']['captureId'])
        && ($source['captureId'] ?? null) === $row['currentStockCapture']['captureId'];
    if ((!$current && ($source['calculationVersion'] ?? 0) !== 1) || ($source['status'] ?? '') !== 'CAPTURED' || !is_array($source['accounts'] ?? null)) {
        $out['issues'][] = 'INTERNAL_TRANSFER_DATA_REQUIRED'; return $out;
    }
    $members = array_column($row['warehouseBreakdown'] ?? [], null, 'warehouseId');
    $seen = []; $reserved = [];
    foreach ($source['accounts'] as $account) {
        $id = (int)($account['sourceWarehouseId'] ?? 0);
        $qty = lps_purchase_number($account['quantity'] ?? null, 0.000001);
        $key = $id . ':' . ($account['documentId'] ?? '');
        $provenance = $current ? ($account['captureId'] ?? null) === $source['captureId'] : !empty($account['generationId']);
        if (!isset($warehouse_groups[$id]) || $qty === null || empty($account['documentId']) || !$provenance || isset($seen[$key])) {
            $out['issues'][] = 'INTERNAL_TRANSFER_DATA_REQUIRED'; continue;
        }
        $seen[$key] = true;
        $reserved[$id] = ($reserved[$id] ?? 0) + $qty;
        $code = $warehouse_groups[$id];
        $out['groups'][$code]['internalReserved'] += $qty;
        $out['accounts'][] = $account;
        $out['groups'][$code]['internalRestored'] += $qty;
        $out['restoredByWarehouse'][$id] = ($out['restoredByWarehouse'][$id] ?? 0.0) + $qty;
    }
    foreach ($reserved as $id => $qty) {
        $physical = lps_purchase_number($members[$id]['metrics']['physicalQuantity'] ?? null, -1000000000);
        $free = lps_purchase_number($members[$id]['metrics']['availableQuantity'] ?? null, -1000000000);
        if ($physical === null || $free === null || $qty > $physical - $free + 0.000001) $out['issues'][] = 'INTERNAL_TRANSFER_RESERVE_MISMATCH';
    }
    // Bad source data must not inflate even a preliminary stock figure.
    if (array_intersect($out['issues'], ['INTERNAL_TRANSFER_DATA_REQUIRED', 'INTERNAL_TRANSFER_RESERVE_MISMATCH'])) {
        foreach ($out['groups'] as &$group) { $group['internalRestored'] = 0.0; }
        unset($group);
        $out['restoredByWarehouse'] = [];
    }
    $out['issues'] = array_values(array_unique($out['issues']));
    return $out;
}

/**
 * Non-accounted customer preorder invoices do not reduce Folio free stock.
 * Their entire outstanding quantity is additional demand, independent of other current reserves.
 */
function lps_purchase_customer_preorders(array $row, array $group): array {
    $empty = ['demand' => 0.0, 'additionalDemand' => 0.0, 'lines' => [], 'issue' => null];
    if (empty($row['currentStockCapture']['captureId'])) return $empty; // direct model fixtures and historical previews
    $source = $row['customerPreorders'] ?? [];
    if (($source['calculationVersion'] ?? 0) !== 1 || ($source['status'] ?? '') !== 'CAPTURED'
        || ($source['captureId'] ?? null) !== $row['currentStockCapture']['captureId'] || !is_array($source['lines'] ?? null)) {
        return array_merge($empty, ['issue' => 'CUSTOMER_PREORDER_DATA_REQUIRED']);
    }
    $by_warehouse = []; $seen = [];
    foreach ($source['lines'] as $line) {
        $id = (int)($line['warehouseId'] ?? 0); if (!in_array($id, $group['warehouseIds'], true)) continue;
        $qty = lps_purchase_number($line['quantity'] ?? null, 0.000001); $line_id = $line['lineId'] ?? null;
        if ($qty === null || !is_int($line_id) || $line_id <= 0 || isset($seen[$line_id])) return array_merge($empty, ['issue' => 'CUSTOMER_PREORDER_DATA_REQUIRED']);
        $seen[$line_id] = true; $by_warehouse[$id][] = $line;
    }
    $out = $empty;
    foreach ($by_warehouse as $id => $lines) {
        $demand = array_sum(array_map(static fn($line) => (float)$line['quantity'], $lines));
        $out['demand'] += $demand; $out['additionalDemand'] += $demand;
        $out['lines'] = array_merge($out['lines'], $lines);
    }
    return $out;
}

function lps_purchase_profile(array $input): array {
    $groups = [];
    foreach (array_slice((array)($input['groups'] ?? []), 0, 50) as $group) {
        if (!is_array($group)) continue;
        $groups[] = [
            'code' => sanitize_key((string)($group['code'] ?? '')),
            'receivingWarehouseId' => absint($group['receivingWarehouseId'] ?? 0),
            'minimumWarehouseId' => absint($group['minimumWarehouseId'] ?? $group['receivingWarehouseId'] ?? 0),
            'respectMaximumStock' => !array_key_exists('respectMaximumStock', $group) || !empty($group['respectMaximumStock']),
            'supplyFromGroupCode' => sanitize_key((string)($group['supplyFromGroupCode'] ?? '')),
            'leadTimeDays' => lps_purchase_number($group['leadTimeDays'] ?? null, 0, 730),
            'targetDays' => lps_purchase_number($group['targetDays'] ?? null, 1, 730),
            'safetyDays' => lps_purchase_number($group['safetyDays'] ?? null, 0, 365),
        ];
    }
    $mode = lps_purchase_pack_mode($input);
    $multiplier = lps_purchase_number($input['maxDemandMultiplier'] ?? 1.1, 1, 100);
    if ($multiplier === null) throw new InvalidArgumentException(__('Set the demand multiplier between 1 and 100.', 'lavka-price-sync'));
    $cold_enabled = !empty($input['coldCoverageEnabled']);
    $freezing_days = lps_purchase_number($input['freezingTargetDays'] ?? 210, 1, 730);
    $non_freezing_days = lps_purchase_number($input['nonFreezingTargetDays'] ?? 150, 1, 730);
    if ($cold_enabled && ($freezing_days === null || $non_freezing_days === null))
        throw new InvalidArgumentException(__('Set both cold-sensitive coverage periods between 1 and 730 days.', 'lavka-price-sync'));
    return ['version' => 2, 'enabled' => !empty($input['enabled']),
        'noOtherIncomingOrders' => !empty($input['noOtherIncomingOrders']),
        'noSupplierMinimumOrder' => !empty($input['noSupplierMinimumOrder']),
        'currentReceiptsWithinLeadTime' => !empty($input['currentReceiptsWithinLeadTime']),
        'allowActualSalesWithoutAvailability' => !empty($input['allowActualSalesWithoutAvailability']),
        'coldCoverageEnabled' => $cold_enabled, 'freezingTargetDays' => $freezing_days, 'nonFreezingTargetDays' => $non_freezing_days,
        'excludeFreezing' => !empty($input['excludeFreezing']),
        'includeOneOffSales' => ($input['includeOneOffSales'] ?? false) === true,
        'packRounding' => $mode, 'respectPack' => $mode !== 'NONE',
        'stockoutCorrectionEnabled' => !empty($input['stockoutCorrectionEnabled']), 'maxDemandMultiplier' => $multiplier,
        'allowTransfers' => !empty($input['allowTransfers']), 'groups' => $groups];
}

function lps_purchase_resolve_groups(array $profile, array $configured): array {
    $plan = $profile['purchasePlanning'] ?? [];
    if (empty($plan['enabled']) || empty($plan['groups'])) {
        throw new InvalidArgumentException(__('Enable purchase planning and select destination groups in the scenario.', 'lavka-price-sync'));
    }
    $catalog = array_column($configured, null, 'code');
    $scope = array_map('intval', (array)($profile['context']['warehouseIds'] ?? []));
    $stock_only = lps_analytics_stock_only_ids((array)($profile['calculation'] ?? []), $scope);
    $used = [];
    $resolved = [];
    foreach ($plan['groups'] as $group) {
        $current = $catalog[$group['code']] ?? null;
        if (!$current || array_diff($current['warehouseIds'], $scope)) {
            throw new InvalidArgumentException(__('Every destination group must exist and all its warehouses must be included in the analytics scenario.', 'lavka-price-sync'));
        }
        foreach ($current['warehouseIds'] as $id) {
            if (isset($used[$id])) throw new InvalidArgumentException(__('Destination groups must not share physical warehouses.', 'lavka-price-sync'));
            $used[$id] = true;
        }
        if (in_array($group['receivingWarehouseId'], $stock_only, true)) {
            throw new InvalidArgumentException(__('A stock-only warehouse cannot receive a planned order. Select a warehouse with full analytics.', 'lavka-price-sync'));
        }
        if (!in_array($group['receivingWarehouseId'], $current['warehouseIds'], true)
            || $group['leadTimeDays'] === null || $group['targetDays'] === null || $group['safetyDays'] === null) {
            throw new InvalidArgumentException(__('Set a receiving warehouse, lead time, target coverage and safety stock days for every destination group.', 'lavka-price-sync'));
        }
        $minimum_id = (int)($group['minimumWarehouseId'] ?? $group['receivingWarehouseId']);
        if (!in_array($minimum_id, $current['warehouseIds'], true) || in_array($minimum_id, $stock_only, true)) {
            throw new InvalidArgumentException(__('Select a minimum-stock source from this group with full analytics.', 'lavka-price-sync'));
        }
        $resolved[] = array_merge($group, ['minimumWarehouseId' => $minimum_id,
            'respectMaximumStock' => ($group['respectMaximumStock'] ?? true) !== false, 'packRounding' => lps_purchase_pack_mode($plan),
            'respectPack' => lps_purchase_pack_mode($plan) !== 'NONE',
            'includeOneOffSales' => !empty($plan['includeOneOffSales']),
            'stockoutCorrectionEnabled' => !empty($plan['stockoutCorrectionEnabled']),
            'maxDemandMultiplier' => lps_purchase_number($plan['maxDemandMultiplier'] ?? 1.1, 1, 100) ?? 1.1,
            'allowActualSalesWithoutAvailability' => !empty($plan['allowActualSalesWithoutAvailability']), 'name' => $current['name'], 'warehouseIds' => $current['warehouseIds'],
            'stockOnlyWarehouseIds' => array_values(array_intersect($current['warehouseIds'], $stock_only)),
            'demandWarehouseIds' => array_values(array_diff($current['warehouseIds'], $stock_only))]);
    }
    $destinations = array_column($resolved, null, 'code');
    foreach ($resolved as $group) {
        $source = $group['supplyFromGroupCode'] ?? '';
        if ($source !== '' && ($source === $group['code'] || !isset($destinations[$source])
            || !empty($destinations[$source]['supplyFromGroupCode']))) {
            throw new InvalidArgumentException(__('Select a different supplier-order group as the replenishment source. Chained routes are not supported.', 'lavka-price-sync'));
        }
    }
    return $resolved;
}

function lps_purchase_period_days(array $period): int {
    $dates = [];
    foreach (['from', 'to'] as $key) {
        $value = (string)($period[$key] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException(__('Select a valid report period.', 'lavka-price-sync'));
        $dates[$key] = $date;
    }
    if ($dates['to'] < $dates['from']) throw new InvalidArgumentException(__('Select a valid report period.', 'lavka-price-sync'));
    return (int)$dates['from']->diff($dates['to'])->days + 1;
}

function lps_purchase_filter_data(array $dimensions): array {
    $group_name = trim((string)($dimensions['groupLevel1Name'] ?? ''));
    $group_code = trim((string)($dimensions['groupLevel1Code'] ?? ''));
    $group_value = $group_code !== '' ? $group_code : $group_name;
    $path = $group_name !== '' ? [$group_name] : [];
    $subgroups = [];
    for ($level = 2; $level <= 6; $level++) {
        $name = trim((string)($dimensions['groupLevel' . $level . 'Name'] ?? ''));
        $code = trim((string)($dimensions['groupLevel' . $level . 'Code'] ?? ''));
        if ($name === '' && $code === '') continue;
        $label = $name !== '' ? $name : $code;
        $path[] = $label;
        $subgroups[] = [
            'value' => $level . ':' . ($code !== '' ? $code : $name),
            'label' => implode(' › ', $path),
        ];
    }
    return [
        'minimumStock' => lps_purchase_number($dimensions['minimumStock'] ?? null, -1000000000),
        'group' => ['value' => $group_value, 'label' => $group_name !== '' ? $group_name : $group_code],
        'subgroups' => $subgroups,
    ];
}

/** Scenario-only policy view. Never change Folio cards or relax missing/invalid MIN. */
function lps_purchase_without_maximum(array $policy): array {
    $policy['maximumStockLimited'] = false;
    $policy['maximumStockLimit'] = null;
    if (in_array($policy['validationState'] ?? '', ['MAXIMUM_STOCK_NOT_SET', 'INVALID_NEGATIVE_MAXIMUM', 'MINIMUM_EXCEEDS_MAXIMUM'], true)) {
        $minimum = lps_purchase_number($policy['minimumStock'] ?? null);
        $reserve = lps_purchase_number($policy['reserveAboveForecast'] ?? null);
        if ($minimum !== null && $reserve !== null && $minimum === $reserve
            && ($policy['replenishmentMode'] ?? '') === ($minimum > 0 ? 'FORECAST_PLUS_MINIMUM_STOCK' : 'DO_NOT_ORDER')) {
            $policy['orderAllowed'] = $minimum > 0;
            $policy['validationState'] = 'VALID';
        }
    }
    return $policy;
}

// Operates on Java's confirmed metrics; never reconstructs Folio movements.
function lps_purchase_calculate(array $row, array $groups, int $period_days, bool $allow_transfers, array $edits = [], ?array $transit_ids = null, array $assembly = []): array {
    $manufactured = !empty($assembly['manufactured']);
    $members = array_column((array)($row['warehouseBreakdown'] ?? []), null, 'warehouseId');
    $transit = $row['inTransitStock'] ?? [];
    $transit_ids = $transit_ids ?? lps_purchase_transit_warehouses();
    $confirmed_transit = lps_purchase_transit($transit, $transit_ids, $row['currentStockCapture'] ?? []);
    $transit_pool = $confirmed_transit['quantity'];
    $network = $row['networkOrderPolicy'] ?? [];
    foreach ($groups as $group) {
        if (($group['respectMaximumStock'] ?? true) !== false) continue;
        foreach ($group['warehouseIds'] as $id) {
            if (isset($members[$id])) $members[$id]['orderPolicy'] = lps_purchase_without_maximum($members[$id]['orderPolicy'] ?? []);
        }
        if (in_array($network['policyWarehouseId'] ?? 7, $group['warehouseIds'], true) && isset($network['policy'])) {
            $validation = $network['policy']['validationState'] ?? '';
            $network['policy'] = lps_purchase_without_maximum($network['policy']);
            if ($validation !== 'VALID' && ($network['policy']['validationState'] ?? '') === 'VALID') {
                $network['orderAllowed'] = $network['policy']['orderAllowed'] ?? null;
                if ($network['orderAllowed'] === true) $network['status'] = 'ALLOWED';
            }
        }
    }
    $result = [];
    $allocated_transit = 0;
    $internal = lps_purchase_internal_stock($row, $groups);
    foreach ($groups as $group) {
        $edit = $edits[$group['code']] ?? [];
        $minimum_id = (int)($group['minimumWarehouseId'] ?? $group['receivingWarehouseId']);
        $pack_mode = $manufactured ? 'NONE' : lps_purchase_pack_mode($edit, lps_purchase_pack_mode($group));
        $respect_pack = $pack_mode !== 'NONE';
        $issues = array_merge($internal['issues'], $assembly['issues'][$group['code']] ?? []);
        $internal_group = $internal['groups'][$group['code']];
        if ($confirmed_transit['issue'] && empty($assembly['ignoreMissingTransit'])) $issues[] = $confirmed_transit['issue'];
        if ($transit_ids && ($edit['receiptsReviewed'] ?? false) !== true) $issues[] = 'RECEIPTS_REVIEW_REQUIRED';
        if (array_intersect($group['warehouseIds'], $transit_ids)) $issues[] = 'TRANSIT_DESTINATION_OVERLAP';
        if (!$manufactured && count((array)($row['dimensions']['currentSuppliers'] ?? [])) !== 1) $issues[] = 'SUPPLIER_NOT_CONFIRMED';
        $physical = $available = $sales = $returns = $reserve = 0.0;
        $cap = 0.0;
        $unlimited = false;
        $valid = true;
        $eligible = false;
        foreach ($group['warehouseIds'] as $id) {
            $member = $members[$id] ?? null;
            $metrics = $member['metrics'] ?? [];
            // Missing warehouse rows are unknown, not proof of zero stock.
            $stock_only = in_array($id, $group['stockOnlyWarehouseIds'] ?? [], true);
            foreach ($stock_only ? ['physicalQuantity', 'availableQuantity'] : ['physicalQuantity', 'availableQuantity', 'returnQuantity'] as $key) {
                if (lps_purchase_number($metrics[$key] ?? null, in_array($key, ['physicalQuantity', 'availableQuantity'], true) ? -1000000000 : 0) === null) $valid = false;
            }
            $physical += (float)($metrics['physicalQuantity'] ?? 0);
            $available += (float)($metrics['availableQuantity'] ?? 0);
            if ($stock_only) continue;
            $units = lps_purchase_forecast_sales($metrics, $group);
            if ($units === null) $valid = false;
            $sales += $units ?? 0.0;
            $returns += (float)($metrics['returnQuantity'] ?? 0);
            $policy = $member['orderPolicy'] ?? [];
            // A ban on buying a child is not a ban on manufacturing it.
            if ($manufactured) { $eligible = true; $unlimited = true; continue; }
            if (($policy['orderAllowed'] ?? null) === false) continue;
            if (($policy['orderAllowed'] ?? null) !== true) {
                $valid = false;
                continue;
            }
            $eligible = true;
            if (($policy['maximumStockLimited'] ?? null) === false) $unlimited = true;
            elseif (($policy['maximumStockLimited'] ?? null) === true && lps_purchase_number($policy['maximumStockLimit'] ?? null) !== null) $cap += (float)$policy['maximumStockLimit'];
            else $valid = false;
        }
        $destination = $members[$group['receivingWarehouseId']] ?? [];
        $destination_policy = $destination['orderPolicy'] ?? [];
        $minimum_source = $members[$minimum_id] ?? [];
        $minimum_policy = $minimum_source['orderPolicy'] ?? [];
        $reserve = lps_purchase_number($minimum_policy['reserveAboveForecast'] ?? null);
        if (!in_array($minimum_id, $group['demandWarehouseIds'] ?? $group['warehouseIds'], true)
            || in_array($minimum_id, $group['stockOnlyWarehouseIds'] ?? [], true)
            || (!$manufactured && ($minimum_policy['orderAllowed'] ?? null) !== true) || $reserve === null) {
            $valid = false;
            $issues[] = 'MINIMUM_SOURCE_NOT_READY';
        }
        if (!$valid) $issues[] = 'INCOMPLETE_WAREHOUSE_DATA';
        if (!$eligible || (!$manufactured && ($destination_policy['orderAllowed'] ?? null) !== true)) $issues[] = 'DESTINATION_POLICY_BLOCKED';
        if (!$manufactured && (($network['orderAllowed'] ?? null) !== true || ($network['status'] ?? '') !== 'ALLOWED')) $issues[] = 'NETWORK_POLICY_NOT_CONFIRMED';
        $profit = lps_purchase_number($row['metrics']['grossProfit'] ?? null, -1000000000);
        if ($profit === null || $profit < 0) $issues[] = 'PROFIT_REVIEW_REQUIRED';
        $demand = lps_purchase_demand($sales, $group, $row);
        if ($valid && $eligible && $demand['status'] === 'HISTORY_NOT_READY') $issues[] = 'STOCKOUT_HISTORY_REQUIRED';
        $daily = $valid && $demand['adjustedSales'] !== null ? $demand['adjustedSales'] / $period_days : null;
        $target = $valid && $eligible && $daily !== null ? $daily * ($group['leadTimeDays'] + $group['targetDays'] + $group['safetyDays']) + $reserve : null;
        if ($target !== null && !$unlimited) $target = min($target, $cap);
        $own_target = $target;
        $component_demand = array_key_exists($group['code'], $assembly['consumption'] ?? []) ? $assembly['consumption'][$group['code']] : 0.0;
        $target = $target !== null && $component_demand !== null ? $target + $component_demand : null;
        $incoming = lps_purchase_number($edit['inTransit'] ?? ((count($groups) === 1 || $transit_pool === 0.0) ? $transit_pool : null));
        $open_orders = lps_purchase_number($edit['openOrders'] ?? null);
        $pack = $manufactured ? 1.0 : lps_purchase_number($edit['pack'] ?? ($row['dimensions']['packageQuantity'] ?? null), 0.000001);
        $moq = $manufactured ? 0.0 : lps_purchase_number($edit['moq'] ?? ($row['dimensions']['minimumOrderQuantity'] ?? null));
        $allocated_transit += $incoming ?? 0;
        $ready = !$issues && $incoming !== null && $open_orders !== null && (!empty($group['supplyFromGroupCode']) || ((!$respect_pack || $pack !== null) && $moq !== null));
        $planning_available = $available + $internal_group['internalRestored'];
        $position = $planning_available + ($incoming ?? 0) + ($open_orders ?? 0);
        $preorders = lps_purchase_customer_preorders($row, $group);
        if ($preorders['issue']) $issues[] = $preorders['issue'];
        $ready = $ready && !$preorders['issue'];
        $statistical_target = $target;
        $target = $target !== null ? $target + $preorders['additionalDemand'] : null;
        $expected_free_after_preorders = max(0, $position - $preorders['additionalDemand']);
        $preorder_uncovered_after_receipts = max(0, $preorders['additionalDemand'] - $position);
        $result[$group['code']] = [
            'policyExcluded' => false,
            'notes' => $demand['status'] === 'ACTUAL_SALES_ONLY' ? ['STOCKOUT_CORRECTION_NOT_CALCULATED'] : [],
            'groupCode' => $group['code'], 'groupName' => $group['name'], 'warehouseIds' => $group['warehouseIds'],
            'stockOnlyWarehouseIds' => $group['stockOnlyWarehouseIds'] ?? [],
            'demandWarehouseIds' => $group['demandWarehouseIds'] ?? $group['warehouseIds'],
            'receivingWarehouseId' => $group['receivingWarehouseId'],
            'minimumWarehouseId' => $minimum_id,
            'respectMaximumStock' => ($group['respectMaximumStock'] ?? true) !== false,
            'minimumWarehouseName' => (string)($minimum_source['warehouseName'] ?? $minimum_id),
            'minimumReserve' => $reserve,
            'supplyFromGroupCode' => $group['supplyFromGroupCode'] ?? '',
            'requiredTransferOverride' => lps_purchase_number($edit['requiredTransfer'] ?? null),
            'plannedTransferIn' => 0.0, 'plannedTransferOut' => 0.0,
            'physical' => $valid ? $physical : null,
            'available' => $valid ? $available : null, 'planningAvailable' => $valid ? $planning_available : null,
            'internalAtReceivingWarehouse' => $internal['restoredByWarehouse'][$group['receivingWarehouseId']] ?? 0.0,
            'internalReserved' => $internal_group['internalReserved'], 'internalRestored' => $internal_group['internalRestored'],
            'regularSales' => $valid ? $sales : null,
            'availability' => lps_purchase_availability($group, $row),
            'returns' => $valid ? $returns : null, 'coverageDays' => $daily > 0 ? max(0, $planning_available) / $daily : null,
            'statisticalTarget' => $statistical_target, 'target' => $target, 'needBeforeReceipts' => $target === null ? null : max(0, $target - $planning_available),
            'customerPreorders' => $preorders['demand'],
            'preorderAdditionalDemand' => $preorders['additionalDemand'], 'expectedFreeAfterPreorders' => $expected_free_after_preorders,
            'preorderUncoveredAfterReceipts' => $preorder_uncovered_after_receipts, 'preorderLines' => $preorders['lines'],
            'ownTarget' => $own_target, 'componentDemand' => $component_demand,
            'childContributions' => $assembly['contributions'][$group['code']] ?? [],
            'manufacturingNeed' => null,
            'inputs' => ['inTransit' => $incoming, 'openOrders' => $open_orders, 'pack' => $pack, 'moq' => $moq],
            'respectPack' => $respect_pack, 'packRounding' => $pack_mode, 'demand' => $demand,
            'receiptsReviewed' => ($edit['receiptsReviewed'] ?? false) === true,
            'position' => $position, 'ready' => $ready, 'issues' => $issues,
            'transferIn' => 0, 'transferOut' => 0, 'transfers' => [],
            'recommendedQuantity' => null, 'managerQuantity' => $manufactured ? null : lps_purchase_number($edit['quantity'] ?? null),
            'managerReason' => sanitize_text_field((string)($edit['reason'] ?? '')),
        ];
        // An explicit zero MIN on a routed group's chosen source is a no-replenishment
        // decision, not missing data. It must not poison the procurement group.
        if (!$manufactured && !empty($group['supplyFromGroupCode'])
            && ($minimum_policy['orderAllowed'] ?? null) === false
            && ($minimum_policy['validationState'] ?? '') === 'VALID'
            && lps_purchase_number($minimum_policy['minimumStock'] ?? null) === 0.0
            && in_array($minimum_id, $group['demandWarehouseIds'] ?? $group['warehouseIds'], true)) {
            $item = &$result[$group['code']];
            $item['policyExcluded'] = true; $item['notes'][] = 'GROUP_REPLENISHMENT_DISABLED_BY_MINIMUM';
            $item['ready'] = true; $item['issues'] = [];
            $item['target'] = $item['ownTarget'] = $item['needBeforeReceipts'] = 0.0;
            unset($item);
        }
    }
    if ($transit_pool !== null && $allocated_transit > $transit_pool + 0.000001) {
        foreach ($result as &$item) { $item['ready'] = false; $item['issues'][] = 'TRANSIT_OVERALLOCATED'; }
        unset($item);
    }
    // Destination forecast becomes source demand even when stock must first be purchased.
    // These are planned replenishments, not executable transfers of stock on hand.
    foreach ($result as $code => &$receiver) {
        if ($receiver['policyExcluded']) continue;
        $source = $receiver['supplyFromGroupCode'];
        if ($source === '') continue;
        if (!isset($result[$source]) || $source === $code || $result[$source]['supplyFromGroupCode'] !== '') {
            $receiver['ready'] = false; $receiver['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED'; continue;
        }
        $donor = &$result[$source];
        $override = $receiver['requiredTransferOverride'];
        if ($override !== null && (floor($override) !== $override || $receiver['managerReason'] === '')) {
            $receiver['ready'] = false; $receiver['issues'][] = 'TRANSFER_OVERRIDE_INVALID';
        }
        if ($receiver['managerQuantity'] !== null) {
            $receiver['ready'] = false; $receiver['issues'][] = 'ROUTED_PURCHASE_NOT_ALLOWED';
        }
        if (!$receiver['ready'] || !$donor['ready']) {
            $receiver['ready'] = $donor['ready'] = false;
            $receiver['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED';
            $donor['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED';
            unset($donor); continue;
        }
        $quantity = $override ?? ($manufactured ? max(0, $receiver['target'] - $receiver['position']) : round(max(0, $receiver['target'] - $receiver['position']), 0, PHP_ROUND_HALF_DOWN));
        $destination = $members[$receiver['receivingWarehouseId']];
        if (!$manufactured && $quantity > 0 && ($destination['orderPolicy']['maximumStockLimited'] ?? null) === true
            && $quantity + $receiver['inputs']['inTransit'] + $receiver['inputs']['openOrders']
                + $receiver['internalAtReceivingWarehouse'] + (float)$destination['metrics']['availableQuantity'] > (float)$destination['orderPolicy']['maximumStockLimit'] + 0.000001) {
            $receiver['ready'] = $donor['ready'] = false;
            $receiver['issues'][] = 'DESTINATION_MAXIMUM_EXCEEDED';
            $donor['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED';
        } else {
            $receiver['plannedTransferIn'] = $quantity;
            $donor['plannedTransferOut'] += $quantity;
        }
        unset($donor);
    }
    unset($receiver);
    foreach ($result as &$receiver) {
        if ($receiver['policyExcluded']) continue;
        $source = $receiver['supplyFromGroupCode'];
        if ($source !== '' && isset($result[$source]) && !$result[$source]['ready']) {
            $receiver['ready'] = false; $receiver['plannedTransferIn'] = 0.0;
            $result[$source]['plannedTransferOut'] = 0.0;
            $receiver['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED';
        }
    }
    unset($receiver);
    // Reserve each donor's own target. Transfer only stock on hand, never expected receipts.
    if ($allow_transfers) {
        foreach ($result as $to => &$receiver) {
            if (!$receiver['ready'] || $receiver['policyExcluded'] || $receiver['supplyFromGroupCode'] !== '') continue;
            $need = max(0, $receiver['target'] - $receiver['position'] + $receiver['plannedTransferOut']);
            $destination = $members[$receiver['receivingWarehouseId']];
            if (!$manufactured && ($destination['orderPolicy']['maximumStockLimited'] ?? null) === true) {
                $headroom = max(0, (float)$destination['orderPolicy']['maximumStockLimit']
                    - (float)$destination['metrics']['availableQuantity'] - $receiver['inputs']['inTransit'] - $receiver['inputs']['openOrders'] - $receiver['internalAtReceivingWarehouse']);
                $need = min($need, $headroom);
            }
            foreach ($result as $from => &$donor) {
                if ($from === $to || !$donor['ready'] || $need <= 0) continue;
                $surplus = max(0, $donor['planningAvailable'] - $donor['target'] - $donor['transferOut'] - $donor['plannedTransferOut']);
                $quantity = min($need, $surplus);
                if ($quantity <= 0) continue;
                $donor['transferOut'] += $quantity;
                $receiver['transferIn'] += $quantity;
                $receiver['transfers'][] = ['fromGroup' => $from, 'fromName' => $donor['groupName'], 'quantity' => $quantity];
                $need -= $quantity;
            }
            unset($donor);
        }
        unset($receiver);
    }
    foreach ($result as $code => &$item) {
        $excluded_purchase = !empty($assembly['excludeSupplierPurchase']);
        if ($excluded_purchase) {
            $item['notes'][] = 'FREEZING_PURCHASE_EXCLUDED';
            $item['managerQuantity'] = null;
        }
        $item['childCoverageShortfall'] = null;
        if ($item['policyExcluded']) {
            $item['recommendedQuantity'] = 0.0; $item['finalQuantity'] = $item['issues'] ? null : 0.0;
            if (($item['managerQuantity'] ?? 0) > 0 || ($item['requiredTransferOverride'] ?? 0) > 0) {
                $item['issues'][] = 'DESTINATION_POLICY_BLOCKED'; $item['finalQuantity'] = null;
            }
            if ($excluded_purchase) $item['finalQuantity'] = 0.0;
            $item['status'] = $item['finalQuantity'] === null ? 'REVIEW_REQUIRED' : 'ORDER_DISABLED';
            unset($item['position'], $item['ready']); continue;
        }
        if ($item['ready']) {
            $need = max(0, $item['target'] - $item['position'] - $item['transferIn'] + $item['transferOut'] - $item['plannedTransferIn'] + $item['plannedTransferOut']);
            $item['manufacturingNeed'] = $manufactured ? $need : null;
            $item['recommendedQuantity'] = $manufactured || $excluded_purchase || $item['supplyFromGroupCode'] !== '' ? 0.0 : lps_purchase_rounded_quantity($need, $item['inputs']['moq'], $item['inputs']['pack'], $item['packRounding']);
            $destination = $members[$item['receivingWarehouseId']];
            $policy = $destination['orderPolicy'];
            $quantity = $item['managerQuantity'] ?? $item['recommendedQuantity'];
            if (!$manufactured && $quantity + $item['transferIn'] + $item['plannedTransferIn'] > 0
                && ($policy['maximumStockLimited'] ?? null) === true && $quantity + $item['inputs']['inTransit'] + $item['inputs']['openOrders'] + $item['transferIn'] + $item['internalAtReceivingWarehouse'] + (float)$destination['metrics']['availableQuantity'] > (float)$policy['maximumStockLimit'] + 0.000001) {
                $item['issues'][] = 'DESTINATION_MAXIMUM_EXCEEDED';
                $item['recommendedQuantity'] = null;
            }
            if ($quantity > 0 && ($quantity + 0.000001 < $item['inputs']['moq'] || ($item['respectPack'] && abs($quantity / $item['inputs']['pack'] - round($quantity / $item['inputs']['pack'])) > 0.000001))) $item['issues'][] = 'PACK_OR_MOQ_VIOLATION';
        } else $item['issues'][] = 'SUPPLY_INPUTS_REQUIRED';
        if ($item['managerQuantity'] !== null && $item['managerReason'] === '') $item['issues'][] = 'MANAGER_REASON_REQUIRED';
        $chosen = $item['managerQuantity'] ?? $item['recommendedQuantity'];
        if (!$manufactured && $item['plannedTransferOut'] > 0 && $chosen !== null
            && $item['position'] + $chosen + $item['transferIn'] - $item['transferOut'] + 0.000001 < $item['plannedTransferOut']) {
            $item['issues'][] = 'PLANNED_REPLENISHMENT_UNCOVERED';
        }
        $item['finalQuantity'] = !$item['issues'] ? ($item['managerQuantity'] ?? $item['recommendedQuantity']) : null;
        if ($excluded_purchase) {
            $item['finalQuantity'] = $item['recommendedQuantity'] = 0.0;
        }
        // Keep the chosen rounding/manual order. Warn when it cannot cover child demand.
        // The own target and routed replenishments retain their existing priority.
        if (!$manufactured && $item['ready'] && $item['finalQuantity'] !== null) {
            $child_demand = $item['componentDemand'];
            foreach ($result as $receiver) {
                if ($receiver['supplyFromGroupCode'] === $code) {
                    $child_demand += min($receiver['componentDemand'] ?? 0, $receiver['plannedTransferIn']);
                }
            }
            $shortfall = min($child_demand, max(0, $need - $item['finalQuantity']));
            $item['childCoverageShortfall'] = $shortfall > 0.000000001 ? $shortfall : 0.0;
        }
        if ($item['issues']) $item['manufacturingNeed'] = null;
        $item['status'] = $item['finalQuantity'] === null ? 'REVIEW_REQUIRED' : 'PREVIEW_READY';
        unset($item['position'], $item['ready']);
    }
    unset($item);
    foreach ($result as &$item) {
        if ($item['policyExcluded']) continue;
        $source = $item['supplyFromGroupCode'];
        if ($source !== '' && isset($result[$source]) && $result[$source]['finalQuantity'] === null) {
            $item['issues'][] = 'REPLENISHMENT_DEPENDENCY_REQUIRED';
            $item['finalQuantity'] = null; $item['childCoverageShortfall'] = null; $item['status'] = 'REVIEW_REQUIRED';
        }
        $item['issues'] = array_values(array_unique($item['issues']));
    }
    unset($item);
    return ['sku' => $row['sku'] ?? '', 'productName' => $row['productName'] ?? '',
        'stockReport' => lps_purchase_stock_report($row, $groups, array_values($result), $period_days),
        'filterData' => lps_purchase_filter_data((array)($row['dimensions'] ?? [])),
        'supplierPrices' => $row['supplierPrices'] ?? [],
        'internalTransferAccounts' => $internal['accounts'],
        'supplier' => $row['dimensions']['currentSuppliers'] ?? [], 'transitPool' => $transit_pool,
        'transitStatus' => $confirmed_transit['status'], 'transitWarehouseIds' => $transit_ids,
        'transitGenerationId' => $transit['generationId'] ?? null,
        'transitConsistency' => $transit['networkSnapshotConsistency'] ?? null,
        'supplierTransitQuantity' => $transit['supplierInTransitAvailableQuantity'] ?? null,
        'transitSources' => $transit['sources'] ?? ($transit ? [$transit] : []),
        'transitWarnings' => $transit['warnings'] ?? [], 'groups' => array_values($result)];
}
