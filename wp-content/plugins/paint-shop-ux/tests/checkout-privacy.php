<?php
/** Offline check for the English option Woo stores on some installations. */
define('ABSPATH', __DIR__);
function is_account_page() { return $GLOBALS['account']; }
function add_action($name, $handler) {
    if ($name === 'wp') $GLOBALS['setup'] = $handler;
}
function add_filter($name, $handler, $priority = 10, $args = 1) {
    if ($name === 'woocommerce_get_privacy_policy_text' && $args === 2) $GLOBALS['privacy'] = $handler;
    if ($name === 'gettext_woocommerce' && $args === 2) $GLOBALS['fallback'] = $handler;
}
function __($message, $domain) {
    if ($domain !== 'paint-shop-ux') throw new RuntimeException('Unexpected domain');
    return 'Translated: ' . $message;
}
require dirname(__DIR__) . '/inc/checkout-comfort.php';
$original = 'Your personal data will be used to process your order, support your experience throughout this website, and for other purposes described in our [privacy_policy].';
$signup = 'Your personal data will be used to support your experience throughout this website, to manage access to your account, and for other purposes described in our [privacy_policy].';
foreach (['checkout' => $original, 'registration' => $signup] as $type => $default) {
    if ($privacy($default, $type) !== 'Translated: ' . $default) throw new RuntimeException('Missing translation or privacy link');
    foreach (['', 'Custom [privacy_policy].', $default . ' Extra.', $default === $signup ? $original : $signup] as $text) {
        if ($privacy($text, $type) !== $text) throw new RuntimeException('Overrode custom text');
    }
}
$account = false;
$setup();
if (isset($fallback)) throw new RuntimeException('Unexpected gettext filter outside account');
$account = true;
$setup();
foreach ([
    '%1$sResend%2$s',
    'Your account is using a temporary password. We emailed you a link to change your password.',
    'Please wait a moment before requesting another link to change your password.',
    'Sorry, we were unable to resend the link. Please try again.',
    'We have emailed you a new link to change your password.',
] as $message) {
    if ($fallback($message, $message) !== 'Translated: ' . $message) throw new RuntimeException('Missing fallback for ' . $message);
    if ($fallback('Localized', $message) !== 'Localized') throw new RuntimeException('Replaced Woo language pack');
}
if ($fallback('Other', 'Other') !== 'Other') throw new RuntimeException('Replaced unrelated text');
echo "Checkout privacy and registration translation checks passed\n";
