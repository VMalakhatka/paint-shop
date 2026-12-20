<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** A guest can submit a private request, never read it or start an account conversation. */
final class MakerGuest
{
    public const TYPE = 'pcoe_maker_guest';
    public const CONTACT = '_pcoe_guest_contact';
    public const MESSAGE = '_pcoe_guest_message';
    public const CONSENT = '_pcoe_guest_consent';

    private const LIMIT = 600;
    private const MARKER = '<div class="lavka-makers" id="makers">';
    private const INSERT = '<div class="lm-brands"';

    public static function boot(): void {
        add_action('init', [self::class, 'register']);
        add_action('template_redirect', [self::class, 'landing'], 5);
        // Keep cleanup active even when the public offer is disabled.
        add_action('wp_scheduled_delete', [self::class, 'expire']);
    }

    public static function register(): void {
        register_post_type(self::TYPE, [
            'public'=>false, 'publicly_queryable'=>false, 'exclude_from_search'=>true,
            'show_ui'=>false, 'show_in_rest'=>false, 'show_in_nav_menus'=>false,
            'can_export'=>false, 'rewrite'=>false, 'query_var'=>false, 'supports'=>false,
            'capabilities'=>array_fill_keys(['edit_post', 'read_post', 'delete_post', 'edit_posts',
                'edit_others_posts', 'publish_posts', 'read_private_posts', 'create_posts'], 'do_not_allow'),
        ]);
    }

