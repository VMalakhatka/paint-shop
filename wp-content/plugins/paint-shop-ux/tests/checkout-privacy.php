<?php
/** Offline check for the English option Woo stores on some installations. */
define('ABSPATH', __DIR__);
function add_action(...$ignored) {}
function add_filter($name, $handler, $priority = 10, $args = 1) {
    if ($name === 'woocommerce_get_privacy_policy_text' && $args === 2) $GLOBALS['privacy'] = $handler;
}
function __($message, $domain) {
    if ($domain !== 'paint-shop-ux') throw new RuntimeException('Unexpected domain');
    return 'Translated: ' . $message;
}
require dirname(__DIR__) . '/inc/checkout-comfort.php';
$original = 'Your personal data will be used to process your order, support your experience throughout this website, and for other purposes described in our [privacy_policy].';
if ($privacy($original, 'checkout') !== 'Translated: ' . $original) throw new RuntimeException('Missing translation or privacy link');
foreach ([[$original, 'registration'], ['', 'checkout'], ['Custom [privacy_policy].', 'checkout'], [$original . ' Extra.', 'checkout']] as [$text, $type]) {
    if ($privacy($text, $type) !== $text) throw new RuntimeException('Overrode custom text');
}
echo "Checkout privacy checks passed\n";
