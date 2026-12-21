<?php
/** Offline UI checks and fixtures for the companion Playwright test. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/inc/product-review-ui.php';

function check_ui(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
class WC_Product {
    public function __construct(private int $count = 0) {}
    public function get_id(): int { return 33; }
    public function get_review_count(): int { return $this->count; }
}
class WP_Comment {
    public int $comment_ID = 42;
    public string $comment_content = 'Original text';
    public function __construct(public string $comment_approved) {}
}
class PSU_Product_Reviews {
    public static bool $enabled = true;
    public static bool $allowed = true;
    public static ?WP_Comment $own = null;
    public static ?array $draft = null;
    public static string $notice = '';
    public static function enabled(int $id): bool { return self::$enabled; }
    public static function eligible(int $id): bool { return self::$allowed; }
    public static function own(int $id): ?WP_Comment { return self::$own; }
    public static function draft(int $id): ?array { return self::$draft; }
    public static function notice(int $id): string { return self::$notice; }
    public static function login_url(int $id): string { return "/my-account/?review=$id"; }
}
function __($s, $domain) {
    check_ui($domain === 'paint-shop-ux', "Missing text domain for $s");
    return isset($GLOBALS['translations']) ? $GLOBALS['translations']->translate($s) : $s;
}
function esc_html__($s, $domain) { return esc_html(__($s, $domain)); }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_textarea($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function is_product() { return true; }
function get_queried_object_id() { return 33; }
function is_user_logged_in() { return $GLOBALS['logged']; }
function get_comment_meta($id, $key, $single) { return $id === 42 && $key === 'rating' ? '3' : ''; }
function admin_url($path) { return "/wp-admin/$path"; }
function pc_wholesale_customer_can_access() { return $GLOBALS['wholesale']; }
function pc_wholesale_help_url($anchor) { return "/help/#$anchor"; }
function wp_nonce_field($action, $name, $referer) {
    echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($action) . '">';
}
function checked($a, $b) { if ($a === $b) echo 'checked="checked"'; }
function render_ui(int $count = 0): array {
    global $product;
    $product = new WC_Product($count);
    ob_start();
    PSU_Product_Review_UI::summary();
    $summary = ob_get_clean();
    ob_start();
    PSU_Product_Review_UI::form($product);
    return [$summary, ob_get_clean()];
}

$logged = true;
$wholesale = false;
if (($argv[1] ?? '') === '--fixture') {
    require (getenv('WP_ROOT') ?: dirname(__DIR__, 4)) . '/wp-includes/pomo/mo.php';
    $translations = new MO();
    check_ui($translations->import_from_file(dirname(__DIR__) . '/languages/paint-shop-ux-uk.mo'), 'Cannot load Ukrainian translation');
    $wholesale = true;
    echo json_encode(render_ui(), JSON_THROW_ON_ERROR);
    exit;
}

PSU_Product_Reviews::$enabled = false;
check_ui(render_ui() === ['', ''], 'Disabled reviews leaked');
PSU_Product_Reviews::$enabled = true;
$logged = false;
[$link, $html] = render_ui();
check_ui(!str_contains($html, '<form') && str_contains($html, '/my-account/?review=33'), 'Guest login link');
$logged = true;
PSU_Product_Reviews::$allowed = false;
[, $html] = render_ui();
check_ui(!str_contains($html, '<form') && str_contains($html, 'processing or completed'), 'Non-buyer');
PSU_Product_Reviews::$allowed = true;
[$link, $html] = render_ui();
check_ui(str_contains($link, 'Leave the first review') && str_contains($link, 'href="#reviews"'), 'First review link');
check_ui(str_contains(render_ui(1)[0], 'Rate this product'), 'Additional review link');
check_ui(!str_contains($html, '/help/') && !str_contains($html, 'checked='), 'No preselection or wholesale prompt for retail buyers');
check_ui(substr_count($html, 'type="radio"') === 5 && str_contains($html, 'psu_product_review_33_0'), 'Rating choices or nonce');
PSU_Product_Reviews::$own = new WP_Comment('0');
[$link, $html] = render_ui();
check_ui(str_contains($link, 'Edit your review') && str_contains($html, 'awaiting moderation'), 'Pending status');
check_ui(str_contains($html, 'Original text') && str_contains($html, 'value="3" required checked'), 'Existing values');
check_ui(str_contains($html, 'psu_product_review_33_42'), 'Edit nonce');
PSU_Product_Reviews::$own->comment_approved = '1';
PSU_Product_Reviews::$draft = ['rating' => 1, 'text' => '</textarea><script>alert()</script>'];
PSU_Product_Reviews::$notice = '<script>notice</script>';
[, $html] = render_ui();
check_ui(str_contains($html, 'published.') && !str_contains($html, '<script>') && str_contains($html, '&lt;/textarea&gt;'), 'Status or escaping');
check_ui(!str_contains($html, 'Original text') && str_contains($html, 'value="1" required checked'), 'Draft takes precedence');
echo "PASS review form eligibility, rating, edit, draft and escaping\n";
