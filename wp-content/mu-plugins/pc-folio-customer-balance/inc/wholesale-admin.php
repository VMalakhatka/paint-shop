<?php
defined('ABSPATH') || exit;

add_action('admin_menu', static function (): void {
    add_submenu_page(
        function_exists('paint_core_lavka_admin_parent_slug') ? paint_core_lavka_admin_parent_slug() : 'woocommerce',
        __('Wholesale payment details', 'pc-folio-customer-balance'),
        __('Wholesale payment details', 'pc-folio-customer-balance'),
        'manage_options', 'pc-folio-wholesale-recipients', 'pc_folio_wholesale_admin'
    );
}, 60);

function pc_folio_wholesale_admin(): void {
    if (!current_user_can('manage_options')) return;
    $state = pc_folio_wholesale_read();
    echo '<div class="wrap"><h1>' . esc_html__('Wholesale payment details', 'pc-folio-customer-balance') . '</h1>';
    echo '<p>' . esc_html__('The default recipient is used for all customers on single and combined Folio payment invoices and confirmations with payment details. WooCommerce bank transfers and the contacts page have separate settings.', 'pc-folio-customer-balance') . '</p>';
    if (is_wp_error($state)) {
        echo '<div class="notice notice-error"><p>' . esc_html($state->get_error_message()) . '</p></div></div>';
        return;
    }
    if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>' . esc_html__('Settings saved.', 'pc-folio-customer-balance') . '</p></div>';
    if (!$state['default']) echo '<div class="notice notice-warning"><p>' . esc_html__('Choose a default recipient for Folio invoices.', 'pc-folio-customer-balance') . '</p></div>';
    $labels = [
        'name' => __('Supplier / payment recipient', 'pc-folio-customer-balance'),
        'tax_id' => __('Tax ID', 'pc-folio-customer-balance'),
        'iban' => __('IBAN', 'pc-folio-customer-balance'),
        'bank' => __('Bank', 'pc-folio-customer-balance'),
        'mfo' => __('Bank code (MFO)', 'pc-folio-customer-balance'),
    ];
    $rows = $state['recipients'];
    if ($rows) $rows = [$state['default'] => $rows[$state['default']]] + $rows;
    foreach ($rows + ['' => []] as $id => $row) {
        $current = $id !== '' && $state['default'] === $id;
        echo '<div class="card" style="max-width:880px;' . ($current ? 'border-left:4px solid #008a20' : '') . '">';
        if ($row) {
            if ($current) echo '<strong style="color:#00642b">' . esc_html__('Default recipient', 'pc-folio-customer-balance') . '</strong>';
            echo '<h2>' . esc_html($row['name']) . '</h2><p><code>' . esc_html($row['iban']) . '</code> · ' . esc_html($row['bank']) . '</p>';
            echo '<p>' . esc_html($labels['tax_id'] . ' ' . $row['tax_id'] . ' · ' . $labels['mfo'] . ' ' . $row['mfo']) . '</p>';
        }
        echo '<details' . (!$rows ? ' open' : '') . '><summary style="cursor:pointer;color:#135e96"><strong>';
        echo esc_html($row ? __('Edit recipient or change default', 'pc-folio-customer-balance') : __('Add recipient', 'pc-folio-customer-balance'));
        echo '</strong></summary><form method="post" autocomplete="off" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="pc_folio_wholesale_save"><input type="hidden" name="recipient_id" value="' . esc_attr($id) . '">';
        echo '<input type="hidden" name="revision" value="' . esc_attr($state['proof']) . '">';
        wp_nonce_field('pc_folio_wholesale_save_' . $id, '_pc_recipient_nonce_' . $id, false);
        echo '<table class="form-table" role="presentation">';
        foreach ($labels as $key => $label) {
            $input = 'pc-recipient-' . $id . '-' . $key;
            echo '<tr><th><label for="' . esc_attr($input) . '">' . esc_html($label) . '</label></th>';
            echo '<td><input required class="regular-text" maxlength="200" id="' . esc_attr($input) . '" name="recipient[' . esc_attr($key) . ']" value="' . esc_attr($row[$key] ?? '') . '"></td></tr>';
        }
        echo '</table>';
        if (!$current) {
            echo '<p><label><input type="checkbox" name="make_default" value="1"' . (!$rows ? ' checked required' : '') . '> ' . esc_html__('Use by default on all Folio payment invoices', 'pc-folio-customer-balance') . '</label></p>';
        }
        echo '<p><label><input type="checkbox" required name="confirmed" value="1"> ' . esc_html__('I have verified that the recipient name, tax ID and bank account belong to the intended payment recipient.', 'pc-folio-customer-balance') . '</label></p>';
        submit_button(__('Save recipient', 'pc-folio-customer-balance'), 'primary', 'submit-' . $id);
        echo '</form></details></div>';
    }
    echo '</div>';
}

function pc_folio_wholesale_save(array $post) {
    global $wpdb;
    if (!current_user_can('manage_options')) return new WP_Error('forbidden', __('Permission denied.', 'pc-folio-customer-balance'));
    $lock = pc_folio_bacs_lock_name();
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
        return new WP_Error('busy', __('Payment recipient settings are being saved by another administrator. Wait a moment, then reload the page before trying again.', 'pc-folio-customer-balance'));
    }
    try {
        foreach (['alloptions', 'notoptions', PC_FOLIO_WHOLESALE_OPTION] as $key) wp_cache_delete($key, 'options');
        $state = pc_folio_wholesale_read();
        if (is_wp_error($state)) return $state;
        $next = pc_folio_wholesale_change($state, $post);
        if (is_wp_error($next)) return $next;
        if ($next === $state) return true;
        update_option(PC_FOLIO_WHOLESALE_OPTION, $next, false);
        wp_cache_delete(PC_FOLIO_WHOLESALE_OPTION, 'options');
        if (pc_folio_wholesale_read() !== $next) {
            return new WP_Error('save_failed', __('Could not verify the saved recipient. Reload the page before trying again.', 'pc-folio-customer-balance'));
        }
        return true;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

add_action('admin_post_pc_folio_wholesale_save', static function (): void {
    if (!current_user_can('manage_options') || !is_string($_POST['recipient_id'] ?? null)) wp_die('', '', ['response' => 403]);
    $id = wp_unslash($_POST['recipient_id']);
    if ($id !== '' && !wp_is_uuid($id, 4)) wp_die('', '', ['response' => 400]);
    check_admin_referer('pc_folio_wholesale_save_' . $id, '_pc_recipient_nonce_' . $id);
    $result = pc_folio_wholesale_save(wp_unslash($_POST));
    if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()), '', ['response' => 409, 'back_link' => true]);
    wp_safe_redirect(admin_url('admin.php?page=pc-folio-wholesale-recipients&saved=1'));
    exit;
});
