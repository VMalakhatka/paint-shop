<?php
// wp --user=test-admin eval-file ... on a disposable WooCommerce installation only.
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'folio_measures_test'
    || wp_get_environment_type() !== 'local' || !current_user_can('manage_woocommerce')) {
    throw new RuntimeException('Disposable local WooCommerce test database required');
}
$check = static function ($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
};
$req = static function ($method, $path, $params) {
    $r = new WP_REST_Request($method, '/wc/v3/' . $path);
    $r->set_body_params($params);
    return rest_do_request($r);
};
$schema = $req('OPTIONS', 'products', [])->get_data();
$check($schema['schema']['properties']['lavka_folio_measurements']['x-lavka-units'] === 'g-mm', 'schema');
update_option('woocommerce_weight_unit', 'kg');
update_option('woocommerce_dimension_unit', 'cm');
update_option('pnpm_settings', ['weight_mode' => 'grams']);
update_option('pnpm_location_mappings', [1 => ['enabled' => 'yes', 'city_ref' => 'test-only']]);
$parcel = static function ($p, $qty) {
    $result = (new Paint\NovaPoshta\Domain\CartShipmentBuilder())->build(['contents' => [
        ['data' => $p, 'quantity' => $qty, 'pc_alloc_plan' => [1 => $qty], 'line_total' => 100]
    ]]);
    if ($result['errors']) throw new RuntimeException(implode('; ', $result['errors']));
    return $result['shipments'][0];
};
$source = ['weight' => 66, 'length' => 45, 'width' => 45, 'height' => 70];
$response = $req('POST', 'products', ['name' => 'Measurement fixture', 'status' => 'draft',
    'regular_price' => '37', 'lavka_folio_measurements' => $source]);
$check($response->get_status() === 201, 'REST create: '.wp_json_encode($response->get_data()));
$id = $response->get_data()['id'];
$p = wc_get_product($id);
$check($p->get_weight() === '0.066' && $p->get_length() === '4.5' && $p->get_width() === '4.5'
    && $p->get_height() === '7' && $p->get_meta('_lts_weight_unit') === 'kg', 'stored kg/cm');
$check($parcel($p, 3)['weight_kg'] === 0.198, 'no second division by 1000');
$old = new WC_Product_Simple();
$old->set_weight('66');
$check($parcel($old, 3)['weight_kg'] === 0.198, 'unmigrated weight still grams');
foreach ([1, 2] as $pass) {
    $response = $req('POST', 'products/batch', ['update' => [['id' => $id,
        'lavka_folio_measurements' => ['weight' => 73, 'width' => 0]]]]);
    $check(($response->get_data()['update'][0]['id'] ?? 0) === $id, 'batch update');
    $p = wc_get_product($id);
    $check($p->get_weight() === '0.073' && $p->get_width() === '' && $p->get_length() === '4.5'
        && $p->get_regular_price() === '37' && $parcel($p, 3)['weight_kg'] === 0.219, 'repeat / partial update');
}
$bad = $req('PUT', 'products/'.$id, ['weight' => '9', 'lavka_folio_measurements' => $source]);
$check($bad->get_status() === 400 && wc_get_product($id)->get_weight() === '0.073', 'reject ambiguous units');
$req('PUT', 'products/'.$id, ['weight' => '0.225']);
$check(wc_get_product($id)->get_weight() === '0.225', 'standard Woo field still kg');
$response = $req('PUT', 'products/'.$id, ['weight' => '73.0', 'lavka_supplier' => '',
    'meta_data' => [['key' => '_ms_hash', 'value' => 'legacy-java']]]);
$check($response->get_status() === 200 && wc_get_product($id)->get_weight() === '0.073', 'previous Java payload');
$sku = 'physical-fixture-'.wp_generate_uuid4();
$fallback = lts_upsert_product_from_item(['sku' => $sku, 'name' => 'PHP fixture', 'hash' => 'php', 'weight' => 73, 'height' => 70], []);
$check($fallback['ok'], 'legacy importer');
$legacy = wc_get_product($fallback['post_id']);
$check($legacy->get_weight() === '0.073' && $legacy->get_height() === '7'
    && $legacy->get_meta('_lts_weight_unit') === 'kg', 'legacy physical fields');
$variation = new WC_Product_Variation();
$variation->set_parent_id($id);
$variation->set_parent_data(['weight' => '0.073']);
$check($parcel($variation, 3)['weight_kg'] === 0.219, 'variation inherits normalized parent weight');
$variation->set_weight('225');
$check($parcel($variation, 3)['weight_kg'] === 0.675, 'own legacy variation weight ignores parent marker');
update_option('woocommerce_weight_unit', 'g');
update_option('woocommerce_dimension_unit', 'mm');
$p = new WC_Product_Simple();
lts_apply_folio_measurements($p, $source);
$check($p->get_weight() === '66' && $p->get_width() === '45' && $parcel($p, 3)['weight_kg'] === 0.198, 'g/mm shop');
$check(is_wp_error(lts_apply_folio_measurements($p, ['weight' => -5])), 'negative input');
echo "Folio measurements: schema, REST create/batch, repeat, zero, legacy weight and checkout passed.\n";
