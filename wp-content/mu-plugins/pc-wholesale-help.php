<?php
/**
 * Plugin Name: PC Wholesale Customer Help
 * Description: Role-gated customer guide, My Account endpoint and contextual help links for wholesale ordering.
 * Version: 1.2.23
 * Author: PaintCore
 * Text Domain: pc-wholesale-help
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

const PC_WHOLESALE_HELP_ENDPOINT = 'yak-zamovyty';
const PC_WHOLESALE_HELP_VERSION = '1.2.23';

/**
 * One allow-list shared by the quick-order page and the customer guide.
 * The filter is intentionally server-side; do not replace it with CSS-only hiding.
 */
function pc_wholesale_customer_roles(): array {
    $roles = apply_filters('pc_wholesale_customer_roles', ['partner', 'opt', 'opt_osn', 'schule']);
    $roles = array_map('sanitize_key', is_array($roles) ? $roles : []);
    return array_values(array_unique(array_filter($roles)));
}

function pc_wholesale_customer_can_access(?WP_User $user = null): bool {
    $user = $user ?: wp_get_current_user();
    if (!$user instanceof WP_User || $user->ID <= 0) {
        return false;
    }

    return (bool) array_intersect(pc_wholesale_customer_roles(), (array) $user->roles);
}

/** Local-only visual preview for an administrator; never adds customer links or menu items. */
function pc_wholesale_help_can_preview(): bool {
    return defined('WP_DEBUG')
        && WP_DEBUG
        && current_user_can('manage_woocommerce')
        && isset($_GET['pc_wholesale_help_preview']);
}

function pc_wholesale_help_register_endpoint(): void {
    add_rewrite_endpoint(PC_WHOLESALE_HELP_ENDPOINT, EP_ROOT | EP_PAGES);
}
add_action('init', 'pc_wholesale_help_register_endpoint');

function pc_wholesale_help_query_vars(array $query_vars): array {
    $query_vars[PC_WHOLESALE_HELP_ENDPOINT] = PC_WHOLESALE_HELP_ENDPOINT;
    return $query_vars;
}
add_filter('woocommerce_get_query_vars', 'pc_wholesale_help_query_vars');

function pc_wholesale_help_endpoint_title(string $title): string {
    return __('How to order', 'pc-wholesale-help');
}
add_filter('woocommerce_endpoint_' . PC_WHOLESALE_HELP_ENDPOINT . '_title', 'pc_wholesale_help_endpoint_title');

function pc_wholesale_help_flush_rewrite_once(): void {
    if ((string) get_option('pc_wholesale_help_rewrite_version', '') === PC_WHOLESALE_HELP_VERSION) {
        return;
    }

    pc_wholesale_help_register_endpoint();
    flush_rewrite_rules(false);
    update_option('pc_wholesale_help_rewrite_version', PC_WHOLESALE_HELP_VERSION, false);
}
add_action('wp_loaded', 'pc_wholesale_help_flush_rewrite_once');

function pc_wholesale_help_account_menu(array $items): array {
    if (!pc_wholesale_customer_can_access()) {
        return $items;
    }

    $result = [];
    $inserted = false;
    foreach ($items as $key => $label) {
        if ('customer-logout' === $key) {
            $result[PC_WHOLESALE_HELP_ENDPOINT] = __('How to order', 'pc-wholesale-help');
            $inserted = true;
        }
        $result[$key] = $label;
    }

    if (!$inserted) {
        $result[PC_WHOLESALE_HELP_ENDPOINT] = __('How to order', 'pc-wholesale-help');
    }
    return $result;
}
add_filter('woocommerce_account_menu_items', 'pc_wholesale_help_account_menu', 100);

function pc_wholesale_help_url(string $anchor = ''): string {
    $base = function_exists('wc_get_account_endpoint_url')
        ? wc_get_account_endpoint_url(PC_WHOLESALE_HELP_ENDPOINT)
        : home_url('/my-account/' . PC_WHOLESALE_HELP_ENDPOINT . '/');

    return $anchor !== '' ? $base . '#' . sanitize_html_class($anchor) : $base;
}

function pc_wholesale_help_quick_order_url(): string {
    $page = get_page_by_path('shvydke-zamovlennia');
    return $page instanceof WP_Post ? get_permalink($page) : home_url('/shvydke-zamovlennia/');
}

function pc_wholesale_help_asset_url(string $path): string {
    return content_url('/mu-plugins/pc-wholesale-help/assets/' . ltrim($path, '/'));
}

function pc_wholesale_help_protect_endpoint(): void {
    if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url(PC_WHOLESALE_HELP_ENDPOINT)) {
        return;
    }
    if (pc_wholesale_customer_can_access() || pc_wholesale_help_can_preview()) {
        return;
    }

    if (function_exists('wc_add_notice')) {
        wc_add_notice(__('This guide is available to wholesale customers after signing in.', 'pc-wholesale-help'), 'notice');
    }
    $target = function_exists('wc_get_account_endpoint_url')
        ? wc_get_account_endpoint_url('orders')
        : home_url('/my-account/');
    wp_safe_redirect($target);
    exit;
}
add_action('template_redirect', 'pc_wholesale_help_protect_endpoint', 8);

/** Remove the quick-order menu entry when the shared role gate denies access. */
function pc_wholesale_help_filter_quick_order_menu(array $items): array {
    if (pc_wholesale_customer_can_access()) {
        return $items;
    }

    $quick_page = get_page_by_path('shvydke-zamovlennia');
    $quick_id = $quick_page instanceof WP_Post ? (int) $quick_page->ID : 0;
    foreach ($items as $index => $item) {
        $is_page = $quick_id > 0 && 'page' === $item->object && (int) $item->object_id === $quick_id;
        $is_url = false !== strpos((string) $item->url, '/shvydke-zamovlennia/');
        if ($is_page || $is_url) {
            unset($items[$index]);
        }
    }
    return $items;
}
add_filter('wp_nav_menu_objects', 'pc_wholesale_help_filter_quick_order_menu', 20);

function pc_wholesale_help_render_context_links(string $label, array $links): void {
    if (!pc_wholesale_customer_can_access()) {
        return;
    }
    ?>
    <aside class="pc-wholesale-help-link" aria-label="<?php esc_attr_e('Help for this page', 'pc-wholesale-help'); ?>">
        <span class="pc-wholesale-help-link__icon" aria-hidden="true">?</span>
        <span><?php echo esc_html($label); ?></span>
        <span class="pc-wholesale-help-link__links">
            <?php foreach ($links as $anchor => $link_label): ?>
                <a href="<?php echo esc_url(pc_wholesale_help_url((string) $anchor)); ?>">
                    <?php echo esc_html((string) $link_label); ?>
                </a>
            <?php endforeach; ?>
        </span>
    </aside>
    <?php
}

function pc_wholesale_help_render_context_link(string $anchor, string $label): void {
    pc_wholesale_help_render_context_links($label, [
        $anchor => __('Open instructions', 'pc-wholesale-help'),
    ]);
}

function pc_wholesale_help_catalog_link(): void {
    pc_wholesale_help_render_context_link('katalog', __('How to choose products in the catalogue', 'pc-wholesale-help'));
}
add_action('woocommerce_shop_loop_header', 'pc_wholesale_help_catalog_link', 4);
add_action('woocommerce_before_single_product', 'pc_wholesale_help_catalog_link', 4);

function pc_wholesale_help_cart_link(): void {
    pc_wholesale_help_render_context_links(__('Cart, import, export and drafts', 'pc-wholesale-help'), [
        'koshyk'    => __('Cart', 'pc-wholesale-help'),
        'cart-stores' => __('Cart items by store', 'pc-wholesale-help'),
        'import'    => __('Import', 'pc-wholesale-help'),
        'eksport'   => __('Export', 'pc-wholesale-help'),
        'chernetky' => __('Drafts', 'pc-wholesale-help'),
    ]);
}
add_action('woocommerce_before_cart', 'pc_wholesale_help_cart_link', 4);

function pc_wholesale_help_checkout_link(): void {
    pc_wholesale_help_render_context_links(__('Checkout and splitting an order by warehouses', 'pc-wholesale-help'), [
        'oformlennia' => __('Checkout', 'pc-wholesale-help'),
        'rozpodil'    => __('Warehouse split', 'pc-wholesale-help'),
        'np-parcels' => __('Several Nova Poshta parcels', 'pc-wholesale-help'),
        'checkout-cod' => __('When is payment on receipt available?', 'pc-wholesale-help'),
        'bank-transfer' => __('How to continue a bank transfer', 'pc-wholesale-help'),
    ]);
}
add_action('woocommerce_before_checkout_form', 'pc_wholesale_help_checkout_link', 4);

function pc_wholesale_help_orders_link(): void {
    pc_wholesale_help_render_context_links(__('Drafts and repeating previous orders', 'pc-wholesale-help'), [
        'chernetky'        => __('Save a draft', 'pc-wholesale-help'),
        'stari-zamovlennia'=> __('Process a draft', 'pc-wholesale-help'),
        'bank-transfer' => __('How to continue a bank transfer', 'pc-wholesale-help'),
    ]);
}
add_action('woocommerce_before_account_orders', 'pc_wholesale_help_orders_link', 2);

function pc_wholesale_help_order_details_link(): void {
    pc_wholesale_help_render_context_links(__('Export or repeat this order', 'pc-wholesale-help'), [
        'stari-zamovlennia' => __('Open instructions', 'pc-wholesale-help'),
        'bank-transfer' => __('How to continue a bank transfer', 'pc-wholesale-help'),
    ]);
}
add_action('woocommerce_order_details_after_order_table', 'pc_wholesale_help_order_details_link', 3);

function pc_wholesale_help_balance_link(): void {
    pc_wholesale_help_render_context_link('balans', __('How to read the customer balance', 'pc-wholesale-help'));
}
add_action('woocommerce_account_folio-balance_endpoint', 'pc_wholesale_help_balance_link', 1);

