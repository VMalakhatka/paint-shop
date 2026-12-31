<?php
if (!defined('ABSPATH')) exit;

/** Универсальная проверка доступа к нашим REST-роутам
 *  1) Basic Auth через Application Passwords (user должен иметь manage_lavka_sync)
 *  2) ИЛИ заголовок X-Auth-Token, совпадающий с опцией api_token
 */
function lavka_rest_auth( WP_REST_Request $req ) {
    $u = wp_get_current_user(); // будет установлен при Basic Auth (App Password)
    if ( $u && $u->ID && user_can( $u, 'manage_lavka_sync' ) ) {
        return true;
    }
    // 1) Application Password / Basic Auth
    if (is_user_logged_in()) {
        $u = wp_get_current_user();
        if ($u && user_can($u, 'manage_lavka_sync')) return true;
    }

    // 2) Fallback-токен
    $opts = lavka_sync_get_options();
    $hdr  = $req->get_header('x-auth-token') ?: '';
    if (!empty($opts['api_token']) && hash_equals($opts['api_token'], $hdr)) {
        return true;
    }

    return new WP_Error('forbidden', 'Unauthorized', ['status'=>401]);
}

/** Справочник складов (таксономия location) */
add_action('rest_api_init', function () {
    $ns = 'lavka/v1';

    register_rest_route($ns, '/locations', [
        'methods'  => 'GET',
        'permission_callback' => 'lavka_rest_auth',
        'callback' => function( WP_REST_Request $req ) {
            $args = [
                'taxonomy'   => 'location',
                'hide_empty' => (int)($req->get_param('hide_empty') ?? 0) === 1,
                'search'     => sanitize_text_field($req->get_param('search') ?? ''),
                'number'     => max(1, min(200, (int)($req->get_param('per_page') ?? 100))),
                'offset'     => max(0, (int)($req->get_param('offset') ?? 0)),
            ];
            $terms = get_terms($args);
            if (is_wp_error($terms)) {
                return new WP_REST_Response(['ok'=>false,'error'=>$terms->get_error_message()], 500);
            }

            // total без пагинации
            $total = (int) wp_count_terms([
                'taxonomy' => 'location',
                'hide_empty' => $args['hide_empty'],
                'search' => $args['search'],
            ]);

            $items = [];
            foreach ($terms as $t) {
                $items[] = [
                    'id'     => (int)$t->term_id,
                    'slug'   => (string)$t->slug,
                    'name'   => (string)$t->name,
                    'parent' => (int)$t->parent,
                    'count'  => (int)$t->count,
                ];
            }
            return new WP_REST_Response([
                'page'       => (int) floor($args['offset'] / $args['number']) + 1,
                'per_page'   => (int) $args['number'],
                'total'      => $total,
                'totalPages' => (int) ceil($total / $args['number']),
                'items'      => $items,
            ], 200);
        },
    ]);

     // /health — быстрый тест доступности и прав
    register_rest_route($ns, '/health', [
        'methods'  => 'GET',
        'permission_callback' => 'lavka_rest_auth',
        'callback' => function(\WP_REST_Request $r) {
            return new WP_REST_Response([
                'ok'    => true,
                'time'  => current_time('mysql'),
                'user'  => is_user_logged_in() ? wp_get_current_user()->user_login : null,
                'site'  => get_bloginfo('name'),
                'ver'   => LAVKA_SYNC_VER,
            ], 200);
        },
    ]);

});

