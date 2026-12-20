<?php
/** Aggregate local counters. No individual event, customer or order identifiers. */
defined('ABSPATH') || exit;

final class Lavka_Delivery_Health {
    const SCHEMA = 'lca_delivery_schema';
    const CODES = ['cart_queued','cart_dropped','cart_sent','batch_sent','batch_ack','batch_retry','batch_replay',
        'issue_received','issue_stored','issue_duplicate','issue_failed','issue_limited'];
    private static array $counts = [];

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

    /** Called only by validated support writes or consented analytics actions. */
    public static function record(string $code, int $count = 1): void {
        if ($count > 0 && in_array($code, self::CODES, true)) {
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
            if (isset($out[$row['metric']])) $out[$row['metric']] = (int) $row['hits'];
        }
        return $out;
    }
}
