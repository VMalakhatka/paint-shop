<?php
/** Retry guard for consented lca_events reads. No Woo cookie or customer session needed. */
defined('ABSPATH') || exit;

final class Lavka_Observation_Receipts {
    private const SCHEMA = 'lca_observation_schema';

    public static function ready(): bool {
        return get_option(self::SCHEMA) === '1';
    }

    public static function install(): void {
        if (wp_doing_ajax() || !current_user_can('manage_options') || !Lavka_Customer_Analytics::enabled()
            || !Lavka_Delivery_Health::ready() || self::ready()) return;
        global $wpdb;
        $table = $wpdb->prefix . 'lca_observation_receipts';
        $wpdb->query("CREATE TABLE IF NOT EXISTS $table (
            digest binary(32) NOT NULL PRIMARY KEY,
            expires bigint unsigned NOT NULL,
            KEY expires (expires)
        ) ENGINE=InnoDB");
        if ($wpdb->last_error) return;
        // A non-transactional counter table would break all-or-nothing receipt handling.
        foreach ([$table, $wpdb->prefix . 'lca_health'] as $name) {
            $engine = $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $name));
            if (strtolower((string) $engine) !== 'innodb') return;
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM $table", ARRAY_A);
        $types = array_column((array) $columns, 'Type', 'Field');
        $keys = array_column((array) $columns, 'Key', 'Field');
        if (($types['digest'] ?? '') === 'binary(32)' && ($keys['digest'] ?? '') === 'PRI'
            && preg_match('/^bigint(?:\(\d+\))? unsigned$/iD', $types['expires'] ?? '')
            && ($keys['expires'] ?? '') === 'MUL') update_option(self::SCHEMA, '1', false);
    }

    /** A first delivery and a retry can overlap, including before a guest has a Woo session. */
    public static function store(string $batch, array $counts): bool {
        global $wpdb;
        $active = false;
        try {
            $table = $wpdb->prefix . 'lca_observation_receipts';
            $write = Lavka_Delivery_Health::upsert_sql($counts);
            $insert = $wpdb->prepare("INSERT IGNORE INTO $table (digest,expires) VALUES (UNHEX(%s),%d)",
                hash('sha256', $batch), time() + 180);
            // Dedicated read endpoint only. SET TRANSACTION refuses nested use rather
            // than letting START TRANSACTION implicitly commit someone else's work.
            if ($wpdb->query('SET TRANSACTION READ WRITE') === false ||
                $wpdb->query('START TRANSACTION') === false) return false;
            $active = true;
            $claimed = $wpdb->query($insert);
            if ($claimed === false || ($claimed === 1 && $wpdb->query($write) === false)) return false;
            if ($wpdb->query('COMMIT') === false) return false;
            $active = false;
            return true;
        } catch (Throwable $ignored) {
            return false;
        } finally {
            if ($active) {
                try { $wpdb->query('ROLLBACK'); } catch (Throwable $ignored) {}
            }
        }
    }

    public static function prune(): void {
        if (!self::ready()) return;
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}lca_observation_receipts WHERE expires < %d", time()));
    }
}