function pc_wholesale_help_documents_link(): void {
    pc_wholesale_help_render_context_link('folio', __('How to view and repeat Folio documents', 'pc-wholesale-help'));
}
add_action('woocommerce_account_folio-documents_endpoint', 'pc_wholesale_help_documents_link', 1);

function pc_wholesale_help_enqueue_assets(): void {
    if (is_admin() || (!pc_wholesale_customer_can_access() && !pc_wholesale_help_can_preview())) {
        return;
    }

    $path = WPMU_PLUGIN_DIR . '/pc-wholesale-help/assets/wholesale-help.css';
    wp_enqueue_style(
        'pc-wholesale-help',
        pc_wholesale_help_asset_url('wholesale-help.css'),
        [],
        file_exists($path) ? (string) filemtime($path) : PC_WHOLESALE_HELP_VERSION
    );
    $script = WPMU_PLUGIN_DIR . '/pc-wholesale-help/assets/context-help.js';
    wp_enqueue_script('pc-wholesale-context-help', pc_wholesale_help_asset_url('context-help.js'), [], (string) filemtime($script), true);
    wp_localize_script('pc-wholesale-context-help', 'pcWholesaleContextHelp', [
        'url' => pc_wholesale_help_url(),
        'label' => __('? How does this work?', 'pc-wholesale-help'),
        'newTab' => __('Opens instructions in a new tab', 'pc-wholesale-help'),
    ]);
}
add_action('wp_enqueue_scripts', 'pc_wholesale_help_enqueue_assets');

function pc_wholesale_help_step(string $number, string $title, string $text): void {
    ?>
    <li class="pc-help-step">
        <span class="pc-help-step__number"><?php echo esc_html($number); ?></span>
        <div><strong><?php echo esc_html($title); ?></strong><span><?php echo esc_html($text); ?></span></div>
    </li>
    <?php
}

function pc_wholesale_help_image(string $file, string $alt, string $caption): void {
    ?>
    <figure class="pc-help-figure">
        <a href="<?php echo esc_url(pc_wholesale_help_asset_url('images/' . $file)); ?>" target="_blank" rel="noopener">
            <img src="<?php echo esc_url(pc_wholesale_help_asset_url('images/' . $file)); ?>"
                alt="<?php echo esc_attr($alt); ?>" loading="lazy" decoding="async">
        </a>
        <figcaption><?php echo esc_html($caption); ?></figcaption>
    </figure>
    <?php
}

