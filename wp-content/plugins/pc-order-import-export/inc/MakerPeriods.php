<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** Two inclusive calendar windows, independent of the current list page. */
final class MakerPeriods
{
    private const MAX_REQUESTS = 1000;

    public static function duration(int $seconds): string {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    public static function median(array $delays): string {
        sort($delays, SORT_NUMERIC);
        $n = count($delays);
        return $n ? self::duration((int)round(($delays[intdiv($n - 1, 2)] + $delays[intdiv($n, 2)]) / 2)) : '—';
    }

    private static function requests(array $starts, int $now, string $threads, string $reply): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.post_author, t.post_date_gmt, $reply AS replied $threads
             AND t.post_date_gmt >= %s AND t.post_date_gmt <= %s LIMIT %d",
            ConversationStore::MESSAGE, ConversationStore::THREAD,
            gmdate('Y-m-d H:i:s', $starts[30]), gmdate('Y-m-d H:i:s', $now), self::MAX_REQUESTS + 1
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error || count($rows) > self::MAX_REQUESTS) throw new \RuntimeException();

        $windows = $totals = [];
        foreach ($starts as $days=>$start) {
            $accounts = $delays = [];
            $requests = 0;
            foreach ($rows as $row) {
                $at = strtotime($row['post_date_gmt'] . ' UTC');
                if ($at < $start) continue;
                ++$requests;
                $customer = (int)$row['post_author'];
                if ($customer) $accounts[$customer] = min($accounts[$customer] ?? $at, $at);
                if ($row['replied']) {
                    $answered = strtotime($row['replied'] . ' UTC');
                    if ($answered <= $now) $delays[] = $answered - $at;
                }
            }
            $windows[$days] = $accounts;
            $totals[$days] = [
                'requests'=>$requests, 'answered'=>count($delays), 'waiting'=>$requests - count($delays),
                'median'=>self::median($delays), 'accounts'=>count($accounts),
            ];
        }
        try {
            $outcomes = (new MakerOrders())->outcomes($windows, $now + 1);
            foreach ($outcomes as $days=>$counts) {
                $totals[$days] += $counts;
                $accounts = $totals[$days]['accounts'];
                // Use the same cohort and unit in both parts of each rate. Views are consent gated.
                foreach (['ordered', 'paid'] as $metric) {
                    if ($accounts && isset($counts[$metric])) {
                        $totals[$days][$metric . '_rate'] = number_format(100 * $counts[$metric] / $accounts, 1, ',', '') . '%';
                    }
                }
            }
        } catch (\Throwable $ignored) {
            // Keep request and response metrics visible if Woo records are incomplete.
        }
        return $totals;
    }

    public static function render(int $now, string $threads, string $reply): void {
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone(wp_timezone())->setTime(0, 0);
        $end = $today->modify('+1 day')->getTimestamp();
        $starts = [7=>$today->modify('-6 days')->getTimestamp(), 30=>$today->modify('-29 days')->getTimestamp()];
        $totals = [];
        try {
            $totals = self::requests($starts, $now, $threads, $reply);
        } catch (\Throwable $ignored) {
            // No partial request samples. The paginated list remains available.
        }
        $since = '';
        foreach ($starts as $days=>$start) {
            $totals[$days] ??= [];
            try {
                $counts = apply_filters('pcoe_maker_funnel_counts', [], $start, $end);
                foreach (['banner_view','banner_click','menu_click','footer_click','landing_view','cta_top','cta_bottom','registered',
                    'category_view','category_click','product_view','product_click','guest_received'] as $key) {
                    if (isset($counts[$key]) && is_numeric($counts[$key])) $totals[$days][$key] = (int)$counts[$key];
                }
                if (!empty($counts['since'])) $since = (string)$counts['since'];
            } catch (\Throwable $ignored) {
                // Missing storefront counters must not hide operational metrics.
            }
        }
        $groups = [
            __('Storefront events with analytics consent', 'pc-order-import-export') => [
                'banner_view'=>__('Homepage banner views', 'pc-order-import-export'),
                'banner_click'=>__('Homepage banner clicks', 'pc-order-import-export'),
                'menu_click'=>__('Top menu clicks', 'pc-order-import-export'),
                'footer_click'=>__('Footer clicks', 'pc-order-import-export'),
                'category_view'=>__('Maker link views in categories', 'pc-order-import-export'),
                'category_click'=>__('Maker link clicks in categories', 'pc-order-import-export'),
                'product_view'=>__('Maker link views on product pages', 'pc-order-import-export'),
                'product_click'=>__('Maker link clicks on product pages', 'pc-order-import-export'),
                'landing_view'=>__('Maker page views', 'pc-order-import-export'),
                'cta_top'=>__('Discount button clicks at the top', 'pc-order-import-export'),
                'cta_bottom'=>__('Discount button clicks at the bottom', 'pc-order-import-export'),
            ],
            __('Registrations and requests', 'pc-order-import-export') => [
                'registered'=>__('Registrations through the maker offer', 'pc-order-import-export'),
                'requests'=>__('Maker requests', 'pc-order-import-export'),
                'answered'=>__('Requests with a public reply', 'pc-order-import-export'),
                'waiting'=>__('Without a first reply', 'pc-order-import-export'),
                'median'=>__('Median time to first reply (hh:mm:ss)', 'pc-order-import-export'),
            ],
            __('Without registration', 'pc-order-import-export') => [
                'guest_received'=>__('Guest messages received, separate from accounts and orders', 'pc-order-import-export'),
            ],
            __('Accounts with a request in the period', 'pc-order-import-export') => [
                'accounts'=>__('Customer accounts', 'pc-order-import-export'),
                'ordered'=>__('Placed an order', 'pc-order-import-export'),
                'paid'=>__('Paid via WayForPay', 'pc-order-import-export'),
                'ordered_rate'=>__('Share of applicants who ordered', 'pc-order-import-export'),
                'paid_rate'=>__('Share of applicants who paid via WayForPay', 'pc-order-import-export'),
                'repeat_ordered'=>__('Placed at least two orders', 'pc-order-import-export'),
                'repeat_paid'=>__('Paid for at least two orders via WayForPay', 'pc-order-import-export'),
            ],
        ];
        ?>
        <section id="pcoe-maker-periods">
            <h3><?php esc_html_e('Cooperation results', 'pc-order-import-export'); ?></h3>
            <p><?php esc_html_e('Both periods include today. One person can trigger several events. Registrations and requests are counted separately from visits.', 'pc-order-import-export'); ?>
                <?php if ($since) echo esc_html(sprintf(__('Event and registration counts start on %s.', 'pc-order-import-export'), $since)); ?></p>
            <div class="pcoe-scroll"><table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php esc_html_e('Metric', 'pc-order-import-export'); ?></th>
                    <?php foreach ($starts as $days=>$start): ?>
                        <th scope="col"><?php echo $days === 7 ? esc_html__('Last 7 days', 'pc-order-import-export') : esc_html__('Last 30 days', 'pc-order-import-export'); ?>
                            <br><small><?php echo esc_html(wp_date('d.m.Y', $start) . ' – ' . wp_date('d.m.Y', $now)); ?></small></th>
                    <?php endforeach; ?>
                </tr></thead>
                <?php foreach ($groups as $title=>$labels): ?>
                    <tbody><tr><th colspan="3" scope="rowgroup"><strong><?php echo esc_html($title); ?></strong></th></tr>
                    <?php foreach ($labels as $key=>$label): ?>
                        <tr><th scope="row"><?php echo esc_html($label); ?></th>
                            <?php foreach ($starts as $days=>$_): ?><td><?php echo esc_html($totals[$days][$key] ?? '—'); ?></td><?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table></div>
            <p><?php esc_html_e('Each account counts once per row. Orders count from its first request in the period. A warehouse split counts once. Payments require a verified WayForPay transaction. Cash on delivery and bank transfers are outside the payment totals.', 'pc-order-import-export'); ?></p>
            <?php if (!isset($totals[30]['ordered'])): ?>
                <p class="pcoe-warning"><?php esc_html_e('Some records could not be checked or exceeded the report limit. Dashes replace incomplete results.', 'pc-order-import-export'); ?></p>
            <?php elseif (!isset($totals[30]['paid'])): ?>
                <p class="pcoe-warning"><?php esc_html_e('WayForPay verification is unavailable. Payment counts are unknown.', 'pc-order-import-export'); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }
}
