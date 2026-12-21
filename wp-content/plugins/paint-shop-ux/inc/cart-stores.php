<?php
/** Classic cart presentation only. The allocation, cart contents and Woo totals stay untouched. */
defined('ABSPATH') || exit;

final class PSU_Cart_Stores {
    public static function assets(): void {
        if (!psu_is_classic_cart_page()) return;
        $base = dirname(__DIR__);
        wp_enqueue_script('psu-cart-stores', plugins_url('assets/cart-stores.js', $base . '/paint-shop-ux.php'),
            ['jquery'], (string) filemtime($base . '/assets/cart-stores.js'), true);
    }

    /** This marker survives quantity updates that replace the variation list and subtotal. */
    public static function marker($item, $key): void {
        echo '<span hidden data-psu-cart-line="' . esc_attr((string) $key) . '"></span>';
    }

    /** Location terms are physical stores. Never group by a Folio document or internal warehouse ID. */
    private static function locations(array $line, array &$labels): array {
        $qty = (float) ($line['quantity'] ?? 0);
        if ($qty <= 0 || !empty($line['pc_retail_location_review']) || !is_array($line['pc_alloc_plan'] ?? null)) return [];
        $sum = 0;
        $stores = [];
        foreach ($line['pc_alloc_plan'] as $term_id => $units) {
            if (!is_numeric($units) || $units < 0 || !ctype_digit((string) $term_id)) return [];
            if ((float) $units === 0.0) continue;
            $id = (int) $term_id;
            if ($id < 1 || (!empty($line['pc_retail_location_id']) && (int) $line['pc_retail_location_id'] !== $id)) return [];
            if (!isset($labels[$id])) {
                $term = get_term($id, 'location');
                if (!$term instanceof WP_Term) return [];
                $labels[$id] = function_exists('pc_retail_store_label') ? pc_retail_store_label($term) : $term->name;
            }
            if ($labels[$id] === '') return [];
            $stores[$labels[$id]] = true;
            $sum += (float) $units;
        }
        return abs($sum - $qty) < 0.000001 ? $stores : [];
    }

    public static function groups(WC_Cart $cart): array {
        $labels = $seen = $groups = [];
        $tax = $cart->display_prices_including_tax();
        $scale = 10 ** wc_get_price_decimals();
        $amounts = !$cart->get_applied_coupons();
        $incomplete = false;
        foreach ($cart->get_cart() as $key => $line) {
            $product = $line['data'] ?? null;
            if (!$product instanceof WC_Product || !$product->needs_shipping()
                || !apply_filters('woocommerce_cart_item_visible', true, $line, $key)) return [];

            $stores = self::locations($line, $labels);
            $seen += $stores;
            if (!$stores) {
                $group = 'unknown';
                $title = __('Check the store allocation', 'paint-shop-ux');
                $incomplete = true;
            } elseif (count($stores) > 1) {
                $group = 'split';
                $title = __('From multiple stores', 'paint-shop-ux');
            } else {
                $title = array_key_first($stores);
                $group = 'store:' . $title;
            }
            $groups[$group] ??= ['title' => $title, 'keys' => [], 'amount' => 0];
            $groups[$group]['keys'][] = (string) $key;

            // Do not apportion a split line or discount. Use Woo's displayed goods subtotal only.
            if (count($stores) !== 1 || !isset($line['line_subtotal'], $line['line_total'])
                || ($tax && !isset($line['line_subtotal_tax']))
                || abs((float) $line['line_total'] - (float) $line['line_subtotal']) > 0.000001) {
                $amounts = false;
            }
            if ($amounts) {
                $value = ((float) $line['line_subtotal'] + ($tax ? (float) $line['line_subtotal_tax'] : 0)) * $scale;
                if ($value < 0 || abs(round($value) - $value) > 0.000001) $amounts = false;
                $groups[$group]['amount'] += (int) round($value);
            }
        }
        if (count($seen) < 2) return [];
        $amounts = $amounts && array_sum(array_column($groups, 'amount')) === (int) round($cart->get_displayed_subtotal() * $scale);
        foreach (['split', 'unknown'] as $tail) {
            if (isset($groups[$tail])) {
                $last = $groups[$tail];
                unset($groups[$tail]);
                $groups[$tail] = $last;
            }
        }
        foreach ($groups as &$group) $group['amount'] = $amounts ? $group['amount'] / $scale : null;
        return ['stores' => array_keys($seen), 'groups' => array_values($groups), 'incomplete' => $incomplete];
    }

    /** This hook is INSIDE .cart_totals, also in Woo and pc_cart_update_item replacement HTML. */
    public static function summary(): void {
        if (!function_exists('WC') || !WC()->cart) return;
        $view = self::groups(WC()->cart);
        if (!$view) return;
        $message = $view['incomplete']
            ? __('Check the quantities and stores before checkout. The shipment plan is incomplete.', 'paint-shop-ux')
            : __('Nova Poshta ships separately from each store. No store pickup. If you choose cash on delivery at checkout, pay for each parcel separately.', 'paint-shop-ux');
        ?>
        <section class="psu-cart-stores">
            <div class="psu-cart-stores__intro">
                <strong><?php echo esc_html(implode(' · ', $view['stores'])); ?></strong>
                <span><?php echo esc_html($message); ?></span>
            </div>
            <ul>
                <?php foreach ($view['groups'] as $group) :
                    $count = count($group['keys']); ?>
                    <li data-psu-store-lines="<?php echo esc_attr(wp_json_encode($group['keys'])); ?>">
                        <div class="psu-cart-store">
                            <strong><?php echo esc_html($group['title']); ?></strong>
                            <span><?php
                                /* translators: %d is the number of distinct editable rows in this group. */
                                echo esc_html(sprintf(_n('%d product line', '%d product lines', $count, 'paint-shop-ux'), $count));
                            ?></span>
                            <?php if ($group['amount'] !== null) : ?>
                                <b><?php echo wp_kses_post(wc_price($group['amount'])); ?></b>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }
}
add_action('wp_enqueue_scripts', [PSU_Cart_Stores::class, 'assets'], 105);
add_action('woocommerce_after_cart_item_name', [PSU_Cart_Stores::class, 'marker'], 25, 2);
add_action('woocommerce_before_cart_totals', [PSU_Cart_Stores::class, 'summary']);
