<?php
// Local WordPress integration test. No media uploads or WooCommerce save hooks.
use Lavka\ProductMediaUpload\SupplierCatalog;
use PhpOffice\PhpSpreadsheet\IOFactory;

if (!defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), ['local', 'development'], true)) {
    throw new RuntimeException('Run only in local/development WordPress.');
}
require_once dirname(__DIR__) . '/lavka-product-media-upload.php';
global $wpdb;
SupplierCatalog::install();
$catalog = new SupplierCatalog();
$registry = new ReflectionMethod($catalog, 'registry');
$table = $wpdb->prefix . 'lpmu_supplier_items';
$source = 'test' . bin2hex(random_bytes(6));
$config = ['name' => 'Lookup test', 'type' => 'xml', 'url' => 'https://example.org/feed', 'match_sku' => false];
$saved = get_option(SupplierCatalog::OPTION, []);
$posts = [];
$queries = [];
$check = static function ($ok, $message) {
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
};
$insert = static function ($table, $values) use ($wpdb) {
    if (!$wpdb->insert($table, $values)) { throw new RuntimeException($wpdb->last_error); }
    return (int) $wpdb->insert_id;
};
$product = static function ($sku, $type = 'product', $status = 'publish') use ($insert, $wpdb, &$posts) {
    $id = $insert($wpdb->posts, ['post_title' => $sku, 'post_type' => $type, 'post_status' => $status,
        'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '']);
    $posts[] = $id;
    $insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_sku', 'meta_value' => $sku]);
    return $id;
};
$stage = static function ($pid, $sku, $barcode, $manual = '') use ($source, $table, $insert) {
    $payload = ['sku' => $sku, 'barcode' => $barcode, 'kind' => 'image', 'images' => ['a.jpg', 'b.jpg']];
    return $insert($table, ['source' => $source, 'generation' => 'test', 'external_key' => hash('sha256', $sku),
        'sku' => $sku, 'barcode' => $barcode, 'name' => $sku, 'product_id' => $pid,
        'manual_sku' => $manual, 'payload' => wp_json_encode($payload)]);
};
$trace = static function ($query) use ($wpdb, &$queries) {
    if (str_contains($query, $wpdb->postmeta) && str_contains($query, 'm.meta_key')) { $queries[] = $query; }
    return $query;
};
$barcodeKeys = static fn() => ['_test_gtin', '_ean'];
$reject = static function ($reason) use ($catalog, $registry, $check) {
    try { $registry->invoke($catalog); }
    catch (RuntimeException $error) {
        $check($error->getMessage() === __('The product match changed. Refresh the catalogue or confirm the exact SKU again.', 'lavka-product-media-upload'), $reason);
        return;
    }
    throw new RuntimeException($reason);
};
try {
    update_option(SupplierCatalog::OPTION, $saved + [$source => $config], false);
    update_option('lpmu_supplier_active_' . $source, ['generation' => 'test'], false);
    add_filter('lavka_product_media_upload_barcode_meta_keys', $barcodeKeys);
    $code = '000' . random_int(1000000000, 9999999999);
    $sku = 'КЦМ-' . $source;
    $manual = 'ML-' . $source;
    $a = $product($sku);
    $b = $product($manual);
    $product(strtolower($manual));
    foreach (['_test_gtin', '_ean'] as $key) {
        $insert($wpdb->postmeta, ['post_id' => $a, 'meta_key' => $key, 'meta_value' => $code]);
    }
    $insert($wpdb->postmeta, ['post_id' => $product($source, 'product', 'trash'), 'meta_key' => '_ean', 'meta_value' => $code]);
    $first = $stage($a, 'ignored-supplier-sku', $code);
    $second = $stage($b, 'ignored-manual-sku', 'ignored-barcode', $manual);
    $_POST['selection'] = wp_slash(wp_json_encode([
        ['item' => $second, 'index' => 0, 'role' => 'main', 'extension' => 'jpg'],
        ['item' => $first, 'index' => 1, 'role' => 'gallery', 'position' => 1, 'extension' => 'jpg'],
        ['item' => $first, 'index' => 0, 'role' => 'main', 'extension' => 'jpg'],
    ]));
    add_filter('query', $trace);
    $result = $registry->invoke($catalog);
    $check(count($queries) === 1 && substr_count($queries[0], $code) === 1 && str_contains($queries[0], $manual)
        && !str_contains($queries[0], 'ignored-'), 'One live query for distinct eligible identifiers only');
    $tmp = wp_tempnam('lookup.xlsx');
    try {
        file_put_contents($tmp, base64_decode($result['xlsx'], true));
        $book = IOFactory::load($tmp);
        $rows = $book->getActiveSheet()->toArray();
        $book->disconnectWorksheets();
        $check(array_column(array_slice($rows, 1), 0) === [$manual, $sku, $sku]
            && $rows[2][2] === "supplier-$first-1.jpg" && $rows[2][3] === 'gallery' && (int) $rows[2][4] === 1,
            'Selection order, repeated product, leading zeros, manual SKU and gallery position survive XLSX');
    } finally { unlink($tmp); }

    $feed = static function () use ($code, $manual) {
        for ($i = 0; $i < 501; $i++) {
            yield ['id' => (string) $i, 'images' => [], 'sku' => $manual, 'barcode' => $code, 'name' => '', 'brand' => '', 'category' => ''];
        }
    };
    $queries = [];
    $config['match_sku'] = true;
    $stream = (new ReflectionMethod($catalog, 'matched_rows'))->invoke($catalog, $feed(), $config, [hash('sha256', '500') => $manual]);
    $matched = iterator_to_array($stream, false);
    $check(count($queries) === 2 && count($matched) === 501 && $matched[0]['match']['state'] === 'ambiguous'
        && $matched[500]['match'] === ['id' => $b, 'state' => 'manual'], 'Feed batches detect conflicts and retain the final manual match');

    $queries = [];
    $empty = [['sku' => $sku, 'barcode' => '', 'manual_sku' => '', 'use_sku' => false]];
    $stream = (new ReflectionMethod($catalog, 'match_batch'))->invoke($catalog, $empty);
    $check(iterator_to_array($stream)[0]['match']['state'] === 'unmatched' && !$queries,
        'An empty barcode with SKU matching disabled never triggers an unfiltered query');

    $wpdb->update($table, ['manual_sku' => 'missing-' . $source], ['id' => $first]);
    $reject('Stale manual SKU cannot fall back to a valid barcode');
    $wpdb->update($table, ['manual_sku' => ''], ['id' => $first]);
    $variation = $product('variation-' . $source, 'product_variation');
    $insert($wpdb->postmeta, ['post_id' => $variation, 'meta_key' => '_test_gtin', 'meta_value' => $code]);
    $reject('New owner outside the selected products blocks a duplicate barcode');
    $wpdb->update($wpdb->postmeta, ['meta_value' => 'changed'], ['post_id' => $a, 'meta_value' => $code]);
    $reject('A barcode reassigned to another product cannot change the destination');
    $wpdb->update($table, ['manual_sku' => $sku], ['id' => $first]);
    $product($manual);
    $reject('A duplicated manual SKU blocks the registry');
} finally {
    remove_filter('query', $trace);
    remove_filter('lavka_product_media_upload_barcode_meta_keys', $barcodeKeys);
    $wpdb->delete($table, ['source' => $source]);
    delete_option('lpmu_supplier_active_' . $source);
    update_option(SupplierCatalog::OPTION, $saved, false);
    foreach ($posts as $pid) {
        $wpdb->delete($wpdb->postmeta, ['post_id' => $pid]);
        $wpdb->delete($wpdb->posts, ['ID' => $pid]);
        clean_post_cache($pid);
    }
}
