<?php
namespace Paint\NovaPoshta\Checkout;

use Paint\NovaPoshta\Infrastructure\DeliveryAddresses;

defined('ABSPATH') || exit;

final class AddressBook
{
    public static function hooks(): void
    {
        add_action('wp_ajax_pnpm_address_book', [self::class, 'ajax']);
        add_action('woocommerce_account_edit-address_endpoint', static function ($endpoint = '') {
            if (!$endpoint) self::render(get_current_user_id(), 'account');
        }, 5);
        add_action('wp_enqueue_scripts', static function () {
            if (is_user_logged_in() && (is_checkout() || is_wc_endpoint_url('edit-address') ||
                (is_account_page() && isset($_GET['pcoe_approval'])))) self::assets();
        });
        add_action('admin_enqueue_scripts', static function () {
            if (in_array($_GET['page'] ?? '', ['pcoe-customers','pnpm-courier'], true) && current_user_can('manage_woocommerce')) self::assets();
        });
    }

    private static function assets(): void
    {
        wp_enqueue_style('pnpm-book', PNPM_URL . 'assets/address-book.css', [], PNPM_VERSION);
        wp_enqueue_script('pnpm-book', PNPM_URL . 'assets/address-book.js', ['jquery'], PNPM_VERSION, true);
        wp_localize_script('pnpm-book', 'pnpmBook', [
            'url'=>admin_url('admin-ajax.php'), 'directory'=>wp_create_nonce('pnpm_checkout_directory'),
            'streetHint'=>__('Select the street from the directory and complete the building and apartment before preview.', 'paint-nova-poshta-multishipping'),
            'lockerHint'=>__('For a parcel locker, use shipment preparation in the Woo order.', 'paint-nova-poshta-multishipping'),
            'doorHint'=>__('For a courier TTN, use customer shipment by Folio documents.', 'paint-nova-poshta-multishipping'),
            'stale'=>__('Delivery addresses changed. Reload the page and check the recipient.', 'paint-nova-poshta-multishipping'),
            'title'=>__('Nova Poshta delivery addresses', 'paint-nova-poshta-multishipping'),
            'prefer'=>__('Make default', 'paint-nova-poshta-multishipping'),
            'clear'=>__('Remove as default', 'paint-nova-poshta-multishipping'),
            'main'=>__('Default', 'paint-nova-poshta-multishipping'),
            'add'=>__('Add address', 'paint-nova-poshta-multishipping'),
            'edit'=>__('Edit address', 'paint-nova-poshta-multishipping'),
            'remove'=>__('Delete address', 'paint-nova-poshta-multishipping'),
            'manual'=>__('Enter manually', 'paint-nova-poshta-multishipping'),
            'keep'=>__('Keep order details', 'paint-nova-poshta-multishipping'),
            'empty'=>__('No saved addresses yet', 'paint-nova-poshta-multishipping'),
            'none'=>__('No saved address selected', 'paint-nova-poshta-multishipping'),
            'use'=>__('Use this address', 'paint-nova-poshta-multishipping'),
            'warning'=>__('Delete this address from the customer’s address book? Existing orders will keep their delivery details.', 'paint-nova-poshta-multishipping'),
            'label'=>__('Store or address label (optional)', 'paint-nova-poshta-multishipping'),
            'last'=>__('Recipient last name', 'paint-nova-poshta-multishipping'),
            'first'=>__('Recipient first name', 'paint-nova-poshta-multishipping'),
            'phone'=>__('Recipient phone', 'paint-nova-poshta-multishipping'),
            'city'=>__('City or settlement', 'paint-nova-poshta-multishipping'),
            'kind'=>__('How to receive the parcel', 'paint-nova-poshta-multishipping'),
            'branch'=>__('Nova Poshta branch', 'paint-nova-poshta-multishipping'),
            'parcel_locker'=>__('Nova Poshta parcel locker', 'paint-nova-poshta-multishipping'),
            'address'=>__('Courier delivery to the address', 'paint-nova-poshta-multishipping'),
            'street'=>__('Street, building and apartment', 'paint-nova-poshta-multishipping'),
            'point'=>__('Branch or parcel locker', 'paint-nova-poshta-multishipping'),
            'search'=>__('Type and select from the list', 'paint-nova-poshta-multishipping'),
            'more'=>__('Show more results', 'paint-nova-poshta-multishipping'),
            'noResults'=>__('No matches. Refine the search.', 'paint-nova-poshta-multishipping'),
            'choose'=>__('Choose the city and pickup point from the lists. For courier delivery enter a street address.', 'paint-nova-poshta-multishipping'),
            'defaultCheck'=>__('Use by default for new orders', 'paint-nova-poshta-multishipping'),
            'save'=>__('Save address', 'paint-nova-poshta-multishipping'),
            'cancel'=>__('Cancel', 'paint-nova-poshta-multishipping'),
            'managerNote'=>__('Changes to saved addresses are visible to the customer. Choosing an address here does not create a shipment.', 'paint-nova-poshta-multishipping'),
            'review'=>__('The parcel will go to this recipient. Billing details stay unchanged.', 'paint-nova-poshta-multishipping'),
            'changed'=>__('Address book updated.', 'paint-nova-poshta-multishipping'),
            'busy'=>__('Saving address book…', 'paint-nova-poshta-multishipping'),
            'failed'=>__('Could not confirm the change. Reload the page and check the address book before trying again.', 'paint-nova-poshta-multishipping'),
            'loading'=>__('Searching Nova Poshta...', 'paint-nova-poshta-multishipping'),
            'unavailable'=>__('Nova Poshta directory could not be loaded.', 'paint-nova-poshta-multishipping'),
        ]);
    }

    public static function config(int $owner, string $mode, array $original = []): array
    {
        if (!$owner) return [];
        $manager = in_array($mode, ['draft','quick','shipment','folio'], true);
        try { DeliveryAddresses::access($owner, $manager); }
        catch (\Throwable) { return []; }
        $book = DeliveryAddresses::read($owner);
        $config = [
            'owner'=>$owner, 'manager'=>$manager, 'mode'=>$mode, 'book'=>$book,
            'nonce'=>wp_create_nonce('pnpm_book_' . $owner . '_' . (int)$manager),
            'original'=>DeliveryAddresses::destination($original) + (in_array($mode, ['quick','shipment'], true)
                ? array_intersect_key($original, ['name'=>true, 'phone'=>true]) : []),
        ];
        if ($mode === 'checkout' && WC()->session) {
            $config['resume'] = WC()->session->get('pnpm_book_choice', []);
        }
        return $config;
    }

    public static function render(int $owner, string $mode, array $original = []): void
    {
        $config = self::config($owner, $mode, $original);
        if (!$config) return;
        echo '<div class="pnpm-book" data-pnpm-book="' . esc_attr(wp_json_encode($config)) . '"></div>';
    }

    public static function ajax(): void
    {
        $owner = absint($_POST['owner'] ?? 0);
        $manager = ($_POST['manager'] ?? '') === '1';
        check_ajax_referer('pnpm_book_' . $owner . '_' . (int)$manager, 'nonce');
        try {
            $result = DeliveryAddresses::change($owner, $manager, wp_unslash($_POST));
        } catch (\RuntimeException $error) {
            wp_send_json_error(['message'=>$error->getMessage()], 409);
        } catch (\Throwable) {
            wp_send_json_error(['message'=>__('Could not confirm the change. Reload the page and check the address book before trying again.', 'paint-nova-poshta-multishipping')], 500);
        }
        wp_send_json_success($result);
    }
}
