<?php
defined('ABSPATH') || exit;

function pc_folio_delivery_title(array $model, bool $expense): string {
    if (!empty($model['sources'])) return __('Combined payment invoice', 'pc-folio-customer-balance');
    return sprintf($expense ? __('Expense invoice No. %s', 'pc-folio-customer-balance')
        : __('Payment invoice No. %s', 'pc-folio-customer-balance'), $model['number']);
}

function pc_folio_delivery_copy_note(): string {
    return __('Informational copy from Folio. No signature. This is not a payment request.', 'pc-folio-customer-balance');
}

function pc_folio_delivery_personal(array $context): bool {
    $shared = defined('PC_GUEST_CUSTOMER_FOLIO_ID') ? PC_GUEST_CUSTOMER_FOLIO_ID : 'ИНЕТ КЛ';
    return !empty($context['user_id']) && trim($context['short_name']) !== ''
        && mb_strtoupper(trim($context['short_name'])) !== mb_strtoupper($shared);
}

function pc_folio_delivery_history_key(array $context, array $doc): string {
    return '_pc_folio_mail_' . hash('sha256', wp_json_encode([$context['short_name'], $doc['documentType'],
        $doc['documentId'], $doc['documentNumber'] ?? '', $doc['documentNumberSuffix'] ?? '', $doc['documentDate'] ?? '']));
}

/** Bind the opened document to the current session, owner and historical lines. Ignore changing catalogue data. */
function pc_folio_delivery_token(array $context, array $doc, array $invoice = []): string {
    $fields = array_flip(['sku', 'name', 'quantity', 'price', 'amount', 'returnLine']);
    $lines = [];
    foreach (($doc['items'] ?? []) as $item) $lines[] = array_intersect_key($item, $fields);
    return wp_create_nonce('pc_folio_export_' . hash('sha256', wp_json_encode([
        $context['user_id'], pc_folio_delivery_history_key($context, $doc),
        $doc['totalAmount'] ?? null, $doc['payerName'] ?? '', $doc['warehouseId'] ?? '', $lines, $invoice,
    ])));
}

function pc_folio_delivery_history(int $user, string $key): array {
    $records = get_user_meta($user, $key, true);
    $history = [];
    foreach (is_array($records) ? $records : [] as $event) {
        $history[] = [
            'date' => wp_date('d.m.Y H:i', $event['time']),
            'format' => $event['format'], 'manager' => $event['manager'],
            'recipient' => $event['recipient'], 'status' => $event['status'],
        ];
    }
    return $history;
}

function pc_folio_delivery_preview(array $context, array $doc): array {
    if (!pc_folio_delivery_personal($context)) return ['blocked' => true];
    $invoice = pc_folio_invoice_settings();
    $payment = !empty($invoice['confirmed']) ? [
        'paymentToken' => pc_folio_delivery_token($context, $doc, $invoice),
        'payee' => $invoice['name'], 'bank' => $invoice['bank'], 'ibanEnd' => substr($invoice['iban'], -4),
    ] : [];
    return $payment + [
        'token' => pc_folio_delivery_token($context, $doc),
        'history' => pc_folio_delivery_history($context['user_id'], pc_folio_delivery_history_key($context, $doc)),
    ];
}

/** The document history contains no files, full addresses, customer names or prices. */
function pc_folio_delivery_send(int $user, string $key, string $request, bool $manager, string $format,
    string $email, string $subject, string $body, string $filename, string $path) {
    $unknown = new WP_Error('mail_unknown', __('Sending was not confirmed. Reopen this document and check the email history and inbox before trying again.', 'pc-folio-customer-balance'));
    $previous = get_user_meta($user, $key, true);
    $events = is_array($previous) ? $previous : [];
    foreach ($events as $event) {
        if ($event['request'] === $request) return $event['status'] === 'accepted' ? true : $unknown;
    }
    $reserved = pc_folio_invoice_reserve_mail($user, $request);
    if (is_wp_error($reserved)) return $reserved;
    if ($reserved === 'accepted') return true;
    [$local, $domain] = explode('@', $email, 2);
    array_unshift($events, [
        'time' => time(), 'manager' => $manager, 'format' => $format, 'request' => $request,
        'recipient' => substr($local, 0, 1) . '***@' . substr($domain, 0, 1) . '***',
        'status' => 'unknown',
    ]);
    $events = array_slice($events, 0, 20);
    $slot = 'pc_folio_invoice_mail_' . $user;
    if (!update_user_meta($user, $key, $events, $previous)) {
        update_option($slot, ['request' => $request, 'status' => 'failed', 'until' => time() + 60], false);
        return new WP_Error('history_error', __('Could not save email history. No email was sent.', 'pc-folio-customer-balance'));
    }
    // A timeout or exception may follow acceptance. Keep the unconfirmed entry and never retry automatically.
    try {
        $accepted = wp_mail($email, str_replace(["\r", "\n"], ' ', $subject), $body, [], [$filename => $path]);
    } catch (Throwable $e) {
        return $unknown;
    }
    $final = $events;
    $final[0]['status'] = $accepted ? 'accepted' : 'failed';
    if (!update_user_meta($user, $key, $final, $events)) return $unknown;
    if ((get_option($slot, [])['request'] ?? '') === $request) {
        update_option($slot, ['request' => $request, 'status' => $final[0]['status'], 'until' => time() + 60], false);
    }
    return $accepted ? true : new WP_Error('mail_failed', __('The mail service did not accept the email. Check the recipient and email history.', 'pc-folio-customer-balance'));
}
