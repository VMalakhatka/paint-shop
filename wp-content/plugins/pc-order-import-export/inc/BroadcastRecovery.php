<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** Restore a stopped preparation or narrow an offer, retaining the original audience and photo cache. */
final class BroadcastRecovery {
    public static function available(array $data): bool {
        if ($data['status'] === 'error' && !self::can_retry($data)) return false;
        if (!in_array($data['status'], ['preparing', 'error'], true) || ($data['format'] ?? '') !== 'offer' || !$data['groups'] || !$data['recipients']) return false;
        foreach ($data['groups'] as $group) {
            if (!empty($group['ready']) || ($data['status'] === 'preparing' && !empty($group['building']))) return false;
        }
        foreach ($data['recipients'] as $recipient) if ($recipient['status'] !== 'pending') return false;
        return true;
    }

    /** Retry only a failed preparation that never crossed the delivery boundary. */
    public static function can_retry(array $data): bool {
        if (($data['status'] ?? '') !== 'error' || empty($data['groups']) || empty($data['recipients'])
            || !empty($data['ready_at']) || !empty($data['auto_started_at'])
            || !in_array($data['kind'] ?? '', ['price','arrival'], true)) return false;
        foreach ($data['recipients'] as $recipient) {
            if (($recipient['status'] ?? '') !== 'pending' || isset($recipient['at'])
                || !isset($data['groups'][$recipient['group'] ?? ''])) return false;
        }
        return true;
    }

    public static function retry(int $id, int $revision): void {
        if (!current_user_can('manage_woocommerce')) throw new \RuntimeException('Forbidden');
        BroadcastStore::lock(static function () use ($id, $revision) {
            $data = BroadcastStore::get($id);
            if (!self::can_retry($data) || $revision !== ($data['preparation_revision'] ?? 0)) {
                throw new \RuntimeException(__('This action is unavailable for the current mailing state.', 'pc-order-import-export'));
            }
            // Keep completed files and their common stock snapshot. With no files, capture fresh stock.
            $hasReady = false;
            foreach ($data['groups'] as &$group) {
                if (!empty($group['ready'])) $hasReady = true;
                else unset($group['building']);
            }
            unset($group);
            if (!$hasReady) unset($data['stock_snapshot'], $data['stock_at']);
            $data['preparation_revision'] = $revision + 1;
            $data['auto_send'] = false;
            $data['preparation_retried'] = true;
            $data['error'] = '';
            $data['status'] = 'preparing';
            Broadcasts::queue_preparation($id);
            BroadcastStore::save($id, $data);
            BroadcastFailure::forget($id);
        });
    }

    private static function product_ids(string $text): array {
        global $wpdb;
        $skus = array_values(array_unique(array_filter(array_map('trim', explode("\n", $text)), 'strlen')));
        if (!$skus) throw new \RuntimeException(__('Enter one product SKU per line.', 'pc-order-import-export'));
        $ids = [];
        foreach (array_chunk($skus, 250) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT product_id, sku FROM {$wpdb->prefix}wc_product_meta_lookup WHERE sku IN ($placeholders)", ...$batch));
            if ($wpdb->last_error) throw new \RuntimeException(__('Could not read product SKUs. Try again.', 'pc-order-import-export'));
            $batch_skus = array_fill_keys($batch, true);
            foreach ($rows as $row) {
                if (isset($batch_skus[$row->sku])) $ids[(int)$row->product_id] = $row->sku;
            }
        }
        return [$skus, $ids];
    }

    public static function prepare(int $id, string $text): void {
        if (!current_user_can('manage_woocommerce')) throw new \RuntimeException('Forbidden');
        BroadcastStore::lock(static function () use ($id, $text) {
            $data = BroadcastStore::get($id);
            if (!self::available($data)) throw new \RuntimeException(__('This action is unavailable for the current mailing state.', 'pc-order-import-export'));
            [$skus, $by_id] = self::product_ids($text);
            $requested = array_keys($by_id);
            $selected = [];
            $selections = [];
            foreach ($data['groups'] as &$group) {
                $ids = array_values(array_intersect(BroadcastSelection::group_ids($group, $data), $requested));
                if (!$ids) throw new \RuntimeException(__('The SKU list has no products in a recipient’s original selection.', 'pc-order-import-export'));
                $selected += array_fill_keys($ids, true);
                unset($group['selection_key'], $group['ids'], $group['building']);
                $group += BroadcastSelection::reference($ids, $data['ids'], $selections);
            }
            unset($group);
            $data['selections'] = $selections;
            $matched = array_intersect_key($by_id, $selected);
            $data['recovery_skus'] = ['matched'=>count($selected), 'missing'=>array_values(array_diff($skus, $matched))];
            if (isset($data['photo_progress'])) {
                $progress = &$data['photo_progress'];
                foreach (['done','attempts'] as $field) $progress[$field] = array_intersect_key($progress[$field] ?? [], $selected);
                $progress['total'] = count($selected);
                unset($progress);
            }
            $data['error'] = '';
            $data['status'] = 'preparing';
            $data['preparation_revision'] = ($data['preparation_revision'] ?? 0) + 1;
            $data['auto_send'] = false;
            unset($data['stock_snapshot'], $data['stock_at']);
            // Queue under the same lock before saving. A failed enqueue leaves the error state retryable.
            Broadcasts::queue_preparation($id);
            BroadcastStore::save($id, $data);
        });
    }
}
