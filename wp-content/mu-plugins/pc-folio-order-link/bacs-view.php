<?php
/** Customer guidance only. The only possible payment CTA opens verified instructions. */
defined('ABSPATH') || exit;

use PaintCore\PCOE\CustomerApproval;
use PaintCore\PCOE\Conversations;

function pc_folio_bacs_check_message(): string {
    return __('Please check the payment with your manager before transferring funds. If you have already paid, do not pay again.', 'pc-folio-order-link');
}

function pc_folio_bacs_owner(WC_Order $order): bool {
    return get_current_user_id() > 0 && (int) $order->get_customer_id() === get_current_user_id();
}

function pc_folio_bacs_approval(WC_Order $order): string {
    if (!pc_folio_bacs_owner($order) || !is_callable([CustomerApproval::class, 'pending_order_url'])) return '';
    $url = CustomerApproval::pending_order_url($order);
    if ($url || !pc_folio_bacs_managed($order) || !$order->has_status(['on-hold', 'processing'])
        || !function_exists('pc_wholesale_customer_can_access') || !pc_wholesale_customer_can_access()) return $url;
    // A manager can request a review of one reserved part. The actual request page
    // remains responsible for authorization and revalidating its live revision.
    foreach ((array) $order->get_meta('_folio_child_order_ids') as $id) {
        if (!is_numeric($id) || (int) $id < 1) continue;
        $part = wc_get_order((int) $id);
        if (!$part instanceof WC_Order || !pc_folio_bacs_managed($part) || !pc_folio_bacs_owner($part)
            || (int) $part->get_parent_id() !== (int) $order->get_id()
            || (int) $part->get_meta('_folio_split_from_order_id') !== (int) $order->get_id()) continue;
        $url = CustomerApproval::pending_order_url($part);
        if ($url) return $url;
    }
    return '';
}

function pc_folio_bacs_parent(WC_Order $part): ?WC_Order {
    $id = (int) $part->get_parent_id();
    if (!$id || $id !== (int) $part->get_meta('_folio_split_from_order_id') || !pc_folio_bacs_owner($part)) return null;
    $order = wc_get_order($id);
    if (!$order instanceof WC_Order || !pc_folio_bacs_owner($order) || $order->get_parent_id()
        || !pc_folio_bacs_managed($order)
        || !in_array((int) $part->get_id(), array_map('intval', (array) $order->get_meta('_folio_child_order_ids')), true)) return null;
    return $order;
}

function pc_folio_bacs_action(WC_Order $order, string $stage, string $approval): array {
    if ($approval) return ['url' => $approval, 'name' => __('Review and confirm', 'pc-folio-order-link')];
    if ($stage === 'pay' && pc_folio_bacs_owner($order)) {
        return ['url' => $order->get_view_order_url() . '#pc-bank-transfer', 'name' => __('Continue payment', 'pc-folio-order-link')];
    }
    if ($stage === 'part' && ($parent = pc_folio_bacs_parent($order))) {
        return ['url' => $parent->get_view_order_url(), 'name' => sprintf(__('Main order #%s', 'pc-folio-order-link'), $parent->get_order_number())];
    }
    return [];
}

function pc_folio_bacs_actions(array $actions, $order): array {
    if (!$order instanceof WC_Order || !pc_folio_bacs_owner($order)) return $actions;
    $managed = pc_folio_bacs_managed($order);
    // Woo also uses this filter in the details table. Do not send the customer to order-pay.
    if ($managed) {
        unset($actions['pay']);
        if ($order->get_meta('_folio_child_order_ids')) unset($actions['pcoe-draft-to-cart']);
    }
    if (!is_wc_endpoint_url('orders')) return $actions;
    $approval = pc_folio_bacs_approval($order);
    if (!$managed && !$approval) return $actions;
    $action = pc_folio_bacs_action($order, $managed ? pc_folio_bacs_stage($order) : '', $approval);
    if (!$action) return $actions;
    $key = $order->get_parent_id() && !$approval ? 'pc-main-order' : 'pc-order-next';
    return [$key => $action] + $actions;
}
add_filter('woocommerce_my_account_my_orders_actions', 'pc_folio_bacs_actions', 50, 2);

