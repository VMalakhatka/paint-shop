<?php
/** Read-only production check via wp eval-file -. No page requests, repair or email. */
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI) exit(1);

final class Lavka_Daily_Stock_Check {
    public const ZERO = ['products'=>0, 'affected'=>0, 'status'=>0, 'qty'=>0, 'term'=>0,
        'missing_row'=>0, 'ambiguous'=>0, 'blank_status'=>0, 'false_out'=>0, 'false_in'=>0];

    /** One row per product. Preserve unknown data as a problem, never substitute zero. */
    public static function tally(array &$group, array $r): void {
        ++$group['products'];
        if (!$r['has_row']) ++$group['missing_row'];
        if (!$r['valid']) ++$group['ambiguous'];
        if (!$r['has_row'] || !$r['valid']) {
            ++$group['affected'];
            return;
        }
        $status = $r['lookup_status'] !== $r['state'];
        $qty = $r['managed'] === 'yes' && (!is_numeric($r['lookup_qty'])
            || abs((float)$r['lookup_qty'] - (float)$r['qty']) > 0.0000005);
        $term = $r['kind'] === 'product' && (bool)$r['has_term'] !== ($r['state'] === 'outofstock');
        if ($status) {
            ++$group['status'];
            if (trim((string)$r['lookup_status']) === '') ++$group['blank_status'];
            if ($r['state'] === 'instock' && $r['lookup_status'] === 'outofstock') ++$group['false_out'];
            if ($r['state'] === 'outofstock' && $r['lookup_status'] === 'instock') ++$group['false_in'];
        }
        if ($qty) ++$group['qty'];
        if ($term) ++$group['term'];
        if ($status || $qty || $term) ++$group['affected'];
    }

    public static function problems(array $report, string $today): array {
        $flags = [];
        $last = $report['last'];
        if (!$last || substr($last['ts'],0,10) !== $today || $last['status'] !== 'OK'
            || (int)$last['not_found'] || (int)$last['updated'] < 1) $flags[] = 'full_sync';
        if (!$report['scheduled']) $flags[] = 'schedule';
        if (!$report['verifier']) $flags[] = 'verifier';
        foreach (['visible','other'] as $name) {
            if ($report[$name]['affected']) $flags[] = $name;
        }
        return $flags;
    }

    private static function read(): array {
        global $wpdb;
        if (lavka_ecosystem_lock_get() || get_option('lavka_full_stock_job')) return ['state'=>'busy'];
        $out = get_term_by('slug','outofstock','product_visibility');
        if (!$out || is_wp_error($out)) throw new RuntimeException('term');
        $tt = (int)$out->term_taxonomy_id;
        $last = $wpdb->get_row("SELECT ts,status,updated,not_found FROM {$wpdb->prefix}lavka_sync_logs
            WHERE action='auto_pull_all' AND dry=0 AND status<>'SKIP' ORDER BY id DESC LIMIT 1", ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('journal');
        $report = ['last'=>$last, 'scheduled'=>(bool)wp_next_scheduled('lavka_auto_pull_all'),
            'verifier'=>function_exists('lavka_stock_index_error'),'visible'=>self::ZERO,'other'=>self::ZERO];
        $condition = PSU_Product_Sitemaps::eligible_sql();
        $visible = $wpdb->get_col("SELECT p.ID FROM $wpdb->posts p WHERE $condition");
        if ($wpdb->last_error || !$visible) throw new RuntimeException('visible');
        $byId = array_fill_keys($visible,'visible');
        $full = $wpdb->get_col("SELECT DISTINCT p.ID FROM $wpdb->posts p
            INNER JOIN $wpdb->postmeta m ON m.post_id=p.ID AND m.meta_key='_sku' AND m.meta_value<>''
            WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ('publish','private','draft','pending')");
        if ($wpdb->last_error || !$full) throw new RuntimeException('queue');
        $byId += array_fill_keys($full,'other');
        ksort($byId, SORT_NUMERIC);
        $started = microtime(true);
        foreach (array_chunk(array_keys($byId),300) as $ids) {
            if (microtime(true)-$started > 45) throw new RuntimeException('time_budget');
            $in = implode(',',array_map('intval',$ids));
            $rows = $wpdb->get_results("SELECT p.ID,p.post_type kind,l.product_id IS NOT NULL has_row,
               l.stock_status lookup_status,l.stock_quantity lookup_qty,tr.object_id IS NOT NULL has_term,
               s.state,s.qty,s.managed,
               (s.nq=1 AND s.ns=1 AND s.nm<=1 AND (s.managed IS NULL OR s.managed IN ('yes','no',''))
                AND s.qty REGEXP '^-?[0-9]{1,15}([.][0-9]{1,6})?$'
                AND s.state IN ('instock','outofstock','onbackorder')) valid
               FROM $wpdb->posts p
               LEFT JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id=p.ID
               LEFT JOIN $wpdb->term_relationships tr ON tr.object_id=p.ID AND tr.term_taxonomy_id=$tt
               LEFT JOIN (SELECT post_id, SUM(meta_key='_stock') nq,SUM(meta_key='_stock_status') ns,
                    SUM(meta_key='_manage_stock') nm,MAX(IF(meta_key='_stock',meta_value,NULL)) qty,
                    MAX(IF(meta_key='_stock_status',meta_value,NULL)) state,
                    MAX(IF(meta_key='_manage_stock',meta_value,NULL)) managed
                    FROM $wpdb->postmeta WHERE post_id IN ($in)
                    AND meta_key IN ('_stock','_stock_status','_manage_stock') GROUP BY post_id) s ON p.ID=s.post_id
               WHERE p.ID IN ($in) ORDER BY p.ID", ARRAY_A);
            if ($wpdb->last_error || !$rows || array_map('intval',array_column($rows,'ID')) !== $ids) {
                throw new RuntimeException('incomplete');
            }
            foreach ($rows as $r) self::tally($report[$byId[$r['ID']]],$r);
            usleep(65000);
        }
        $report['alerts'] = self::problems($report,gmdate('Y-m-d'));
        $report['state'] = $report['alerts'] ? 'alert' : 'ok';
        return $report;
    }

    public static function run(): array {
        global $wpdb;
        if (wp_parse_url(home_url(), PHP_URL_HOST) !== 'kreul.com.ua') return ['state'=>'wrong_site'];
        add_filter('pre_wp_mail','__return_false', PHP_INT_MAX);
        add_filter('pre_update_option',static fn($new,$key,$old)=>$old,PHP_INT_MAX,3);
        if (false === $wpdb->query('START TRANSACTION READ ONLY')) return ['state'=>'read_only_unavailable'];
        try {
            return self::read();
        } catch (Throwable $e) {
            $code = in_array($e->getMessage(),['term','journal','visible','queue','time_budget','incomplete'],true)
                ? $e->getMessage() : 'check_failed';
            return ['state'=>'unavailable','reason'=>$code];
        } finally {
            $wpdb->query('ROLLBACK');
        }
    }
}

echo 'KREUL_STOCK '.json_encode(['utc'=>gmdate('c')] + Lavka_Daily_Stock_Check::run()).PHP_EOL;