add_action('rest_api_init', function () {
    $ns = 'lavka/v1';

    register_rest_route($ns, '/stock/bulk', [
        'methods'  => WP_REST_Server::CREATABLE, // POST
        'permission_callback' => 'lavka_rest_auth',
        'callback' => function( WP_REST_Request $req ) {

            // --- ВАЛИДАЦИЯ ТЕЛА JSON ---
            $json = $req->get_json_params() ?: [];
            if (!is_array($json)) {
                return new WP_REST_Response(['ok'=>false,'error'=>'Invalid JSON body'], 400);
            }

            $items = $json['items'] ?? null;
            if (!is_array($items) || empty($items)) {
                return new WP_REST_Response([
                    'ok'    => false,
                    'error' => "Field 'items' must be a non-empty array"
                ], 422);
            }

            // булевы флаги из тела
            $flags = ['set_manage','upd_status','attach_terms','set_primary','duplicate_slug_meta','dry'];
            $opt = [];
            foreach ($flags as $k) {
                $opt[$k] = filter_var($json[$k] ?? false, FILTER_VALIDATE_BOOL);
            }

            // проверяем каждый item: ТОЛЬКО stocks
            $errors = [];
            foreach ($items as $idx => $it) {
                if (!is_array($it)) { $errors[] = "items[$idx] must be an object"; continue; }

                $sku = isset($it['sku']) ? trim((string)$it['sku']) : '';
                if ($sku === '') $errors[] = "items[$idx].sku is required";

                if (!isset($it['stocks']) || !is_array($it['stocks']) || empty($it['stocks'])) {
                    $errors[] = "items[$idx].stocks must be a non-empty array";
                    continue;
                }
                foreach ($it['stocks'] as $j => $row) {
                    if (!is_array($row)) { $errors[] = "items[$idx].stocks[$j] must be an object"; continue; }
                    $slug = isset($row['location_slug']) ? sanitize_title($row['location_slug']) : '';
                    if ($slug === '') $errors[] = "items[$idx].stocks[$j].location_slug is required";
                    if (!array_key_exists('qty', $row) || !is_numeric($row['qty'])) {
                        $errors[] = "items[$idx].stocks[$j].qty must be a number";
                    }
                }
            }

            if ($errors) {
                return new WP_REST_Response([
                    'ok'     => false,
                    'error'  => 'Validation failed',
                    'errors' => $errors
                ], 422);
            }
            // --- /валидация ---

            // JSON уже в $json, items валидны
            $items = $json['items'];

            // дефолты из опций (если какие-то ключи не заведены — будут false)
            $o = lavka_sync_get_options();
            $defaults = [
                'dry'                 => false,
                'set_manage'          => !empty($o['set_manage']),
                'upd_status'          => !empty($o['upd_status']),
                'attach_terms'        => !empty($o['attach_terms']),
                'set_primary'         => !empty($o['set_primary']),
                'duplicate_slug_meta' => !empty($o['duplicate_slug_meta']),
            ];

            // что пришло в JSON по флагам (мы их уже собрали в $opt выше)
            $opts = array_merge($defaults, $opt);
            $opts['set_primary'] = false;

            // ограничение на размер пачки
            $max = 500;
            if (count($items) > $max) {
                return new WP_REST_Response(['ok'=>false,'error'=>"Too many items (max {$max})"], 413);
            }

            // обработка
            $results   = [];
            $not_found = 0;

            foreach ($items as $it) {
                $sku   = (string)($it['sku'] ?? '');
                $lines = (array) ($it['stocks'] ?? []);
                if ($sku === '' || !$lines) continue;

                $res = lavka_write_stock_for_sku($sku, $lines, $opts);
                $results[] = $res;
                if (empty($res['found'])) $not_found++;
            }

            $error = lavka_stock_batch_error($results, $opts);
            if ($error !== null) {
                return new WP_REST_Response(['ok'=>false, 'error'=>$error, 'diagnostic'=>$error], 500);
            }
            return new WP_REST_Response([
                'ok'         => true,
                'dry'        => (bool)$opts['dry'],
                'processed'  => count($results),
                'not_found'  => $not_found,
                'results'    => $results,
            ], 200);
        },
    ]);
});

/** ====== МЭППИНГ СКЛАДОВ: GET/PUT /locations/map ====== */

/** нормализация кода внешнего склада */
function lavka_map_norm_code($s){
    $s = trim((string)$s);
    if ($s === '') return '';
    // приводим к верхнему регистру и убираем лишние пробелы
    return strtoupper(preg_replace('~\s+~',' ',$s));
}

