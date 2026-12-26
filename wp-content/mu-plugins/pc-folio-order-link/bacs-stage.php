<?php
/** One payer per checkout. A warehouse status is never evidence of a bank transfer. */
defined('ABSPATH') || exit;

use PaintCore\PCOE\CustomerApproval;

function pc_folio_bacs_managed($order): bool {
    return $order instanceof WC_Order && $order->get_payment_method() === 'bacs'
        && (in_array($order->get_created_via(), ['checkout', 'store-api', 'pc-folio-split'], true)
            || $order->get_meta('_folio_split_from_order_id'));
}

function pc_folio_bacs_minor($amount): int {
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2})0*)?$/D', (string) $amount, $parts)) return -1;
    return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
}

/** Bind the checkout total to the verified Woo recipient. Do not copy bank fields to the order. */
function pc_folio_bacs_basis(WC_Order $order): string {
    $details = function_exists('pc_folio_payment_details') ? pc_folio_payment_details() : [];
    $minor = pc_folio_bacs_minor($order->get_total());
    if (!$details || $minor < 1 || $order->get_currency() !== 'UAH') return '';
    $payload = wp_json_encode([$minor, $details]);
    return $payload ? hash_hmac('sha256', $payload, wp_salt('auth')) : '';
}

function pc_folio_bacs_capture(WC_Order $order): void {
    if (!pc_folio_bacs_managed($order) || $order->get_parent_id() || $order->get_meta('_pc_bacs_basis')
        || $order->get_meta('_folio_create_attempted_at') || $order->get_date_paid()) return;
    $order->update_meta_data('_pc_bacs_basis', pc_folio_bacs_basis($order) ?: 'unavailable');
}
add_action('woocommerce_checkout_create_order', 'pc_folio_bacs_capture', 90);
add_action('woocommerce_store_api_checkout_update_order_from_request', static function ($order, $request) {
    if ($request->get_method() === 'POST' && $order->has_status('checkout-draft')) pc_folio_bacs_capture($order);
}, 90, 2);

function pc_folio_bacs_review(WC_Order $order): bool {
    return $order->get_meta('_folio_manual_payment_recovery')
        || (is_callable([CustomerApproval::class, 'has_payment_review']) && CustomerApproval::has_payment_review($order));
}

/** Match saved documents, children and amount using local HPOS reads only. */
function pc_folio_bacs_documents_match(WC_Order $order): bool {
    $ids = $order->get_meta('_folio_child_order_ids');
    $state = (string) $order->get_meta('_folio_auto_status');
    $split = (string) $order->get_meta('_folio_split_status');
    $result = pc_folio_get_order_documents_result($order);
    if (!$ids && !$result && !$split && !$state && !$order->get_meta('_folio_create_attempted_at')) {
        return !pc_folio_auto_checkout_enabled();
    }
    if ($state !== 'success' || !empty($result['errors']) || empty($result['documents'])
        || !is_array($result['documents']) || (isset($result['ok']) && !$result['ok'])) return false;

    // Folio account lines exclude Woo shipping, fees and taxes. Compare in kopecks.
    $goods = pc_folio_bacs_minor($order->get_total());
    foreach ([$order->get_shipping_total(), $order->get_total_tax(), $order->get_total_fees()] as $extra) {
        $value = pc_folio_bacs_minor(ltrim((string) $extra, '-'));
        if ($value < 0) return false;
        $goods -= $extra < 0 ? -$value : $value;
    }
    $documents = [];
    foreach ($result['documents'] as $doc) {
        if (!is_array($doc) || pc_folio_is_missing_document($doc)
            || !in_array($doc['document_type'] ?? $doc['documentType'] ?? '', ['account', 'ACCOUNT'], true)) return false;
        $id = (int) ($doc['document_id'] ?? $doc['documentId'] ?? 0);
        if ($id < 1 || array_key_exists($id, $documents)) return false;
        $sum = 0;
        foreach ((array) ($doc['items'] ?? []) as $line) {
            $value = pc_folio_bacs_minor($line['amount'] ?? '');
            if ($value < 0) return false;
            $sum += $value;
        }
        // Some earlier adapters only supplied the document link.
        $documents[$id] = empty($doc['items']) ? null : $sum;
    }
    if (!$ids) {
        return $split === 'ready' && count($documents) === 1
            && array_key_exists((int) $order->get_meta('_folio_document_id'), $documents)
            && (reset($documents) === null || reset($documents) === $goods);
    }
    if ($split !== 'split_created' || !is_array($ids) || count($ids) !== count($documents)) return false;
    $total = 0;
    foreach ($ids as $id) {
        if (!is_numeric($id) || (int) $id < 1) return false;
        $part = wc_get_order((int) $id);
        if (!$part instanceof WC_Order || $part->get_created_via() !== 'pc-folio-split'
            || (int) $part->get_parent_id() !== (int) $order->get_id()
            || (int) $part->get_meta('_folio_split_from_order_id') !== (int) $order->get_id()
            || (int) $part->get_customer_id() !== (int) $order->get_customer_id()
            || $part->get_payment_method() !== 'bacs' || $part->get_currency() !== 'UAH'
            || $part->get_meta('_folio_split_document_kind') !== 'account'
            || !$part->has_status('processing') || $part->get_transaction_id()
            || (float) $part->get_total_refunded() !== 0.0 || pc_folio_bacs_review($part)) return false;
        // Woo sets date_paid on these processing children immediately, even before BACS opens.
        $doc = (int) $part->get_meta('_folio_document_id');
        $minor = pc_folio_bacs_minor($part->get_total());
        if (!array_key_exists($doc, $documents) || $minor < 1
            || ($documents[$doc] !== null && $documents[$doc] !== $minor)) return false;
        unset($documents[$doc]);
        $total += $minor;
    }
    return !$documents && $total === $goods;
}

