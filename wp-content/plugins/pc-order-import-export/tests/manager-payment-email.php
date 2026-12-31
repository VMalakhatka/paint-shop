<?php
/** Local WC email rendering only. No orders saved, no mail sent. */
use PaintCore\PCOE\ManagerNotifications;

if (!defined('WP_CLI') || !WP_CLI || wp_parse_url(home_url(), PHP_URL_HOST) !== 'paint.local') {
    throw new RuntimeException('Run on paint.local only');
}
add_filter('pre_wp_mail', static function () { throw new RuntimeException('Unexpected mail'); }, PHP_INT_MAX);
add_filter('pre_http_request', static fn() => new WP_Error('disabled', 'Offline test'), PHP_INT_MAX);
$check = static function ($ok, $what) {
    if (!$ok) throw new RuntimeException($what);
};
$domain = 'pc-order-import-export';
$mailer = WC()->mailer()->get_emails();
$mail = $mailer['WC_Email_New_Order'];
$header = __('Payment for goods', $domain);
$bank = __('For any bank transfer, call VE and confirm receipt of the funds before picking.', $domain);
$call = __('Call the customer before picking. Confirm the items, the amount for the goods and the pickup or delivery location.', $domain);
$card = __('Check WFP in the Folio invoice comment and the payment for this order. If the amount matches, no bank statement is needed.', $domain);
$clarify = __('Clarify how the goods will be paid for before picking. The shipping fee is separate.', $domain);
$zero = __('Check the order total before picking. Do not request payment until verified.', $domain);
$cases = [
    ['wayforpay', ['pnpm_nova_poshta'], 'Card via WayForPay', $card],
    ['wayforpay', ['local_pickup'], 'Card via WayForPay', $card],
    ['bacs', ['local_pickup'], 'Bank transfer to an account', $bank],
    ['bacs', ['pnpm_nova_poshta'], 'Bank transfer to an account', $bank],
    ['bacs', [], 'Bank transfer to an account', $bank],
    ['cod', ['pnpm_nova_poshta'], 'Pay on receipt at Nova Poshta', $call],
    ['cod', ['pnpm_nova_poshta', 'pnpm_nova_poshta'], 'Pay on receipt at Nova Poshta', $call],
    ['cod', ['local_pickup'], 'Pay in store at pickup', $call],
    ['cod', ['pnpm_nova_poshta', 'local_pickup'], 'Pay on receipt', $call],
    ['cod', [], 'Pay on receipt', $call],
    ['other', [], 'Payment method not specified', $clarify],
    ['bacs', ['local_pickup'], 'Bank transfer to an account', $zero],
];
foreach ($cases as [$gateway, $methods, $label, $action]) {
    $order = new WC_Order();
    $order->set_date_created(time());
    $order->set_payment_method($gateway);
    // Generic gateway titles must not override the stored method and shipping lines.
    if ($gateway !== 'other') $order->set_payment_method_title('Generic label');
    $order->set_total($action === $zero ? '0' : '100.00');
    foreach ($methods as $method) {
        $item = new WC_Order_Item_Shipping();
        $item->set_method_id($method);
        $item->set_method_title('Delivery');
        $order->add_item($item);
    }
    $mail->object = $order;
    foreach ([$mail->get_content_html(), $mail->get_content_plain()] as $template) {
        $text = wp_strip_all_tags($template);
        $context = $gateway . '/' . implode(',', $methods);
        $expected = __($label, $domain);
        $check(substr_count($text, $header) === 1 && strpos($text, $header) < strpos($text, $expected), 'Heading before method');
        $check(substr_count($text, $expected) === 1, 'Missing or duplicate method ' . $context);
        $check(strpos($text, $expected) < strpos($text, __('Folio documents', $domain)), 'Must precede documents');
        foreach ([$bank, $call, $card, $clarify, $zero] as $hint) {
            $check(str_contains($text, $hint) === ($hint === $action), 'Wrong action ' . $context);
        }
    }
    foreach (['WC_Email_Customer_Processing_Order', 'WC_Email_Customer_On_Hold_Order'] as $name) {
        $customer = $mailer[$name];
        $customer->object = $order;
        foreach ([$customer->get_content_html(), $customer->get_content_plain()] as $text) {
            $check(!str_contains($text, $action) && !str_contains($text, $header), 'Internal action leaked to buyer');
        }
    }
}
foreach ([[false, $mail], [true, (object) ['id'=>'cancelled_order']], [true, null]] as [$admin, $email]) {
    ob_start();
    ManagerNotifications::payment($order, $admin, false, $email);
    $check(ob_get_clean() === '', 'Unexpected non-manager output');
}
echo 'PASS '.count($cases).' order mail cases, HTML and plain, '.get_locale()."\n";
