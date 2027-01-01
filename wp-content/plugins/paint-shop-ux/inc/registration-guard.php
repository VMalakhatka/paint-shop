<?php
/** Protect only the native Woo My Account signup. No login, checkout or customer creation hooks. */
defined('ABSPATH') || exit;

final class PSU_Registration_Guard {
    private const FAST_SECONDS = 4;
    private const BUCKET_SECONDS = 600;
    private const BURST = 4;
    private const RETRY_SECONDS = 900;
    private static ?string $retry_for = null;
    private static ?string $pending = null;

    public static function boot(): void {
        add_action('woocommerce_register_form', [self::class, 'fields']);
        // WC_Form_Handler checks its registration nonce before this filter.
        add_filter('woocommerce_process_registration_errors', [self::class, 'validate'], 99, 4);
        // Specific to the signup handler, including when another plugin disables auto-login.
        add_filter('woocommerce_registration_auth_new_customer', [self::class, 'created'], 1);
        add_action('shutdown', [self::class, 'finish'], 1);
    }

    private static function enabled(): bool {
        return !is_user_logged_in() && apply_filters('psu_registration_guard_enabled', true);
    }

    private static function proof(int $issued, ?string $retry_for): string {
        $scope = $retry_for === null ? 'form' : 'retry|' . $retry_for;
        return wp_hash('psu-register-v1|' . get_current_blog_id() . '|' . $issued . '|' . $scope, 'nonce');
    }

    public static function fields(): void {
        if (!self::enabled()) return;
        $now = time();
        $proof = self::proof($now, self::$retry_for);
        printf('<input type="hidden" name="psu_signup" value="%d.%s">', $now, esc_attr($proof));
        // Omit the decoy on the second pass in case a password manager filled it.
        if (self::$retry_for === null) {
            echo '<span hidden inert aria-hidden="true" style="display:none!important"><input type="text" name="psu_site_link" value="" tabindex="-1" autocomplete="off"></span>';
        }
    }

    /** Fixed time buckets count successes across the shop. No IP, email or session keys. */
    private static function bucket(): string {
        return 'psu_signup_count_' . intdiv(time(), self::BUCKET_SECONDS);
    }

    private static function decision(string $email): string {
        $field = $_POST['psu_signup'] ?? null;
        if (!is_string($field) || !preg_match('/^([0-9]{10})\.([a-f0-9]{32,128})$/D', $field, $parts)) {
            return 'form';
        }
        $issued = (int) $parts[1];
        $age = time() - $issued;
        if ($age < 0 || $age > DAY_IN_SECONDS) return 'form';
        if ($age <= self::RETRY_SECONDS && hash_equals(self::proof($issued, $email), $parts[2])) {
            return 'retry';
        }
        if (!hash_equals(self::proof($issued, null), $parts[2])) return 'form';

        $decoy = $_POST['psu_site_link'] ?? '';
        if (!is_string($decoy) || trim($decoy) !== '') return 'trap';
        if ($age > self::FAST_SECONDS) return 'pass';

        // Autofill alone is normal. Do not normalize plus tags or workspace domains.
        [$local, $domain] = explode('@', $email, 2);
        if ($domain === 'gmail.com' && substr_count(explode('+', $local, 2)[0], '.') >= 2) {
            return 'quick';
        }
        try {
            if ((int) get_transient(self::bucket()) >= self::BURST) return 'burst';
        } catch (Throwable $ignored) {
            // Best-effort background signal only.
        }
        return 'pass';
    }

    public static function validate($errors, $_username, $_password, $raw_email) {
        if (!self::enabled() || $errors->has_errors() || !is_string($raw_email)) return $errors;
        $email = strtolower(sanitize_email($raw_email));
        if (!is_email($email)) return $errors; // Let WooCommerce explain invalid input.
        $result = self::decision($email);
        if ($result === 'pass' || $result === 'retry') {
            self::$pending = $result;
            return $errors;
        }

        // WooCommerce keeps the email in its native template. No account or email on this pass.
        self::$retry_for = $email;
        $errors->add('psu_confirm_signup', __('Please check your email address and press Register once more. You do not need to open your inbox.', 'paint-shop-ux'));
        self::report($result);
        return $errors;
    }

    public static function created($allow_login) {
        if (self::$pending === null) return $allow_login;
        $outcome = self::$pending === 'retry' ? 'recovered' : 'created';
        self::$pending = null;
        try {
            $key = self::bucket();
            $count = (int) get_transient($key);
            if ($count < self::BURST) set_transient($key, $count + 1, self::BUCKET_SECONDS);
        } catch (Throwable $ignored) {
            // Never interrupt the normal redirect after Woo has created a customer.
        }
        self::report($outcome);
        return $allow_login;
    }

    public static function finish(): void {
        if (self::$pending === null) return;
        self::$pending = null;
        self::report('unconfirmed');
    }

    private static function report(string $outcome): void {
        try {
            do_action('psu_registration_outcome', $outcome);
        } catch (Throwable $ignored) {
            // A disabled or unavailable supervisor must not change registration.
        }
    }
}