/** собрать мэппинг из таксономии: [{term_id, slug, name, codes:[]}, …] */
function lavka_map_collect(): array {
    $terms = get_terms([
        'taxonomy'   => 'location',
        'hide_empty' => false,
        'number'     => 0,
    ]);
    if (is_wp_error($terms) || empty($terms)) return [];

    $out = [];
    foreach ($terms as $t) {
        $codes = get_term_meta($t->term_id, 'lavka_ext_codes', true);
        $codes = is_array($codes) ? array_values(array_unique(array_filter(array_map('lavka_map_norm_code',$codes)))) : [];
        $out[] = [
            'id'      => (int)$t->term_id,
            'term_id' => (int)$t->term_id,
            'slug'    => (string)$t->slug,
            'name'    => (string)$t->name,
            'codes'   => $codes,
        ];
    }
    return $out;
}

/** записать мэппинг: payload {"mapping":[{"term_id":3943,"codes":["ODESA","WH-7"]}, ...]} */
function lavka_map_write(array $mapping): array {
    $written = 0; $errors = [];
    foreach ($mapping as $row) {
        $tid   = (int)($row['term_id'] ?? 0);
        $codes = $row['codes'] ?? [];
        if ($tid <= 0 || !is_array($codes)) { $errors[] = ['term_id'=>$tid,'error'=>'bad_row']; continue; }

        $codes = array_values(array_unique(array_filter(array_map('lavka_map_norm_code',$codes))));
        update_term_meta($tid, 'lavka_ext_codes', $codes);
        $written++;
    }
    return ['written'=>$written, 'errors'=>$errors];
}

add_action('rest_api_init', function () {
    $ns = 'lavka/v1';

    register_rest_route($ns, '/stock/query-apply', [
        'methods'  => WP_REST_Server::CREATABLE, // POST
        'permission_callback' => 'lavka_rest_auth', // App Password или X-Auth-Token
        'callback' => function( WP_REST_Request $req ) {
            $json = (array)$req->get_json_params();
            $skus = (array)($json['skus'] ?? []);
            $dry  = filter_var($req->get_param('dry') ?? $json['dry'] ?? false, FILTER_VALIDATE_BOOL);
            $res  = lavka_sync_java_query_and_apply($skus, ['dry'=>$dry]);
            return new WP_REST_Response($res, !empty($res['ok']) ? 200 : 400);
        },
        'args' => [
            'dry' => [ 'required'=>false ],
        ],
    ]);
});

add_action('rest_api_init', function(){
    $ns = 'lavka/v1';

    // GET /locations/map — прочитать текущий мэппинг
    register_rest_route($ns, '/locations/map', [
        'methods'  => 'GET',
        'permission_callback' => 'lavka_rest_auth', // cookie+nonce (админ) ИЛИ Basic/X-Auth-Token (Java)
        'callback' => function( WP_REST_Request $req ){
            return new WP_REST_Response([
                'items' => lavka_map_collect()
            ], 200);
        },
    ]);

    // PUT /locations/map — сохранить мэппинг
    register_rest_route($ns, '/locations/map', [
        'methods'  => 'PUT',
        'permission_callback' => 'lavka_rest_auth',
        'callback' => function( WP_REST_Request $req ){
            $json = $req->get_json_params() ?: [];
            $mapping = $json['mapping'] ?? null;
            if (!is_array($mapping)) {
                return new WP_REST_Response(['ok'=>false,'error'=>"Body must contain 'mapping' array"], 422);
            }
            $res = lavka_map_write($mapping);
            return new WP_REST_Response(['ok'=>true] + $res, 200);
        },
    ]);
});

/**
 * Один запрос страницы движения.
 */
