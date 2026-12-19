<?php
/** wp eval-file .../tests/makers-local.php on a local site with a published makers page. Read-only. */
use PaintCore\PCOE\Conversations;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['paint.local','localhost','127.0.0.1'], true)) {
    throw new RuntimeException('Local only');
}
$checks = 0;
$check = static function (bool $result, string $test) use (&$checks): void {
    if (!$result) throw new RuntimeException($test);
    ++$checks;
};
$maker_page = get_page_by_path('dlia-maistriv', OBJECT, 'page');
$check($maker_page && psu_makers_landing_url() === get_permalink($maker_page), 'Published page required');
$prior_query = $GLOBALS['wp_query'];
$prior_post = $GLOBALS['post'] ?? null;
$force_on = static fn() => 'yes';
$force_off = static fn() => 'no';
$option = 'pre_option_' . Conversations::OPTION;
try {
    $q = new WP_Query();
    $q->is_page = $q->is_singular = true;
    $q->queried_object = $maker_page;
    $q->queried_object_id = $maker_page->ID;
    $GLOBALS['wp_query'] = $q;
    $GLOBALS['post'] = $maker_page;
    $menu = psu_makers_menu_items('<li><a href="/">Shop</a></li>');
    $check(substr_count($menu, 'dlia-maistriv') === 1 && str_contains($menu, 'aria-current="page"'), 'Active link');
    $check(psu_makers_menu_items($menu) === $menu, 'No duplicate link');
    $check(str_contains(psu_site_header_menu(), 'dlia-maistriv'), 'Menu integration');
    $check(has_filter('the_content','psu_makers_actions') === 8, 'Content hook');
    ob_start();
    psu_makers_banner();
    psu_makers_banner();
    $banner = ob_get_clean();
    $check(substr_count($banner, 'href="' . esc_url(get_permalink($maker_page)) . '"') === 1, 'One banner to the correct page');
    $map = ['https://example.invalid/1500000001.jpg' => 1500000001, 'https://example.invalid/1500000003.jpg' => 0];
    $matched = '<img src="https://example.invalid/1500000001.jpg" class="photo" alt="Sample">';
    $rest = '<img src="https://example.invalid/1500000002.jpg"><img src="https://example.invalid/1500000003.jpg">'
        . '<img src="https://example.invalid/1500000001.jpg" class="wp-image-999"><img src="https://other.invalid/image.jpg">';
    $out = psu_makers_tag_photos($matched . $rest, $map);
    $check(str_contains($out, 'photo wp-image-1500000001 size-full'), 'Matched full size with existing class');
    $check(str_ends_with($out, $rest), 'Foreign, ambiguous and existing IDs unchanged');
    $check(psu_makers_tag_photos($out, $map) === $out, 'Media tags are stable');
    $original = '<div class="lavka-makers" id="makers"><a class="lm-button" href="#lm-contact">Обговорити співпрацю <span>→</span></a>'
        . '<a class="lm-button" href="https://kreul.com.ua/my-account/?pcoe_chat=1">Написати з кабінету <span>→</span></a>'
        . '<p class="lm-account-help">Old instructions</p><a href="#lm-contact">Info</a></div>';
    $new = file_get_contents(dirname(__DIR__,4) . '/content/makers-landing/page.html');
    add_filter($option, $force_on);
    foreach ([$original, $new] as $source) {
        $result = psu_makers_actions($source);
        $check(substr_count($result, 'href="' . esc_url(Conversations::maker_url()) . '"') === 2, 'Both CTA destinations');
        $check(!str_contains($result, 'Old instructions') && str_contains($result, 'href="#lm-contact"'), 'Other anchors preserved');
        $check(psu_makers_actions($result) === $result, 'Idempotent rendering');
    }
    $check(psu_makers_actions('<div>Other content</div>') === '<div>Other content</div>', 'Unrelated content untouched');
    add_filter($option, $force_off, 20);
    $check(substr_count(psu_makers_actions($original), 'href="mailto:shop@paint.dn.ua"') === 2, 'Email fallback');
    $q->is_page = false;
    $check(psu_makers_actions($original) === $original, 'No rewriting on other routes');
} finally {
    remove_filter($option, $force_on);
    remove_filter($option, $force_off, 20);
    $GLOBALS['wp_query'] = $prior_query;
    $GLOBALS['post'] = $prior_post;
}
WP_CLI::success("Passed $checks makers landing checks");
