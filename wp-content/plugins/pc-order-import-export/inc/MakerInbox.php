<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** No synthetic customer, chat author or email delivery. A manager replies outside the store. */
final class MakerInbox
{
    private const REPLIED = '_pcoe_guest_replied_gmt';
    private const ACTION = 'pcoe_maker_guest_status';

    public static function boot(): void {
        if (!is_admin()) return;
        add_filter('pcoe_manager_messages_view', [self::class, 'messages'], 8);
        add_action('admin_post_' . self::ACTION, [self::class, 'post']);
    }

    private static function url(array $args = []): string {
        return Conversations::url(['maker_guests'=>1] + $args, true);
    }

    public static function messages(bool $handled): bool {
        if ($handled || !is_admin() || !ConversationStore::manager()) return $handled;
        if (($_GET['maker_guests'] ?? '') !== '1') {
            global $wpdb;
            $waiting = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $wpdb->posts p WHERE p.post_type=%s AND p.post_status='private'
                AND NOT EXISTS (SELECT 1 FROM $wpdb->postmeta m WHERE m.post_id=p.ID AND m.meta_key=%s)",
                MakerGuest::TYPE, self::REPLIED
            ));
            echo '<p><a class="button" href="' . esc_url(self::url()) . '">' .
                esc_html__('Guest requests', 'pc-order-import-export') . ' <strong>(' . esc_html($waiting ?? '—') . ')</strong></a></p>';
            return false;
        }
        echo '<p><a class="button" href="' . esc_url(Conversations::url([], true)) . '">' .
            esc_html__('All conversations', 'pc-order-import-export') . '</a> <a class="button" href="' .
            esc_url(Conversations::url(['maker_report'=>1], true)) . '">' . esc_html__('Maker requests', 'pc-order-import-export') . '</a></p>';
        echo '<h2>' . esc_html__('Guest requests', 'pc-order-import-export') . '</h2>';
        echo '<p>' . esc_html__('Reply by email or phone, then mark the request as answered. Changing the status sends nothing. Requests are deleted after 30 days.', 'pc-order-import-export') . '</p>';
        if (isset($_GET['guest_id'])) self::detail(absint($_GET['guest_id']));
        else self::queue();
        return true;
    }

    private static function queue(): void {
        $waiting = ($_GET['guest_waiting'] ?? '') === '1';
        $page = max(1, min(10000, absint($_GET['guest_page'] ?? 1)));
        $query = new \WP_Query([
            'post_type'=>MakerGuest::TYPE, 'post_status'=>'private', 'paged'=>$page, 'posts_per_page'=>20,
            'orderby'=>['date'=>'DESC', 'ID'=>'DESC'], 'update_post_term_cache'=>false,
            'meta_query'=>$waiting ? [['key'=>self::REPLIED, 'compare'=>'NOT EXISTS']] : [],
        ]);
        ?>
        <p><a href="<?php echo esc_url(self::url(['guest_waiting'=>(int)!$waiting])); ?>">
            <?php echo esc_html($waiting ? __('Show all requests', 'pc-order-import-export') : __('Only awaiting reply', 'pc-order-import-export')); ?>
        </a></p>
        <?php if (!$query->posts): ?>
            <p><?php esc_html_e('No guest requests here.', 'pc-order-import-export'); ?></p>
        <?php else: ?>
            <table class="widefat striped"><thead><tr>
                <th scope="col"><?php esc_html_e('Received', 'pc-order-import-export'); ?></th>
                <th scope="col"><?php esc_html_e('Marked as answered', 'pc-order-import-export'); ?></th>
            </tr></thead><tbody>
            <?php foreach ($query->posts as $row):
                $reply = (int)get_post_meta($row->ID, self::REPLIED, true); ?>
                <tr><td><a href="<?php echo esc_url(self::url(['guest_id'=>$row->ID])); ?>">
                    <?php echo esc_html('#' . $row->ID . ' · ' . get_date_from_gmt($row->post_date_gmt, 'd.m.Y H:i')); ?>
                </a></td><td><?php echo esc_html($reply ? wp_date('d.m.Y H:i', $reply) : __('Manager reply needed', 'pc-order-import-export')); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif;
        foreach ([-1=>__('Previous', 'pc-order-import-export'), 1=>__('Next', 'pc-order-import-export')] as $delta=>$label) {
            $to = $page + $delta;
            if ($to > 0 && $to <= $query->max_num_pages) {
                echo '<a class="button" href="' . esc_url(self::url(['guest_page'=>$to, 'guest_waiting'=>(int)$waiting])) . '">' . esc_html($label) . '</a> ';
            }
        }
    }

    private static function valid(int $id): bool {
        return $id > 0 && get_post_type($id) === MakerGuest::TYPE && get_post_status($id) === 'private'
            && get_post_meta($id, MakerGuest::CONSENT, true) === 'reply_v1';
    }

    private static function detail(int $id): void {
        echo '<p><a href="' . esc_url(self::url()) . '">' . esc_html__('Show all requests', 'pc-order-import-export') . '</a></p>';
        if (!self::valid($id)) {
            echo '<p role="alert">' . esc_html__('Conversation unavailable.', 'pc-order-import-export') . '</p>';
            return;
        }
        $reply = (int)get_post_meta($id, self::REPLIED, true);
        $contact = (string)get_post_meta($id, MakerGuest::CONTACT, true);
        $href = is_email($contact) ? 'mailto:' . str_replace('%40', '@', rawurlencode($contact)) : 'tel:' . $contact;
        ?>
        <div class="card" style="overflow-wrap:anywhere">
            <h3><?php echo esc_html('#' . $id . ' · ' . get_date_from_gmt(get_post_field('post_date_gmt', $id), 'd.m.Y H:i')); ?></h3>
            <p><a href="<?php echo esc_url($href); ?>"><?php echo esc_html($contact); ?></a></p>
            <p style="white-space:pre-wrap"><?php echo esc_html(get_post_meta($id, MakerGuest::MESSAGE, true)); ?></p>
            <?php if ($reply): ?>
                <p role="status"><?php esc_html_e('Marked as answered', 'pc-order-import-export'); ?> · <?php echo esc_html(wp_date('d.m.Y H:i', $reply)); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::ACTION . '_' . $id . '_' . $reply, '_wpnonce', false); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="guest_id" value="<?php echo $id; ?>">
                <button class="button button-primary" name="operation" value="<?php echo $reply ? 'reopen' : 'answered'; ?>">
                    <?php echo esc_html($reply ? __('Reopen request', 'pc-order-import-export') : __('Mark as answered', 'pc-order-import-export')); ?>
                </button>
                <details style="margin-top:1em"><summary><?php esc_html_e('Delete request', 'pc-order-import-export'); ?></summary>
                    <button class="button" name="operation" value="delete"><?php esc_html_e('Permanently delete the message and contact', 'pc-order-import-export'); ?></button>
                </details>
            </form>
        </div>
        <?php
    }

    public static function post(): void {
        $id = absint($_POST['guest_id'] ?? 0);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !ConversationStore::manager() || !self::valid($id)) {
            wp_die(esc_html__('Conversation unavailable.', 'pc-order-import-export'), '', ['response'=>403]);
        }
        $reply = (int)get_post_meta($id, self::REPLIED, true);
        check_admin_referer(self::ACTION . '_' . $id . '_' . $reply);
        $op = $_POST['operation'] ?? '';
        $ok = match (true) {
            $op === 'answered' && !$reply => add_post_meta($id, self::REPLIED, time(), true),
            $op === 'reopen' && $reply > 0 => delete_post_meta($id, self::REPLIED, $reply),
            $op === 'delete' => wp_delete_post($id, true),
            default => false,
        };
        if (!$ok) wp_die(esc_html__('Conversation unavailable.', 'pc-order-import-export'), '', ['response'=>409]);
        wp_safe_redirect(self::url($op === 'delete' ? [] : ['guest_id'=>$id]), 303);
        exit;
    }
}
