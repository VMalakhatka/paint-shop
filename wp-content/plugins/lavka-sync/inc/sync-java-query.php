<?php
if (!defined('ABSPATH')) exit;

// Freeze and request the same identities. Do not lose the literal SKU "0".
function lavka_stock_query_skus(array $skus): array {
    return array_values(array_unique(array_filter(array_map('trim', $skus),
        static fn($sku) => $sku !== '')));
}

/**
 * Читает мэппинг из WP-опции и формирует payload для Java:
 *   { skus: [...], locations: [{id: <term_id>, codes: [..]}, ...] }
 * Затем POST к /admin/stock/stock/query и применение ответа к Woo.
 */
function lavka_sync_java_query_and_apply(array $skus, array $opts = [], ?Lavka_Full_Stock_Trace $trace = null, ?callable $guard = null): array {
    $o = lavka_sync_get_options();

     static $cache_logged = false;

    if (!$cache_logged) {

        $cache_logged = true;

    }

    // 1) Нормализуем SKU
    $skus = lavka_stock_query_skus($skus);

    if (!$skus) {
        return ['ok'=>false, 'error'=>'Empty SKUs list', 'diagnostic'=>'EMPTY_SKUS'];
    }

// берём мэппинг и ГОТОВИМ locations
    $mapItems  = lavka_map_collect();
    $locations = [];
    foreach ($mapItems as $row) {
        $tid   = (int)($row['term_id'] ?? 0);
        $codes = array_values(array_filter(
            array_map('strval', (array)($row['codes'] ?? [])),
            fn($s)=> $s !== ''
        ));
        if ($tid && $codes) {
            $locations[] = ['id' => $tid, 'codes' => $codes]; // ВАЖНО
        }
    }
    if (!$locations) {
        return ['ok'=>false, 'error'=>'No locations mapping available', 'diagnostic'=>'NO_LOCATIONS'];
    }

    // 3) Флаги записи
    $flags = [
        'dry'                 => false,
        'set_manage'          => true,
        'upd_status'          => true,
        'attach_terms'        => true,
        'set_primary'         => false,
        'duplicate_slug_meta' => false,
    ];
    $flags = array_merge($flags, array_intersect_key($opts, $flags));
    // The full response covers only mapped locations. Never revive stale, unmapped stock.
    $flags['location_ids'] = array_column($locations, 'id');

    // 4) Запрос к Java
    $base = rtrim($o['java_base_url'] ?? '', '/');
    $path = '/' . ltrim($o['java_stock_query_path'] ?? '/admin/stock/stock/query', '/');
    $url  = $base . $path;

    $payload = [
        'skus'      => $skus,
        'locations' => $locations,
    ];
    lavka_sync_debug_log('[lavka] stock query payload: '.wp_json_encode($payload));

    if ($trace) $trace->stage('JAVA_STOCK_QUERY');
    $resp = wp_remote_post($url, [
        'timeout' => 160,
        'headers' => [
            'X-Auth-Token'  => $o['api_token'] ?? '',
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ],
        'body' => wp_json_encode($payload),
    ]);

    if (is_wp_error($resp)) {
        $error = $resp->get_error_message();
        $kind = preg_match('/cURL error (\d{1,3})\b/i', $error, $m) ? 'JAVA_CURL_' . $m[1] : 'JAVA_TRANSPORT';
        return ['ok'=>false, 'error'=>$error, 'diagnostic'=>$kind];
    }
    $code = wp_remote_retrieve_response_code($resp);

    $rawBody = wp_remote_retrieve_body($resp);

    $body = json_decode($rawBody, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return [
            'ok'    => false,
            'error' => 'JSON decode error: '.json_last_error_msg(), 'diagnostic' => 'JAVA_JSON_HTTP_' . (int)$code
        ];
    }
    if ($code < 200 || $code >= 300) {
        return ['ok'=>false, 'error'=>"Java status $code", 'body'=>$body, 'diagnostic'=>'JAVA_HTTP_' . (int)$code];
    }

    $items = (array)($body['items'] ?? []);
    // The full-stock query returns one item per requested SKU in order, even for zero stock.
    // Validate the entire page before any update: a missing line is not a zero quantity.
    if ($trace) {
        if (array_column($items, 'sku') !== $skus || count($items) !== count($skus)) {
            return ['ok' => false, 'diagnostic' => 'INCOMPLETE_SKU_RESPONSE'];
        }
        $ids = $flags['location_ids'];
        foreach ($items as $item) {
            $lines = $item['lines'] ?? null;
            if (!is_array($lines) || count($lines) !== count($ids) || array_column($lines, 'id') !== $ids) {
                return ['ok' => false, 'diagnostic' => 'INCOMPLETE_LOCATION_RESPONSE'];
            }
            foreach ($lines as $line) {
                if (!is_numeric($line['qty'] ?? null)) return ['ok' => false, 'diagnostic' => 'INVALID_QTY'];
            }
        }
        $trace->stage('APPLY_WOO_STOCK');
    }

    $results = [];
    $notFound = 0;

    $nextGuard = 0;
    foreach ($items as $it) {
        $sku   = (string)($it['sku'] ?? '');
        $lines = [];

        foreach ((array)($it['lines'] ?? []) as $ln) {
            $lines[] = [
                'term_id' => (int)($ln['id'] ?? 0),
                'qty'     => $ln['qty'] ?? null,
            ];
        }

        if ($sku !== '' && $lines) {
            if ($guard && time() >= $nextGuard) {
                if (!$guard()) throw new RuntimeException('STOCK_LEASE_LOST');
                $nextGuard = time() + 1;
            }

            if ($trace) $trace->applying($sku);
            $res = lavka_write_stock_for_sku(
                $sku,
                $lines,
                $flags
            );
            if ($trace) $trace->applying('');
            if (in_array(false, array_column($res['lines'] ?? [], 'ok'), true)) {
                return ['ok' => false, 'diagnostic' => 'WOO_STOCK_LINE_FAILED'];
            }

            $results[] = $res;

            if (empty($res['found'])) {
                $notFound++;
            }
        }
    }
    $index = [];
    if (!$flags['dry'] && class_exists('Lavka_Stock_Index')) {
        $targets = [];
        foreach ($results as $r) {
            if (!empty($r['product_id'])) $targets[$r['product_id']] = ['sku'=>$r['sku'], 'total'=>$r['total']];
        }
        if ($trace) $trace->stage('CHECK_STOCK_INDEX');
        $index = Lavka_Stock_Index::reconcile($targets, !empty($flags['upd_status']), $guard);
        if (!$trace) Lavka_Stock_Index::record($index);
    }
    unset($items);
    unset($body);
    return [
        'ok'        => true,
        'dry'       => (bool)$flags['dry'],
        'processed' => count($results),
        'index'     => $index,
        'not_found' => $notFound,
        'results'   => $results,
    ];
}
