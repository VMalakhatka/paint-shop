<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

final class BroadcastSelection {
    /** A group without a selection inherits the complete catalogue, including its order. */
    public static function reference(array $ids, array $catalogue, array &$selections): array {
        if ($ids === $catalogue) return [];
        $key = hash('sha256', serialize($ids));
        $selections[$key] ??= $ids;
        // Older workers see an empty list rather than exposing a broader selection.
        return ['selection_key' => $key, 'ids' => []];
    }

    public static function compact(array &$data): void {
        $catalogue = $data['ids'] ?? [];
        $selections = $data['selections'] ?? [];
        foreach ($data['groups'] as &$group) {
            if (isset($group['selection_key'])) {
                self::group_ids($group, $data);
            } elseif (isset($group['ids'])) {
                $selection = self::reference($group['ids'], $catalogue, $selections);
                unset($group['ids']);
                $group += $selection;
            }
        }
        unset($group);
        if ($selections) $data['selections'] = $selections;
    }

    public static function group_ids(array $group, array $data): array {
        if (isset($group['selection_key'])) {
            $ids = $data['selections'][$group['selection_key']] ?? null;
            if (!is_array($ids)) throw new \RuntimeException(__('The product selection for this mailing is missing.','pc-order-import-export'));
            return $ids;
        }
        return $group['ids'] ?? $data['ids'] ?? [];
    }
}