    public static function landing(): void {
        if (!is_page('dlia-maistriv') || is_admin() || is_feed() || is_embed() || is_preview()
            || is_user_logged_in() || !apply_filters('pcoe_maker_guest_enabled', false)) return;
        $page = get_queried_object();
        if (!$page || $page->post_status !== 'publish' || $page->post_password !== ''
            || !str_contains($page->post_content, self::MARKER) || !str_contains($page->post_content, self::INSERT)) return;

        $result = [];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['pcoe_guest_submit'])) {
            // Keep even validation failures out of page caches; never put the reply address in a URL.
            if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
            nocache_headers();
            $result = self::receive();
        }
        add_action('wp_enqueue_scripts', static function () {
            wp_enqueue_style('pcoe-maker-guest', PCOE_URL . 'assets/maker-guest.css', [],
                (string)filemtime(PCOE_DIR . '/assets/maker-guest.css'));
        });
        // After the core/html block and shortcode filters. Never render user text in an excerpt or head tag.
        add_filter('the_content', static function (string $html) use ($result): string {
            if (!in_the_loop() || !is_main_query() || get_the_ID() !== get_queried_object_id()
                || !str_contains($html, self::MARKER) || str_contains($html, 'id="pcoe-guest"')) return $html;
            $offset = strpos($html, self::INSERT);
            if ($offset === false) return $html;
            $more = '<a class="pcoe-guest-link" href="#pcoe-maker-guest">'
                . esc_html__('Write without registering', 'pc-order-import-export') . '</a>';
            $html = preg_replace_callback('~<p class="lm-account-help">[^<]*</p>~u',
                static fn($match) => $match[0] . $more, $html, 1) ?? $html;
            return substr_replace($html, self::form($result), $offset, 0);
        }, PHP_INT_MAX - 1);
    }

    /** Guest nonces can be shared by a page cache. Require a same-origin browser POST as well. */
    private static function same_origin(): bool {
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
        if ($site && $site !== 'same-origin') return false;
        $source = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
        if (!$source) return $site === 'same-origin';
        $origin = wp_parse_url($source);
        $home = wp_parse_url(home_url('/'));
        return isset($origin['scheme'], $origin['host']) && $origin['scheme'] === $home['scheme']
            && strtolower($origin['host']) === strtolower($home['host'])
            && ($origin['port'] ?? null) === ($home['port'] ?? null);
    }

    private static function field(string $name): string {
        $value = $_POST['pcoe_guest_' . $name] ?? '';
        return is_string($value) && strlen($value) <= 4096 ? trim(wp_unslash($value)) : '';
    }

    private static function contact(string $raw): string {
        if (strlen($raw) > 254) return '';
        if (is_email($raw)) return $raw;
        $phone = preg_replace('/[ ()\-]/', '', $raw);
        if (preg_match('/^0[1-9][0-9]{8}$/D', $phone)) return '+38' . $phone;
        if (preg_match('/^\+?380[1-9][0-9]{8}$/D', $phone)) return '+' . ltrim($phone, '+');
        if (str_starts_with($phone, '+380')) return '';
        return preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone) ? $phone : '';
    }

    private static function receive(): array {
        if (!self::same_origin() || self::field('submit') !== '1' || ($_POST['pcoe_guest_website'] ?? '') !== '') {
            return ['error'=>__('Please open the maker page and try again.', 'pc-order-import-export')];
        }
        $raw = sanitize_text_field(self::field('contact'));
        $message = sanitize_textarea_field(self::field('message'));
        $consent = self::field('consent') === '1';
        $values = compact('raw', 'message', 'consent');
        $contact = self::contact(self::field('contact'));
        if (!wp_verify_nonce(self::field('nonce'), 'pcoe_guest_submit')) {
            return $values + ['error'=>__('The form has been refreshed. Check your details and send again.', 'pc-order-import-export')];
        }
        if (!$contact) {
            return $values + ['error'=>__('Enter a valid email address or phone number. For numbers outside Ukraine, include + and the country code.', 'pc-order-import-export')];
        }
        if ($message === '' || mb_strlen($message) > self::LIMIT) {
            return $values + ['error'=>__('Enter a message of 1–600 characters.', 'pc-order-import-export')];
        }
        if (!$consent) {
            return $values + ['error'=>__('Please confirm we may contact you about this request.', 'pc-order-import-export')];
        }

        try {
            // Serialize simultaneous tabs, throttle and commit all protected fields together.
            $outcome = ConversationStore::lock('maker-guest', static fn() => self::save($contact, $message));
        } catch (\Throwable $e) {
            return $values + ['error'=>__('We could not confirm receipt. Please try sending the same message again.', 'pc-order-import-export')];
        }
        if ($outcome === 'limited') {
            return $values + ['error'=>__('Too many requests. Please try again in 10 minutes.', 'pc-order-import-export')];
        }
        if ($outcome === 'new') do_action('pcoe_maker_guest_received');
        return ['sent'=>true];
    }

    private static function save(string $contact, string $message): string {
        global $wpdb;
        if (!ConversationStore::storage_ready()) throw new \RuntimeException();
        $salt = wp_salt('nonce');
        $hash = static fn(string $value) => hash_hmac('sha256', $value, $salt);
        // Two dated opaque slugs cover a rolling day including a resubmit after midnight.
        // Never deduplicate on just a shared nonce or the visitor's network.
        $now = time();
        $start = $now - DAY_IN_SECONDS;
        $request = strtolower($contact) . "\n" . $message;
        $slug = $hash(gmdate('Y-m-d', $now) . $request);
        $existing = get_posts([
            'post_type'=>self::TYPE, 'post_status'=>'private', 'fields'=>'ids', 'numberposts'=>1,
            'cache_results'=>false, 'post_name__in'=>[$slug, $hash(gmdate('Y-m-d', $start) . $request)],
            'date_query'=>[['column'=>'post_date_gmt', 'after'=>gmdate('Y-m-d H:i:s', $start), 'inclusive'=>true]],
        ]);
        if ($wpdb->last_error) throw new \RuntimeException();
        if ($existing) return 'duplicate';

        $limits = [
            'pcoe_guest_net_' . $hash($_SERVER['REMOTE_ADDR'] ?? '') => 8,
            'pcoe_guest_to_' . $hash(strtolower($contact)) => 3,
        ];
        $counts = [];
        foreach ($limits as $key => $limit) {
            $count = (int)get_transient($key);
            if ($count >= $limit) return 'limited';
            $counts[$key] = $count + 1;
        }
        $id = wp_insert_post([
            'post_type'=>self::TYPE, 'post_status'=>'private', 'post_author'=>0,
            'post_name'=>$slug, 'post_title'=>self::TYPE, 'post_date_gmt'=>gmdate('Y-m-d H:i:s', $now),
            'ping_status'=>'closed', 'comment_status'=>'closed',
        ], true);
        if (!$id || is_wp_error($id)) throw new \RuntimeException();
        // A plugin that changes our slug would silently defeat replay protection.
        // wpdb normally includes the full INSERT in PHP logs on a database error.
        $previous = $wpdb->suppress_errors();
        try {
            $saved = get_post($id);
            if (!$saved || $saved->post_type !== self::TYPE || $saved->post_status !== 'private'
                || $saved->post_name !== $slug) throw new \RuntimeException();
            foreach ([self::CONTACT=>$contact, self::MESSAGE=>$message, self::CONSENT=>'reply_v1'] as $key => $value) {
                if (!add_post_meta($id, $key, wp_slash($value), true)) throw new \RuntimeException();
            }
        } finally {
            $wpdb->suppress_errors($previous);
            // No uncommitted record in persistent object caches on rollback.
            wp_cache_delete($id, 'posts');
            wp_cache_delete($id, 'post_meta');
        }
        foreach ($counts as $key => $count) {
            if (!set_transient($key, $count, 10 * MINUTE_IN_SECONDS)) throw new \RuntimeException();
        }
        return 'new';
    }

    public static function expire(): void {
        $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        do {
            $ids = get_posts([
                'post_type'=>self::TYPE, 'post_status'=>['private', 'trash'], 'fields'=>'ids',
                'numberposts'=>100, 'orderby'=>'ID', 'order'=>'ASC', 'cache_results'=>false,
                'date_query'=>[['column'=>'post_date_gmt', 'before'=>$cutoff, 'inclusive'=>true]],
            ]);
            foreach ($ids as $id) {
                if (!wp_delete_post($id, true)) return;
            }
        } while (count($ids) === 100);
    }

    private static function form(array $result): string {
        $privacy = get_privacy_policy_url();
        ob_start(); ?>
        <details id="pcoe-guest" class="pcoe-guest"<?php if ($result) echo ' open'; ?>>
            <summary class="pcoe-guest-link"><?php esc_html_e('Write without registering', 'pc-order-import-export'); ?></summary>
            <?php if (!empty($result['sent'])): ?>
                <div id="pcoe-maker-guest" role="status" tabindex="-1">
                    <?php esc_html_e('Thank you! We received your message and will reply by email or phone.', 'pc-order-import-export'); ?>
                </div>
            <?php else: ?>
                <form id="pcoe-maker-guest" method="post" action="<?php echo esc_url(get_permalink(get_queried_object_id()) . '#pcoe-guest'); ?>" tabindex="-1">
                    <?php if (isset($result['error'])): ?>
                        <div role="alert"><?php echo esc_html($result['error']); ?></div>
                    <?php endif; ?>
                    <input type="hidden" name="pcoe_guest_submit" value="1">
                    <?php wp_nonce_field('pcoe_guest_submit', 'pcoe_guest_nonce', false); ?>
                    <input type="text" name="pcoe_guest_website" value="" hidden tabindex="-1" autocomplete="off" aria-hidden="true">
                    <label><?php esc_html_e('Email or phone number', 'pc-order-import-export'); ?>
                        <input type="text" name="pcoe_guest_contact" required maxlength="254" autocapitalize="none" spellcheck="false" value="<?php echo esc_attr($result['raw'] ?? ''); ?>">
                    </label>
                    <label><?php esc_html_e('What do you make and which materials do you need?', 'pc-order-import-export'); ?>
                        <textarea name="pcoe_guest_message" required rows="3" maxlength="<?php echo self::LIMIT; ?>"><?php echo esc_textarea($result['message'] ?? ''); ?></textarea>
                    </label>
                    <label class="pcoe-guest-consent">
                        <input type="checkbox" required name="pcoe_guest_consent" value="1" <?php checked(!empty($result['consent'])); ?>>
                        <span><?php esc_html_e('I agree to the use of my details only to reply to this request.', 'pc-order-import-export'); ?></span>
                    </label>
                    <div class="pcoe-guest-note">
                        <?php esc_html_e('We delete guest requests after 30 days.', 'pc-order-import-export'); ?>
                        <?php if ($privacy): ?><a href="<?php echo esc_url($privacy); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Privacy policy', 'pc-order-import-export'); ?></a><?php endif; ?>
                    </div>
                    <button type="submit"><?php esc_html_e('Send message', 'pc-order-import-export'); ?></button>
                </form>
            <?php endif; ?>
        </details>
        <?php return (string)ob_get_clean();
    }
}
