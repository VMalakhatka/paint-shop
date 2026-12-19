<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** Read-only, manager-only projection. No message bodies, contact details or external lookups. */
final class MakerReport
{
    private const PAGE_SIZE = 20;
    private const ORDER_LIMIT = 21;

    public static function boot(): void {
        if (is_admin()) add_filter('pcoe_manager_messages_view', [self::class, 'messages']);
    }

    public static function messages(bool $handled): bool {
        if ($handled || !is_admin() || !current_user_can('manage_woocommerce')) return $handled;
        if (($_GET['maker_report'] ?? '') !== '1') {
            echo '<p><a class="button" href="' . esc_url(self::url()) . '">' . esc_html__('Maker requests', 'pc-order-import-export') . '</a></p>';
            return false;
        }
        echo '<p><a class="button" href="' . esc_url(Conversations::url([], true)) . '">' . esc_html__('All conversations', 'pc-order-import-export') . '</a></p>';
        try {
            self::render();
        } catch (\Throwable $e) {
            echo '<p role="alert">' . esc_html__('Could not load maker requests. Try again.', 'pc-order-import-export') . '</p>';
        }
        return true;
    }

    private static function url(int $page = 1, bool $waiting = false): string {
        $args = ['maker_report'=>1, 'maker_page'=>$page];
        if ($waiting) $args['maker_waiting'] = 1;
        return Conversations::url($args, true);
    }

