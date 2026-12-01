<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

final class AssortmentDelivery {
    public const TYPE = 'pcoe-assortment';

    private static function owner_key(int $user): string {
        return hash('sha256', wp_json_encode(AssortmentReport::context($user)));
    }

    /** Keep the ranking, and map to published catalogue IDs without loading every Woo product. */
    private static function products(array $skus): array {
        global $wpdb;
        $result = [];
        foreach (array_chunk($skus, 300) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT l.sku,p.ID FROM {$wpdb->wc_product_meta_lookup} l
                JOIN {$wpdb->posts} p ON p.ID=l.product_id LEFT JOIN {$wpdb->posts} parent ON parent.ID=p.post_parent
                WHERE l.sku IN ($marks) AND p.post_type IN ('product','product_variation') AND p.post_status='publish'
                AND p.post_password='' AND (p.post_type='product' OR (parent.post_status='publish' AND parent.post_password=''))", $chunk));
            if ($wpdb->last_error) throw new \RuntimeException(__('The catalogue could not be read.', 'pc-order-import-export'));
            $found = [];
            foreach ($rows as $row) $found[mb_strtolower($row->sku)] = $row;
            foreach ($chunk as $sku) {
                $row = $found[mb_strtolower($sku)] ?? null;
                if ($row) $result[(int)$row->ID] = $row->sku;
            }
        }
        return $result;
    }

    public static function prepare(int $user, string $scope, int $days): int {
        $owner = self::owner_key($user);
        $data = AssortmentReport::build($user, $scope, $days);
        $data['products'] = self::products($data['skus']);
        $shares = [];
        foreach ($data['products'] as $id=>$sku) $shares[$id] = $data['shares'][mb_strtolower($sku)];
        $data['shares'] = $shares;
        unset($data['skus']);
        $data['owner'] = $owner;
        $slug = hash('sha256', $user.':'.wp_json_encode($data));
        return ManagerWorkspace::lock('assortment:'.$user, static function () use ($user, $slug, $data) {
            $old = get_posts(['post_type'=>self::TYPE,'post_status'=>'private','author'=>$user,'name'=>$slug,'numberposts'=>1,'fields'=>'ids']);
            if ($old && get_post_meta($old[0], '_pcoe_assortment', true) === $data) return (int)$old[0];
            $id = wp_insert_post(['post_type'=>self::TYPE,'post_status'=>'private','post_author'=>$user,'post_name'=>$slug,
                'post_title'=>sprintf('%s – %s', $data['from'], $data['end'])], true);
            if (is_wp_error($id) || !$id) {
                throw new \RuntimeException(__('The report could not be saved.', 'pc-order-import-export'));
            }
            if (!add_post_meta($id, '_pcoe_assortment', wp_slash($data), true)) {
                wp_delete_post($id, true);
                throw new \RuntimeException(__('The report could not be saved.', 'pc-order-import-export'));
            }
            return $id;
        });
    }

    public static function read(int $user, int $id): array {
        $post = get_post($id);
        if (!$post || $post->post_type !== self::TYPE || $post->post_status !== 'private' || (int)$post->post_author !== $user) self::unavailable();
        $data = get_post_meta($id, '_pcoe_assortment', true);
        if (!is_array($data) || !isset($data['owner']) || !is_string($data['owner']) || !hash_equals($data['owner'],self::owner_key($user))) self::unavailable();
        return $data;
    }

    private static function unavailable(): void {
        throw new \RuntimeException(__('This report is unavailable for this account.', 'pc-order-import-export'));
    }

    public static function product(int $id, string $sku) {
        $product = wc_get_product($id);
        return $product && $product->get_sku() === $sku && PriceList::eligible($product) && CatalogDraft::eligible($product) ? $product : null;
    }

    public static function can_draft($product): bool {
        if (!$product || !$product->is_purchasable() || $product->is_type('variable')) return false;
        $price = $product->get_price();
        return is_numeric($price) && is_finite((float)$price) && (float)$price >= 0
            && !($product->is_type('variation') && in_array('', $product->get_attributes(), true));
    }

    public static function can_email(int $user): bool {
        return Broadcasts::allowed($user) && !empty(CustomerSubscriptions::profile($user)['topics']);
    }

