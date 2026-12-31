<?php
if (!defined('ABSPATH')) exit;

// Freeze and request the same identities. Do not lose the literal SKU "0".
function lavka_stock_query_skus(array $skus): array {
    return array_values(array_unique(array_filter(array_map('trim', $skus),
        static fn($sku) => $sku !== '')));
}

/** Common completion barrier for Java pulls, movements and incoming bulk requests. */
function lavka_stock_batch_error(array $results, array $flags, ?callable $guard = null): ?string {
    $ids = [];
    foreach ($results as $item) {
        if (in_array(false, array_column($item['lines'] ?? [], 'ok'), true)) return 'WOO_STOCK_LINE_FAILED';
        if (!empty($item['found'])) $ids[] = (int)($item['product_id'] ?? 0);
    }
    if (!$ids || !empty($flags['dry'])) return null;
    return lavka_stock_index_error($ids, !empty($flags['upd_status']), $guard);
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

    $conflicts = [];
    // Only the scheduled full job handles an incomplete result. A movement
    // checkpoint, manual pull or unknown response must still fail closed.
    $can_split = $trace && !empty($opts['isolate_conflicts']) && !$flags['dry'];
    while (true) {
        if ($trace) $trace->stage('JAVA_STOCK_QUERY');
        $resp = wp_remote_post($url, [
            'timeout' => 160,
            'headers' => [
                'X-Auth-Token' => $o['api_token'] ?? '',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode(['skus' => $skus, 'locations' => $locations]),
        ]);
        if (is_wp_error($resp)) {
            $error = $resp->get_error_message();
            $kind = preg_match('/cURL error (\d{1,3})\b/i', $error, $m) ? 'JAVA_CURL_' . $m[1] : 'JAVA_TRANSPORT';
            return ['ok'=>false, 'error'=>$error, 'diagnostic'=>$kind];
        }
        $code = (int)wp_remote_retrieve_response_code($resp);
        $rawBody = wp_remote_retrieve_body($resp);
        $body = json_decode($rawBody, true);
        if (!$can_split || $code !== 409 || ($body['code'] ?? null) !== 'STOCK_SKU_AMBIGUOUS') break;
        $can_split = false;
        $offsets = json_decode($rawBody)->indexes ?? null;
        if (!is_array($offsets) || !$offsets || count($body) !== 2) {
            return ['ok'=>false, 'diagnostic'=>'INVALID_STOCK_CONFLICT'];
        }
        $exclude = [];
        foreach ($offsets as $i) {
            if (!is_int($i) || !isset($skus[$i]) || isset($exclude[$i])) {
                return ['ok'=>false, 'diagnostic'=>'INVALID_STOCK_CONFLICT'];
            }
            $exclude[$i] = $skus[$i];
        }
        if ($guard && !$guard()) throw new RuntimeException('STOCK_LEASE_LOST');
        $conflicts = array_values($exclude);
        $skus = array_values(array_diff_key($skus, $exclude));
        if (!$skus) {
            return ['ok'=>false, 'diagnostic'=>'STOCK_SKU_AMBIGUOUS', 'conflicts'=>$conflicts,
                    'processed'=>0, 'not_found'=>0, 'results'=>[]];
        }
    }
    if ($code < 200 || $code >= 300) {
        return ['ok'=>false, 'error'=>"Java status $code", 'body'=>$body, 'diagnostic'=>'JAVA_HTTP_' . (int)$code];
    }
    if (json_last_error() !== JSON_ERROR_NONE) {
        return [
            'ok'    => false,
            'error' => 'JSON decode error: '.json_last_error_msg(), 'diagnostic' => 'JAVA_JSON_HTTP_' . (int)$code
        ];
    }
    $items = (array)($body['items'] ?? []);
    // Both checkpointed paths need a complete snapshot before writing the first SKU.
    // Standalone partial imports may deliberately leave other locations unchanged.
    if ($trace || !empty($opts['require_complete'])) {
        if (!array_is_list($items) || array_column($items, 'sku') !== $skus || count($items) !== count($skus)) {
            return ['ok' => false, 'diagnostic' => 'INCOMPLETE_SKU_RESPONSE'];
        }
        $ids = $flags['location_ids'];
        foreach ($items as $item) {
            $lines = $item['lines'] ?? null;
            if (!is_array($lines) || !array_is_list($lines) || count($lines) !== count($ids) || array_column($lines, 'id') !== $ids) {
                return ['ok' => false, 'diagnostic' => 'INCOMPLETE_LOCATION_RESPONSE'];
            }
            foreach ($lines as $line) {
                if (!is_numeric($line['qty'] ?? null) || !is_finite((float)$line['qty'])) {
                    return ['ok' => false, 'diagnostic' => 'INVALID_QTY'];
                }
            }
        }
        if ($trace) $trace->stage('APPLY_WOO_STOCK');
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
    unset($items);
    unset($body);
    if ($trace) $trace->stage('VERIFY_WOO_STOCK');
    $error = lavka_stock_batch_error($results, $flags, $guard);
    if ($error !== null) return ['ok' => false, 'diagnostic' => $error, 'error' => $error];
    return [
        'ok'        => !$conflicts,
        'conflicts' => $conflicts,
        'diagnostic'=> $conflicts ? 'STOCK_SKU_AMBIGUOUS' : null,
        'dry'       => (bool)$flags['dry'],
        'processed' => count($results),
        'not_found' => $notFound,
        'results'   => $results,
    ];
}
