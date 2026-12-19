<?php
/** Entry points to the existing editorial page. PCOE owns all messages and customer data. */
defined('ABSPATH') || exit;

use PaintCore\PCOE\Conversations;

function psu_makers_landing_url(): string {
    $page = get_page_by_path('dlia-maistriv', OBJECT, 'page');
    if (!$page || $page->post_status !== 'publish' || $page->post_password !== '') return '';
    return (string) get_permalink($page);
}

/** Keep the saved menu and its role-dependent links intact, including a hand-added makers page. */
function psu_makers_menu_items(string $items): string {
    $url = psu_makers_landing_url();
    if (!$url) return $items;
    $path = untrailingslashit(wp_parse_url($url, PHP_URL_PATH));
    $tags = new WP_HTML_Tag_Processor($items);
    while ($tags->next_tag('a')) {
        $href = $tags->get_attribute('href');
        if (is_string($href) && untrailingslashit((string) wp_parse_url($href, PHP_URL_PATH)) === $path) return $items;
    }
    $current = is_page('dlia-maistriv');
    return $items . '<li class="menu-item psu-makers-link' . ($current ? ' current-menu-item' : '') . '"><a href="'
        . esc_url($url) . '"' . ($current ? ' aria-current="page"' : '') . '>'
        . esc_html__('Cooperation', 'paint-shop-ux') . '</a></li>';
}
add_filter('wp_nav_menu_items', static function ($items, $args) {
    return ($args->menu_id ?? '') === 'psu-primary-menu' ? psu_makers_menu_items($items) : $items;
}, 100, 2);

function psu_makers_banner(): void {
    static $shown = false;
    $url = psu_makers_landing_url();
    if (!$url || $shown) return;
    $shown = true;
    ?>
    <a class="psu-makers-banner" href="<?php echo esc_url($url); ?>">
        <span class="psu-makers-banner__copy">
            <strong><?php esc_html_e('For makers and workshops', 'paint-shop-ux'); ?></strong>
            <span><?php esc_html_e('Do you make pieces to order or in small batches?', 'paint-shop-ux'); ?></span>
        </span>
        <span class="psu-makers-banner__action"><?php esc_html_e('Get an individual discount', 'paint-shop-ux'); ?> <span aria-hidden="true">→</span></span>
    </a>
    <?php
}

add_action('wp', static function (): void {
    if (!psu_is_storefront_home() || !psu_makers_landing_url()) return;
    // The root is a Woo shop archive. Keep the product search and page-size controls together.
    add_action('woocommerce_shop_loop_header', 'psu_makers_banner', 4);
    add_action('wp_enqueue_scripts', static function (): void {
        $file = dirname(__DIR__) . '/assets/makers-banner.css';
        wp_enqueue_style('psu-makers-banner', plugins_url('assets/makers-banner.css',
            dirname(__DIR__) . '/paint-shop-ux.php'), [], (string) filemtime($file));
    }, 120);
});

/** Bind only the exact full-size URLs from this page's release. This keeps Media Cloud
 *  from reverse-looking up every URL in postmeta, without modifying saved HTML or media.
 */
function psu_makers_photo_ids(string $html, int $parent): string {
    if ($parent < 1 || !str_contains($html, '<img')) return $html;
    $photos = get_posts([
        'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => $parent,
        'post_mime_type' => 'image', 'posts_per_page' => 12, 'no_found_rows' => true,
        'update_post_term_cache' => false,
    ]);
    $map = [];
    foreach ($photos as $photo) {
        if (get_post_meta($photo->ID, '_lavka_makers_release', true) !== 'makers-landing-20261103') continue;
        $url = wp_get_attachment_url($photo->ID);
        if (!$url) continue;
        // Ambiguous mappings are left to WordPress, as are edited or external URLs.
        $map[$url] = isset($map[$url]) ? 0 : (int) $photo->ID;
    }
    return psu_makers_tag_photos($html, $map);
}

function psu_makers_tag_photos(string $html, array $map): string {
    if (!$map) return $html;
    $tags = new WP_HTML_Tag_Processor($html);
    while ($tags->next_tag('img')) {
        $src = $tags->get_attribute('src');
        if (!is_string($src) || empty($map[$src])) continue;
        $classes = (string) $tags->get_attribute('class');
        if (preg_match('/(?:^|\s)(wp-image-|size-)/', $classes)) continue;
        $tags->add_class('wp-image-' . $map[$src]);
        $tags->add_class('size-full');
    }
    return $tags->get_updated_html();
}

/** Upgrade only the two known actions in the published core/html block, before typography filters.
 *  Also supports the refreshed source bundle. No write to post_content, images or the editor.
 */
function psu_makers_actions(string $html): string {
    if (!str_contains($html, '<div class="lavka-makers" id="makers">') || is_admin() || is_feed()
        || !is_page('dlia-maistriv') || get_the_ID() !== get_queried_object_id()) return $html;

    $html = psu_makers_photo_ids($html, (int) get_queried_object_id());
    $chat = is_callable([Conversations::class, 'maker_url']) && Conversations::enabled();
    $url = $chat ? Conversations::maker_url() : 'mailto:shop@paint.dn.ua';
    $label = esc_html__('Get an individual discount', 'paint-shop-ux');
    $hint = $chat
        ? __('After login or registration, the subject will be filled in. Describe your work and send your request. We will agree on your discount in the conversation.', 'paint-shop-ux')
        : __('Tell us about your work by email to discuss your individual discount.', 'paint-shop-ux');

    $action = '<a class="lm-button" href="' . esc_url($url) . '">' . $label . ' ';
    $account = 'https://kreul.com.ua/my-account/?pcoe_chat=1';
    $html = str_replace([
        '<a class="lm-button" href="#lm-contact">Обговорити співпрацю ',
        '<a class="lm-button" href="' . $account . '">Написати з кабінету ',
        '<a class="lm-button" href="' . $account . '&amp;pcoe_maker=1#pcoe-maker-form">Отримати індивідуальну знижку ',
    ], $action, $html, $changed);
    if (!$changed) return $html;
    // Keep decorative arrows as text, even when the WordPress emoji CDN is unavailable.
    $html = str_replace('<span aria-hidden="true">↗</span>', '<span aria-hidden="true">→</span>', $html);
    if (!$chat) {
        $html = str_replace('Зареєструйтеся або увійдіть на сайт і напишіть нам про свої вироби в особистому кабінеті.',
            esc_html__('Our team can take your request by email.', 'paint-shop-ux'), $html);
    }
    return preg_replace_callback('~<p class="lm-account-help">[^<]*</p>~u',
        static fn() => '<p class="lm-account-help">' . esc_html($hint) . '</p>', $html, 1) ?? $html;
}
add_filter('the_content', 'psu_makers_actions', 8);
