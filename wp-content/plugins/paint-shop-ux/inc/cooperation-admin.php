<?php
/** WooCommerce administration only. One form per slot keeps unrelated settings intact. */
defined('ABSPATH') || exit;

final class PSU_Cooperation_Admin {
    private const CAP = 'manage_woocommerce';
    private const SLUG = 'psu-cooperation';
    private const TAXONOMIES = ['categories' => 'product_cat', 'brands' => 'product_brand'];

    public static function boot(): void {
        add_action('admin_menu', static function () {
            $title = __('Cooperation', 'paint-shop-ux');
            add_submenu_page('woocommerce', $title, $title, self::CAP, self::SLUG, [self::class, 'page']);
        }, 60);
        add_action('admin_post_psu_cooperation_save', [self::class, 'save']);
        add_action('wp_ajax_psu_cooperation_terms', [self::class, 'search']);
    }

    private static function authorize(): void {
        if (!current_user_can(self::CAP)) wp_die(esc_html__('Access denied.', 'paint-shop-ux'), '', ['response' => 403]);
    }

    private static function url(string $key): string {
        return add_query_arg(['page' => self::SLUG, 'offer' => $key], admin_url('admin.php'));
    }

    /** Reject malformed or incomplete submissions before replacing an active slot. */
    public static function validate(string $key, array $post) {
        $invalid = new WP_Error('invalid', __('Check the page, categories and brands. Settings were not saved.', 'paint-shop-ux'));
        if (!in_array($key, PSU_Cooperation::KEYS, true) || ($post['complete'] ?? '') !== '1') return $invalid;
        $rule = [];
        foreach (['enabled', 'category', 'product', 'guest', 'retail', 'wholesale', 'guest_form'] as $name) {
            if (isset($post[$name]) && $post[$name] !== '1') return $invalid;
            $rule[$name] = isset($post[$name]) && ($name !== 'guest_form' || $key === 'makers');
        }
        foreach (['label' => 60, 'intro' => 120] as $name => $limit) {
            if (!is_string($post[$name] ?? null)) return $invalid;
            $rule[$name] = sanitize_text_field($post[$name]);
            if (mb_strlen($rule[$name]) > $limit) return $invalid;
        }
        if (!is_string($post['page_id'] ?? null) || !ctype_digit($post['page_id'])) return $invalid;
        $rule['page'] = (int) $post['page_id'];
        if ($rule['page'] && PSU_Cooperation::page_url($rule['page']) === '') return $invalid;
        foreach (self::TAXONOMIES as $name => $taxonomy) {
            $ids = $post[$name] ?? [];
            if (!is_array($ids) || count($ids) > 100) return $invalid;
            foreach ($ids as $id) {
                if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) return $invalid;
            }
            $rule[$name] = array_values(array_unique(array_map('intval', $ids)));
            if (!$rule[$name]) continue;
            $valid = get_terms(['taxonomy' => $taxonomy, 'include' => $rule[$name], 'fields' => 'ids',
                'hide_empty' => false, 'hierarchical' => false]);
            if (!is_array($valid) || array_diff($rule[$name], $valid)) return $invalid;
        }
        if ($rule['brands']) $rule['category'] = false;
        if ($rule['enabled'] && (!$rule['page'] || !$rule['categories'] || (!$rule['category'] && !$rule['product'])
            || (!$rule['guest'] && !$rule['retail'] && !$rule['wholesale']))) {
            return new WP_Error('incomplete', __('To enable a link, select a published page, at least one category, a placement and an audience.', 'paint-shop-ux'));
        }
        return $rule;
    }

    public static function save(): void {
        self::authorize();
        $post = wp_unslash($_POST);
        $key = is_string($post['offer'] ?? null) ? $post['offer'] : '';
        check_admin_referer('psu_cooperation_save_' . $key);
        $rule = self::validate($key, $post);
        if (is_wp_error($rule)) wp_die(esc_html($rule->get_error_message()), '', ['back_link' => true, 'response' => 400]);
        $saved = (array) get_option(PSU_Cooperation::OPTION, []);
        $saved[$key] = $rule;
        update_option(PSU_Cooperation::OPTION, $saved, false);
        if ((get_option(PSU_Cooperation::OPTION, [])[$key] ?? null) !== $rule) {
            wp_die(esc_html__('Could not save the offer.', 'paint-shop-ux'), '', ['response' => 500]);
        }
        wp_safe_redirect(add_query_arg('saved', '1', self::url($key)));
        exit;
    }

    private static function term_name(WP_Term $term): string {
        $parts = [$term->name];
        if ($term->taxonomy === 'product_cat') {
            foreach (get_ancestors($term->term_id, 'product_cat', 'taxonomy') as $id) {
                $parent = get_term($id, 'product_cat');
                if ($parent instanceof WP_Term) array_unshift($parts, $parent->name);
            }
        }
        return html_entity_decode(implode(' › ', $parts), ENT_QUOTES, 'UTF-8') . ' (#' . $term->term_id . ')';
    }

    public static function search(): void {
        self::authorize();
        check_ajax_referer('psu_cooperation_terms', 'security');
        $field = is_string($_GET['field'] ?? null) ? $_GET['field'] : '';
        $query = is_string($_GET['q'] ?? null) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
        if (!isset(self::TAXONOMIES[$field]) || mb_strlen($query) > 80
            || (ctype_digit($query) ? (int) $query < 1 : mb_strlen($query) < 2)) wp_send_json_error([], 400);
        $args = ['taxonomy' => self::TAXONOMIES[$field], 'hide_empty' => false, 'hierarchical' => false,
            'orderby' => 'name', 'number' => 25, 'update_term_meta_cache' => false];
        if (ctype_digit($query)) $args['include'] = [(int) $query];
        else $args['search'] = $query;
        $terms = get_terms($args);
        if (!is_array($terms)) wp_send_json_error([], 500);
        $items = [];
        foreach ($terms as $term) $items[] = ['id' => $term->term_id, 'name' => self::term_name($term)];
        wp_send_json_success($items);
    }

    private static function picker(string $name, array $selected, string $title, string $help): void {
        $taxonomy = self::TAXONOMIES[$name];
        ?>
        <tr><th scope="row"><label for="psu-<?php echo esc_attr($name); ?>"><?php echo esc_html($title); ?></label></th>
        <td data-psu-picker="<?php echo esc_attr($name); ?>">
            <p class="description"><?php echo esc_html($help); ?></p>
            <ul data-selected>
            <?php foreach ($selected as $id) :
                $term = get_term($id, $taxonomy);
                $text = $term instanceof WP_Term ? self::term_name($term) : sprintf(__('Missing term #%d. Uncheck to remove.', 'paint-shop-ux'), $id);
                ?>
                <li><label><input type="checkbox" checked name="<?php echo esc_attr($name); ?>[]" value="<?php echo (int) $id; ?>"> <?php echo esc_html($text); ?></label></li>
            <?php endforeach; ?>
            </ul>
            <input id="psu-<?php echo esc_attr($name); ?>" class="regular-text" type="search" autocomplete="off" maxlength="80"
                placeholder="<?php esc_attr_e('Find by name, slug or ID', 'paint-shop-ux'); ?>">
            <p class="description" aria-live="polite"></p><ul data-results></ul>
        </td></tr>
        <?php
    }

    private static function stats(string $key): void {
        $today = current_datetime()->setTime(0, 0);
        $end = $today->modify('+1 day');
        $rows = [];
        foreach ([7, 30] as $days) {
            $counts = apply_filters('pcoe_cooperation_counts', [], $key, $end->modify("-$days days")->getTimestamp(), $end->getTimestamp());
            if ($counts) $rows[$days] = $counts;
        }
        if (!$rows) return;
        ?>
        <h2><?php esc_html_e('Link activity with analytics consent', 'paint-shop-ux'); ?></h2>
        <table class="widefat striped"><thead><tr>
            <th><?php esc_html_e('Period through today', 'paint-shop-ux'); ?></th>
            <th><?php esc_html_e('Category impressions', 'paint-shop-ux'); ?></th>
            <th><?php esc_html_e('Category clicks', 'paint-shop-ux'); ?></th>
            <th><?php esc_html_e('Product impressions', 'paint-shop-ux'); ?></th>
            <th><?php esc_html_e('Product clicks', 'paint-shop-ux'); ?></th>
        </tr></thead><tbody>
            <?php foreach ($rows as $days => $counts) : ?>
            <tr><th scope="row"><?php echo esc_html(sprintf(__('%d days', 'paint-shop-ux'), $days)); ?></th>
            <?php foreach (['category_view', 'category_click', 'product_view', 'product_click'] as $name) : ?>
                <td><?php echo (int) ($counts[$name] ?? 0); ?></td>
            <?php endforeach; ?></tr>
            <?php endforeach; ?>
        </tbody></table>
        <?php
    }

    public static function page(): void {
        self::authorize();
        $key = in_array($_GET['offer'] ?? '', PSU_Cooperation::KEYS, true) ? $_GET['offer'] : 'makers';
        $rule = PSU_Cooperation::settings($key);
        $tabs = [
            'makers' => __('For makers', 'paint-shop-ux'),
            'schools' => PSU_Cooperation::default_label('schools'),
            'wholesale' => PSU_Cooperation::default_label('wholesale'),
            'promotions' => PSU_Cooperation::default_label('promotions'),
        ];
        $asset = 'assets/cooperation-admin.js';
        wp_enqueue_script('psu-cooperation-admin', plugins_url($asset, dirname(__DIR__) . '/paint-shop-ux.php'), [],
            (string) filemtime(dirname(__DIR__) . '/' . $asset), true);
        wp_localize_script('psu-cooperation-admin', 'psuCooperationAdmin', [
            'security' => wp_create_nonce('psu_cooperation_terms'),
            'searching' => __('Searching…', 'paint-shop-ux'),
            'empty' => __('No matches found.', 'paint-shop-ux'),
            'more' => __('First 25 matches. Refine your search to see others.', 'paint-shop-ux'),
            'error' => __('Search failed. Reload the page and try again.', 'paint-shop-ux'),
        ]);
        $pages = get_pages(['post_status' => 'publish', 'hierarchical' => false, 'sort_column' => 'post_title']);
        $checkbox = static function (string $name, string $text) use ($rule): void {
            echo '<label style="display:inline-block;margin:0 1em .5em 0"><input type="checkbox" name="' . esc_attr($name)
                . '" value="1" ' . checked(!empty($rule[$name]), true, false) . '> ' . esc_html($text) . '</label>';
        };
        ?>
        <div class="wrap" id="psu-cooperation">
        <h1><?php esc_html_e('Cooperation', 'paint-shop-ux'); ?></h1>
        <?php if (isset($_GET['saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Offer saved.', 'paint-shop-ux'); ?></p></div>
        <?php endif; ?>
        <p><?php esc_html_e('Only the first matching link appears, in tab order. These settings do not change the home banner or navigation.', 'paint-shop-ux'); ?></p>
        <nav class="nav-tab-wrapper">
        <?php foreach ($tabs as $id => $title) : ?>
            <a class="nav-tab<?php if ($id === $key) echo ' nav-tab-active'; ?>" href="<?php echo esc_url(self::url($id)); ?>"><?php echo esc_html($title); ?></a>
        <?php endforeach; ?>
        </nav>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="psu_cooperation_save">
            <input type="hidden" name="offer" value="<?php echo esc_attr($key); ?>">
            <?php wp_nonce_field('psu_cooperation_save_' . $key); ?>
            <table class="form-table"><tbody>
            <tr><th scope="row"><?php esc_html_e('Catalog link', 'paint-shop-ux'); ?></th><td>
                <?php $checkbox('enabled', __('Enable this link', 'paint-shop-ux')); ?>
            </td></tr>
            <tr><th scope="row"><label for="psu-page"><?php esc_html_e('Destination page', 'paint-shop-ux'); ?></label></th><td>
                <select id="psu-page" name="page_id" class="regular-text">
                <option value="0"><?php esc_html_e('Select a published page', 'paint-shop-ux'); ?></option>
                <?php foreach ($pages as $page) :
                    if ($page->post_password !== '') continue; ?>
                    <option value="<?php echo (int) $page->ID; ?>" <?php selected($rule['page'], $page->ID); ?>><?php echo esc_html($page->post_title . ' (#' . $page->ID . ')'); ?></option>
                <?php endforeach; ?>
                </select>
            </td></tr>
            <tr><th scope="row"><label for="psu-label"><?php esc_html_e('Link text', 'paint-shop-ux'); ?></label></th><td>
                <input class="regular-text" id="psu-label" name="label" maxlength="60" type="text"
                    placeholder="<?php echo esc_attr(PSU_Cooperation::default_label($key)); ?>" value="<?php echo esc_attr($rule['label']); ?>">
            </td></tr>
            <tr><th scope="row"><label for="psu-intro"><?php esc_html_e('Intro on desktop product pages', 'paint-shop-ux'); ?></label></th><td>
                <input class="large-text" id="psu-intro" name="intro" maxlength="120" type="text"
                    placeholder="<?php echo esc_attr(PSU_Cooperation::default_intro($key)); ?>" value="<?php echo esc_attr($rule['intro']); ?>">
                <p class="description"><?php esc_html_e('Leave the text fields blank for translated defaults. Custom text is shown in all languages.', 'paint-shop-ux'); ?></p>
            </td></tr>
            <tr><th scope="row"><?php esc_html_e('Show on', 'paint-shop-ux'); ?></th><td>
                <?php $checkbox('category', __('Category pages', 'paint-shop-ux'));
                $checkbox('product', __('Product pages', 'paint-shop-ux')); ?>
            </td></tr>
            <tr><th scope="row"><?php esc_html_e('Show to', 'paint-shop-ux'); ?></th><td>
                <?php $checkbox('guest', __('Guests', 'paint-shop-ux'));
                $checkbox('retail', __('Retail customers', 'paint-shop-ux'));
                $checkbox('wholesale', __('Wholesale customers', 'paint-shop-ux')); ?>
                <?php if ($key === 'makers') : ?>
                    <p class="description"><?php esc_html_e('Existing maker partners do not see this catalog link.', 'paint-shop-ux'); ?></p>
                <?php endif; ?>
            </td></tr>
            <?php self::picker('categories', $rule['categories'], __('Product categories', 'paint-shop-ux'),
                __('Choose up to 100 categories. Their subcategories are included automatically.', 'paint-shop-ux'));
            if (taxonomy_exists('product_brand') || $rule['brands']) self::picker('brands', $rule['brands'], __('Brands', 'paint-shop-ux'),
                __('Optional. Selecting brands limits this link to matching product pages in the chosen categories and turns off category placement.', 'paint-shop-ux')); ?>
            <?php if ($key === 'makers') : ?>
            <tr><th scope="row"><?php esc_html_e('Makers page', 'paint-shop-ux'); ?></th><td>
                <?php $checkbox('guest_form', __('Allow messages without registration on the makers page, independently of catalog links', 'paint-shop-ux')); ?>
            </td></tr>
            <?php endif; ?>
            </tbody></table>
            <input type="hidden" name="complete" value="1">
            <?php submit_button(); ?>
        </form>
        <?php self::stats($key); ?>
        </div>
        <?php
    }
}
