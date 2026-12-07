<?php
namespace Paint\NovaPoshta\Infrastructure;

defined('ABSPATH') || exit;

/** Store only controlled field names and carrier error codes, never a provider payload. */
final class CarrierWriteFailure
{
    private const FIELDS = [
        'ContactSender', 'SendersPhone', 'SenderAddress', 'CitySender', 'Sender', 'ContactRecipient',
        'RecipientsPhone', 'RecipientAddress', 'CityRecipient', 'Recipient', 'FirstName', 'LastName',
        'MiddleName', 'Phone', 'Weight', 'SeatsAmount', 'OptionsSeat', 'Cost', 'PayerType',
        'PaymentMethod', 'ServiceType', 'BackwardDeliveryData', 'AfterpaymentOnGoodsCost',
    ];

    public static function capture(string $stage, $response): array
    {
        $info = ['stage' => $stage, 'reason' => 'unconfirmed', 'codes' => [], 'fields' => [], 'validation' => []];
        if (is_wp_error($response)) {
            $info['reason'] = match ($response->get_error_code()) {
                'pnpm_api_busy', 'pnpm_api_rate_limited' => 'busy',
                'pnpm_api_unavailable' => 'connection',
                'pnpm_api_invalid_response' => 'invalid_response',
                default => 'unconfirmed',
            };
            return $info;
        }
        if (!is_array($response)) return $info;
        $contactRejected = false;
        if ($stage === 'recipient' && ($response['success'] ?? null) === true) {
            $contact = $response['data'][0]['ContactPerson'] ?? [];
            $contact = $contact[0] ?? $contact;
            if (is_array($contact) && ($contact['success'] ?? null) === false) {
                $contactRejected = true;
                $response = $contact;
            }
        }
        $errors = (array) ($response['errors'] ?? []);
        foreach ((array) ($response['errorCodes'] ?? []) as $code) {
            if (is_scalar($code) && preg_match('/^\d{8,12}$/D', (string) $code)) $info['codes'][] = (string) $code;
        }
        if ($contactRejected) {
            $info['reason'] = 'contact_rejected';
        } elseif (($response['success'] ?? null) === false && empty($response['data']) && ($errors || $info['codes'])) {
            $info['reason'] = 'rejected';
        }
        foreach ($errors as $error) {
            if (!is_string($error)) continue;
            if (preg_match('/\b(not (?:selected|specified|set|filled)|required|missing)\b/i', $error)) $info['validation'][] = 'required';
            if (preg_match('/\b(not found|does not exist)\b/i', $error)) $info['validation'][] = 'not_found';
            if (preg_match('/\b(invalid|incorrect|not valid)\b/i', $error)) $info['validation'][] = 'invalid';
            $words = preg_split('/[^a-z]+/i', strtolower($error), -1, PREG_SPLIT_NO_EMPTY);
            foreach (self::FIELDS as $field) {
                if (in_array(strtolower($field), $words, true)) $info['fields'][] = $field;
            }
        }
        $info['codes'] = array_slice(array_values(array_unique($info['codes'])), 0, 5);
        $info['validation'] = array_values(array_unique($info['validation']));
        $info['fields'] = array_values(array_unique($info['fields']));
        return $info;
    }

    public static function message(array $info): string
    {
        $recipient = ($info['stage'] ?? '') === 'recipient';
        $reason = $info['reason'] ?? '';
        if ($recipient) {
            $stage = match ($reason) {
                'contact_rejected' => __('Nova Poshta rejected the recipient contact. The recipient record may already exist. The TTN request was not sent.', 'paint-nova-poshta-multishipping'),
                'rejected' => __('Nova Poshta rejected the recipient request. The TTN request was not sent.', 'paint-nova-poshta-multishipping'),
                default => __('The recipient registration result is unconfirmed. The TTN request was not sent.', 'paint-nova-poshta-multishipping'),
            };
        } else {
            $stage = $reason === 'rejected'
                ? __('Nova Poshta rejected the TTN registration request.', 'paint-nova-poshta-multishipping')
                : __('Nova Poshta did not confirm the result of the TTN registration request.', 'paint-nova-poshta-multishipping');
        }
        $details = match ($reason) {
            'busy' => __('The carrier service was busy or limited requests.', 'paint-nova-poshta-multishipping'),
            'connection' => __('The carrier connection failed.', 'paint-nova-poshta-multishipping'),
            'invalid_response' => __('The carrier response could not be read.', 'paint-nova-poshta-multishipping'),
            default => '',
        };
        foreach ((array) ($info['validation'] ?? []) as $issue) {
            $details .= ' ' . match ($issue) {
                'required' => __('A required value was not provided.', 'paint-nova-poshta-multishipping'),
                'not_found' => __('A referenced record was not found in the carrier directory.', 'paint-nova-poshta-multishipping'),
                'invalid' => __('The carrier reported an invalid value.', 'paint-nova-poshta-multishipping'),
                default => '',
            };
        }
        $fields = array_intersect(self::FIELDS, (array) ($info['fields'] ?? []));
        if ($fields) {
            $details .= ' ' . sprintf(__('Fields reported by Nova Poshta: %s.', 'paint-nova-poshta-multishipping'), implode(', ', $fields));
            if (array_intersect(['ContactSender','SendersPhone'], $fields)) {
                $details .= ' ' . __('Check the warehouse sender mapping and phone in Nova Poshta settings.', 'paint-nova-poshta-multishipping');
            }
        }
        $codes = array_filter((array) ($info['codes'] ?? []), static fn($v) => is_string($v) && preg_match('/^\d{8,12}$/D', $v));
        if ($codes) $details .= ' ' . sprintf(__('Nova Poshta error code: %s.', 'paint-nova-poshta-multishipping'), implode(', ', $codes));
        if (trim($details) === '') $details = __('No specific cause could be identified from the carrier response.', 'paint-nova-poshta-multishipping');
        return $stage . ' ' . trim($details) . ' ' . __('Ask an administrator to check the result in the Nova Poshta business account before any further action.', 'paint-nova-poshta-multishipping');
    }
}
