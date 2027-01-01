<?php
/** Aggregate local counters. No individual event, customer or order identifiers. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/ajax-rejections.php';

final class Lavka_Delivery_Health {
    const SCHEMA = 'lca_delivery_schema';
    const CODES = ['cart_queued','cart_dropped','cart_sent','batch_sent','batch_ack','batch_retry','batch_replay',
        'issue_received','issue_stored','issue_duplicate','issue_failed','issue_limited'];
    // Keep absent metrics distinct from a measured zero in older windows.
    private const COVERAGE = ['grant_saved','checkout_open','order_tag_ready','order_tag_wait','order_prepared','order_accepted','search_found','miss_filtered','observation_retry'];
    // Server-only COD milestones. Never accept these via the browser queue or record().
    private const COD = ['accepted'=>'cod_accepted', 'success'=>'cod_success', 'incomplete'=>'cod_incomplete',
        'replay'=>'cod_replay', 'busy'=>'cod_busy'];
    private const SIGNUP = [
        'created'=>'reg_created', 'recovered'=>'reg_recovered', 'unconfirmed'=>'reg_unconfirmed',
        'trap'=>'reg_trap', 'form'=>'reg_form', 'quick'=>'reg_quick', 'burst'=>'reg_burst',
    ];
    private const CHECKOUT = ['checkout_attempt', 'checkout_success', 'checkout_failed', 'checkout_validation', 'checkout_incomplete'];
    private const FORM = ['form_observed','form_ready','form_wait','form_error','form_missing'];
    private static array $counts = [];
    // The three bits mean footer marker, supervisor startup and jQuery availability.
    private const PAGE_KIND = '(home|catalog|item|cart|checkout|other)';

    private static function page_metric(string $code): bool {
        return (bool) preg_match('/^page_' . self::PAGE_KIND . '_[01]{3}$/D', $code);
    }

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

    /** Shared by same-origin queue reads and counter-only delivery. Requires updated consent. */
    public static function observe(): ?bool {
        if ((empty($_POST['observation']) && empty($_POST['grant_saved']) && empty($_POST['page_check']))
            || !Lavka_Customer_Analytics::maker_consent()) return null;
        $observed = [];
        if (($_POST['grant_saved'] ?? '') === '1') $observed['grant_saved'] = 1;
        $value = $_POST['observation'] ?? '';
        if (is_string($value) && preg_match('/^([a-z_]{1,24})\.([a-zA-Z0-9]{1,16})$/D', $value, $parts)) {
            $code = $parts[1];
            if ((in_array($code, ['checkout_open','search_found','miss_filtered'], true) || self::topic($code))
                && wp_verify_nonce($parts[2], 'lca_observe/' . $code)) $observed[$code] = 1;
        }
        $page = $_POST['page_check'] ?? '';
        if (is_string($page) && preg_match('/^' . self::PAGE_KIND . '\.([a-zA-Z0-9]{1,16})\.([01]{3})$/D', $page, $parts)
            && wp_verify_nonce($parts[2], 'lca_page/' . $parts[1])) {
            $observed['page_' . $parts[1] . '_' . $parts[3]] = 1;
        }
        if (!$observed) return null;
        $batch = $_POST['batch'] ?? '';
        $retry = ($_POST['retry'] ?? '') === '1';
        if (is_string($batch) && preg_match('/^[a-f0-9]{32}$/D', $batch) && self::ready()
            && Lavka_Observation_Receipts::ready()) {
            if ($retry) $observed['observation_retry'] = 1;
            return Lavka_Observation_Receipts::store($batch, $observed);
        }
        // Legacy browser or pending schema upgrade: retain one-shot semantics.
        if (!$retry) foreach ($observed as $metric=>$count) {
            self::$counts[$metric] = (self::$counts[$metric] ?? 0) + $count;
        }
        return null;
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

    /** Server only. The registration guard never passes any form fields. */
    public static function registration_outcome($result): void {
        if (!is_string($result) || !isset(self::SIGNUP[$result])) return;
        try {
            if (!Lavka_Customer_Analytics::enabled()) return;
            $codes = ['reg_attempt', self::SIGNUP[$result]];
            if ($result === 'recovered') $codes[] = 'reg_created';
            if (in_array($result, ['trap','form','quick','burst'], true)) $codes[] = 'reg_prompt';
            foreach ($codes as $code) self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
        } catch (Throwable $ignored) {
            // Diagnostics must not interrupt signup.
        }
    }

    /** One server-side result per classic submission. Validation is a subset of failures. */
    public static function checkout_outcome(string $result): void {
        if (!in_array($result, self::CHECKOUT, true) || $result === 'checkout_attempt') return;
        try {
            if (!Lavka_Customer_Analytics::enabled()) return;
            $codes = ['checkout_attempt', $result];
            if ($result === 'checkout_validation') $codes[] = 'checkout_failed';
            foreach ($codes as $code) self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
            // Keep the all-attempt totals above even if diagnostics are disabled or fail.
            // Inspect no fields for staff, basic permission or an absent / refused choice.
            if (!Lavka_Customer_Analytics::maker_consent()) return;
            $raw = $_POST['lca_attribution'] ?? null;
            $signal = is_string($raw) && strlen($raw) <= 1024 ? json_decode(wp_unslash($raw), true, 4) : null;
            $state = 'form_missing';
            if (is_array($signal) && is_bool($signal['tag_loaded'] ?? null)) {
                if ($signal['tag_loaded']) $state = 'form_ready';
                elseif (($signal['tag_failed'] ?? false) === true) $state = 'form_error';
                else $state = 'form_wait';
            }
            foreach (['form_observed', $state] as $code) self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
        } catch (Throwable $ignored) {
            // A settings failure must not affect the Woo response or other counters.
        }
    }

    /** Server only, before the shared shutdown write. No customer or request fields. */
    public static function ajax_rejected(string $code): void {
        if (Lavka_Ajax_Rejections::valid($code) && Lavka_Customer_Analytics::enabled()) {
            self::$counts[$code] = (self::$counts[$code] ?? 0) + 1;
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
            $wpdb->query(self::upsert_sql($counts));
        } catch (Throwable $ignored) {
            // Diagnostics must never interfere with a shopping or payment response.
        }
    }

    /** Prepare before entering any transaction. Only internal allowlisted counters reach here. */
    public static function upsert_sql(array $counts): string {
        global $wpdb;
        $values = [];
        $day = wp_date('Y-m-d');
        ksort($counts);
        foreach ($counts as $metric=>$count) $values[] = $wpdb->prepare('(%s,%s,%d)', $day, $metric, $count);
        return "INSERT INTO {$wpdb->prefix}lca_health (local_day,metric,hits) VALUES "
            . implode(',', $values) . ' ON DUPLICATE KEY UPDATE hits=hits+VALUES(hits)';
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
        $out = [];
        foreach ($rows as $row) {
            $code = $row['metric'];
            if ((int) $row['hits'] <= 0) continue;
            if (self::page_metric($code) || Lavka_Ajax_Rejections::valid($code)
                || in_array($code, self::CODES, true) || in_array($code, self::COD, true)
                || in_array($code, self::SIGNUP, true) || in_array($code, ['reg_attempt', 'reg_prompt'], true)
                || in_array($code, self::CHECKOUT, true) || in_array($code, self::FORM, true)
                || in_array($code, self::COVERAGE, true) || self::topic($code)) {
                $out[$code] = (int) $row['hits'];
            }
        }
        // A receipt can arrive on another day. A cart event says nothing about
        // support permission. Infer missing outcomes only for observed operations.
        foreach ([
            'cart_queued'=>['cart_sent','cart_dropped'],
            'batch_sent'=>['batch_ack','batch_retry','batch_replay'],
            'issue_received'=>['issue_stored','issue_duplicate','issue_failed','issue_limited'],
            'cod_accepted'=>self::COD,
            'reg_attempt'=>array_merge(self::SIGNUP, ['reg_prompt']),
            'checkout_attempt'=>self::CHECKOUT,
            'form_observed'=>self::FORM,
        ] as $baseline=>$outcomes) {
            if (isset($out[$baseline])) $out += array_fill_keys($outcomes, 0);
        }
        return $out;
    }
}