function lavka_java_movement_page(string $fromIso, int $page, int $pageSize): array {
    $opts = lavka_sync_get_options();
    $base = rtrim($opts['java_base_url'] ?? '', '/');
    if (!$base) return ['ok'=>false, 'diagnostic'=>'NO_JAVA_BASE'];

    // ДЕФОЛТ — SINGULAR
    $path = '/' . ltrim($opts['java_stock_movement_path'] ?? '/admin/stock/stock/movements', '/');
    $url  = $base . $path;

    $locations = lavka_get_locations_mapping_for_java();
    if (!$locations) return ['ok'=>false, 'diagnostic'=>'NO_LOCATIONS'];
    $body = [
        'from'      => $fromIso,
        'locations' => $locations,
        'page'      => max(0, $page),
        'pageSize'  => max(1, min(LAVKA_MOV_MAX_PAGESIZE, $pageSize ?: LAVKA_MOV_DEF_PAGESIZE)),
    ];
    $args = [
        'timeout' => 160,
        'headers' => [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-Auth-Token' => $opts['api_token'] ?? '',
        ],
        'body' => wp_json_encode($body),
    ];

    // ЛОГ: куда стучимся
    lavka_sync_debug_log('[lavka] movement URL try: ' . $url);

    $resp = wp_remote_post($url, $args);

    // Фолбэк: если 404 и в пути было /movements — попробуем /movement
    if (!is_wp_error($resp)) {
        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 404 && preg_match('#/movements/?$#', $path)) {
            $alt = $base . preg_replace('#/movements/?$#', '/movement', $path);
            lavka_sync_debug_log('[lavka] movement URL fallback: ' . $alt);
            $resp = wp_remote_post($alt, $args);
        }
    }

    if (is_wp_error($resp)) {
        lavka_sync_debug_log('[lavka] movement error: ' . $resp->get_error_message());
        return ['ok'=>false, 'diagnostic'=>'JAVA_TRANSPORT'];
    }

    $code = wp_remote_retrieve_response_code($resp);
    $bodyRaw = wp_remote_retrieve_body($resp);
    if ($code < 200 || $code >= 300) {
        return ['ok'=>false, 'diagnostic'=>'JAVA_HTTP_' . (int)$code];
    }

    // Keep {} distinct from []: only an actual empty list can close an empty window.
    $json = json_decode($bodyRaw);
    if (json_last_error() !== JSON_ERROR_NONE) return ['ok'=>false, 'diagnostic'=>'JAVA_JSON_HTTP_' . (int)$code];
    if (!is_array($json->items ?? null)) return ['ok'=>false, 'diagnostic'=>'INVALID_MOVEMENT_PAGE'];
    return ['ok'=>true, 'data'=>(array)$json];
}

// Java serializes Instant as either ISO-8601 or Unix seconds, depending on Jackson.
function lavka_movement_timestamp($value): ?int {
    if (is_numeric($value)) {
        return $value > 0 && $value < 253402300800 ? (int)$value : null;
    }
    if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
        return null;
    }
    $date = date_parse($value);
    return $date['warning_count'] || $date['error_count'] ? null : (strtotime($value) ?: null);
}