    /** Count private threads, never messages or repeated copies of the marker. Only one page enters Woo. */
    private static function leads(bool $waiting): array {
        global $wpdb;
        $threads = "FROM {$wpdb->posts} t WHERE t.post_type=%s AND t.post_status='private'
            AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} tag WHERE tag.post_id=t.ID
                AND tag.meta_key='_pcoe_maker_lead' AND tag.meta_value='1')";
        $reply = "(SELECT MIN(m.post_date_gmt) FROM {$wpdb->posts} m
            INNER JOIN {$wpdb->postmeta} a ON a.post_id=m.ID AND a.meta_key='_chat_actor' AND a.meta_value='manager'
            INNER JOIN {$wpdb->postmeta} v ON v.post_id=m.ID AND v.meta_key='_chat_visibility' AND v.meta_value='public'
            WHERE m.post_parent=t.ID AND m.post_type=%s AND m.post_status='private'
                AND m.post_author<>t.post_author AND m.post_date_gmt>=t.post_date_gmt)";
        $totals = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS requests, COUNT(DISTINCT NULLIF(t.post_author,0)) AS accounts, COUNT($reply) AS answered $threads",
            ConversationStore::MESSAGE, ConversationStore::THREAD
        ), ARRAY_A);
        if (!$totals || $wpdb->last_error) throw new \RuntimeException();
        $count = (int)$totals['requests'] - ($waiting ? (int)$totals['answered'] : 0);
        $pages = max(1, (int)ceil($count / self::PAGE_SIZE));
        $requested = $_GET['maker_page'] ?? 1;
        $page = is_scalar($requested) ? max(1, min($pages, (int)$requested)) : 1;
        if (!$count) return [$totals, [], $page, $pages];

        // Find the next request across all pages. When two start in the same second the higher ID wins.
        $next = "(SELECT MIN(n.post_date_gmt) FROM {$wpdb->posts} n WHERE n.post_author=t.post_author
            AND n.post_type=t.post_type AND n.post_status='private'
            AND (n.post_date_gmt>t.post_date_gmt OR (n.post_date_gmt=t.post_date_gmt AND n.ID>t.ID))
            AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} tag WHERE tag.post_id=n.ID
                AND tag.meta_key='_pcoe_maker_lead' AND tag.meta_value='1'))";
        // Filter before paging. The queue is oldest first, but the order cut-off includes answered requests too.
        $direction = $waiting ? 'ASC' : 'DESC';
        $fields = $waiting ? 'NULL' : $reply;
        $where = $waiting ? "$threads AND $reply IS NULL" : $threads;
        $types = $waiting ? [ConversationStore::THREAD, ConversationStore::MESSAGE] : [ConversationStore::MESSAGE, ConversationStore::THREAD];
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.ID, t.post_author, t.post_date_gmt, $fields AS replied, $next AS next_lead $where
             ORDER BY t.post_date_gmt $direction, t.ID $direction LIMIT %d OFFSET %d",
            $types[0], $types[1], self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) throw new \RuntimeException();
        return [$totals, $rows, $page, $pages];
    }

    /** One original checkout in [request, next request). Null means unknown, false means none. */
    private static function firstOrder(int $customer, int $start, int $end) {
        if ($customer < 1 || $start < 1) return null;
        if ($start >= $end) return false;
        try {
            $statuses = ['pending','on-hold','processing','completed','cancelled','refunded','failed','pc-draft'];
            $orders = wc_get_orders([
                'type'=>'shop_order', 'customer_id'=>$customer, 'parent'=>0,
                'status'=>array_map(static fn($s) => 'wc-' . $s, $statuses),
                'date_created'=>$start . '...' . ($end - 1), 'orderby'=>'date', 'order'=>'ASC', 'limit'=>self::ORDER_LIMIT,
            ]);
            if (!is_array($orders)) return null;
            $first = false;
            foreach ($orders as $order) {
                if (!$order instanceof \WC_Order || (int)$order->get_customer_id() !== $customer
                    || !in_array($order->get_created_via(), ['checkout','store-api'], true) || $order->get_parent_id()
                    || $order->get_meta('_folio_parent_order_id') || $order->get_meta('_folio_split_from_order_id')
                    || $order->get_meta('_pcoe_execution_source_id') || !in_array($order->get_status(), $statuses, true)) continue;
                // Folio can move an actual submitted parent into pc-draft after splitting by warehouse.
                if ($order->get_status() === 'pc-draft') {
                    $children = $order->get_meta('_folio_child_order_ids');
                    if (!is_array($children) || !array_filter(array_map('absint', $children))) continue;
                }
                $date = $order->get_date_created();
                if (!$date || $date->getTimestamp() < $start || $date->getTimestamp() >= $end) continue;
                if (!$first || [$date->getTimestamp(), $order->get_id()] < [$first->get_date_created()->getTimestamp(), $first->get_id()]) {
                    $first = $order;
                }
            }
            // Do not assume a missing order or resolve an ambiguous timestamp at the scan boundary.
            if (count($orders) >= self::ORDER_LIMIT) {
                $last = end($orders);
                if (!$first || !$last->get_date_created()
                    || $last->get_date_created()->getTimestamp() <= $first->get_date_created()->getTimestamp()) return null;
            }
            return $first;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function orderCell($order): string {
        if ($order === null) return esc_html__('Order lookup incomplete', 'pc-order-import-export');
        if (!$order) return esc_html__('No order found', 'pc-order-import-export');
        if (!current_user_can('edit_shop_order', $order->get_id())) return esc_html__('Order placed', 'pc-order-import-export');
        $status = wc_get_order_status_name($order->get_status());
        if ($order->get_status() === 'pc-draft') $status .= ' · ' . __('Split by warehouse', 'pc-order-import-export');
        return '<a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($order->get_order_number()) . '</a> · '
            . esc_html($status) . '<br>' . esc_html(wp_date('d.m.Y H:i:s', $order->get_date_created()->getTimestamp()));
    }

    private static function duration(int $seconds): string {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }

    private static function render(): void {
        $waiting = ($_GET['maker_waiting'] ?? '') === '1';
        [$totals, $rows, $page, $pages] = self::leads($waiting);
        $matched = $unknown = 0;
        $delays = $waits = [];
        $now = time();
        $end = $now + 1;
        $body = '';
        foreach ($rows as $row) {
            $id = (int)$row['ID'];
            $customer = (int)$row['post_author'];
            $opened = strtotime($row['post_date_gmt'] . ' UTC');
            $until = $row['next_lead'] ? strtotime($row['next_lead'] . ' UTC') : $end;
            $order = self::firstOrder($customer, $opened, min($end, $until));
            if ($order === null) ++$unknown;
            elseif ($order) ++$matched;
            $response = '<strong>' . esc_html__('No reply yet', 'pc-order-import-export') . '</strong>';
            $elapsed = $pending = '—';
            if ($row['replied']) {
                $at = strtotime($row['replied'] . ' UTC');
                $delays[] = $at - $opened;
                $response = esc_html(wp_date('d.m.Y H:i:s', $at));
                $elapsed = self::duration($at - $opened);
            } else {
                $age = max(0, $now - $opened);
                $waits[] = $age;
                $pending = self::duration($age);
            }
            $body .= '<tr><td><a href="' . esc_url(Conversations::url(['chat_id'=>$id], true)) . '">'
                . esc_html__('Open conversation', 'pc-order-import-export') . ' #' . $id . '</a></td><td>'
                . esc_html(wp_date('d.m.Y H:i:s', $opened)) . '</td><td>' . ($customer ? '#' . $customer : '—')
                . '</td><td>' . $response . '</td><td>' . $elapsed . '</td><td>' . $pending . '</td><td>' . self::orderCell($order) . '</td></tr>';
        }
        sort($delays, SORT_NUMERIC);
        $n = count($delays);
        $median = $n ? self::duration((int)round(($delays[intdiv($n - 1, 2)] + $delays[intdiv($n, 2)]) / 2)) : '—';
        $known = count($rows) - $unknown;
        ?>
        <section class="pcoe-card" id="pcoe-maker-report">
            <h2><?php esc_html_e('Maker requests', 'pc-order-import-export'); ?></h2>
            <p><?php esc_html_e('Each conversation started through the maker form counts once. Only a public reply from staff counts as a response.', 'pc-order-import-export'); ?></p>
            <div class="pcoe-actions">
                <span><?php esc_html_e('All maker requests', 'pc-order-import-export'); ?> <strong><?php echo (int)$totals['requests']; ?></strong></span>
                <span><?php esc_html_e('Customer accounts', 'pc-order-import-export'); ?> <strong><?php echo (int)$totals['accounts']; ?></strong></span>
                <span><?php esc_html_e('Without a first reply', 'pc-order-import-export'); ?> <strong><?php echo (int)$totals['requests'] - (int)$totals['answered']; ?></strong></span>
            </div>
            <nav class="pcoe-actions">
                <a class="button<?php if (!$waiting) echo ' button-primary'; ?>" <?php if (!$waiting) echo 'aria-current="page"'; ?> href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('All maker requests', 'pc-order-import-export'); ?></a>
                <a class="button<?php if ($waiting) echo ' button-primary'; ?>" <?php if ($waiting) echo 'aria-current="page"'; ?> href="<?php echo esc_url(self::url(1, true)); ?>"><?php esc_html_e('Waiting for first reply', 'pc-order-import-export'); ?></a>
            </nav>
            <?php if (!$rows): ?>
                <p><?php echo $waiting && $totals['requests'] ? esc_html__('All requests have received a reply.', 'pc-order-import-export') : esc_html__('No maker requests yet.', 'pc-order-import-export'); ?></p>
            <?php else: ?>
                <h3><?php esc_html_e('This page', 'pc-order-import-export'); ?> <?php echo $page . ' / ' . $pages; ?></h3>
                <div class="pcoe-actions">
                    <span><?php esc_html_e('Requests followed by an order', 'pc-order-import-export'); ?> <strong><?php echo $known ? $matched . ' / ' . $known : '—'; ?></strong></span>
                    <?php if (!$waiting): ?><span><?php esc_html_e('Median time to first reply (answered requests)', 'pc-order-import-export'); ?> <strong><?php echo $median; ?></strong></span><?php endif; ?>
                    <span><?php esc_html_e('Longest current wait for a first reply', 'pc-order-import-export'); ?> <strong><?php echo $waits ? self::duration(max($waits)) : '—'; ?></strong></span>
                </div>
                <p><?php esc_html_e('The first order placed on the site after a request belongs to the most recent request from that account. It may be unpaid or cancelled.', 'pc-order-import-export'); ?></p>
                <?php if ($unknown): ?><p class="pcoe-warning"><?php esc_html_e('Requests with incomplete order lookup are excluded from the order ratio.', 'pc-order-import-export'); ?></p><?php endif; ?>
                <div class="pcoe-scroll"><table class="widefat striped">
                    <thead><tr>
                        <th scope="col"><?php esc_html_e('Open conversation', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('Date', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('Customer', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('First public reply', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('Time to reply (hh:mm:ss)', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('Waiting time (hh:mm:ss)', 'pc-order-import-export'); ?></th>
                        <th scope="col"><?php esc_html_e('First order after request', 'pc-order-import-export'); ?></th>
                    </tr></thead>
                    <tbody><?php echo $body; ?></tbody>
                </table></div>
                <nav class="pcoe-actions">
                    <?php if ($page > 1): ?><a class="button" href="<?php echo esc_url(self::url($page - 1, $waiting)); ?>"><?php esc_html_e('Previous page', 'pc-order-import-export'); ?></a><?php endif; ?>
                    <?php if ($page < $pages): ?><a class="button" href="<?php echo esc_url(self::url($page + 1, $waiting)); ?>"><?php esc_html_e('Next page', 'pc-order-import-export'); ?></a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
        <?php
    }
}
