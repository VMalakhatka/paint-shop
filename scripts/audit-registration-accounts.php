<?php
/** WP-CLI eval-file only. Count review signals without exporting identities or writing to WordPress. */
if (!defined('WP_CLI') || !WP_CLI || PHP_SAPI !== 'cli') exit(1);

final class Lavka_Registration_Audit {
    private static function read(string $sql, int $max): array {
        global $wpdb;
        $rows = $wpdb->get_results($sql . ' LIMIT ' . ($max + 1), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error || count($rows) > $max) {
            throw new RuntimeException('Read failed or safety limit exceeded');
        }
        return $rows;
    }

    /** Only consumer Gmail. Keep plus tags distinct. Never use this for authentication or customer links. */
    private static function mailbox(string $email): string {
        if (!preg_match('/^([a-z0-9.]+)(\+[^@]+)?@gmail\.com$/D', $email, $parts)) return '';
        return str_replace('.', '', $parts[1]) . ($parts[2] ?? '') . '@gmail.com';
    }

    public static function summarize(array $people, array $orders, string $since): array {
        $by_id = $by_email = $by_box = $groups = $protected = [];
        foreach ($orders as $order) {
            if ($order['customer_id']) $by_id[$order['customer_id']] = true;
            $email = strtolower(trim((string)$order['billing_email']));
            if ($email !== '') $by_email[$email] = true;
            $box = self::mailbox($email);
            if ($box !== '') $by_box[$box] = true;
        }

        $empty = ['customers'=>0, 'with_order'=>0, 'no_profile_or_order'=>0,
            'dotted'=>0, 'dotted_with_order'=>0, 'dotted_for_review'=>0, 'shared_for_review'=>0];
        $stats = ['all_roles'=>count($people), 'all_time'=>$empty, 'since_utc'=>$since, 'recent'=>$empty];
        foreach ($people as $p) {
            $email = strtolower(trim($p['user_email']));
            $box = self::mailbox($email);
            if ($box === '') continue;
            $groups[$box] = ($groups[$box] ?? 0) + 1;
            if (!$p['customer_only'] || $p['profile'] || $p['special_mapping'] ||
                isset($by_id[$p['ID']]) || isset($by_box[$box])) {
                $protected[$box] = true;
            }
        }
        $sizes = [];
        foreach (array_diff_key($groups, $protected) as $size) {
            if ($size > 1) $sizes[] = $size;
        }
        rsort($sizes);
        $stats['shared_review_group_sizes'] = $sizes;
        foreach ($people as $p) {
            if (!$p['customer_only']) continue;
            $email = strtolower(trim($p['user_email']));
            $box = self::mailbox($email);
            $order = isset($by_id[$p['ID']]) || isset($by_email[$email]) || isset($by_box[$box]);
            $empty_profile = !$p['profile'] && !$order;
            $dotted = $box !== '' && substr_count(explode('+',explode('@',$email)[0])[0], '.') >= 2;
            $review = $empty_profile && !$p['special_mapping'] && $box !== '' && !isset($protected[$box]);
            foreach (['all_time','recent'] as $period) {
                if ($period === 'recent' && $p['user_registered'] < $since) continue;
                $stats[$period]['customers']++;
                if ($order) $stats[$period]['with_order']++;
                if ($empty_profile) $stats[$period]['no_profile_or_order']++;
                if ($dotted) $stats[$period]['dotted']++;
                if ($dotted && $order) $stats[$period]['dotted_with_order']++;
                if ($review && $dotted) $stats[$period]['dotted_for_review']++;
                if ($review && $groups[$box] > 1) $stats[$period]['shared_for_review']++;
            }
        }
        return $stats;
    }

    public static function run(): array {
        global $wpdb;
        if (!\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
            || !defined('PC_GUEST_CUSTOMER_FOLIO_ID')) throw new RuntimeException('Unsupported shop');
        $roles = $wpdb->prefix.'capabilities';
        $since = (new DateTimeImmutable('yesterday midnight', wp_timezone()))->setTimezone(new DateTimeZone('UTC'));
        $sql = $wpdb->prepare(
            "SELECT u.ID, u.user_email, u.user_registered,
              MAX(CASE WHEN m.meta_key=%s AND m.meta_value=%s THEN 1 ELSE 0 END) AS customer_only,
              MAX(CASE WHEN m.meta_key NOT IN (%s,'_folio_partner_id','_folio_partner_short_name')
                  AND TRIM(m.meta_value)<>'' THEN 1 ELSE 0 END) AS profile,
              MAX(CASE WHEN m.meta_key IN ('_folio_partner_id','_folio_partner_short_name')
                  AND TRIM(m.meta_value) NOT IN ('',%s) THEN 1 ELSE 0 END) AS special_mapping
             FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id=u.ID
              AND m.meta_key IN (%s,'first_name','last_name','billing_phone','billing_first_name','billing_last_name',
                  'shipping_first_name','shipping_last_name','billing_company','_folio_partner_id','_folio_partner_short_name')
             GROUP BY u.ID,u.user_email,u.user_registered",
            $roles, serialize(['customer'=>true]), $roles, PC_GUEST_CUSTOMER_FOLIO_ID, $roles
        );
        if (false === $wpdb->query('START TRANSACTION READ ONLY')) throw new RuntimeException('Read-only transaction required');
        try {
            $people = self::read($sql, 6000);
            $orders = self::read("SELECT DISTINCT customer_id,billing_email FROM {$wpdb->prefix}wc_orders WHERE type='shop_order'", 20000);
            return self::summarize($people, $orders, $since->format('Y-m-d H:i:s'));
        } finally {
            $wpdb->query('ROLLBACK');
        }
    }
}

try {
    WP_CLI::line(wp_json_encode(Lavka_Registration_Audit::run(), JSON_PRETTY_PRINT));
} catch (Throwable $ignored) {
    WP_CLI::error('Registration audit unavailable. Check HPOS, guest mapping, read access and size limits. No partial totals.');
}