function pc_folio_bacs_progress(WC_Order $order): void {
    if ($order->get_customer_id() && !pc_folio_bacs_owner($order)) return;
    $stage = pc_folio_bacs_stage($order);
    $approval = pc_folio_bacs_approval($order);
    $action = pc_folio_bacs_action($order, $stage, $approval);
    $list = is_wc_endpoint_url('orders');
    // On the detail page the transfer panel follows immediately.
    if ($stage === 'pay' && !$list && !$approval) $action = [];
    if ($approval) $stage = 'approval';
    $steps = [
        __('Order received', 'pc-folio-order-link'),
        __('Bank transfer', 'pc-folio-order-link'),
        __('Fulfilment', 'pc-folio-order-link'),
    ];
    $current = 1;
    switch ($stage) {
        case 'approval':
            $title = __('Your confirmation is needed', 'pc-folio-order-link');
            $message = __('Check the items and delivery details requested by your manager. Confirming does not transfer money.', 'pc-folio-order-link');
            array_splice($steps, 1, 0, [__('Confirmation', 'pc-folio-order-link')]);
            break;
        case 'pay':
            $title = sprintf(__('Bank transfer for order #%s', 'pc-folio-order-link'), $order->get_order_number());
            $message = __('If you have already transferred the money, do not pay again. The manager checks incoming transfers.', 'pc-folio-order-link');
            break;
        case 'part':
            $title = __('Warehouse part of an order', 'pc-folio-order-link');
            $message = __('Do not pay for this part separately. Its warehouse status does not confirm payment. Check the main order.', 'pc-folio-order-link');
            $steps = [];
            break;
        case 'complete':
        case 'processing':
            $title = $stage === 'complete' ? __('Order completed', 'pc-folio-order-link') : __('Order in progress', 'pc-folio-order-link');
            $message = __('This is the fulfilment status. Ask your manager to verify the transfer. Do not pay again.', 'pc-folio-order-link');
            $current = 2;
            break;
        case 'closed':
            $title = __('Payment unavailable', 'pc-folio-order-link');
            $message = __('Do not transfer funds for this order. Contact your manager if money was debited.', 'pc-folio-order-link');
            $steps = [];
            break;
        default:
            $title = __('Payment needs checking', 'pc-folio-order-link');
            $message = pc_folio_bacs_check_message();
            $steps[1] = __('Payment check', 'pc-folio-order-link');
    }
    echo '<section id="pc-bank-transfer" class="pc-bank-step" aria-labelledby="pc-bank-title">';
    if ($steps) {
        echo '<ol>';
        foreach ($steps as $i => $label) {
            echo '<li' . ($current === $i ? ' aria-current="step"' : '') . '>' . esc_html($label) . '</li>';
        }
        echo '</ol>';
    }
    echo '<h2 id="pc-bank-title">' . esc_html($title) . '</h2>';
    if ($stage === 'pay') {
        echo '<p class="pc-bank-amount">' . wp_kses_post($order->get_formatted_order_total()) . '</p>';
        if ($order->get_meta('_folio_child_order_ids')) {
            echo '<p><strong>' . esc_html__('One transfer covers all warehouses. Do not pay for each part separately.', 'pc-folio-order-link') . '</strong></p>';
        }
    }
    echo '<p>' . esc_html($message) . '</p>';
    if ($action) echo '<a class="button pc-order-next" href="' . esc_url($action['url']) . '">' . esc_html($action['name']) . '</a>';
    if ($stage === 'review' && pc_folio_bacs_owner($order) && is_callable([Conversations::class, 'order_link'])) {
        Conversations::order_link($order);
    }
    echo '</section>';
}

function pc_folio_bacs_transfer_panel(WC_Order $order): void {
    if ($order->get_customer_id() && !pc_folio_bacs_owner($order)) return;
    pc_folio_render_progress($order);
    if (pc_folio_bacs_stage($order) !== 'pay' || pc_folio_bacs_approval($order)) return;
    echo '<div class="pc-bank-details">';
    pc_folio_bacs_render_details();
    pc_folio_bacs_render_qr($order);
    echo '</div>';
}

add_action('wp_head', static function () {
    if (!function_exists('is_account_page') || (!is_account_page() && !is_order_received_page())) return;
    ?>
    <style>
    .pc-bank-step{scroll-margin-top:6rem;margin:0 0 1.25rem;padding:clamp(14px,3vw,24px);background:#faf6ef;border:1px solid #e6d8c6;border-radius:12px;color:#332920;overflow-wrap:anywhere}
    .pc-bank-step ol{display:flex;gap:.45rem;list-style:none;padding:0;margin:0 0 1.2rem}
    .pc-bank-step li{flex:1;min-width:0;border-top:4px solid #d5c9b9;padding-top:.45rem;font-size:.875rem;line-height:1.35;color:#63564b}
    .pc-bank-step li[aria-current]{color:#763625;border-color:currentColor;font-weight:700}
    .pc-bank-step h2{margin:0 0 .45rem;font-size:1.3rem;line-height:1.3;color:inherit}
    .pc-bank-step p{margin:0 0 .55rem;line-height:1.5}
    .pc-bank-step p:last-child{margin-bottom:0}
    .pc-bank-amount{font-size:1.65rem;font-weight:700}
    .woocommerce a.button.pc-order-next,.pc-bank-step a.button.pc-order-next{display:inline-block;background:#793e2e;color:white;border:1px solid #793e2e;border-radius:7px;line-height:1.35;font-weight:600;text-align:center;padding:.74rem 1rem;margin:.25rem 0;white-space:normal;overflow-wrap:anywhere;box-sizing:border-box;max-width:100%}
    .woocommerce a.button.pc-order-next:hover,.pc-bank-step a.button.pc-order-next:hover{background:#562619;color:white}
    .woocommerce a.button.pc-main-order{white-space:normal;overflow-wrap:anywhere}
    .pc-bank-details .woocommerce-bacs-bank-details,.pc-bank-details .bacs_details strong{overflow-wrap:anywhere}
    .woocommerce .pc-bank-details ul.bacs_details{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:.8rem;margin:0 0 1rem;padding:0}
    .woocommerce .pc-bank-details ul.bacs_details li{float:none;border:0;text-transform:none;font-size:.91rem;line-height:1.4;padding:0;margin:0;white-space:normal}
    @media(max-width:600px){
        .pc-bank-step ol{flex-direction:column;gap:.4rem}
        .pc-bank-step li{border-top:0;border-left:4px solid #d5c9b9;padding:0 0 0 .6rem}
        .pc-bank-step .button.pc-order-next{width:100%}
    }
    </style>
    <?php
});
