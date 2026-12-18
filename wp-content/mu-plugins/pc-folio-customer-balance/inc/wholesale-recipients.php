<?php
defined('ABSPATH') || exit;

const PC_FOLIO_WHOLESALE_OPTION = 'pc_folio_wholesale_recipients';

/** One signed list and one stable recipient ID. Never derive invoice recipients from checkout or POST. */
function pc_folio_wholesale_pack(array $recipients, string $default) {
    $ibans = [];
    if (!isset($recipients[$default])) {
        return new WP_Error('missing_default', __('Choose a default recipient for Folio invoices.', 'pc-folio-customer-balance'));
    }
    foreach ($recipients as $id => $row) {
        if (!is_string($id) || !wp_is_uuid($id, 4) || !is_array($row)
            || array_keys($row) !== ['name', 'tax_id', 'iban', 'bank', 'mfo']
            || count(array_filter($row, 'is_string')) !== 5) {
            return new WP_Error('invalid_recipient', __('Check the payment recipient fields.', 'pc-folio-customer-balance'));
        }
        $valid = pc_folio_invoice_validate_settings($row + ['confirmed' => true]);
        if (is_wp_error($valid)) return $valid;
        if (!preg_match('/^UA[0-9]{27}$/D', $row['iban']) || substr($row['iban'], 4, 6) !== $row['mfo']) {
            return new WP_Error('invalid_mfo', __('The bank code (MFO) must match the IBAN.', 'pc-folio-customer-balance'));
        }
        if (isset($ibans[$row['iban']])) {
            return new WP_Error('duplicate_iban', __('This IBAN is already in the recipient list.', 'pc-folio-customer-balance'));
        }
        $ibans[$row['iban']] = true;
    }
    $data = ['version' => 1, 'default' => $default, 'recipients' => $recipients];
    $json = wp_json_encode($data);
    if (!is_string($json)) return new WP_Error('invalid_recipient', __('Check the payment recipient fields.', 'pc-folio-customer-balance'));
    $data['proof'] = hash_hmac('sha256', PC_FOLIO_WHOLESALE_OPTION . ':' . $json, wp_salt('auth'));
    return $data;
}

function pc_folio_wholesale_read() {
    $saved = get_option(PC_FOLIO_WHOLESALE_OPTION, null);
    if ($saved === null) return ['recipients' => [], 'default' => '', 'proof' => 'empty'];
    if (is_array($saved) && ($saved['version'] ?? 0) === 1 && is_array($saved['recipients'] ?? null)
        && is_string($saved['default'] ?? null) && is_string($saved['proof'] ?? null)) {
        $checked = pc_folio_wholesale_pack($saved['recipients'], $saved['default']);
        if (!is_wp_error($checked) && hash_equals($checked['proof'], $saved['proof'])) return $checked;
    }
    return new WP_Error('unverified', __('The recipient list could not be verified. Payment invoices are blocked. Contact the administrator.', 'pc-folio-customer-balance'));
}

function pc_folio_wholesale_default(): array {
    $state = pc_folio_wholesale_read();
    if (is_wp_error($state) || !$state['default']) return [];
    return $state['recipients'][$state['default']] + ['confirmed' => true];
}

/** Apply exactly one explicit edit to a verified state. An edit never implicitly changes the default. */
function pc_folio_wholesale_change(array $state, array $post) {
    if (!is_string($post['revision'] ?? null) || !hash_equals($state['proof'], $post['revision'])) {
        return new WP_Error('stale', __('The recipient list has changed. Reload this page and check the details again.', 'pc-folio-customer-balance'));
    }
    $id = $post['recipient_id'] ?? null;
    $rows = $state['recipients'];
    $default = $state['default'];
    if (!is_string($id) || ($id !== '' && !isset($rows[$id])) || ($post['confirmed'] ?? '') !== '1') {
        return new WP_Error('not_confirmed', __('Check and confirm the payment recipient.', 'pc-folio-customer-balance'));
    }
    $data = $post['recipient'] ?? null;
    $row = [];
    foreach (['name', 'tax_id', 'iban', 'bank', 'mfo'] as $field) {
        if (!is_array($data) || !is_string($data[$field] ?? null) || mb_strlen($data[$field]) > 200) {
            return new WP_Error('invalid_recipient', __('Check the payment recipient fields.', 'pc-folio-customer-balance'));
        }
        $row[$field] = trim(sanitize_text_field($data[$field]));
    }
    $row['iban'] = strtoupper(preg_replace('/\s+/u', '', $row['iban']));
    if ($id === '') $id = wp_generate_uuid4();
    $rows[$id] = $row;
    if (($post['make_default'] ?? '') === '1') $default = $id;
    return pc_folio_wholesale_pack($rows, $default);
}
