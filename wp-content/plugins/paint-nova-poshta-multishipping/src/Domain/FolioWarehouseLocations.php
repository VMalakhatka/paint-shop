<?php
namespace Paint\NovaPoshta\Domain;

defined('ABSPATH') || exit;

/** Physical dispatch locations configured for the accounting warehouses. */
final class FolioWarehouseLocations
{
    /** An ambiguous warehouse is retained with location zero so callers cannot guess. */
    public static function byWarehouse(): array
    {
        $map = [];
        $terms = get_terms(['taxonomy'=>'location', 'hide_empty'=>false]);
        if (is_wp_error($terms)) return [];
        foreach ($terms as $term) {
            $location = (int)$term->term_id;
            $warehouses = function_exists('lavka_get_location_folio_warehouses')
                ? lavka_get_location_folio_warehouses($location)
                : get_term_meta($location, 'lavka_folio_warehouses', true);
            foreach ((array)$warehouses as $warehouse) {
                $id = (string)($warehouse['id'] ?? '');
                if ($id === '') continue;
                $map[$id] = isset($map[$id]) && $map[$id] !== $location ? 0 : $location;
            }
        }
        return $map;
    }
}
