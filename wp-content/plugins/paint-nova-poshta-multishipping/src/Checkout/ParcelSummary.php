<?php
namespace Paint\NovaPoshta\Checkout;

use Paint\NovaPoshta\Domain\ParcelCollection;

defined('ABSPATH') || exit;

/** A read-only view of one Woo checkout with several physical NP origins. */
final class ParcelSummary
{
    /** No destination yet. Use the same allocation that determines pickup eligibility. */
    public static function preview(array $ids): void
    {
        $shipments = array_map(static fn($id) => ['location_id' => $id], $ids);
        self::output($shipments, null, true);
    }

    public static function render(array $quote): void
    {
        $parts = [];
        // Check the final gateway list too. A profile flag alone cannot offer a disabled gateway.
        if (!empty($quote['policy']['cod_allowed']) && function_exists('psu_checkout_cod_allowed')
            && is_callable(['PC_Folio_COD_Checkout', 'validatedParcels'])
            && isset(WC()->payment_gateways()->get_available_payment_gateways()['cod'])) {
            $parts = ParcelCollection::checkout($quote['shipments'], (float) WC()->cart->get_total('edit'));
        }
        $awaitingPoint = !empty($quote['policy']['cod_allowed']) && empty($quote['recipient']['point_ref'])
            && in_array($quote['recipient']['delivery_type'] ?? '', ['branch', 'parcel_locker'], true);
        self::output($quote['shipments'], self::estimate($quote), false, $parts, $awaitingPoint);
    }

    /** Use cents. A missing tariff must never look like free delivery. */
    private static function cents($amount): ?int
    {
        if (!is_numeric($amount) || !is_finite((float) $amount) || (float) $amount < 0) return null;
        return (int) round((float) $amount * 100);
    }

    /** The quote's carrier_cost excludes the parcel locker surcharge. Policy coverage
     * is applied once to the whole order, never apportioned or charged here.
     * @return array{rates:array<int,int>,store:int,customer:int}|null
     */
    private static function estimate(array $quote): ?array
    {
        if (empty($quote['estimate_available']) || !empty($quote['errors'])) return null;
        $policy = $quote['policy'] ?? [];
        $total = self::cents($policy['total'] ?? null);
        $customer = self::cents($policy['customer_total'] ?? null);
        $store = self::cents($policy['store_total'] ?? null);
        if ($customer === null || $store === null || $total !== $customer + $store) return null;

        $rates = [];
        foreach ((array) ($quote['quotes'] ?? []) as $row) {
            $id = (int) ($row['location_id'] ?? 0);
            $base = self::cents($row['carrier_cost'] ?? null);
            $locker = self::cents($row['parcel_locker_surcharge'] ?? null);
            if ($id < 1 || isset($rates[$id]) || !$base || $locker === null) return null;
            $rates[$id] = $base + $locker;
        }
        $ids = array_map('intval', array_column($quote['shipments'], 'location_id'));
        if (count($rates) !== count($quote['shipments']) || count(array_unique($ids)) !== count($rates)
            || array_diff($ids, array_keys($rates)) || array_sum($rates) !== $total) return null;
        return compact('rates', 'store', 'customer');
    }

    private static function origin(array $shipment, int $number): string
    {
        $id = (int) ($shipment['location_id'] ?? 0);
        $term = $id > 0 ? get_term($id, 'location') : null;
        if ($term instanceof \WP_Term && function_exists('pc_retail_store_label')) {
            $label = pc_retail_store_label($term);
        } else {
            $label = trim((string) ($shipment['customer_label'] ?? ''));
            if ($label === '') $label = (string) ($term->name ?? $shipment['location_name'] ?? '');
        }
        if ($label !== '' && !is_numeric($label)) return $label;
        /* translators: %d: parcel sequence number when no city name is available. */
        return sprintf(__('Parcel %d', 'paint-nova-poshta-multishipping'), $number);
    }

    private static function row(string $label, int $amount, string $kind, string $prefix = ''): void
    {
        echo '<div class="pnpm-parcel-line pnpm-parcel-' . esc_attr($kind) . '"><dt>' . esc_html($label) . '</dt>';
        echo '<dd>' . esc_html($prefix) . wp_kses_post(wc_price($amount / 100)) . '</dd></div>';
    }

