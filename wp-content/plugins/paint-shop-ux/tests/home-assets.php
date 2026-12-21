<?php
/** Offline checks for the real storefront enqueue callbacks and header. No database or HTTP. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
class WP_Widget {}
function check($ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function add_filter(...$unused) {}
function add_shortcode(...$unused) {}
function add_action($name, $handler, ...$unused) {
    if ($name !== 'wp_enqueue_scripts' || !($handler instanceof Closure)) return;
    $owner = basename((new ReflectionFunction($handler))->getFileName());
    if (in_array($owner, ['paint-shop-ux.php','site-header.php','psu-search-filters.php','pc-wholesale-quick-order.php'], true)) {
        $GLOBALS['hooks'][] = $handler;
    }
}
function wp_register_style(...$unused) {}
function wp_register_script(...$unused) {}
function wp_enqueue_style($handle, $src = '', $deps = [], $version = null) {
    $GLOBALS['styles'][$handle][] = [$src, $version];
}
function wp_enqueue_script($handle, ...$args) { $GLOBALS['scripts'][] = $handle; }
function wp_add_inline_style($handle, $css) { $GLOBALS['css'][$handle][] = $css; }
function wp_add_inline_script($handle, $js) { $GLOBALS['js'][$handle][] = $js; }
function wp_create_nonce($key) { return 'sample-nonce'; }
function plugins_url($path, $file) {
    $root = explode('/wp-content/', dirname($file), 2)[1];
    return 'https://store.invalid/wp-content/' . $root . '/' . $path;
}
function is_admin() { return false; }
function is_shop() { return $GLOBALS['route'] === 'shop'; }
function is_product_taxonomy() { return $GLOBALS['route'] === 'category'; }
function is_search() { return $GLOBALS['route'] === 'search'; }
function is_product() { return $GLOBALS['route'] === 'item'; }
function is_woocommerce() { return true; }
function apply_filters($hook, $value) { return $value; }
function is_active_sidebar($name) { return false; }
function do_action(...$unused) {}
function has_filter(...$unused) { return false; }
function remove_filter(...$unused) {}
function wp_nav_menu($args) { return '<ul id="psu-primary-menu"><li><a href="/shop/">Catalogue</a></li></ul>'; }
function home_url($path) { return 'https://store.invalid' . $path; }
function admin_url($path) { return home_url('/wp-admin/' . $path); }
function get_bloginfo($key) { return 'Test & Shop'; }
function esc_html_e($s, $domain) { echo esc_html($s); }
function esc_attr_e($s, $domain) { echo esc_attr($s); }
function esc_html($s) { return htmlspecialchars($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_url($s) { return htmlspecialchars($s); }
function __($s, $domain) { return $s; }

$no_gate = in_array('--no-gate', $argv, true);
if (!$no_gate) {
    function pc_wholesale_customer_can_access() { return $GLOBALS['wholesale']; }
}
$mu = dirname(__DIR__, 3) . '/mu-plugins';
require $mu . '/pc-wholesale-quick-order.php';
require $mu . '/psu-search-filters.php';
require dirname(__DIR__) . '/paint-shop-ux.php';

foreach (['shop', 'category', 'search', 'item', 'quick-order'] as $route) {
    foreach ([false, true] as $wholesale) {
        $styles = $scripts = $css = $js = [];
        foreach ($hooks as $hook) $hook();
        $want = $wholesale || $no_gate;
        $quickCSS = implode('', $css['pc-qo-inline'] ?? []);
        $quickJS = implode('', $js['jquery'] ?? []);
        check(substr_count($quickCSS, '.slu-stock-mini{') === 1, 'Shared stock labels');
        check(substr_count($quickCSS, '.pc-qo-table{') === (int)$want, 'Quick-order CSS scope');
        check(substr_count($quickJS, 'pc_bulk_add_to_cart') === (int)$want, 'Quick-order JS scope');
        check(str_contains($quickJS, 'sample-nonce') === $want, 'Quick-order nonce scope');
        check(in_array('jquery', $scripts, true), 'Header dependency');
        $catalog = in_array($route, ['shop', 'category', 'search'], true);
        foreach ([
            'psu-inline' => 'plugins/paint-shop-ux/assets/storefront-base.css',
            'psu-search-filters-inline' => 'mu-plugins/psu-search-filters.css',
        ] as $handle => $file) {
            $needed = $handle === 'psu-inline' || $catalog;
            check(!isset($css[$handle]), 'No duplicate inline CSS');
            check(count($styles[$handle] ?? []) === (int)$needed, 'Stylesheet once in the right context');
            if (!$needed) continue;
            $actual = dirname(__DIR__, 3) . '/' . $file;
            check(is_readable($actual) && $styles[$handle][0] === [
                home_url('/wp-content/' . $file), (string)filemtime($actual)
            ], 'Public asset URL + version');
        }
    }
}

ob_start();
psu_render_site_header();
psu_render_site_header();
$html = ob_get_clean();
check(substr_count($html, '<header ') === 1 && substr_count($html, '<img ') === 1, 'One header and logo');
check(str_contains($html, 'site-logo.svg?ver=' . filemtime(dirname(__DIR__) . '/assets/site-logo.svg')), 'Versioned logo');
check(!str_contains($html, 'id="svg11"') && str_contains($html, 'alt="Test &amp; Shop"'), 'External logo and escaped name');
check(str_contains($html, 'rel="home"') && str_contains($html, 'psu-primary-menu'), 'Home link and primary menu');
echo in_array('--fixture', $argv, true) ? $html : "Homepage, catalog and quick-order assets passed\n";
