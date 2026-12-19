<?php
/** Standalone, no WordPress or database. Run php tests/home-seo.php. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
const UK_TITLE = 'Лавка Художника — художні матеріали та товари для творчості в Україні';
const UK_DESCRIPTION = 'Художні фарби, матеріали для творчості та декору від Pébéo, KREUL, Cernit. Для художників, майстрів, студій та магазинів. Гурт і роздріб. Доставка Україною.';

function add_filter($name, $fn, $priority = 10) { $GLOBALS['hooks'][$name][$priority][] = $fn; }
function add_action($name, $fn, $priority = 10) { add_filter($name, $fn, $priority); }
function did_action($name) { return $GLOBALS['fired'][$name] ?? 0; }
function is_admin() { return !empty($GLOBALS['flags']['admin']); }
function wp_doing_ajax() { return !empty($GLOBALS['flags']['ajax']); }
function is_preview() { return !empty($GLOBALS['flags']['preview']); }
function is_404() { return !empty($GLOBALS['flags']['404']); }
function is_feed() { return !empty($GLOBALS['flags']['feed']); }
function is_search() { return !empty($GLOBALS['flags']['search']); }
function is_tax() { return !empty($GLOBALS['flags']['tax']); }
function is_paged() { return !empty($GLOBALS['flags']['is_paged']); }
function is_front_page() { return !empty($GLOBALS['flags']['front']); }
function is_shop() { return !empty($GLOBALS['flags']['shop']); }
function get_query_var($name) { return $GLOBALS['flags'][$name] ?? ''; }
function home_url($path) { return 'https://store.test' . $path; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return esc_html($text); }
function __($msgid, $domain) {
    if ($domain !== 'paint-shop-ux') throw new RuntimeException('Unexpected domain');
    return match ($msgid) {
        'Lavka Khudozhnyka — art supplies and craft materials in Ukraine' => UK_TITLE,
        'Artist paints, craft supplies and decorative materials from Pébéo, KREUL and Cernit. For artists, makers, studios and shops. Wholesale and retail. Delivery across Ukraine.' => UK_DESCRIPTION,
    };
}
function run_hook($name, $value = '') {
    $hooks = $GLOBALS['hooks'][$name] ?? [];
    ksort($hooks);
    foreach ($hooks as $callbacks) foreach ($callbacks as $callback) $value = $callback($value);
    return $value;
}
function verify($ok, $which) { if (!$ok) throw new RuntimeException($which); }

require __DIR__ . '/../inc/home-seo.php';
$initial = $hooks;
function open_page($url, $context) {
    $GLOBALS['hooks'] = $GLOBALS['initial'];
    $GLOBALS['fired'] = [];
    $GLOBALS['flags'] = $context;
    $_SERVER['REQUEST_URI'] = $url;
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $_GET);
    run_hook('wp');
}

foreach ([['/', ['front'=>true]], ['/', ['shop'=>true]], ['/?utm_source=ref&gclid=123', ['front'=>true,'shop'=>true]]] as [$url,$context]) {
    foreach ([true, false] as $rank_math) {
        open_page($url, $context);
        if ($rank_math) {
            add_filter('pre_get_document_title', static fn() => 'Rank Math formatted title', 15);
            add_filter('rank_math/frontend/description', static fn() => 'Woo shop excerpt', 10);
            add_action('wp_head', static function () {
                $GLOBALS['fired']['rank_math/head'] = 1;
                echo '<meta name="description" content="' . esc_attr(run_hook('rank_math/frontend/description')) . '"/>';
            }, 1);
            verify(run_hook('rank_math/frontend/title', 'Old') === UK_TITLE, 'Rank Math title');
        }
        ob_start();
        echo '<title>' . run_hook('pre_get_document_title', 'Old') . '</title>';
        run_hook('wp_head');
        $html = ob_get_clean();
        verify(substr_count($html, '<title>') === 1 && str_contains($html, '<title>' . UK_TITLE . '</title>'), 'Document title');
        verify(substr_count($html, 'name="description"') === 1 && str_contains($html, 'content="' . UK_DESCRIPTION . '"'), 'One description');
    }
}
foreach (['admin','ajax','preview','404','feed','search','tax','is_paged','page','paged'] as $flag) {
    open_page('/', ['front'=>true, $flag=>2]);
    verify($hooks === $initial, 'Unexpected metadata for ' . $flag);
}
foreach (['/shop/', '/page/2/', '/category/paints/', '/p/example/', '/dlia-maistriv/', '/?s=paint', '/?catalog_search=brush',
          '/?pp=48', '/?per_page=20', '/?paged=3', '/?product-page=2', '/?utm_medium=email&in_stock=1', '/?orderby=price',
          '/?psu_filters=1', '/?product_cat=clay', '/?location%5B%5D=one', '/?add-to-cart=123'] as $url) {
    open_page($url, ['shop'=>true]);
    verify($hooks === $initial, 'Unexpected metadata for ' . $url);
}
open_page('/', []);
verify($hooks === $initial, 'Unknown route');
define('REST_REQUEST', true);
open_page('/', ['front'=>true]);
verify($hooks === $initial, 'REST');
echo "Home SEO tests passed\n";
