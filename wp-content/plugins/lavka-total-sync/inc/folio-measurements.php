<?php
/** Source fields are grams and millimetres, independent of the product's sale unit. */
defined('ABSPATH') || exit;

function lts_apply_folio_measurements(WC_Product $product, array $raw) {
    foreach (['weight', 'length', 'width', 'height'] as $field) {
        if (!isset($raw[$field])) continue; // Missing values do not erase manual data.
        if (!is_numeric($raw[$field]) || !is_finite((float) $raw[$field]) || (float) $raw[$field] < 0) {
            return new WP_Error('lts_invalid_measurement', 'FULL_SYNC_INVALID_MEASUREMENT', ['status' => 400]);
        }
        $weight = $field === 'weight';
        $unit = $weight ? get_option('woocommerce_weight_unit', 'kg') : get_option('woocommerce_dimension_unit', 'cm');
        if (!in_array($unit, $weight ? ['kg','g','lbs','oz'] : ['cm','mm','m','in','yd'], true)) {
            return new WP_Error('lts_unknown_unit', 'FULL_SYNC_UNKNOWN_WOO_UNIT', ['status' => 409]);
        }
        $value = $weight ? wc_get_weight((float) $raw[$field], $unit, 'g')
                         : wc_get_dimension((float) $raw[$field], $unit, 'mm');
        // A source zero denotes an unknown measurement, not a physical zero to display.
        $product->{'set_' . $field}($value > 0 ? $value : '');
        if ($weight) {
            if ($value > 0) $product->update_meta_data('_lts_weight_unit', $unit);
            else $product->delete_meta_data('_lts_weight_unit');
        }
    }
    return $product;
}

add_filter('woocommerce_rest_product_schema', static function ($properties) {
    $number = ['type' => 'number', 'minimum' => 0];
    $properties['lavka_folio_measurements'] = [
        'description' => 'Folio shipping weight in grams and dimensions in millimetres.',
        'type' => 'object', 'context' => ['edit'], 'additionalProperties' => false,
        'properties' => array_fill_keys(['weight', 'length', 'width', 'height'], $number),
        'x-lavka-units' => 'g-mm',
    ];
    return $properties;
});

add_filter('woocommerce_rest_pre_insert_product_object', static function ($product, $request) {
    if (is_wp_error($product)) return $product;
    if (!$request->has_param('lavka_folio_measurements')) {
        // Previous full-sync Java used native field names for raw g/mm. Leave ordinary Woo writes alone.
        if (!$request->has_param('lavka_supplier') ||
            !in_array('_ms_hash', array_column((array) $request['meta_data'], 'key'), true)) return $product;
        $raw = (array) $request['dimensions'];
        $raw['weight'] = $request['weight'];
        return lts_apply_folio_measurements($product, $raw);
    }
    if ($request->has_param('weight') || $request->has_param('dimensions')) {
        return new WP_Error('lts_conflicting_units', 'FULL_SYNC_CONFLICTING_MEASUREMENT_FIELDS', ['status' => 400]);
    }
    return lts_apply_folio_measurements($product, (array) $request['lavka_folio_measurements']);
}, 15, 2);