/** Same eligibility for account actions, emails, details, bank links and QR. */
function pc_folio_bacs_stage(WC_Order $order): string {
    if (!pc_folio_bacs_managed($order)) return '';
    if ($order->get_parent_id() || $order->get_meta('_folio_split_from_order_id')
        || $order->get_created_via() === 'pc-folio-split') return 'part';
    if ($order->has_status(['cancelled', 'failed', 'refunded', 'trash'])) return 'closed';
    if ((float) $order->get_total_refunded() !== 0.0 || pc_folio_bacs_review($order)) return 'review';
    if ($order->has_status('completed')) return 'complete';
    if ($order->has_status('processing')) return 'processing';
    if (!$order->has_status('on-hold') || $order->is_paid() || $order->get_date_paid()
        || $order->get_transaction_id() || !$order->get_meta('_pc_bacs_basis')) return 'review';
    $basis = pc_folio_bacs_basis($order);
    if (!$basis || !hash_equals($basis, (string) $order->get_meta('_pc_bacs_basis'))) return 'review';
    return pc_folio_bacs_documents_match($order) ? 'pay' : 'review';
}

/** The native BACS gateway must see the real checkout cart even after a successful reservation. */
function pc_folio_bacs_await_gateway(WC_Order $order): bool {
    return $order->get_payment_method() === 'bacs' && pc_folio_bacs_managed($order)
        && !$order->get_parent_id() && !$order->get_date_paid() && (float) $order->get_total() > 0
        && in_array(current_filter(), ['woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed'], true);
}

/** A split parent may already be a draft when checkout checks needs_payment(). */
function pc_folio_bacs_dispatch(WC_Order $order): void {
    $id = (int) $order->get_id();
    add_filter('woocommerce_order_needs_payment', static function ($needed, $candidate) use ($id) {
        if ($candidate instanceof WC_Order && (int) $candidate->get_id() === $id
            && $candidate->get_payment_method() === 'bacs' && $candidate->has_status('pc-draft')
            && !$candidate->get_date_paid() && (float) $candidate->get_total() > 0
            && $candidate->get_meta('_folio_split_status') === 'split_created'
            && !doing_action('woocommerce_checkout_order_processed')
            && !doing_action('woocommerce_store_api_checkout_order_processed')) return true;
        return $needed;
    }, 99, 2);
}