function lavka_sync_java_movement_apply_loop(array $args = []): array {
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(600);
    $dry = !empty($args['dry']);
    $pageSize = max(1, min(LAVKA_MOV_MAX_PAGESIZE, (int)($args['pageSize'] ?? LAVKA_MOV_DEF_PAGESIZE)));
    $fromIso = trim((string)($args['from'] ?? ''));
    $lastTo = get_option(LAVKA_LAST_TO_OPTION, '');
    $pending = get_option('lavka_sync_movement_pending_from', '');
    $automaticWindow = $fromIso === '';
    if ($automaticWindow) {
        $fromIso = $pending ?: lavka_calc_movement_from(lavka_get_auto_mov_cfg(), $lastTo);
    }

    $progress = [
        'updated' => 0, 'not_found' => 0, 'pages' => 0, 'dry' => $dry,
        'serverFrom' => $fromIso, 'serverTo' => null, 'earlyStop' => false,
    ];
    $fail = static function (string $stage, string $reason) use (&$progress): array {
        $page = $progress['pages'];
        return $progress + [
            'ok' => false, 'error' => $reason, 'page' => $page,
            'details' => ['stage' => $stage, 'failedPage' => $stage === 'CHECKPOINT' ? null : $page + 1, 'diagnostic' => $reason],
        ];
    };

    $start = lavka_movement_timestamp($fromIso);
    if (!$start) return $fail('MOVEMENT', 'INVALID_FROM');
    // Without a previous checkpoint the fallback (last FULL or today minus three days)
    // can shift overnight. Pin that first window separately, never as a successful run.
    if (!$dry && $automaticWindow && !$lastTo && !$pending) {
        if (!update_option('lavka_sync_movement_pending_from', $fromIso, false)) {
            return $fail('CHECKPOINT', 'PENDING_FROM_WRITE_FAILED');
        }
        $pending = $fromIso;
    }

    $details = ['updated' => [], 'not_found' => [], 'truncated' => 0];
    $firstEnd = null;
    $pageWidth = null;
    for ($p = 0; $p < 100000; $p++) {
        try {
            $call = lavka_java_movement_page($fromIso, $p, $pageSize);
        } catch (Throwable $e) {
            return $fail('MOVEMENT', 'MOVEMENT_EXCEPTION');
        }
        if (empty($call['ok'])) {
            return $fail('MOVEMENT', $call['diagnostic'] ?? 'MOVEMENT_REQUEST_FAILED');
        }
        $d = $call['data'];
        $items = $d['items'];
        if (!is_bool($d['last'] ?? null)
            || ((array_key_exists('page', $d) || $p > 0) && ($d['page'] ?? null) !== $p)
            || (!$items && ($p > 0 || !$d['last'])) || count($items) > ($pageWidth ?? $pageSize)) {
            return $fail('MOVEMENT', 'INVALID_MOVEMENT_PAGE');
        }
        // Java may cap the requested size; only the last page may be shorter.
        $pageWidth ??= count($items);
        if (!$d['last'] && count($items) !== $pageWidth) {
            return $fail('MOVEMENT', 'INCOMPLETE_MOVEMENT_PAGE');
        }
        $end = lavka_movement_timestamp($d['serverTo'] ?? null);
        if (!$end || $end < ($firstEnd ?? $start)
            || (array_key_exists('serverFrom', $d) && lavka_movement_timestamp($d['serverFrom']) !== $start)) {
            return $fail('MOVEMENT', 'INVALID_MOVEMENT_WINDOW');
        }
        // Java recomputes "now" on every page. Never skip a day if a run spans midnight.
        $firstEnd ??= $end;
        $progress['serverTo'] ??= $d['serverTo'];

        $skus = [];
        foreach ($items as $item) {
            if (!is_string($item->sku ?? null) || trim($item->sku) === '') {
                return $fail('MOVEMENT', 'INVALID_MOVEMENT_SKU');
            }
            $skus[] = $item->sku;
        }
        if ($skus) {
            try {
                $res = lavka_sync_java_query_and_apply($skus, ['dry' => $dry, 'require_complete' => true]);
            } catch (Throwable $e) {
                return $fail('STOCK', 'STOCK_EXCEPTION');
            }
            if (empty($res['ok'])) {
                return $fail('STOCK', $res['diagnostic'] ?? 'STOCK_REQUEST_FAILED');
            }
            $progress['updated'] += $res['processed'];
            $progress['not_found'] += $res['not_found'];
            foreach ($res['results'] as $row) {
                $key = $row['found'] ? 'updated' : 'not_found';
                if (count($details[$key]) >= 300) {
                    $details['truncated'] = 1;
                    continue;
                }
                $details[$key][] = $row['found']
                    ? [$row['sku'], $row['total'], wp_json_encode($row['lines'])]
                    : [$row['sku']];
            }
        }

        $progress['pages']++;
        $isLast = $d['last'];
        unset($skus, $res, $items, $call, $d);
        lavka_sync_release_memory();
        if (!$isLast) continue;

        // A one-off manual date must not acknowledge an unrelated scheduled window.
        if (!$dry && $automaticWindow) {
            $save = is_numeric($progress['serverTo']) ? gmdate('c', $firstEnd) : $progress['serverTo'];
            if ($save !== $lastTo && !update_option(LAVKA_LAST_TO_OPTION, $save, false)) {
                return $fail('CHECKPOINT', 'LAST_TO_WRITE_FAILED');
            }
            if ($pending) delete_option('lavka_sync_movement_pending_from');
        }
        return $progress + ['ok' => true, 'details' => $details];
    }
    return $fail('MOVEMENT', 'MOVEMENT_PAGE_LIMIT');
}