    public static function email(int $user, int $report, bool $excel = false): void {
        if (!current_user_can('manage_woocommerce')) self::unavailable();
        self::read($user,$report);
        if (!self::can_email($user)) self::mail_blocked();
        $key = $excel ? '_pcoe_assortment_mail_xlsx' : '_pcoe_assortment_mail';
        if (self::already_sent($report,$key)) return;
        // The recipient may opt out while a long workbook is being prepared.
        $files = $excel ? AssortmentWorkbook::attachment($user,$report) : [];
        try {
            $allowed = CustomerSubscriptions::while_mailing_allowed($user, static function () use ($user,$report,$key,$excel,$files) {
                $account = get_userdata($user);
                if (!self::can_email($user) || !is_email($account->user_email)) self::mail_blocked();
                $data = self::read($user,$report);
                if (self::already_sent($report,$key)) return;
                $switched = switch_to_locale(get_user_locale($user));
                try {
                    $subject = __('Your assortment report', 'pc-order-import-export');
                    $body = sprintf(__('Your assortment report for %1$s – %2$s is ready. Sign in to your account to view the products and choose items for a draft.', 'pc-order-import-export'), $data['from'], $data['end']);
                    if ($excel) $body .= "\n".__('The Excel file with the full report is attached.', 'pc-order-import-export');
                    $body .= "\n\n".AssortmentWorkspace::url($user,false,$report);
                    if (!update_post_meta($report,$key,'sending')) throw new \RuntimeException(__('The report could not be saved.', 'pc-order-import-export'));
                    try { $ok = wp_mail($account->user_email,$subject,$body,[],$files); }
                    catch (\Throwable $e) { throw new \RuntimeException(__('Check the mail journal before repeating this delivery.', 'pc-order-import-export')); }
                    if (!update_post_meta($report,$key,$ok ? 'accepted' : 'failed')) throw new \RuntimeException(__('Check the mail journal before repeating this delivery.', 'pc-order-import-export'));
                    if (!$ok) throw new \RuntimeException(__('The mail service did not accept the report.', 'pc-order-import-export'));
                } finally { if ($switched) restore_previous_locale(); }
            });
            if (!$allowed) self::mail_blocked();
        } finally { foreach ($files as $path) if (is_file($path)) unlink($path); }
    }

    private static function already_sent(int $report, string $key): bool {
        wp_cache_delete($report,'post_meta');
        $state = get_post_meta($report,$key,true);
        if ($state === 'sending') throw new \RuntimeException(__('Check the mail journal before repeating this delivery.', 'pc-order-import-export'));
        return $state === 'accepted';
    }

    private static function mail_blocked(): void {
        throw new \RuntimeException(__('Email is unavailable for this customer. You can save the selection as a draft.', 'pc-order-import-export'));
    }

    public static function draft(int $user, int $report, array $quantities, string $request): int {
        $data = self::read($user,$report);
        if (!wp_is_uuid($request,4)) self::unavailable();
        $items = [];
        foreach ($quantities as $id=>$quantity) {
            if ($quantity === '' || $quantity === '0') continue;
            $qty = CatalogDraft::quantity($quantity);
            if (!isset($data['products'][$id])) self::unavailable();
            $items[(int)$id] = $qty;
        }
        if (!$items || count($items) > AssortmentWorkspace::PAGE_SIZE) throw new \RuntimeException(__('Enter quantities for the products to put in the draft.', 'pc-order-import-export'));
        $receipt = '_pcoe_assortment_draft_'.hash('sha256',get_current_user_id().':'.$request);
        $hash = hash('sha256', wp_json_encode($items));
        return ManagerWorkspace::lock('assortment-draft:'.$report, static function () use ($user,$report,$data,$items,$receipt,$hash) {
            wp_cache_delete($report, 'post_meta');
            $previous = get_post_meta($report, $receipt, true);
            if ($previous) {
                $saved = wc_get_order($previous['id']);
                if ($previous['hash'] !== $hash || !$saved || (int)$saved->get_customer_id() !== $user) self::unavailable();
                return (int)$previous['id'];
            }
            $lines = BroadcastPricing::scope($user, static function () use ($items,$data) {
                $lines = [];
                foreach ($items as $id=>$qty) {
                    $product = self::product($id,$data['products'][$id]);
                    if (!self::can_draft($product)) self::unavailable();
                    $lines[] = [$product, $qty, wc_get_price_excluding_tax($product, ['qty'=>$qty])];
                }
                return $lines;
            });
            global $wpdb;
            if ($wpdb->query('START TRANSACTION') === false) self::unavailable();
            try {
                $order = new \WC_Order();
                $order->set_customer_id($user);
                $order->set_status('pc-draft');
                $order->set_created_via('pcoe-assortment');
                $customer = new \WC_Customer($user);
                $order->set_address($customer->get_billing('edit'), 'billing');
                $order->set_address($customer->get_shipping('edit'), 'shipping');
                $order->update_meta_data('_pc_draft_title', __('Assortment report', 'pc-order-import-export').' '.$data['end']);
                $order->update_meta_data('_pcoe_assortment_report', $report);
                if (current_user_can('manage_woocommerce')) $order->update_meta_data('_pcoe_manager_created_by', get_current_user_id());
                DraftPurpose::store($order, ['draft_purpose'=>'draft']);
                $order->save();
                foreach ($lines as [$product,$qty,$total]) {
                    if (!$order->add_product($product,$qty,['subtotal'=>$total,'total'=>$total])) self::unavailable();
                }
                $order->calculate_totals();
                $order->save();
                if (!add_post_meta($report,$receipt,['id'=>$order->get_id(),'hash'=>$hash],true) || $wpdb->query('COMMIT') === false) self::unavailable();
                return $order->get_id();
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                wp_cache_delete($report,'post_meta');
                throw $e;
            }
        });
    }
}