function pc_wholesale_help_render_endpoint(): void {
    if (!pc_wholesale_customer_can_access() && !pc_wholesale_help_can_preview()) {
        return;
    }

    $shop_url = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/shop/');
    $cart_url = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/cart/');
    $checkout_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/');
    $account_url = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : home_url('/my-account/');
    $orders_url = function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('orders') : $account_url;
    $balance_url = function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('folio-balance') : $account_url;
    $documents_url = function_exists('wc_get_account_endpoint_url') ? wc_get_account_endpoint_url('folio-documents') : $account_url;
    $folio_available = function_exists('pc_folio_balance_user_context') && (bool) pc_folio_balance_user_context();
    ?>
    <article class="pc-wholesale-help" id="pochatok">
        <header class="pc-help-hero">
            <span class="pc-help-eyebrow"><?php esc_html_e('Wholesale customer guide', 'pc-wholesale-help'); ?></span>
            <h1><?php esc_html_e('How to order on the KREUL website', 'pc-wholesale-help'); ?></h1>
            <p><?php esc_html_e('Choose products in the catalogue, as a list or from a file; check warehouses; save drafts; repeat previous purchases and view Folio documents.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-actions">
                <a class="button" href="<?php echo esc_url($shop_url); ?>"><?php esc_html_e('Open catalogue', 'pc-wholesale-help'); ?></a>
                <a class="button" href="<?php echo esc_url(pc_wholesale_help_quick_order_url()); ?>"><?php esc_html_e('Order from a list', 'pc-wholesale-help'); ?></a>
                <a class="button" href="<?php echo esc_url($cart_url); ?>"><?php esc_html_e('Open cart', 'pc-wholesale-help'); ?></a>
                <a class="button" href="<?php echo esc_url($orders_url); ?>"><?php esc_html_e('My orders', 'pc-wholesale-help'); ?></a>
            </div>
        </header>

        <nav class="pc-help-toc" aria-label="<?php esc_attr_e('Guide contents', 'pc-wholesale-help'); ?>">
            <a href="#sklad"><span>1</span><?php esc_html_e('Warehouse mode', 'pc-wholesale-help'); ?></a>
            <a href="#katalog"><span>2</span><?php esc_html_e('Catalogue', 'pc-wholesale-help'); ?></a>
            <a href="#spyskom"><span>3</span><?php esc_html_e('Product list', 'pc-wholesale-help'); ?></a>
            <a href="#koshyk"><span>4</span><?php esc_html_e('Cart', 'pc-wholesale-help'); ?></a>
            <a href="#import"><span>5</span><?php esc_html_e('Import', 'pc-wholesale-help'); ?></a>
            <a href="#eksport"><span>6</span><?php esc_html_e('Export', 'pc-wholesale-help'); ?></a>
            <a href="#crm-catalog"><span>↗</span><?php esc_html_e('Purchase price feed for CRM / SalesDrive', 'pc-wholesale-help'); ?></a>
            <a href="#partner-catalog"><span>↗</span><?php esc_html_e('Data and photos for your website', 'pc-wholesale-help'); ?></a>
            <a href="#chernetky"><span>7</span><?php esc_html_e('Drafts', 'pc-wholesale-help'); ?></a>
            <a href="#assortment-report"><?php esc_html_e('Assortment report', 'pc-order-import-export'); ?></a>
            <a href="#email-mailings"><?php esc_html_e('News and price lists by email', 'pc-wholesale-help'); ?></a>
            <a href="#messages"><?php esc_html_e('Messages with your manager', 'pc-wholesale-help'); ?></a>
            <a href="#order-details"><?php esc_html_e('Order details and delivery', 'pc-wholesale-help'); ?></a>
            <a href="#vidhuky"><?php esc_html_e('How to leave a product review', 'pc-wholesale-help'); ?></a>
            <a href="#stari-zamovlennia"><span>8</span><?php esc_html_e('Draft processing', 'pc-wholesale-help'); ?></a>
            <a href="#oformlennia"><span>9</span><?php esc_html_e('Checkout', 'pc-wholesale-help'); ?></a>
            <a href="#np-parcels"><?php esc_html_e('Several Nova Poshta parcels', 'pc-wholesale-help'); ?></a>
            <a href="#checkout-cod"><?php esc_html_e('Payment on receipt (Nova Poshta)', 'pc-wholesale-help'); ?></a>
            <a href="#rozpodil"><span>10</span><?php esc_html_e('Warehouse split', 'pc-wholesale-help'); ?></a>
            <a href="#balans"><span>11</span><?php esc_html_e('Balance', 'pc-wholesale-help'); ?></a>
            <a href="#folio"><span>12</span><?php esc_html_e('Folio documents', 'pc-wholesale-help'); ?></a>
        </nav>

        <section class="pc-help-section" id="sklad">
            <div class="pc-help-warning"><?php esc_html_e('Automatic distribution may split your order between Kyiv and Odesa into separate shipments. Choose one warehouse if you need a single shipment.', 'paint-core'); ?></div>
            <div class="pc-help-section__heading"><span>01</span><div><h2><?php esc_html_e('Choose how products are written off from warehouses', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Select the mode before adding products. If you change it later, review the entire cart again.', 'pc-wholesale-help'); ?></p></div></div>
            <p><?php esc_html_e('The logo at the top opens the home page. Tap a shop or wholesale phone number to call. On a phone, Menu opens links to products, your account and cart. Product list is available after signing in with a wholesale role, including on a phone. Warehouse controls stay visible when the menu is closed.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Select Menu again or press Escape to close it. Use Tab to move between links and controls. Without JavaScript, menu links remain expanded.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('site-header-mobile-2026-10-21.jpg', __('Header, menu and warehouse controls on a phone', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <div class="pc-help-grid pc-help-grid--three">
                <div class="pc-help-card pc-help-card--accent"><h3><?php esc_html_e('The system decides', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('Recommended: the site automatically distributes the required quantity among available warehouses.', 'pc-wholesale-help'); ?></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Selected warehouse first', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('The site takes products from the selected warehouse first and covers any shortage from other warehouses.', 'pc-wholesale-help'); ?></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Selected warehouse only', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('Only stock from one selected warehouse may be ordered. Other warehouses are not used.', 'pc-wholesale-help'); ?></p></div>
            </div>
            <p><?php esc_html_e('Only positive balances count. If Kyiv has none and Odesa has four, you can order four from Odesa. In single-warehouse mode, select Odesa before adding the product.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Guests and retail customers choose a store in the header. If the cart contains goods from another city, select Stay or press Esc to cancel, or select Switch to change the store for new items. Existing items stay with their original stores. Wholesale customers use the allocation modes above.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="#cart-stores"><?php esc_html_e('Cart items by store', 'pc-wholesale-help'); ?></a>
            <div class="pc-help-note"><strong><?php esc_html_e('Look for “Allocation”.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('It shows the exact warehouse and quantity that will be used for each product.', 'pc-wholesale-help'); ?></div>
        </section>

        <section class="pc-help-section" id="katalog">
            <div class="pc-help-section__heading"><span>02</span><div><h2><?php esc_html_e('Order from catalogue cards', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Best when you want to browse photos, categories and product variants.', 'pc-wholesale-help'); ?></p></div></div>
            <p><?php esc_html_e('Search by SKU with or without spaces and hyphens. Try KR16296 for KR-16296. The catalogue also recognises common Ukrainian and Russian product names and some keyboard layout mistakes.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The catalogue looks for all the key words together. For example, searching for glass paint takes both the material and the surface into account.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If a category or filtered search returns no results, choose “Search the whole catalogue without filters”. This keeps your search text. Check availability at your warehouse before ordering.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If there are no exact matches, check Similar products or remove a filter. Check the SKU, colour, volume and price before ordering. The store never substitutes an item automatically.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('search-related-uk.png', __('Similar products after a search without results. Example prices only.', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('If an old page number no longer exists, the catalogue may open the first page of the same category or brand. If a product link no longer works, search by name or SKU on the error page or open the catalogue.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If a product is hidden, its saved link opens a page saying that the product cannot be found. Send the SKU to your manager to ask about availability or a replacement.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('On a phone, choosing a category from its tile, the category menu or breadcrumbs opens it at the large heading. Scroll up to reach search and filters. Tablets, computers, page reloads and Back keep normal browser scrolling.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('On a category page, search and filters appear above its title and description. When products are found, you can also choose 12, 24 or 48 products per page there. The illustration stays in the description, with available subcategories and products below. Open a product card to view that product\'s photos.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('catalog-category-layout-2026-10-21.jpg', __('Search above the category title and description', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <div class="pc-help-note"><strong><?php esc_html_e('Fewer category transitions.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('Starting with the second category level, all products from that branch appear below the child category tiles, including products from deeper subcategories.', 'pc-wholesale-help'); ?></div>
            <p><?php esc_html_e('Page numbers above and below the products show the current and total pages. Your category and filters stay selected when changing pages.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The catalogue, product page, cart and account share consistent fonts, fields and buttons. Your active account section and selected page size are highlighted. On a phone the catalogue keeps three columns and the account menu wraps. Keyboard focus has a visible outline.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('storefront-filters-mobile-2026-10-21.png', __('Catalogue filters on a phone', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('Choose 12, 24 or 48 products per page. Changing this number returns to page one and keeps your filters. Resizing the screen does not reload the catalogue or change your selection.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('On a phone or computer, open Additional filters to choose supplier, unit, warehouses, availability or price. The active count stays visible when collapsed. Search, Apply filters and Reset remain available; collapsing does not clear your choices.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Use the single search above the filters for names, SKUs, barcodes and other indexed fields. From two characters, suggestions show a photo, your price and warehouse availability. An exact SKU comes first. Suggestions respect the current category and filters. Open a suggestion or press Enter without selecting one for normal search; normal search also works when suggestions are unavailable.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('While the search button says “Searching for products…”, wait for the results. You can edit the query to start a different search.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/catalog-search-progress.png')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Search progress on a phone', 'pc-wholesale-help'); ?></a>
            <p><?php esc_html_e('Catalogue titles occupy three lines; longer names end with an ellipsis. SKUs remain visible on phones, with three products per row. Short names are used only in the final subgroup with no visible child categories; search and broader sections use complete names. Open a product to read its full name. Warehouse names are uppercase: the warehouse selected or used first is bold green, and other stock is lighter. Labels and the total are omitted; both warehouses and their quantities share one line.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/catalog-cards-mobile-2026-10-07.jpg')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Compact catalogue on a phone', 'pc-wholesale-help'); ?></a>
            <p><?php esc_html_e('When a final subgroup has a short shared product name below its heading, that line stays at the top while you scroll through its products. It keeps the series name visible beside the shortened colour or variant names on the cards.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('catalog-context-sticky-mobile-2026-10-21.jpg', __('Shared subgroup name while scrolling', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('To add a product, choose a quantity and press the cart button. Old add links from the catalogue leave your cart unchanged. If you see only a link with an arrow, follow it and choose your product. Without JavaScript, enter the quantity in the field and press the cart button.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The gap between SKU and price is halved. Quantity controls and the cart button stay together, with the cart immediately after +, including the count already in your cart. On phones, minus, plus and cart buttons have larger tap areas at least 32 px high. A category without its own photo uses a product photo from its branch, following the shop supplier order. Products without photos are skipped; if none have photos, the category name appears instead.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/catalog-search-mobile.png')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Product suggestions', 'pc-wholesale-help'); ?></a>
            <p><?php esc_html_e('Choose units, suppliers and warehouses available in the current category and its subcategories. Equivalent unit spellings such as 50мл and 50 мл, or a trailing period after a unit, share one option and match all original spellings. Folio data is unchanged; volumes are not converted and units are not pack quantities. Products without a synced unit remain available when All units is selected.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Selected filters remain visible above products when Additional filters is collapsed, including on an empty result page. Use the cross to remove one restriction or Clear all to remove all restrictions. The category, sorting and page size stay unchanged; the page returns to the beginning. These labels show applied filters, not unsaved form changes.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/catalog-selected-filters-mobile.png')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Selected filters on a phone', 'pc-wholesale-help'); ?></a>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/catalog-unit-filter-mobile.png')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Unit filter on a phone', 'pc-wholesale-help'); ?></a>
            <p><?php esc_html_e('In the category menu, select a name to open its page or use + to load subcategories. Use the minus button to collapse a branch and More categories to continue the list. If loading fails, choose Retry or open the category link. Without JavaScript, use category links and the subcategory tiles on their pages. The account and checkout show an Open catalogue link instead of the tree.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Empty branches and categories hidden by the shop do not appear in the menu. Only published products visible in the catalogue count, including products in available subcategories. Out-of-stock products count unless the shop hides them.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Categories hidden by the shop are also omitted from the category tiles on the home page and in subcategories.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/category-menu-mobile.png')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Category menu on a phone', 'pc-wholesale-help'); ?></a>
            <ol class="pc-help-steps">
                <?php pc_wholesale_help_step('1', __('Open the catalogue', 'pc-wholesale-help'), __('Choose a category or search by product name, SKU or barcode.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('2', __('Apply filters', 'pc-wholesale-help'), __('Combine supplier, warehouse, stock availability and price within the current category and its subcategories. Reset returns to this category. Products follow the supplier order set by the shop; full descriptions are available on product pages.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('3', __('Check the product', 'pc-wholesale-help'), __('Review the SKU, available barcode, your price and stock by warehouse.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('4', __('Enter the quantity', 'pc-wholesale-help'), __('Use the minus, plus or quantity field, then press the cart button.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('5', __('Review the cart', 'pc-wholesale-help'), __('Check every item and its warehouse allocation before checkout.', 'pc-wholesale-help')); ?>
            </ol>
            <p><?php esc_html_e('On a product page, photos appear beside the full name, your price, warehouse stock and purchase controls; on a phone these blocks are stacked. SKU and the available barcode are below the purchase controls, followed by description, attributes, reviews and related products. For a simple product, wait for the result after adding it. If the site cannot confirm the result, check your cart before trying again; the request is not retried automatically.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('product-meta-2026-11-03.png', __('Check the product', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('Product pages show only brands explicitly enabled in the catalogue supplier filter. Unconfigured brands stay hidden. If none are enabled for a product, the brand row is omitted.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Select any thumbnail below the product photo to switch images, or use the magnifying glass to enlarge the current photo. All images assigned to this product remain available; thumbnails fill the gallery width.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_asset_url('images/product-page-mobile-2026-10-15.jpg')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Product page on a phone', 'pc-wholesale-help'); ?></a>
            <a class="pc-help-inline-action" href="#vidhuky"><?php esc_html_e('How to leave a product review', 'pc-wholesale-help'); ?></a>
            <a class="pc-help-inline-action" href="<?php echo esc_url($shop_url); ?>"><?php esc_html_e('Go to catalogue', 'pc-wholesale-help'); ?> →</a>
            <?php pc_wholesale_help_image('catalog-product-cards.jpg', __('Catalogue cards with quantity and stock by warehouse', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
        </section>

        <section class="pc-help-section" id="spyskom">
            <div class="pc-help-section__heading"><span>03</span><div><h2><?php esc_html_e('Order products from a list', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Best for a large order when you already know product names or SKUs.', 'pc-wholesale-help'); ?></p></div></div>
            <ol class="pc-help-steps">
                <?php pc_wholesale_help_step('1', __('Open “Product list”', 'pc-wholesale-help'), __('Sort by title, SKU or price; hide products with zero availability if needed.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('2', __('Enter quantities', 'pc-wholesale-help'), __('Fill in the quantity only for products you need.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('3', __('Add all', 'pc-wholesale-help'), __('Press “Add all to cart” before moving to another page of the list.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('4', __('Check the result', 'pc-wholesale-help'), __('Read the message with selected and added items, then open the cart.', 'pc-wholesale-help')); ?>
            </ol>
            <a class="pc-help-inline-action" href="<?php echo esc_url(pc_wholesale_help_quick_order_url()); ?>"><?php esc_html_e('Go to product list', 'pc-wholesale-help'); ?> →</a>
            <div class="pc-help-gallery">
                <?php pc_wholesale_help_image('quick-order-controls.jpg', __('Controls on the product list page', 'pc-wholesale-help'), __('Sorting, hiding zero stock and adding selected quantities.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_image('quick-order-table.jpg', __('Wholesale quick-order table', 'pc-wholesale-help'), __('Products, SKU, price, cart quantity, availability and new quantity.', 'pc-wholesale-help')); ?>
            </div>
        </section>

        <section class="pc-help-section" id="koshyk">
            <p><?php esc_html_e('The crossed-eye button hides the bottom cart bar in this browser tab. It appears again when you add another product. You can still open the cart from the site menu.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('On a phone, after adding a product, the bottom bar shows the number of units, the product subtotal and Go to cart. It stays while browsing categories. Product added confirms a successful addition. Delivery, discounts and the final total are checked in the cart. The bar is hidden for an empty cart, in Draft mode, My account, the cart and checkout, and temporarily while typing.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('mobile-cart-hide.png', __('Cart', 'pc-wholesale-help'), __('Go to the cart from the bottom bar on your phone.', 'pc-wholesale-help')); ?>
            <div class="pc-help-section__heading"><span>04</span><div><h2><?php esc_html_e('Check the cart', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('For every item, check the product, SKU, price, quantity, subtotal and the “Allocation” line.', 'pc-wholesale-help'); ?></p></div></div>
            <p><?php esc_html_e('The cart uses the full page width. On a phone, each item shows its photo and full name, with price, quantity and subtotal underneath. Change the quantity in its field or use the cross to remove an item.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-card" id="cart-stores">
                <h3><?php esc_html_e('Cart items by store', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('For goods from Kyiv and Odesa, check the item count and the subtotal for each store when available. Adding the same product from two stores at retail creates two rows.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('A wholesale item split between stores appears once under From several stores. Edit its total quantity in one field and check Allocation. If a product is unavailable, follow the warning before checkout.', 'pc-wholesale-help'); ?></p>
                <a class="pc-help-inline-action" href="#np-parcels"><?php esc_html_e('Several Nova Poshta parcels', 'pc-wholesale-help'); ?></a>
            </div>
            <?php pc_wholesale_help_image('cart-stores-uk.png', __('Cart items by store', 'pc-wholesale-help'), __('Example cart with separate Kyiv and Odesa groups. Products and prices are illustrative.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('After changing the quantity or removing an item, check the store groups and totals. Wait for “Updating cart…” to disappear before making the same change again.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('You can select checkout while the cart is updating. If all quantities are confirmed without adjustments, the checkout page opens automatically. You still confirm the order there.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If you request more than is available, check the quantity shown next to the product. Confirm the adjusted cart by selecting checkout again.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('cart-adjustment.png', __('Example of a quantity adjusted to available stock', 'pc-wholesale-help'), __('Example of a quantity adjusted to available stock', 'pc-wholesale-help')); ?>
            <p id="cart-warehouse"><?php esc_html_e('In “Only selected location” mode, if an item is out of stock at that warehouse, the cart keeps its last confirmed quantity and includes it in the total. The quantity field is locked. Use “Show first unavailable item” below the total. Choose “Change warehouse” or remove the highlighted item with ×. Once all items are available, check the quantities and total before checkout.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('cart-warehouse-unavailable.png', __('Example of a saved item with no stock at the selected warehouse', 'pc-wholesale-help'), __('Example of a saved item with no stock at the selected warehouse', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('If the cart cannot confirm a change, your entry stays in the field. Check the quantity and select “Recalculate cart”. If asked to reload, note your changes first. Check the updated total before proceeding to checkout.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Leaving the quantity field blank restores the previous quantity. Enter zero or use the cross to remove a product.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The allocation row also updates for the confirmed quantity, including products split between Kyiv and Odesa.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-note pc-help-note--example"><strong><?php esc_html_e('Example:', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('“Allocation: Kyiv — 2, Odesa — 3” means that five units will be collected from two warehouses.', 'pc-wholesale-help'); ?></div>
            <?php pc_wholesale_help_image('cart-compact-mobile.jpg', __('Cart', 'pc-wholesale-help'), __('Cart', 'pc-wholesale-help')); ?>
            <?php pc_wholesale_help_image('cart-warehouse-split.jpg', __('Cart with one item split between two warehouses', 'pc-wholesale-help'), __('A split is normal in automatic warehouse mode.', 'pc-wholesale-help')); ?>
        </section>

        <section class="pc-help-section" id="import">
            <h2><?php esc_html_e('Order from the full price list', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('The price list includes only visible website categories. Hidden groups, their subgroups and products without a visible category are omitted. Products assigned to both hidden and visible groups appear under a visible group. Group headings are dark burgundy; the Order quantity column stays yellow.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Download the full XLSX price list in My orders or the cart. It follows the category tree of the website: expand and collapse groups using the outline buttons on the left in Excel. Each product appears once, with its barcode, your current price, combined Kyiv and Odesa stock, category path and product link. Unknown prices or stock remain blank. Out-of-stock products are included.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Commercial offer photos are prepared in background batches with saved progress. Unavailable images retain product links after a retry. Existing prepared files do not change; ask the manager for a newly prepared offer.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Open the order in My account to see the saved Folio documents or processing status. Continue Folio processing is available only for a verified unsubmitted order when payment no longer blocks processing. After an unknown result, contact the manager instead of ordering again. Document links are not a live reserve check; non-accounting documents do not reserve goods.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If you received a promotion code, apply it in the cart or checkout. Dates, order conditions and usage limits are checked. A gift coupon does not reduce the total: the manager receives instructions to add your gift. Contact the manager if the code is rejected.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('After submitting checkout, wait for the result and do not submit again. Online payment and Folio documents have separate statuses. The result page refreshes for up to two minutes. If confirmation is delayed, contact your manager; do not repeat a charged payment.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('A manager may email you a commercial offer in Excel: a table with category headings and separate Group and Subgroup columns on every product row, with your prices, descriptions and available photos. The yellow Order quantity column is blank; available stock is shown separately. Enter quantities before importing the file: leave only what you want to order, and clear or set other rows to zero. Prices and stock are captured when the mailing is prepared; the site checks current prices and availability when you order.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Category headings are not order lines. Filled quantities in collapsed groups are still imported. Do not sort the entire sheet as a flat table: this would mix category headings with products.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Fill in the yellow Order quantity column and upload the saved file into a draft or cart. Keep the column names and SKUs. Blank quantities and zeros are ignored; negative values, text and formulas are rejected. All filled rows are imported, including rows hidden by Excel filters. Products in this price list are matched by SKU, and current account prices replace the file prices. A draft does not reserve stock; the cart checks current availability.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-section__heading"><span>05</span><div><h2><?php esc_html_e('Import your order from a file', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Supported files: CSV, XLSX and XLS. The first row must contain column names.', 'pc-wholesale-help'); ?></p></div></div>
            <p><?php esc_html_e('Column names can be Ukrainian, Russian, or English, and columns can appear in any order.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-grid pc-help-grid--three pc-help-aliases">
                <div class="pc-help-card"><h3><?php esc_html_e('SKU / article', 'pc-wholesale-help'); ?></h3><p><code>sku</code>, <code>SKU</code>, <code>Артикул</code>, <code>Код</code>, <code>Код товару</code>, <code>article</code>, <code>mpn</code>, <code>model sku</code></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('GTIN / barcode', 'pc-wholesale-help'); ?></h3><p><code>gtin</code>, <code>GTIN</code>, <code>ean</code>, <code>ean13</code>, <code>upc</code>, <code>barcode</code>, <code>Штрих код</code>, <code>Штрих-код</code>, <code>Штрихкод</code></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Quantity', 'pc-wholesale-help'); ?></h3><p><code>qty</code>, <code>q-ty</code>, <code>quantity</code>, <code>qnt</code>, <code>count</code>, <code>Кількість</code>, <code>К-сть</code>, <code>Количество</code>, <code>К-во</code>, <code>шт</code>, <code>pcs</code>, <code>pieces</code></p></div>
            </div>
            <div class="pc-help-note"><strong><?php esc_html_e('Search order:', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('If both SKU and GTIN are present in a row, the site checks GTIN first. If no product is found, it then searches by SKU.', 'pc-wholesale-help'); ?></div>
            <div class="pc-help-sheet-example">
                <div class="pc-help-sheet-example__title"><strong><?php esc_html_e('Excel example', 'pc-wholesale-help'); ?></strong><span><?php esc_html_e('One row may contain only SKU, another only GTIN, and a row may contain both.', 'pc-wholesale-help'); ?></span></div>
                <div class="pc-help-sheet-example__scroll">
                    <table>
                        <thead><tr><th>sku</th><th>gtin</th><th>q-ty</th></tr></thead>
                        <tbody>
                            <tr><td>SKU-PRYKLAD-001</td><td></td><td>2</td></tr>
                            <tr><td></td><td>4820000000001</td><td>5</td></tr>
                            <tr><td>SKU-PRYKLAD-003</td><td>4820000000002</td><td>1</td></tr>
                        </tbody>
                    </table>
                </div>
                <p><?php
                    /* translators: %1$s is the GTIN column name; %2$s is the quantity column name. */
                    printf(esc_html__('The combination %1$s + %2$s is supported. The rows in the Excel file are examples; replace or delete them before import.', 'pc-wholesale-help'), '<code>gtin</code>', '<code>q-ty</code>');
                ?></p>
            </div>
            <div class="pc-help-downloads">
                <a href="<?php echo esc_url(pc_wholesale_help_asset_url('wholesale-order-template.csv')); ?>" download><?php esc_html_e('Download CSV template', 'pc-wholesale-help'); ?></a>
                <a href="<?php echo esc_url(pc_wholesale_help_asset_url('wholesale-order-template.xlsx')); ?>" download><?php esc_html_e('Download Excel example', 'pc-wholesale-help'); ?></a>
            </div>
            <div class="pc-help-grid pc-help-grid--two">
                <div class="pc-help-card"><h3><?php esc_html_e('Import to cart', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('On a computer or tablet, open the import block in the cart, choose a file and import it. New products are added to the products already in the cart.', 'pc-wholesale-help'); ?></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Import to draft', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('Open “My orders”, choose a file and optionally enter a draft title. The current cart is not changed.', 'pc-wholesale-help'); ?></p></div>
            </div>
            <p><?php esc_html_e('Use SKU/article or GTIN/barcode for the product and a supported quantity column such as qty, q-ty or Кількість. Empty, zero and negative quantities are skipped. Always review the row-by-row import report.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-warning"><strong><?php esc_html_e('Current data wins.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('The cart uses your current WooCommerce price, current availability and current warehouse mode, not the price from the file.', 'pc-wholesale-help'); ?></div>
            <p><?php esc_html_e('Customer draft imports also use current account prices. After cart import, review the report, then refresh the list. Do not import again if the products were already added.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('cart-tools-tablet-2026-10-21.jpg', __('Cart tools on a tablet', 'pc-wholesale-help'), __('CSV/XLSX export, export settings, import and Save as draft are below the cart totals on a computer or tablet. This block is hidden on phones.', 'pc-wholesale-help')); ?>
        </section>

        <section class="pc-help-section" id="eksport">
            <div class="pc-help-section__heading"><span>06</span><div><h2><?php esc_html_e('Export the cart or an order', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Cart export is available on a computer or tablet. Export from the details of a previous order in My orders remains available on phones too.', 'pc-wholesale-help'); ?></p></div></div>
            <ol class="pc-help-steps">
                <?php pc_wholesale_help_step('1', __('Choose columns', 'pc-wholesale-help'), __('SKU, barcode, title, quantity, price, total and notes are available.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('2', __('Choose warehouse format', 'pc-wholesale-help'), __('Use one product row with allocation in notes, or separate rows for each warehouse.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('3', __('Download the file', 'pc-wholesale-help'), __('Choose CSV or XLSX. Export does not change or clear the cart.', 'pc-wholesale-help')); ?>
            </ol>
        </section>

        <section class="pc-help-section" id="chernetky">
            <p><?php esc_html_e('Choose Ordinary draft or Preorder invoice before saving. Saving keeps the choice in the draft; a Folio document is created only after preview and confirmation. A preorder is a non-accounting invoice marked PRD and counts towards the preorder reserve for six months. Only automatically saved unavailable quantities receive the out-of-stock marker.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-section__heading"><span>07</span><div><h2><?php esc_html_e('Save the cart as a draft', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('On a computer or tablet, enter an optional title in the cart and press “Save as draft”. The draft will appear in “My orders”.', 'pc-wholesale-help'); ?></p></div></div>
            <div class="pc-help-warning"><strong><?php esc_html_e('Important:', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('After a successful save, the current cart is cleared. A draft does not reserve stock.', 'pc-wholesale-help'); ?></div>
            <a class="pc-help-inline-action" href="<?php echo esc_url($orders_url); ?>"><?php esc_html_e('Open my orders', 'pc-wholesale-help'); ?> →</a>
        </section>

        <section class="pc-help-section" id="subscriptions"><h2><?php esc_html_e('My subscriptions and notifications', 'pc-order-import-export'); ?></h2><p><?php esc_html_e('In account details, choose mailing topics and product interests. A rule combines a catalogue brand with a category including subcategories. For example, select Cernit with polymer clay and add another rule for all Darwi products. You can keep news and promotions unrestricted using separate rules. Save account changes. Managers see the preferences in the customer card. Files contain only matching products; changing preferences after preparation excludes that recipient until a new mailing is prepared. Waiting-list notices and order messages are separate. Personal delivery schedules are not enabled yet.', 'pc-wholesale-help'); ?></p></section>
        <section class="pc-help-section" id="messages">
            <h2><?php esc_html_e('Messages with your manager', 'pc-wholesale-help'); ?></h2>
            <?php include __DIR__ . '/pc-wholesale-help/messages-guide.php'; ?>
        </section>
        <section class="pc-help-section" id="order-details">
            <h2><?php esc_html_e('Where to find order details and delivery', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('In My account, open My orders and choose View for the required order. The order page shows its date, status, products, totals, payment method, addresses and your checkout comment when provided.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Customer-visible order updates appear on the order page. Manager private notes and replies sent by email are not shown as a conversation here. Saved Nova Poshta TTNs appear in the delivery section; a TTN alone does not confirm dispatch.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('For warehouse invoices and document lines, open Folio documents in My account. If an order was split, check each linked child order. Ask the manager if a document or shipment is not yet available.', 'pc-wholesale-help'); ?></p>
        </section>
        <section class="pc-help-section" id="vidhuky">
            <h2><?php esc_html_e('How to leave a product review', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('Anyone can read published reviews. To write one, sign in to the account you used to order the product. The order must be Processing (including a reservation) or Completed. If your order was split by warehouse, check the part that contains this product.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The Verified purchase label confirms that the reviewer ordered this product on the website. It does not confirm payment or delivery.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('In My orders, select View and then Rate this product next to the item. You can also use the link near the product name on its page. If prompted, sign in to return to the reviews.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Select 1 to 5 stars and describe your experience in up to 3,000 characters. Omit links and contact details. Select Submit for moderation. The shop can reply under a published review.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('product-reviews-uk.png', __('Review form with a star rating, a text box and a button to submit for moderation', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('You can leave one review per product. To update it, select My review in the order or Edit your review on the product page. After you resubmit, the review is hidden from other visitors until the shop approves it again.', 'pc-wholesale-help'); ?></p>
        </section>
        <section class="pc-help-section" id="stari-zamovlennia">
            <?php if (class_exists('\\PaintCore\\PCOE\\DraftHelp')) \PaintCore\PCOE\DraftHelp::render('processing'); ?>
            <p><?php esc_html_e('When a manager processes your draft, it stays as the original request. Warehouse orders link directly to it and each has its own Folio account. Goods awaiting transfer form a separate order; shortages form a separate draft with a non-accounting account. Open the original draft to see linked orders, or use Source order to return from an order. Do not submit the original request again.', 'pc-wholesale-help'); ?></p>
            <h2><?php esc_html_e('Build a draft from the catalogue', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('After signing in, Purchase / Draft and How to work with a draft? are next to the warehouse controls in the header. On narrow screens they wrap onto separate lines. Open the help to read it, then close it to return to the compact view. The Cart menu link has a basket icon.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The catalogue uses the available screen width with small equal side margins. Purchase / Draft uses the same text size as the desktop shop selector and menu.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('site-header-compact-2026-10-26.png', __('Compact catalogue header', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('After signing in, switch Purchase to Draft, select your editable draft or create a new one. Add visible catalogue products in any positive whole quantity, including out-of-stock products. Select all attributes for a variable product. Adding the same variant again increases its quantity.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Draft mode hides warehouse stock and ignores stock and warehouse filters. Open draft to edit quantities; zero removes a line. The cart is unchanged, stock is not reserved and no Folio document is created. Prices are provisional. Drafts already submitted to Folio cannot be edited here. If a save is not confirmed, check the draft before trying again.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-section__heading"><span>08</span><div><h2><?php esc_html_e('How to process a draft', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Open “My orders”, press “Process draft” next to the required draft, and choose one of two scenarios.', 'pc-wholesale-help'); ?></p></div></div>
            <div class="pc-help-note"><strong><?php esc_html_e('Preview first, apply second.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('The preview shows the result without changing the cart or recording a Folio document. The operation runs only after a separate confirmation (apply).', 'pc-wholesale-help'); ?></div>
            <p><?php esc_html_e('A manager can prepare a draft for you. It appears in My orders without changing your current cart. If the manager has already submitted it to Folio, check the result with the manager before placing another order.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-grid pc-help-grid--two pc-help-draft-scenarios">
                <div class="pc-help-card pc-help-card--accent">
                    <h3><?php esc_html_e('Available goods to cart; remainder stays in the draft', 'pc-wholesale-help'); ?></h3>
                    <p><?php esc_html_e('Choose “Load available quantities into the cart”. The preview table shows the requested quantity, the quantity available for the cart, and the unavailable remainder.', 'pc-wholesale-help'); ?></p>
                    <ul>
                        <li><?php esc_html_e('After apply, the current cart is cleared and replaced with the currently available quantities at current prices.', 'pc-wholesale-help'); ?></li>
                        <li><?php esc_html_e('An empty current cart is valid: after apply, the site initializes it in your current session and adds the available part of the draft.', 'pc-wholesale-help'); ?></li>
                        <li><?php esc_html_e('The unavailable quantity remains in the same draft.', 'pc-wholesale-help'); ?></li>
                        <li><?php esc_html_e('The unavailable remainder is recorded as one non-accounting Folio document.', 'pc-wholesale-help'); ?></li>
                    </ul>
                </div>
                <div class="pc-help-card">
                    <h3><?php esc_html_e('Entire draft to a non-accounting Folio document', 'pc-wholesale-help'); ?></h3>
                    <p><?php esc_html_e('Choose “Send the entire draft to a non-accounting Folio document”, for example for a prepaid order that is currently out of stock.', 'pc-wholesale-help'); ?></p>
                    <ul>
                        <li><?php esc_html_e('Review the preview and then confirm the separate apply action.', 'pc-wholesale-help'); ?></li>
                        <li><?php esc_html_e('The entire valid draft is recorded in one non-accounting Folio document.', 'pc-wholesale-help'); ?></li>
                        <li><?php esc_html_e('The current cart remains unchanged.', 'pc-wholesale-help'); ?></li>
                    </ul>
                </div>
            </div>
            <div class="pc-help-warning"><strong><?php esc_html_e('Protect the current cart.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('Only the first scenario clears and replaces the current cart. Save the cart as a separate draft or export it before apply if you need its current contents.', 'pc-wholesale-help'); ?></div>
            <div class="pc-help-note"><strong><?php esc_html_e('No warehouse movement.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('The document uses the configured non-accounting Folio warehouse. Its marker follows the chosen purpose: ordinary draft, preorder, or automatic out-of-stock remainder. It does not write off or reserve current warehouse stock.', 'pc-wholesale-help'); ?></div>
            <p><?php esc_html_e('If Folio returns an error or the result is unknown, do not create a copy or repeat confirmation blindly. Ask the manager to check existing documents using the draft number and error message. If draft lines or availability changed, a new preview is required.', 'pc-wholesale-help'); ?></p>
            <?php if (class_exists('\\PaintCore\\PCOE\\Waitlist') && \PaintCore\PCOE\Waitlist::allowed()): ?>
            <div id="waiting-list" class="pc-help-card">
                <h3><?php esc_html_e('Waiting list and draft tracking', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('Add a product by SKU or choose tracking when creating a draft. In the waiting list, enable email notifications to receive stock notices without visiting the site. Background checks run about every 15 minutes. Postponing pauses notices for seven days; removing the request stops them. You can turn email notifications off at any time.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Open Waiting list to review the product, source date and quantity. Add selected goods to the cart, prepare a draft, postpone for seven days or remove the request. A product already in a tracked draft links to that draft. The list never reserves goods or replaces your cart.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Purchases made through Folio are not reconciled automatically yet. Remove completed requests yourself. After an uncertain result, check your cart and drafts before acknowledging the previous action.', 'pc-wholesale-help'); ?></p>
            </div>
            <?php endif; ?>
            <h3><?php esc_html_e('Repeat a previous completed order', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('Open the order details and use the available repeat action. Current prices, availability and warehouse allocation are recalculated. To add only selected products without clearing the cart, repeat them from a Folio document.', 'pc-wholesale-help'); ?></p>
        </section>

        <section class="pc-help-section" id="oformlennia">
            <p><?php esc_html_e('Before checkout, you can sign in. Without signing in, a new account is created using the order email, or the order is linked to the existing account for that email. This does not sign you in or change an existing profile. For wholesale prices and terms, sign in before ordering. After a new account is created, check your email to set a password; if sending fails, use password recovery.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Email is required for every order. With store pickup, street, city, region and postcode are not required. Switching back to delivery restores its address requirements.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-section__heading"><span>09</span><div><h2><?php esc_html_e('Complete checkout', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Check contact details, recipient, delivery, payment, products, quantities and totals before confirming.', 'pc-wholesale-help'); ?></p></div></div>
            <ol class="pc-help-steps">
                <?php pc_wholesale_help_step('1', __('Open checkout', 'pc-wholesale-help'), __('Go from the reviewed cart to checkout.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('2', __('Complete delivery', 'pc-wholesale-help'), __('For Nova Poshta, enter the mobile number of the person receiving the parcel (0XX XXX XX XX or +380 XX XXX XX XX) and choose a branch, parcel locker or courier address. If you select a different recipient, enter their number in the shipping details.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('3', __('Add a note for the manager', 'pc-wholesale-help'), __('If needed, enter an order note. Its first 30 characters are also passed to the Folio document; the complete note remains in the site order.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('4', __('Choose payment', 'pc-wholesale-help'), __('Select one of the methods available for your account.', 'pc-wholesale-help')); ?>
                <?php pc_wholesale_help_step('5', __('Confirm once', 'pc-wholesale-help'), __('Wait for Folio to finish. If your saved order needs review, give the manager its number. Do not place it again.', 'pc-wholesale-help')); ?>
            </ol>
            <p><?php esc_html_e('For a Nova Poshta branch or locker, select the city and point. For a courier, enter the street and building. Agree to the store terms, then select Continue to card payment to pay by card.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('After changing delivery, wait until “Updating total…” disappears. Check the total and press the order button once. If the update fails, select “Update total” to recalculate without placing an order.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-card" id="np-parcels">
                <h3><?php esc_html_e('Several Nova Poshta parcels', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('For Nova Poshta delivery, enter one recipient and one destination for all parcels. Confirm the whole cart once. Parcels from different stores may arrive on different days.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Check the estimated rate for each parcel before the store contribution. The amount due to Nova Poshta is your share of delivery for all parcels. The estimated total with delivery includes the goods and your share.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('For example, with rates of 80 and 90 UAH and a store contribution of 50 UAH, you pay about 120 UAH for delivery. With goods worth 1,000 UAH, the estimate is 1,120 UAH before any money transfer fees.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Select the destination city to calculate delivery. If a rate is unavailable, Nova Poshta will determine the cost. Delivery may still be chargeable. You can continue if there are no other errors.', 'pc-wholesale-help'); ?></p>
                <a class="pc-help-inline-action" href="#checkout-cod"><?php esc_html_e('When is payment on receipt available?', 'pc-wholesale-help'); ?></a>
            </div>
            <p><?php esc_html_e('Nova Poshta delivery is paid separately to the carrier, not with the goods. Free delivery covers only the base tariff under your delivery policy; insurance and extras remain payable. Free store pickup is offered for goods allocated to one warehouse. Wait for confirmation before visiting.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The Nova Poshta label shows your customer profile threshold. Above that goods total, the store covers the base tariff. Pickup names the warehouse holding your goods, not your address city. Address delivery costs more than branch delivery; choose a branch in the delivery type selector to avoid the courier surcharge.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-card" id="checkout-cod">
                <h3><?php esc_html_e('Payment on receipt (Nova Poshta)', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('For payment on receipt with multiple parcels, choose a Nova Poshta branch or parcel locker. This option is unavailable for courier delivery of multiple parcels, store pickup and customer-provided TTNs. Wait for the total to update. If your customer group or shipment does not qualify, choose another payment method.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('If you choose payment on receipt, check the goods amount for each parcel at checkout. For example, for goods worth 1,000 UAH, you might pay 600 UAH when you collect the Kyiv parcel and 400 UAH when you collect the Odesa parcel.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Submit the order once. If you are signed in, look for the original order number in My orders. If you checked out without signing in, look for it on the confirmation page.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('The order confirmation and Folio documents do not prove payment or TTN creation. The amount due on a TTN does not confirm that the store received the money. The manager checks each amount before dispatch. Delivery and transfer fees are calculated separately for each parcel under the agreed terms.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Collecting or refusing one parcel does not settle the entire order. If a TTN amount differs from what you agreed, contact the manager before paying and provide the order and TTN numbers.', 'pc-wholesale-help'); ?></p>
                <p><strong><?php esc_html_e('No confirmation? Do not pay online or place the order again. Check My orders if you can. Ask the store to check whether the order was received. Give the order number if available, or the approximate time and amount.', 'pc-wholesale-help'); ?></strong></p>
            </div>
            <p><?php esc_html_e('After WayForPay, the website shows payment confirmation or a waiting message. If money was charged but confirmation is pending, refresh the page later and check My orders. Do not pay again; contact the manager if the status does not update.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If WayForPay is temporarily unavailable, the site explains the problem and stops automatic redirects to payment. Choose another available method or contact the manager. An existing order is saved. If money was charged, do not pay again; ask the manager to check the payment. Refresh checkout after the service recovers.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('For a Folio invoice, use the recipient and IBAN on the latest invoice. They can differ from the WooCommerce order email, QR code or contacts page. If the details differ for the same order, check with your manager before paying. Previously sent emails and downloaded files do not update automatically.', 'pc-wholesale-help'); ?></p>
            <h3 id="bank-transfer"><?php esc_html_e('How to continue a bank transfer', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('Open the main order from the email or choose Continue payment in My orders. After a password reset, sign in with the new password if asked. Use the total and reference of the main order once. Warehouse records do not confirm payment. If you see Review and confirm, check the request first. If details are missing or different, ask your manager before paying.', 'pc-wholesale-help'); ?></p>
            <?php pc_wholesale_help_image('bank-transfer-step.png', __('How to continue a bank transfer', 'pc-wholesale-help'), __('How to continue a bank transfer', 'pc-wholesale-help')); ?>
            <p><?php esc_html_e('For an unpaid bank-transfer order in UAH, the order result page and My account show a bank QR with the amount and order number. Scan it inside your banking app, or use Open banking app on the same phone. Camera links depend on your bank and phone settings. Check the details before confirming. If you have already paid, do not pay again: the manager must confirm receipt of the funds.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-card" id="np-address-book">
                <h3><?php esc_html_e('Nova Poshta delivery addresses', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('In My account → Addresses, choose Add address. Enter a store label, first and last name and phone. Select the city and branch or parcel locker from the lists, or enter a courier address. Tick Use by default for new orders and save.', 'pc-wholesale-help'); ?></p>
                <?php pc_wholesale_help_image('np-address-book.png', __('Nova Poshta delivery addresses', 'pc-wholesale-help'), __('At checkout or when confirming an order, choose Nova Poshta, check the selected recipient and switch stores if needed. You can also add or edit an address here. The manager sees the same book. Changes do not update earlier orders.', 'pc-wholesale-help')); ?>
                <a href="<?php echo esc_url(wc_get_account_endpoint_url('edit-address')); ?>"><?php esc_html_e('Nova Poshta delivery addresses', 'pc-wholesale-help'); ?></a>
            </div>
            <div class="pc-help-card" id="np-point-limits">
                <h3><?php esc_html_e('Nova Poshta point restrictions', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('Choose a city and delivery type, then search by point number or address. Use Load more points to continue beyond the first results, even if the current page has no points of your chosen type.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Enter 10 or №10 to find point 10. The exact number comes first on each page, followed by numbers starting with 10. To look up a house number, include the street name.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Open Point restrictions and hours below the selected address to see weight, dimensions, declared value and the weekly schedule. Check any missing or zero limit with the manager. Only available points can be selected.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('When you place the order, the shop checks the city, point and delivery type again with Nova Poshta. If the point is no longer available, select another one. If the directory is temporarily unavailable, keep your selection and try again later. A missing price estimate alone does not prevent checkout.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Directory data may be up to 15 minutes old. The card does not check whether your packed order fits. Confirm boxes, actual and volumetric weight, access and goods restrictions with the manager. If loading fails, retry; do not treat the missing card as permission to ship.', 'pc-wholesale-help'); ?></p>
            </div>
            <div class="pc-help-card" id="customer-ttn">
                <h3><?php esc_html_e('Ship using your existing Nova Poshta TTN', 'pc-wholesale-help'); ?></h3>
                <p><?php esc_html_e('Order emails to you and the store show the delivery method and your TTNs by warehouse before the products. For split orders, inherited shipping details are explicitly marked as covering all warehouses of the original order.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Regular checkout offers Nova Poshta and available store pickup only. To use your own TTN, contact the manager. Previously saved TTNs and their review status remain in your orders.', 'pc-wholesale-help'); ?></p>
                <p><?php esc_html_e('Delivery is 0 UAH in this order; carrier charges are paid under your TTN. Pay for our goods separately. The warehouse reviews the shipment before dispatch. You can see the numbers in your order; contact the manager for corrections. Uploading QR images or PDF labels is not available yet.', 'pc-wholesale-help'); ?></p>
            </div>
            <a class="pc-help-inline-action" href="<?php echo esc_url($checkout_url); ?>"><?php esc_html_e('Go to checkout', 'pc-wholesale-help'); ?> →</a>
        </section>

        <section class="pc-help-section" id="rozpodil">
            <div class="pc-help-section__heading"><span>10</span><div><h2><?php esc_html_e('Why an order may be split', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Folio creates warehouse documents separately. One WooCommerce cart may therefore become several linked orders, invoices or shipments.', 'pc-wholesale-help'); ?></p></div></div>
            <a class="pc-help-inline-action" href="#np-parcels"><?php esc_html_e('Several Nova Poshta parcels', 'pc-wholesale-help'); ?></a>
            <div class="pc-help-grid pc-help-grid--three">
                <div class="pc-help-card"><h3><?php esc_html_e('One warehouse', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('One order and one Folio document remain.', 'pc-wholesale-help'); ?></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Several warehouses', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('Linked child orders appear for individual warehouses and may be shipped separately.', 'pc-wholesale-help'); ?></p></div>
                <div class="pc-help-card"><h3><?php esc_html_e('Stock shortage', 'pc-wholesale-help'); ?></h3><p><?php esc_html_e('The available part may be processed while the missing part waits for a manager review.', 'pc-wholesale-help'); ?></p></div>
            </div>
            <div class="pc-help-note"><strong><?php esc_html_e('Do not pay linked child orders separately', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('unless a manager clearly asks you to do so.', 'pc-wholesale-help'); ?></div>
        </section>

        <section class="pc-help-section" id="assortment-report">
            <h2><?php esc_html_e('Assortment report', 'pc-order-import-export'); ?></h2>
            <p><?php esc_html_e('Choose a period and compare with your current price group or the whole network, including retail. The group uses Folio customers linked to website accounts with that role. The report ranks catalogue items by the number of other buyers with positive purchases after returns. Enter quantities on the current page to create an ordinary draft.', 'pc-order-import-export'); ?></p>
            <p><?php esc_html_e('Turnover shares use all shipments less returns in the selected scope and period. Download the full Excel report, or ask your manager to email it as an attachment.', 'pc-order-import-export'); ?></p>
            <?php pc_wholesale_help_image('assortment-report-uk.png', __('Assortment report', 'pc-order-import-export'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
        </section>

        <section class="pc-help-section" id="email-mailings">
            <h2><?php esc_html_e('News and price lists by email', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('You can ask your manager to stop all mailings, including waiting-list alerts. You will still receive order and account emails.', 'pc-order-import-export'); ?></p>
            <p><?php esc_html_e('Your manager may email a message, a full price list or a mini price list for a new arrival. The Excel file uses your price conditions on the site. Prices and stock are captured when the mailing is prepared; check current availability before ordering. Reply to the email to contact the sending manager. In My Account → Account details → News and price lists you can decline these mailings and save changes. Order and confirmation emails remain enabled.', 'pc-wholesale-help'); ?></p>
        </section>

        <section class="pc-help-section" id="customer-confirmation">
            <p><?php esc_html_e('A manager may reserve goods that are awaiting transfer to the shipping warehouse in a separate order. Such an order is on hold and explicitly marked as not ready for picking. You may review and confirm it, but confirmation does not mean the transfer or shipment has happened. Your manager will confirm readiness separately.', 'pc-wholesale-help'); ?></p>
            <h2><?php esc_html_e('Confirm an order prepared by a manager', 'pc-wholesale-help'); ?></h2>
            <p><?php esc_html_e('The manager can prepare delivery for your order without changing your profile. After separately creating a Nova Poshta waybill, the manager can email its number and tracking link to the email on your order. Different warehouses may have different waybills. A created waybill does not yet confirm physical dispatch. Automatic Telegram delivery notices are not enabled.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The manager can combine selected accounts from different warehouses into one confirmation. Its Excel file has one worksheet without photos, with source account numbers, dates, warehouses and a common total. Payment details may be included. Agree the payable amount with the manager, taking previous payments into account. Original accounts remain separate; an email reply does not automatically confirm the request on the website.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If payment details in an earlier combined confirmation are hidden because they changed or could not be verified, ask the manager for an updated confirmation before paying. Do not use an earlier email or file.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The manager can email an Excel copy for review together with the confirmation link. Check the products, quantities, prices and document totals; linked Folio documents are on separate sheets. Reply to the email with agreement or corrections, or open the link to choose delivery and confirm on the website. Replying by email or editing the file does not automatically confirm or change the website order.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('The manager may request confirmation separately for reserved parts of your order by warehouse. Unavailable quantities stay separate and are not ready for assembly. Review the products in each confirmation request.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Open the link sent by your manager, or Review and confirm order in your order details. Sign in with the account that owns the order. Review the products, quantities, prices and linked Folio accounts. Choose delivery and payment preferences, enter recipient, phone and city/branch/address or pickup location, then tick the review checkbox and confirm.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Use saved customer details to choose your profile address or details from one of your orders. Check the recipient, phone and destination, or select Enter other details. These fields support browser autofill. Your changes are saved with this confirmation and do not overwrite your profile. After you confirm, your managers are notified and can review your choices.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('For Nova Poshta, choose a city from the list, then a branch, parcel locker or courier address. Click Calculate delivery. You will see the parcel count, carrier estimate, store contribution and your share. Changing the destination requires a new calculation. The estimate is saved for the manager and does not change the order total or create a shipment. Packaging and final charges are checked by the manager.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Your choices are saved for the manager. This confirmation does not charge you, change Folio documents or start shipment. Delivery availability and cost are agreed separately. If the order changes, ask the manager to send its updated version for confirmation.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(wc_get_page_permalink('myaccount')); ?>"><?php esc_html_e('Open my account', 'pc-wholesale-help'); ?> →</a>
        </section>

        <section class="pc-help-section" id="balans">
            <div class="pc-help-section__heading"><span>11</span><div><h2><?php esc_html_e('View the customer balance', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Choose a start date or all time, generate the report, then export XLSX or print it if needed.', 'pc-wholesale-help'); ?></p></div></div>
            <p><?php esc_html_e('The report may show opening balance, invoices, payments, total debt, overdue amount, prepayment and the amount due now. The table below explains each operation and the balance before and after it.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('Preorder invoices reserve the outstanding amount of active, non-accounted PRD invoices with operation *РАЗОВАЯ from the last six calendar months. The balance lists these invoices separately and includes them in the amount payable. Payment markers do not change this reserve. Older preorders must be recreated by the manager. In Folio documents, select Preorder invoices to view them.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('In the XLSX export, preorder invoices and their total also appear below the movements on the main sheet. A separate invoice sheet is included for working with the data.', 'pc-wholesale-help'); ?></p>
            <?php if ($folio_available): ?>
                <a class="pc-help-inline-action" href="<?php echo esc_url($balance_url); ?>"><?php esc_html_e('Open customer balance', 'pc-wholesale-help'); ?> →</a>
            <?php endif; ?>
        </section>

        <section class="pc-help-section" id="partner-catalog">
            <h2><?php esc_html_e('Data and photos for your website', 'pc-wholesale-help'); ?></h2>
            <div class="pc-help-downloads">
                <a href="<?php echo esc_url(add_query_arg('pcoe_catalog','1',wc_get_page_permalink('myaccount'))); ?>"><?php esc_html_e('Open product export', 'pc-wholesale-help'); ?></a>
                <a href="<?php echo esc_url(plugins_url('pc-order-import-export/assets/partner-catalog-guide-uk.pdf')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Short guide (PDF, Ukrainian)', 'pc-wholesale-help'); ?></a>
            </div>
            <h3 id="partner-catalog-selection"><?php esc_html_e('How to select products', 'pc-wholesale-help'); ?></h3>
            <ol>
                <li><?php esc_html_e('Sign in to your wholesale account and open Data and photos for your website. If this menu is missing, ask your manager to check your access.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Choose a category with subcategories, a brand or SKUs, one per line. Filters work together: a SKU outside the chosen category or brand is excluded. Select up to 500 products.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('You can upload CSV/XLSX up to 5 MB instead of typing SKUs. Use column A of the first sheet, with an optional SKU or Артикул header and no formulas. Uploading replaces the typed list.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Select Save and preview. Check the total count, purchase and retail prices, stock and excluded SKUs. Only the first 25 products are displayed; files contain the entire selection. Saving pauses the Prom link until you review and enable it again.', 'pc-wholesale-help'); ?></li>
            </ol>
            <h3 id="partner-catalog-files"><?php esc_html_e('Which file to choose', 'pc-wholesale-help'); ?></h3>
            <ol>
                <li><?php esc_html_e('Download Excel / Download CSV: a flat table with SKU, barcode, names, descriptions, category path, unit, pack quantity, purchase and retail prices, stock, public attributes and full-size photo links. Keep this purchase-price file for your own work; do not publish it.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('CSV for WooCommerce / XML for Prom: import formats with retail prices only. These are the normal retail prices saved on our site; your own markup is not configured here. First test a few products, map categories and check images, prices and availability in your shop.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Download photos (ZIP): up to 100 images, grouped by product. Read manifest.csv inside: it lists saved and missing images. Limits are 5 MB per image, 50 MB in total and limited preparation time. For a larger selection, use photo links from Excel/CSV or smaller archives. Prom XML contains up to 10 photos per product.', 'pc-wholesale-help'); ?></li>
            </ol>
            <p><?php esc_html_e('You can select the same brands as on the storefront. Prom and SalesDrive export those brand names. Variations use the parent product’s brands. If no brand is shown, the XML omits the vendor field.', 'pc-wholesale-help'); ?></p>
            <h3 id="partner-catalog-prom"><?php esc_html_e('How to connect Prom', 'pc-wholesale-help'); ?></h3>
            <ol>
                <li><?php esc_html_e('After reviewing the selection, tick the price confirmation and select Enable Prom link. Copy the personal XML link into the import settings of your Prom shop. Share it only with your import service, not on public pages.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Start with a small test import. For later updates, select prices and availability if you want to keep descriptions you edited in Prom. Product IDs remain stable. Do not automatically delete products just because you changed the selection.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Set the import schedule in Prom. Our snapshot refreshes on request at intervals of at least 10 minutes; its timestamp is shown in UTC. Stock comes from the website price-list data for Kyiv and Odesa and is not a promise of real-time availability. Unknown stock is not marked available. Exports do not create orders, reserves or shipments.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Pause link stops access. Replace link invalidates the previous address; paste the new address into Prom. Saving any selection pauses the link and requires a new review and enable action. If a request fails, keep your previous imported catalogue.', 'pc-wholesale-help'); ?></li>
            </ol>
            <h3 id="partner-catalog-errors"><?php esc_html_e('If products or photos are missing', 'pc-wholesale-help'); ?></h3>
            <ol>
                <li><?php esc_html_e('No products or some SKUs missing: check exact website SKUs and the combined category/brand filters. Hidden or unpublished products are not exported. More than 500 products: narrow the selection; the system does not silently truncate it.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Missing images: check manifest.csv, then use photo links or export fewer products. Missing pack quantity: the rest of the file can still be used; ask your manager for packaging. Missing retail price prevents a Prom export and needs the manager to check the product.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Link unavailable: check that it is enabled and that Prom has the latest address. If export still fails, retry later or send the manager the time, format, affected SKUs and a screenshot. Do not send your personal XML link in public messages.', 'pc-wholesale-help'); ?></li>
            </ol>
        </section>
        <section class="pc-help-section" id="crm-catalog">
            <h2><?php esc_html_e('Purchase price feed for CRM / SalesDrive', 'pc-wholesale-help'); ?></h2>
            <ol>
                <li><?php esc_html_e('In Data and photos for your website, open Purchase price feed for CRM / SalesDrive. Select several brands and the Kyiv or Odesa group. Warehouse composition comes from the shared site settings for all customers. This export reads existing website data and does not run another Folio synchronization. The retail Prom selection is separate.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Select Prepare CRM file. You may close the page while it is prepared in the background. Select Refresh CRM status to read the latest progress and see the download button when the file is ready. The limit is 30,000 catalogue records or 30 MB, not 500 products. If preparation fails, no partial file is published; correct the issue and select Prepare CRM file again.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Review the first ten products and download CRM XML for review. You can download it while your CRM link is paused. It contains your purchase prices, stock, SKUs, EAN when present, descriptions, public attributes and image URLs. Unknown stock is exported as zero. A product without a purchase price stays in the file with its available details. Its purchase price fields are omitted. The retail_price field contains the regular retail price when available. Data is read from the website, not directly from Folio in real time.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Tick the authorization to share purchase prices, then select Enable CRM link. The personal URL works without signing in and remains the same during normal updates. Do not publish it or replace your retail Prom URL with it. Anyone with this URL can read these purchase prices.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('In SalesDrive, use the supplier XML import with blocks offers / offer. Match vendorCode to SKU, barcode to EAN, quantity_in_stock to quantity, and purchase_price (or price) to purchase cost. These are not your selling prices. Test the mapping with a small selection and keep supplier stock separate from your own inventory. Import into a real SalesDrive account still needs verification.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Configure the read schedule in your CRM. Enabled snapshots refresh about every 30 minutes when the website scheduler runs. Preparation may take longer when the website scheduler is delayed. A previous complete file can be served during refresh for at most two hours; afterwards the service returns an error rather than an empty or outdated catalogue. Keep the previous import if a request fails.', 'pc-wholesale-help'); ?></li>
                <li><?php esc_html_e('Saving brands or warehouses pauses the link until you review and enable it again. Pause CRM link stops access. Replace CRM link invalidates the old address; update it in your CRM. Exports do not create orders, reserves, payments or shipments.', 'pc-wholesale-help'); ?></li>
            </ol>
            <p><?php esc_html_e('You can select the same brands as on the storefront. Prom and SalesDrive export those brand names. Variations use the parent product’s brands. If no brand is shown, the XML omits the vendor field.', 'pc-wholesale-help'); ?></p>
            <a class="pc-help-inline-action" href="<?php echo esc_url(add_query_arg('pcoe_catalog','1',wc_get_page_permalink('myaccount')).'#pcoe-crm-catalog'); ?>"><?php esc_html_e('Open CRM export', 'pc-wholesale-help'); ?></a>
        </section>
        <section class="pc-help-section" id="folio">
            <div class="pc-help-section__heading"><span>12</span><div><h2><?php esc_html_e('View and repeat Folio documents', 'pc-wholesale-help'); ?></h2><p><?php esc_html_e('Choose a period and document types, then open an invoice, expense invoice or payment for details.', 'pc-wholesale-help'); ?></p></div></div>
            <h3 id="folio-search"><?php esc_html_e('Find and open a document', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('Choose the dates and document types, then select Show documents. Match the number, date, amount and warehouse, and select View. Scroll the table sideways if the action is not visible. Expand the period if the list is empty.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If a Folio document has a later date, include that date in the document period. Viewing documents does not change their dates or the balance calculation.', 'pc-wholesale-help'); ?></p>
            <h3 id="folio-repeat"><?php esc_html_e('Repeat selected products', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('From an invoice or expense invoice, select the products you need and add them to the current cart or save them as a new draft. The current cart is not cleared in this workflow.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('WFP at the start of a new Folio invoice information field means the website verified its WayForPay payment. This marker is not a separate Folio payment document and does not itself change the accounting balance. Existing invoices are not relabelled automatically.', 'pc-wholesale-help'); ?></p>
            <h3 id="folio-invoice"><?php esc_html_e('Download an expense invoice or a payment invoice', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('Open an expense invoice. Under Document and format choose Expense invoice PDF or Expense invoice XLSX for an unsigned copy of the shipment. Select Download file. Only Excel includes current verified barcodes. Missing barcodes stay blank.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('For several shipments, ask your manager for one payment invoice in Excel. The first sheet shows bank details and all products, their quantities, prices and amounts. The second shows each original line with its expense invoice number, date and warehouse. Check earlier payments before paying.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('For payment, open an invoice or expense invoice and select Payment invoice XLSX. The file shows the full historical amount. Check your balance for partial payments. Payments and returns are excluded. Exporting does not change Folio.', 'pc-wholesale-help'); ?></p>
            <h3 id="folio-invoice-email"><?php esc_html_e('Email the selected file', 'pc-wholesale-help'); ?></h3>
            <p><?php esc_html_e('Check the file and recipient. You can change your profile email for this message only. Select Send by email and confirm. Check Email history, your inbox and spam folder before retrying. Acceptance by the mail service does not confirm delivery.', 'pc-wholesale-help'); ?></p>
            <p><?php esc_html_e('If the section and your Folio customer name are visible but loading reports a permission error, refresh the page once. If it happens again, tell the manager your login and the time of the error.', 'pc-wholesale-help'); ?></p>
            <div class="pc-help-warning"><strong><?php esc_html_e('Historical prices are for reference only.', 'pc-wholesale-help'); ?></strong> <?php esc_html_e('The new cart always uses current prices, availability and allocation. Payments and returns cannot be repeated as an order.', 'pc-wholesale-help'); ?></div>
            <?php if ($folio_available): ?>
                <a class="pc-help-inline-action" href="<?php echo esc_url($documents_url); ?>"><?php esc_html_e('Open Folio documents', 'pc-wholesale-help'); ?> →</a>
            <?php endif; ?>
        </section>

        <p><?php esc_html_e('The site footer links to the catalogue and your account, and to this guide when you are signed in as a wholesale customer. It also contains purchase terms, payment and delivery, refunds, and seller contacts.', 'pc-wholesale-help'); ?></p>
        <p><?php esc_html_e('Open Cooperation in the site footer and choose For makers to see materials and individual cooperation terms. The list opens with a click or with Enter or Space on the keyboard.', 'pc-wholesale-help'); ?></p>
        <?php pc_wholesale_help_image('site-footer-cooperation-mobile-2026-11-05.png', __('Footer links on a phone', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
        <p><?php esc_html_e('Information pages use a comfortable text width and clear spacing, including on a phone. If a page cannot be found, use the catalogue link to continue browsing products.', 'pc-wholesale-help'); ?></p>
        <?php pc_wholesale_help_image('ordinary-page-mobile-2026-10-21.jpg', __('Information page on a phone', 'pc-wholesale-help'), __('Click the image to enlarge it.', 'pc-wholesale-help')); ?>
        <footer class="pc-help-footer">
            <div><strong><?php esc_html_e('Need help?', 'pc-wholesale-help'); ?></strong><p><?php esc_html_e('Tell the wholesale manager your WooCommerce order number and what you expected to see. Never send your password or bank card details.', 'pc-wholesale-help'); ?></p></div>
            <a href="#pochatok"><?php esc_html_e('Back to top', 'pc-wholesale-help'); ?> ↑</a>
        </footer>
        <?php do_action('pc_wholesale_help_after_sections'); ?>
    </article>
    <?php
}
add_action('woocommerce_account_' . PC_WHOLESALE_HELP_ENDPOINT . '_endpoint', 'pc_wholesale_help_render_endpoint');
