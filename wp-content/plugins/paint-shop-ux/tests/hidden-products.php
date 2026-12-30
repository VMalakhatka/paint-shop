<?php
/** Standalone regression test: php tests/hidden-products.php */
define('ABSPATH', __DIR__);
$hooks = $removed = [];
function add_filter($hook, $callback, $priority, $args) { $GLOBALS['hooks'][$hook] = $callback; }
function add_action($name, $cb, $priority) { $GLOBALS['early'][$name][$priority] = $cb; }
function remove_action($hook, $callback, $priority = 10) { $GLOBALS['removed'][] = $callback; }
function is_admin() { return $GLOBALS['admin'] ?? false; }
function absint($value) { return abs((int) $value); }
function status_header($status) { $GLOBALS['status'] = $status; }
function nocache_headers() { $GLOBALS['uncached'] = true; }
function wp_list_pluck($rows, $key) { return array_column($rows, $key); }
function __($message, $domain) { return $message; }
function get_post($id) {
    $type = [7 => 'page', 8 => 'product_variation'][$id] ?? 'product';
    return (object) ['ID' => $id, 'post_type' => $type, 'post_parent' => $id === 8 ? 2 : 0];
}
function get_the_terms($post, $taxonomy) {
    expect($taxonomy === 'product_visibility', 'Only use the Woo visibility taxonomy');
    $slugs = [
        2 => ['exclude-from-search', 'featured', 'exclude-from-catalog'],
        3 => ['exclude-from-catalog'], 4 => ['exclude-from-search'],
        5 => ['outofstock'], 6 => ['exclude-from-search', 'exclude-from-catalog', 'outofstock'],
    ][$post->ID] ?? [];
    return array_map(static fn($v) => (object) ['slug' => $v], $slugs);
}
class WP_REST_Response {
    public function __construct(private array $data) {}
    public function get_data() { return $this->data; }
    public function set_data($data) { $this->data = $data; }
}
class WP_Error {
    public function __construct($code, $message, public array $data) {}
}
class StoreRequest {
    public function __construct(public string $route, public array $params = []) {}
    public function get_method() { return 'GET'; }
    public function get_route() { return $this->route; }
    public function get_url_params() { return $this->params; }
}
class ProductQuery {
    public $posts, $post, $queried_object, $queried_object_id, $is_feed = false;
    public $post_count = 1, $found_posts = 1, $max_num_pages = 1, $main = true, $missing = false;
    public function __construct($id) {
        $this->queried_object_id = $id;
        $this->queried_object = $this->post = get_post($id);
        $this->posts = [$this->post];
    }
    public function is_main_query() { return $this->main; }
    public function is_singular($types) { return in_array($this->post->post_type, $types, true); }
    public function get_queried_object_id() { return $this->queried_object_id; }
    public function get($key) { return 0; }
    public function set_404() { $this->missing = true; }
}
function expect($ok, $label) { if (!$ok) throw new RuntimeException($label); }
require dirname(__DIR__) . '/inc/hidden-products.php';
$handle = $hooks['pre_handle_404'];
$add = $hooks['woocommerce_add_to_cart_validation'];
$embed = $hooks['is_post_embeddable'];
$api = $hooks['rest_request_after_callbacks'];
foreach ([1, 3, 4, 5, 7] as $id) {
    expect(!$handle(false, new ProductQuery($id)), 'Visible, partial, out-of-stock or unrelated');
    expect($add(true, $id) && !$add(false, $id), 'Preserve cart rejection by another plugin');
}
$q = new ProductQuery(2);
$q->main = false;
expect(!$handle(false, $q), 'Leave secondary queries alone');
$admin = true;
expect(!$handle(false, new ProductQuery(2)), 'Keep the editing screen');
$admin = false;
expect(!PSU_Hidden_Products::blocked(), 'Unrelated requests do not get noindex');
foreach ([2, 6, 8] as $id) {
    $q = new ProductQuery($id);
    expect($handle(false, $q) && $q->missing && $status === 404 && $uncached, 'Real uncached 404');
    expect(!$q->posts && !$q->post && !$q->queried_object && !$q->post_count && !$q->queried_object_id, 'No product data');
    expect(!$add(true, $id) && !$embed(true, get_post($id)), 'No direct cart or embed access');
}
expect(empty($early), 'Normal GET keeps the helpful HTML 404');
foreach ([['GET', true, 2, true], ['GET', true, 3, false], ['HEAD', false, 2, true],
    ['HEAD', false, 1, false], ['POST', true, 2, false]] as [$method,$feed,$id,$skip]) {
    $early = [];
    $_SERVER['REQUEST_METHOD'] = $method;
    $q = new ProductQuery($id);
    $q->is_feed = $feed;
    $handle(false, $q);
    expect(isset($early['template_redirect'][-1000]) === $skip, 'Only hidden feeds and HEAD skip the template');
}
expect(PSU_Hidden_Products::blocked() && in_array('redirect_canonical', $removed, true), 'No SEO redirect');
foreach (['id' => 2, 'slug' => 'example'] as $name => $value) {
    $request = new StoreRequest('/wc/store/v1/products/' . $value, [$name => $value]);
    $result = $api(new WP_REST_Response(['id' => 2]), null, $request);
    expect($result instanceof WP_Error && $result->data['status'] === 404, 'Store API hides product');
}
$batch = new WP_REST_Response([['id' => 2], ['id' => 3]]);
$result = $api($batch, null, new StoreRequest('/wc/store/v1/products'));
expect($result->get_data() === [['id' => 3]], 'Public collection excludes hidden products');
$sync = new WP_REST_Response(['id' => 2]);
expect($api($sync, null, new StoreRequest('/wc/v3/products/2', ['id' => 2])) === $sync, 'Woo REST still works');
echo "Hidden products OK\n";