    private static function output(array $shipments, ?array $estimate, bool $awaitingCity, array $parts = [], bool $awaitingPoint = false): void
    {
        $count = count($shipments);
        if ($count < 2) return;
        /* translators: %d: number of shipments from distinct physical stores. */
        $heading = sprintf(_n('%d parcel', '%d parcels', $count, 'paint-nova-poshta-multishipping'), $count);
        ?>
        <tr class="pnpm-checkout-summary pnpm-parcel-summary"><td colspan="2">
          <div class="pnpm-parcel-box">
            <strong class="pnpm-parcel-heading"><?php echo esc_html($heading); ?></strong>
            <p><?php esc_html_e('Place one order for one destination. Parcels may arrive on different days.', 'paint-nova-poshta-multishipping'); ?></p>
            <?php if ($estimate) : ?>
              <div class="pnpm-parcel-caption"><?php esc_html_e('Estimated Nova Poshta rates', 'paint-nova-poshta-multishipping'); ?></div>
              <dl class="pnpm-parcel-lines">
                <?php
                foreach (array_values($shipments) as $index => $shipment) {
                    self::row(self::origin($shipment, $index + 1), $estimate['rates'][(int) $shipment['location_id']], 'origin');
                }
                if ($estimate['store'] > 0) {
                    self::row(__('Covered by the store', 'paint-nova-poshta-multishipping'), $estimate['store'], 'store', '−');
                }
                self::row(__('Payable to Nova Poshta', 'paint-nova-poshta-multishipping'), $estimate['customer'], 'carrier', '≈ ');
                // Woo's current payable balance includes discounts, fees and taxes. Only
                // add the carrier estimate for a zero-charge shipping method.
                $cart = WC()->cart;
                if ($cart && (float) $cart->get_shipping_total() === 0.0 && (float) $cart->get_shipping_tax() === 0.0) {
                    $balance = self::cents($cart->get_total('edit'));
                    if ($balance !== null) {
                        $label = $parts ? __('Goods total', 'paint-nova-poshta-multishipping') : __('Payable to the store', 'paint-nova-poshta-multishipping');
                        self::row($label, $balance, 'goods');
                        self::row(__('Total including delivery', 'paint-nova-poshta-multishipping'), $balance + $estimate['customer'], 'combined', '≈ ');
                    }
                }
                ?>
              </dl>
              <p class="pnpm-parcel-foot"><?php esc_html_e('Pay delivery separately to Nova Poshta. The final price depends on packaging and carrier charges.', 'paint-nova-poshta-multishipping'); ?></p>
            <?php else : ?>
              <ul class="pnpm-parcel-origins">
                <?php foreach (array_values($shipments) as $index => $shipment) : ?>
                  <li><?php echo esc_html(self::origin($shipment, $index + 1)); ?></li>
                <?php endforeach; ?>
              </ul>
              <p><?php echo esc_html($awaitingCity
                  ? __('Enter the destination city to estimate delivery.', 'paint-nova-poshta-multishipping')
                  : __('Nova Poshta will determine the price. Delivery is paid separately from the order.', 'paint-nova-poshta-multishipping')); ?></p>
            <?php endif; ?>
            <?php if ($parts) : ?>
              <div class="pnpm-parcel-note">
                <strong><?php esc_html_e('If you choose payment on receipt', 'paint-nova-poshta-multishipping'); ?></strong>
                <dl>
                  <?php foreach (array_values($shipments) as $index => $shipment) {
                      self::row(self::origin($shipment, $index + 1), $parts[(int)$shipment['location_id']], 'collection');
                  } ?>
                </dl>
                <p><?php esc_html_e('Pay for the goods in each parcel separately. Delivery and any transfer fee follow the shipment terms.', 'paint-nova-poshta-multishipping'); ?></p>
              </div>
            <?php elseif ($awaitingPoint) : ?>
              <p class="pnpm-parcel-note"><?php esc_html_e('Choose a branch or parcel locker to see the available payment methods.', 'paint-nova-poshta-multishipping'); ?></p>
            <?php elseif (!$awaitingCity) : ?>
              <p class="pnpm-parcel-note"><?php esc_html_e('Payment on receipt is unavailable for these shipments. Choose another payment method.', 'paint-nova-poshta-multishipping'); ?></p>
            <?php endif; ?>
          </div>
        </td></tr>
        <?php
    }
}
