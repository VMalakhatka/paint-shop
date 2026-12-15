<?php
namespace Paint\NovaPoshta\Infrastructure;

defined('ABSPATH') || exit;

/** One private book per Woo account. Only explicit book actions can change it. */
final class DeliveryAddresses
{
    const META = '_pnpm_delivery_addresses';
    const LIMIT = 50;

    public static function read(int $owner): array
    {
        $book = $owner ? get_user_meta($owner, self::META, true) : [];
        return is_array($book) && isset($book['entries'], $book['revision'], $book['preferred'])
            ? $book : ['entries'=>[], 'revision'=>'', 'preferred'=>''];
    }

    private static function stale(): never
    {
        throw new \RuntimeException(__('Delivery addresses changed. Reload the page and check the recipient.', 'paint-nova-poshta-multishipping'));
    }

    public static function access(int $owner, bool $manager): void
    {
        if ($owner > 0) {
            if (!$manager && get_current_user_id() === $owner) return;
            if ($manager && current_user_can('manage_woocommerce') && class_exists(\PaintCore\PCOE\ManagerWorkspace::class)) {
                \PaintCore\PCOE\ManagerWorkspace::customer($owner);
                return;
            }
        }
        throw new \RuntimeException(__('Delivery address access denied.', 'paint-nova-poshta-multishipping'));
    }

    /** Recover the official label for a previously selected city after the short search cache expires. */
    public static function savedCity(int $owner, string $ref): ?array
    {
        if ($owner && $ref !== '') {
            foreach (self::read($owner)['entries'] as $entry) {
                if ($entry['city_ref'] === $ref) return ['ref'=>$ref, 'label'=>$entry['city_label']];
            }
        }
        return null;
    }

    private static function text(array $data, string $key, int $max = 300): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw new \RuntimeException(__('Check the delivery address fields.', 'paint-nova-poshta-multishipping'));
        }
        return trim(sanitize_text_field($value));
    }

    /** Resolve canonical labels server-side. Never trust a typed branch number or a client label. */
    private static function validated(int $owner, array $data): array
    {
        $phone = self::text($data, 'phone', 40);
        $error = RecipientIdentity::phoneError($phone);
        if ($error !== '') throw new \RuntimeException($error);
        $names = RecipientIdentity::names([
            'FirstName'=>self::text($data, 'first'), 'LastName'=>self::text($data, 'last'),
        ]);
        $type = self::text($data, 'delivery_type', 20);
        $ref = self::text($data, 'city_ref', 36);
        $city = (new RecipientDirectory(new ApiClient()))->selected($ref);
        if (is_wp_error($city)) $city = self::savedCity($owner, $ref);
        if (!$city) throw new \RuntimeException(__('Choose a city from the Nova Poshta list.', 'paint-nova-poshta-multishipping'));
        $row = [
            'label'=>self::text($data,'label',80), 'first'=>$names['FirstName'], 'last'=>$names['LastName'],
            'phone'=>RecipientIdentity::phone($phone), 'city_ref'=>$ref, 'city_label'=>$city['label'],
            'delivery_type'=>$type, 'point_ref'=>'', 'point_label'=>'', 'address'=>'',
        ];
        if ($type === 'address') {
            $row['address'] = self::text($data, 'address');
            if ($row['address'] === '') throw new \RuntimeException(__('Enter the courier delivery street and building.', 'paint-nova-poshta-multishipping'));
        } else {
            $row['point_ref'] = self::text($data, 'point_ref', 36);
            $row['point_label'] = self::point($row);
        }
        return $row;
    }

    private static function point(array $row): string
    {
        $kinds = ['branch'=>'branch', 'parcel_locker'=>'postomat'];
        if (isset($kinds[$row['delivery_type']]) && $row['point_ref'] !== '') {
            $point = (new WarehouseDirectory(new ApiClient()))->find($row['city_ref'], $row['point_ref']);
            if (!is_wp_error($point) && !empty($point['selectable']) && $point['kind'] === $kinds[$row['delivery_type']]) {
                return $point['label'];
            }
        }
        throw new \RuntimeException(__('The selected point could not be verified. Search and select it again.', 'paint-nova-poshta-multishipping'));
    }

    public static function change(int $owner, bool $manager, array $input): array
    {
        self::access($owner, $manager);
        $op = self::text($input, 'op', 16);
        $id = self::text($input, 'id', 36);
        $version = self::text($input, 'revision', 36);
        if (!in_array($op, ['save','prefer','remove'], true) || (!$id && $op !== 'save')) self::stale();
        $row = $op === 'save' ? self::validated($owner, $input) : null;
        // Serialize first insert too. Do not hold this lock across a carrier request.
        global $wpdb;
        $lock = 'pnpm:book:' . substr(hash('sha256', $wpdb->usermeta . ':' . $owner), 0, 40);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== '1') self::stale();
        try {
            wp_cache_delete($owner, 'user_meta');
            $book = self::read($owner);
            if ($book['revision'] !== $version || ($id !== '' && !isset($book['entries'][$id]))) self::stale();
            if ($op === 'remove') {
                unset($book['entries'][$id]);
                if ($book['preferred'] === $id) $book['preferred'] = '';
            } elseif ($op === 'prefer') {
                $book['preferred'] = $book['preferred'] === $id ? '' : $id;
            } else {
                if (!$id && count($book['entries']) >= self::LIMIT) {
                    throw new \RuntimeException(__('The address book is full. Remove an unused address first.', 'paint-nova-poshta-multishipping'));
                }
                $id = $id ?: wp_generate_uuid4();
                $book['entries'][$id] = $row;
                if (($input['preferred'] ?? '') === '1') $book['preferred'] = $id;
                elseif ($book['preferred'] === $id) $book['preferred'] = '';
            }
            $book['revision'] = wp_generate_uuid4();
            if (!update_user_meta($owner, self::META, wp_slash($book))) self::stale();
            return ['book'=>$book, 'id'=>$op === 'remove' ? '' : $id];
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Posted selections only contain owner-scoped IDs and a version. No posted recipients. */
    public static function selection(int $owner, array $input, bool $manager): array
    {
        $id = self::text($input, 'pnpm_book_id', 36);
        if ($id === '') return [];
        self::access($owner, $manager);
        $book = self::read($owner);
        $row = $book['entries'][$id] ?? null;
        if (!$row || $book['revision'] !== ($input['pnpm_book_revision'] ?? null)) self::stale();
        if ($row['delivery_type'] !== 'address' && self::point($row) !== $row['point_label']) {
            throw new \RuntimeException(__('The selected point could not be verified. Search and select it again.', 'paint-nova-poshta-multishipping'));
        }
        return $row;
    }

    public static function destination(array $row): array
    {
        return array_intersect_key($row, array_flip(['city_ref','city_label','delivery_type','point_ref','point_label','address']));
    }

    /** Snapshot shipping only. Never write the account's billing identity or create a shipment. */
    public static function apply(\WC_Order $order, array $row): void
    {
        if (!$row) return;
        $order->set_shipping_first_name($row['first']);
        $order->set_shipping_last_name($row['last']);
        $order->set_shipping_phone($row['phone']);
        $order->set_shipping_country('UA');
        $order->set_shipping_city($row['city_label']);
        $order->set_shipping_address_1($row['address'] ?: $row['point_label']);
        $order->set_shipping_address_2('');
        $order->set_shipping_state('');
        $order->set_shipping_postcode('');
        $order->set_shipping_company('');
        $order->update_meta_data('_pnpm_recipient', self::destination($row));
    }
}
