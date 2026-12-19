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

    public static function boot(): void {
        add_action('wp_ajax_pcoe_maker_event', [self::class, 'receive']);
        add_action('wp_ajax_nopriv_pcoe_maker_event', [self::class, 'receive']);
        add_action('pcoe_maker_registered', [self::class, 'registered']);
        add_filter('pcoe_maker_funnel_counts', [self::class, 'counts'], 10, 3);
        add_action('wp_scheduled_delete', [self::class, 'expire']);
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
        // No browser can submit a registration, a payment or a custom field.
        if (array_diff($events, self::EVENTS)) wp_send_json_error(null, 400);
        if (!self::increment($events)) wp_send_json_error(null, 503);
        wp_send_json_success();
    }

    /** Fired by the successful WooCommerce registration hook, not the login/redirect. */
    public static function registered(int $customer): void {
        if ($customer > 0) self::increment(['registered']);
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
        if (!current_user_can('manage_woocommerce') || $from >= $end) return $counts;
        global $wpdb;
        $start = wp_date('Y-m-d', $from);
        $until = wp_date('Y-m-d', $end);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_name",
            $wpdb->esc_like(self::PREFIX) . '%'
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) return $counts;
        $result = array_fill_keys(array_merge(self::EVENTS, ['registered']), 0);
        $first = null;
        foreach ($rows as $row) {
            $name = substr($row['option_name'], strlen(self::PREFIX));
            $day = substr($name, 0, 10);
            $key = substr($name, 11);
            if (!isset($result[$key]) || $day >= $until) continue;
            // Do not imply that a partial first reporting window is historical data.
            $first ??= $day;
            if ($day >= $start) $result[$key] += (int) $row['option_value'];
        }
        if ($first && $first > current_datetime()->modify('-29 days')->format('Y-m-d')) {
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
