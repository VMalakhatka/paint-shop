<?php
/** Aggregate local counters. No individual event, customer or order identifiers. */
defined('ABSPATH') || exit;

final class Lavka_Delivery_Health {
    const SCHEMA = 'lca_delivery_schema';
    const CODES = ['cart_queued','cart_dropped','cart_sent','batch_sent','batch_ack','batch_retry','batch_replay',
        'issue_received','issue_stored','issue_duplicate','issue_failed','issue_limited'];
    // Keep absent metrics distinct from a measured zero in older windows.
    private const COVERAGE = ['grant_saved','checkout_open','order_tag_ready','order_tag_wait','order_prepared','order_accepted','search_found','miss_filtered'];
    // Server-only COD milestones. Never accept these via the browser queue or record().
    private const COD = ['accepted'=>'cod_accepted', 'success'=>'cod_success', 'incomplete'=>'cod_incomplete',
        'replay'=>'cod_replay', 'busy'=>'cod_busy'];
    private static array $counts = [];

    private static function topic(string $code): bool {
        return str_starts_with($code, 'miss_') && strlen($code) <= 24
            && class_exists('PSU_Search_Intent') && isset(PSU_Search_Intent::labels()[substr($code, 5)]);
    }

    /** Sign a fixed label only. Neither request text nor a per-user identifier goes in the observation. */
    public static function observation(string $surface, string $query, int $count, bool $filtered): string {
        if ($surface === 'checkout') {
            $code = 'checkout_open';
        } elseif ($surface === 'catalog' && trim($query) !== '' && (int) get_query_var('paged') <= 1
            && empty($_GET['product-page']) && class_exists('PSU_Search_Intent')) {
            $code = $count > 0 ? 'search_found' : ($filtered ? 'miss_filtered' : 'miss_' . PSU_Search_Intent::code($query));
            if (!in_array($code, self::COVERAGE, true) && !self::topic($code)) return '';
        } else {
            return '';
        }
        return $code . '.' . wp_create_nonce('lca_observe/' . $code);
    }

    /** Part of the existing same-origin queue read. No new request or pre-consent counter. */
    public static function observe(): void {
        if (($_POST['retry'] ?? '') === '1' || (empty($_POST['observation']) && empty($_POST['grant_saved']))
            || !Lavka_Customer_Analytics::maker_consent()) return;
        if (($_POST['grant_saved'] ?? '') === '1') self::record('grant_saved');
        $value = $_POST['observation'] ?? '';
        if (!is_string($value) || !preg_match('/^([a-z_]{1,24})\.([a-zA-Z0-9]{1,16})$/D', $value, $parts)) return;
        $code = $parts[1];
        if ((in_array($code, ['checkout_open','search_found','miss_filtered'], true) || self::topic($code))
            && wp_verify_nonce($parts[2], 'lca_observe/' . $code)) self::record($code);
    }

    public static function ready(): bool {
        return get_option(self::SCHEMA) === '1';
    }

    public static function install(): void {
        if (wp_doing_ajax() || !current_user_can('manage_options') || !Lavka_Customer_Analytics::enabled() || self::ready()) return;
        global $wpdb;
        $table = $wpdb->prefix . 'lca_health';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE $table (
            local_day date NOT NULL,
            metric varchar(24) NOT NULL,
            hits bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (local_day,metric)
        ) " . $wpdb->get_charset_collate() . ';');
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            $columns = $wpdb->get_results("SHOW COLUMNS FROM $table", ARRAY_A);
            $primary = $wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name = 'PRIMARY'", ARRAY_A);
            if (!$columns || !$primary || $wpdb->last_error) return;
            $types = array_column($columns, 'Type', 'Field');
            $pk = array_column($primary, 'Column_name', 'Seq_in_index');
            ksort($pk);
            if (($types['local_day'] ?? '') === 'date' && ($types['metric'] ?? '') === 'varchar(24)'
                && preg_match('/^bigint(?:\(\d+\))? unsigned$/iD', $types['hits'] ?? '')
                && array_values($pk) === ['local_day','metric']) update_option(self::SCHEMA, '1', false);
        }
    }

    /** Aggregate checkout infrastructure health without reading the session, order or consent. */
    public static function cod_outcome($outcome): void {
        if (!is_string($outcome) || !isset(self::COD[$outcome])) return;
        try {
            if (!Lavka_Customer_Analytics::enabled()) return;
            $code = self::COD[$outcome];
            self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
        } catch (Throwable $ignored) {
            // Diagnostics must not interrupt checkout, even if a settings filter fails.
        }
    }

    /** Called only by validated support writes or consented analytics actions. */
    public static function record(string $code, int $count = 1): void {
        if ($count > 0 && (in_array($code, self::CODES, true) || in_array($code, self::COVERAGE, true) || self::topic($code))) {
            self::$counts[$code] = (self::$counts[$code] ?? 0) + $count;
        }
    }

    /** One small atomic upsert per non-empty request, including bulk cart edits. */
    public static function save(): void {
        if (!self::$counts) return;
        $counts = self::$counts;
        self::$counts = [];
        try {
            if (!self::ready()) return;
            global $wpdb;
            $values = [];
            $day = wp_date('Y-m-d');
            ksort($counts);
            foreach ($counts as $metric=>$count) $values[] = $wpdb->prepare('(%s,%s,%d)', $day, $metric, $count);
            $wpdb->query("INSERT INTO {$wpdb->prefix}lca_health (local_day,metric,hits) VALUES "
                . implode(',', $values) . ' ON DUPLICATE KEY UPDATE hits=hits+VALUES(hits)');
        } catch (Throwable $ignored) {
            // Diagnostics must never interfere with a shopping or payment response.
        }
    }

    public static function prune(): void {
        if (!self::ready()) return;
        global $wpdb;
        $cutoff = (new DateTimeImmutable('today', wp_timezone()))->modify('-34 days')->format('Y-m-d');
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}lca_health WHERE local_day < %s", $cutoff));
    }

    /** All customers combined, same WordPress dates as Woo. Null means no evidence. */
    public static function summary(array $range): ?array {
        if (!self::ready() || !current_user_can('manage_options')) return null;
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT metric,SUM(hits) AS hits FROM {$wpdb->prefix}lca_health
             WHERE local_day BETWEEN %s AND %s GROUP BY metric", $range['startDate'], $range['endDate']), ARRAY_A);
        if (!$rows || $wpdb->last_error) return null;
        $out = array_fill_keys(self::CODES, 0);
        foreach ($rows as $row) {
            $code = $row['metric'];
            // A window predating the COD hook has no baseline, even if other counters exist.
            if (in_array($code, self::COD, true)) $out += array_fill_keys(self::COD, 0);
            if (isset($out[$code]) || in_array($code, self::COVERAGE, true) || self::topic($code)) {
                $out[$code] = (int) $row['hits'];
            }
        }
        return $out;
    }
}
