<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** Daily counters, never a clickstream. No account IDs, visit keys, URLs or form inputs. */
final class MakerFunnel
{
    private const PREFIX = '_pcoe_maker_day_';
    private const EVENTS = [
        'banner_view', 'banner_click', 'menu_click', 'footer_click',
        'landing_view', 'cta_top', 'cta_bottom',
    ];
    private const OFFERS = ['makers'=>'maker', 'schools'=>'schools', 'wholesale'=>'wholesale', 'promotions'=>'promotions'];
    private const PLACEMENTS = ['category_view', 'category_click', 'product_view', 'product_click'];

    public static function boot(): void {
        add_action('wp_ajax_pcoe_maker_event', [self::class, 'receive']);
        add_action('wp_ajax_nopriv_pcoe_maker_event', [self::class, 'receive']);
        add_action('pcoe_maker_registered', [self::class, 'registered']);
        add_action('pcoe_maker_guest_received', [self::class, 'guestReceived'], 10, 0);
        add_filter('pcoe_maker_funnel_counts', [self::class, 'counts'], 10, 3);
        add_filter('pcoe_cooperation_counts', [self::class, 'cooperationCounts'], 10, 4);
        add_action('wp_scheduled_delete', [self::class, 'expire']);
    }

    /** Storage key => report key. Never derive names from editable text or a URL. */
    private static function placements(string $offer): array {
        $keys = [];
        foreach (self::PLACEMENTS as $name) $keys[self::OFFERS[$offer] . '_' . $name] = $name;
        return $keys;
    }

    public static function receive(): void {
        $nonce = $_POST['nonce'] ?? null;
        $payload = $_POST['events'] ?? null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($nonce)
            || !is_callable(['Lavka_Customer_Analytics', 'maker_consent'])
            || !\Lavka_Customer_Analytics::maker_consent()
            || !wp_verify_nonce($nonce, 'pcoe_maker_event')) {
            wp_send_json_error(null, 403);
        }
        if (!is_string($payload) || $payload === '' || strlen($payload) > 128) wp_send_json_error(null, 400);
        $events = array_unique(explode(',', $payload));
        // Registrations and accepted guest messages are server-only.
        $allowed = array_flip(self::EVENTS);
        foreach (self::OFFERS as $offer => $_) $allowed += self::placements($offer);
        if (array_diff_key(array_flip($events), $allowed)) wp_send_json_error(null, 400);
        if (!self::increment($events)) wp_send_json_error(null, 503);
        wp_send_json_success();
    }

    /** Fired by the successful WooCommerce registration hook, not the login/redirect. */
    public static function registered(int $customer): void {
        if ($customer > 0) self::increment(['registered']);
    }

    /** The guest handler signals acceptance once. No submission fields reach this counter. */
    public static function guestReceived(): void {
        self::increment(['guest_received']);
    }

    /** Single atomic upsert per batch. These private, non-autoloaded rows are read only
     *  with the range query below, never through get_option or the options cache.
     */
    private static function increment(array $events): bool {
        global $wpdb;
        $day = self::PREFIX . wp_date('Y-m-d') . '_';
        $names = array_map(static fn($event) => $day . $event, $events);
        sort($names, SORT_STRING);
        $values = implode(',', array_fill(0, count($names), "(%s,'1','no')"));
        return false !== $wpdb->query($wpdb->prepare(
            "INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES $values
             ON DUPLICATE KEY UPDATE option_value=CAST(option_value AS UNSIGNED)+1", $names
        ));
    }

    public static function counts(array $counts, int $from, int $end): array {
        $keys = array_merge(self::EVENTS, ['registered', 'guest_received']);
        $names = array_combine($keys, $keys) + self::placements('makers');
        return self::summary($counts, $names, $from, $end, true);
    }

    public static function cooperationCounts(array $counts, string $offer, int $from, int $end): array {
        if (!isset(self::OFFERS[$offer])) return $counts;
        return self::summary($counts, self::placements($offer), $from, $end, false);
    }

    private static function summary(array $counts, array $names, int $from, int $end, bool $showSince): array {
        if (!current_user_can('manage_woocommerce') || $from >= $end) return $counts;
        global $wpdb;
        $start = wp_date('Y-m-d', $from);
        $until = wp_date('Y-m-d', $end);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_name",
            $wpdb->esc_like(self::PREFIX) . '%'
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) return $counts;
        $result = array_fill_keys($names, 0);
        $first = null;
        foreach ($rows as $row) {
            $name = substr($row['option_name'], strlen(self::PREFIX));
            $day = substr($name, 0, 10);
            $key = $names[substr($name, 11)] ?? null;
            if ($key === null || $day >= $until) continue;
            // Do not imply that a partial first reporting window is historical data.
            $first ??= $day;
            if ($day >= $start) $result[$key] += (int) $row['option_value'];
        }
        if ($showSince && $first && $first > current_datetime()->modify('-29 days')->format('Y-m-d')) {
            $result['since'] = $first;
        }
        return $result + $counts;
    }

    /** Keep today and the previous 29 site-local dates. Reuse WordPress's daily cleanup. */
    public static function expire(): void {
        global $wpdb;
        $oldest = current_datetime()->modify('-29 days')->format('Y-m-d');
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $wpdb->options WHERE option_name LIKE %s AND option_name < %s",
            $wpdb->esc_like(self::PREFIX) . '%', self::PREFIX . $oldest
        ));
    }
}
