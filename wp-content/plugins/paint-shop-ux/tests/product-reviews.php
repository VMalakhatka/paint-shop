<?php
/** Standalone review policy and lifecycle checks. No WordPress installation or customer data. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/inc/product-reviews.php';
use PSU_Product_Reviews as Reviews;

function expect($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function __($s, $domain) { return $s; }
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook] = $callback; }
function add_action(...$args) { add_filter(...$args); }
function get_current_blog_id() { return 1; }
function get_current_user_id() { return $GLOBALS['user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function current_user_can($cap) { return get_current_user_id() === 99; }
function get_post_type($id) { return $id === 9 ? 'page' : 'product'; }
function get_post_status($id) { return $id === 6 ? 'draft' : 'publish'; }
function post_password_required($id) { return $id === 5; }
function wc_review_ratings_enabled() { return true; }
function comments_open($id) { return $id !== 4; }
function wp_verify_nonce($value, $action) { return $value === $action . '_' . get_current_user_id(); }
function sanitize_textarea_field($text) { return trim(strip_tags($text)); }
function wp_slash($data) { return $data; }
function is_wp_error($obj) { return $obj instanceof WP_Error; }
class WP_Error { public function __construct($code, $message, public $data) {} }
class WP_Comment extends stdClass {}
class PSU_Hidden_Products { static function hidden($id) { return $id === 3; } }
class PSU_Archive_Sitemap { static function contains_product($id) { return $id === 8; } }
class PSU_Product_Review_Orders {
    static function eligible($id, $fresh = false) {
        expect($fresh, 'Always recheck under the current identity on submit');
        return $id !== 7;
    }
}

$store = $metadata = $hooks = $flash = [];
$user = 12;
$wpdb = new class {
    public $prefix = 'site_', $comments = 'site_comments', $last_error = '', $lock = false, $busy = false;
    function prepare($sql, ...$args) { return [$sql, $args]; }
    function get_var($statement) {
        [$sql, $args] = $statement;
        if (str_contains($sql, 'GET_LOCK(')) {
            if ($this->busy) return 0;
            expect(!$this->lock, 'Unexpected lock');
            $this->lock = $args[0];
            return 1;
        }
        if (str_contains($sql, 'RELEASE_LOCK(')) {
            expect($this->lock === $args[0], 'Released the wrong lock');
            $this->lock = false;
            return 1;
        }
        expect($this->lock && str_contains($sql, 'comment_parent = 0'), 'Ownership read outside lock or included replies');
        foreach (array_reverse($GLOBALS['store']) as $row) {
            if ($row->user_id === $args[0] && $row->comment_post_ID === $args[1]) return $row->comment_ID;
        }
        return null;
    }
};
function wp_insert_comment($data) {
    global $store, $metadata, $wpdb;
    expect($wpdb->lock, 'Unserialized insert');
    $id = count($store) + 1;
    $row = new WP_Comment();
    foreach ($data as $key => $val) $row->$key = $val;
    $row->comment_ID = $id;
    $store[$id] = $row;
    $metadata[$id] = $data['comment_meta'];
    return $id;
}
function wp_update_comment($data, $return_errors) {
    global $store, $metadata, $wpdb;
    expect($wpdb->lock && $return_errors, 'Unserialized update');
    if (!empty($GLOBALS['fail'])) return new WP_Error('db', '', 500);
    $id = $data['comment_ID'];
    $store[$id]->comment_approved = $data['comment_approved'];
    $store[$id]->comment_content = $data['comment_content'];
    $metadata[$id] = $data['comment_meta'];
    return 0; // A rating-only change need not update a column in wp_comments.
}
function get_comment($id) { return $GLOBALS['store'][$id] ?? null; }
function get_comment_meta($id, $key, $single) { return $GLOBALS['metadata'][$id][$key] ?? ''; }
function get_comments($args) {
    expect($args['parent'] === 0 && $args['status'] === ['approve','hold'], 'Include own pending but no spam or replies');
    return array_filter($GLOBALS['store'], fn($row) => $row->user_id === $args['user_id']
        && in_array($row->comment_post_ID, $args['post__in'], true));
}
function get_permalink($id) { return '/product/' . $id . '/'; }
function get_transient($key) { return $GLOBALS['flash'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['flash'][$key]); }
function form($id = 1, $review = 0) {
    return ['product_id' => (string) $id, 'review_id' => (string) $review,
        'psu_review_nonce' => "psu_product_review_{$id}_{$review}_" . get_current_user_id(),
        'rating' => '1', 'review_text' => 'На склі сохне 1.5 години.'];
}
Reviews::boot();
foreach (['pre_comment_approved', 'rest_pre_insert_comment', 'admin_post_psu_product_review',
    'admin_post_nopriv_psu_product_review', 'comments_template'] as $hook) {
    expect(is_callable($hooks[$hook]), 'Missing hook ' . $hook);
}
$user = 0;
expect(Reviews::save(form()) === 'denied', 'Guest');
$user = 12;
foreach ([3,4,5,6,7,8,9] as $id) expect(Reviews::save(form($id)) === 'denied', 'Unavailable product or order ' . $id);
foreach (['psu_review_nonce' => 'invalid', 'product_id' => '2', 'review_id' => '1'] as $key => $val) {
    expect(Reviews::save([$key => $val] + form()) === 'denied', 'Nonce scope ' . $key);
}
foreach (['0', '-1', '6', '1.0', '1a', '5' . "\n", ['5']] as $value) {
    expect(Reviews::save(['rating' => $value] + form()) === 'invalid', 'Rating validation');
}
foreach (['   ', ['text'], "\u{200B}", str_repeat('а', 3001), '<b></b>'] as $value) {
    expect(Reviews::save(['review_text' => $value] + form()) === 'invalid', 'Text validation');
}
foreach (['test.com.ua', 'https://test', 'www.test', 'x&#46;org', 'Лінк <a href="/abc">тут</a>', 'example.xyz'] as $value) {
    expect(Reviews::save(['review_text' => $value] + form()) === 'links', 'Link ' . $value);
}
$wpdb->busy = true;
expect(Reviews::save(form()) === 'retry' && !$store, 'Fail closed on lock timeout');
$wpdb->busy = false;
expect(Reviews::own(1) === null, 'No review yet');
expect(Reviews::save(form() + ['user_id' => 999, 'comment_approved' => 1]) === 'saved', 'Valid negative review');
expect(!$wpdb->lock && $metadata[1] === ['rating' => 1, 'verified' => 1]
    && Reviews::own(1)->user_id === 12 && $store[1]->comment_approved === 0, 'Pending, verified and attributed');
expect(Reviews::save(form()) === 'retry' && count($store) === 1 && !$wpdb->lock, 'Double submit');
$user = 13;
expect(!Reviews::own(1) && Reviews::save(form(1,1)) === 'retry', 'Different buyer cannot see pending or edit');
expect(Reviews::save(form()) === 'saved' && count($store) === 2, 'Separate buyer of same product');
$user = 12;
expect(Reviews::save(form(2,1)) === 'retry', 'Wrong product');
$store[1]->comment_approved = 1;
$fail = true;
expect(Reviews::save(form(1,1)) === 'retry' && !$wpdb->lock && $store[1]->comment_approved === 1, 'Failed edit');
$fail = false;
expect(Reviews::save(['rating' => '5', 'review_text' => '<b>Інша думка</b>'] + form(1,1)) === 'saved'
    && $store[1]->comment_content === 'Інша думка' && $store[1]->comment_approved === 0
    && $metadata[1]['rating'] === 5 && count($store) === 2, 'Moderate edited review again');
$raw = ['comment_post_ID' => 1];
expect(Reviews::guard(1, $raw)->data === 403 && is_wp_error(Reviews::guard_rest($raw)), 'Direct submission');
expect(Reviews::guard(1, ['comment_post_ID' => 9]) === 1, 'Unrelated comment');
$reply = $raw + ['comment_parent' => 1];
expect(is_wp_error(Reviews::guard(1, $reply)), 'Customer reply cannot bypass review checks');
$user = 99;
expect(Reviews::guard(1, $reply) === 1 && is_wp_error(Reviews::guard(1, ['comment_post_ID' => 2] + $reply)), 'Staff reply');
expect(Reviews::approved_only(['post_id' => 1, 'include_unapproved' => [12]]) === ['post_id' => 1, 'status' => 'approve', 'hierarchical' => 'threaded'], 'Public list');
$_POST['psu_review_product'] = '1';
expect(Reviews::after_login('/account') === '/product/1/#reviews', 'Return to product');
foreach (['https://not-a-product.test', '3', '4', '8', ['1']] as $id) {
    $_POST['psu_review_product'] = $id;
    expect(Reviews::after_login('/account') === '/account', 'Keep login destination for invalid product');
}
$token = $_GET['psu_review'] = str_repeat('a', 24);
$flash['psu_review_1:12:1_' . $token] = ['code' => 'links', 'draft' => ['text' => 'test.com', 'rating' => 2]];
expect(!Reviews::draft(1), 'Wrong draft owner');
$user = 12;
expect(!Reviews::draft(2) && Reviews::notice(1) && Reviews::draft(1)['rating'] === 2 && !$flash, 'Scoped one-time draft');
echo "PASS review policy, ownership, moderation, duplicate handling, guards, login and private draft\n";
