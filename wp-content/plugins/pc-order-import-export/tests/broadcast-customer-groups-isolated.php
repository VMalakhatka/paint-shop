<?php
/** wp eval-file on a disposable WooCommerce installation. No outgoing mail or HTTP. */
use PaintCore\PCOE\Broadcasts;
use PaintCore\PCOE\BroadcastStore;
use PaintCore\PCOE\BroadcastUi;
use PaintCore\PCOE\CustomerGroups;
use PaintCore\PCOE\CustomerSubscriptions;
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'pcoe_isolated' || !str_starts_with(ABSPATH, '/private/tmp/pcoe-waitlist-')) {
    throw new RuntimeException('Disposable database only');
}
require_once ABSPATH.'wp-admin/includes/user.php';
$sent = []; $users = []; $terms = []; $mailings = []; $checks = 0;
$tag = 'qa-'.strtolower(wp_generate_password(8, false));
$original = get_current_user_id(); $originalGet = $_GET;
add_filter('pre_http_request', static fn() => new WP_Error('blocked', 'Offline fixture'), PHP_INT_MAX);
add_filter('pre_wp_mail', static function ($pre, $mail) use (&$sent) {
    $sent[] = $mail['to'];
    return true;
}, PHP_INT_MAX, 2);
$check = static function ($ok, $message) use (&$checks) {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$newUser = static function ($role, $group = '', $city = 'Київ') use (&$users, $tag) {
    $name = $tag.'-'.sprintf('%03d', count($users));
    $id = wp_insert_user(['user_login'=>$name, 'user_email'=>$name.'@example.invalid', 'role'=>$role,
        'display_name'=>$name, 'user_pass'=>wp_generate_password()]);
    if (is_wp_error($id)) throw new RuntimeException('Cannot create fixture');
    $users[] = $id;
    update_user_meta($id, 'billing_city', $city);
    if ($group !== '') update_user_meta($id, CustomerGroups::META, $group);
    return $id;
};
$render = static function (array $get) {
    $_GET = $get;
    ob_start(); BroadcastUi::render(); return ob_get_clean();
};
$xpath = static function ($html) {
    $doc = new DOMDocument(); @$doc->loadHTML('<?xml encoding="UTF-8">'.$html);
    return new DOMXPath($doc);
};
try {
    $manager = $newUser('shop_manager');
    wp_set_current_user($manager);
    $label = 'Дилеры & '.$tag;
    $group = CustomerGroups::create($label);
    $terms[] = (int)substr($group, 6);
    $other = CustomerGroups::create('Интернет Клиент '.$tag);
    $terms[] = (int)substr($other, 6);
    $a = $newUser('customer', $group);
    $b = $newUser('partner', $group);
    $outside = $newUser('customer', $other);
    $unassigned = $newUser('customer');
    $blocked = $newUser('customer', $group);
    $optOut = $newUser('customer', $group);
    $school = $newUser('customer', CustomerGroups::SCHOOLS);
    CustomerSubscriptions::set_manager_excluded($blocked, true);
    update_user_meta($optOut, Broadcasts::OPT_OUT, '1');
    for ($i=0; $i<99; $i++) $last = $newUser('customer', $group, 'Одеса');
    $filter = ['search'=>$tag, 'customer_group'=>$group];
    $all = ['all_filtered'=>'1'];
    $html = $render($filter);
    $dom = $xpath($html);
    $check($dom->evaluate('string(//select[@name="customer_group"]/option[@selected])') === $label, 'Group selection persists');
    $check($dom->evaluate('string(//input[@type="hidden" and @name="customer_group"]/@value)') === $group, 'Applied group reaches POST');
    $check($dom->query('//input[@name="users[]"]')->length === 100, 'Only the first 100 matches are shown');
    $check($dom->query('//input[@name="users[]" and @disabled]')->length === 2, 'Both refusal types are visible and disabled');
    $check($dom->evaluate('string(//tbody/tr[1]/td[3])') === $label && str_contains($html,esc_html($label)), 'Escaped group column in selection');
    $check(!str_contains($html, get_userdata($outside)->user_email), 'Other groups hidden from selection');
    $rows = Broadcasts::recipients($filter + $all);
    $check(count($rows['rows'])===101 && isset($rows['rows'][$last]) && $rows['skipped']===2, 'Select all goes beyond the first 100 and respects exclusions');
    $check(!isset($rows['rows'][$outside]) && !isset($rows['rows'][$unassigned]), 'No unrelated customers');
    $check(array_keys(Broadcasts::recipients($filter + ['users'=>[$a,$outside,$unassigned]])['rows'])===[$a], 'Manual IDs cannot bypass group');
    $check(array_keys(Broadcasts::recipients($filter + $all + ['city'=>'Київ','role'=>'partner'])['rows'])===[$b], 'Group combines with search, city and role');
    $check(array_keys(Broadcasts::recipients($all + ['search'=>$tag,'customer_group'=>CustomerGroups::SCHOOLS])['rows'])===[$school], 'Built-in group');
    $check(isset(Broadcasts::recipients($all + ['search'=>$tag])['rows'][$unassigned]), 'All groups include unassigned customers');
    foreach (['group-999999999', ['retail-store'], ' ', '***'] as $bad) {
        $invalid = ['customer_group'=>$bad,'search'=>$tag];
        $check(!str_contains($render($invalid), 'id="pcoe-broadcast-compose"'), 'Invalid filter cannot show all customers');
        try { Broadcasts::recipients($invalid + $all); throw new LogicException('Invalid group broadened the selection'); }
        catch (RuntimeException $e) { $check($e->getMessage()===__('Unknown customer group.','pc-order-import-export'), 'Reject invalid group on POST'); }
    }
    $sent = [];
    $id = Broadcasts::create($filter + $all + ['city'=>'Київ','kind'=>'text','request_key'=>wp_generate_uuid4(),'subject'=>'Тест','message'=>'Тест групи']);
    $mailings[] = $id;
    $review = $render(['mailing'=>$id]);
    $state = BroadcastStore::get($id);
    $check(!$sent && $state['status']==='ready' && array_keys($state['recipients'])===[$a,$b], 'Preview only, exact recipients');
    $check($xpath($review)->evaluate('string(//tbody/tr[1]/td[3])')===$label, 'Group is visible in review');
    if ($dir=getenv('PCOE_BROADCAST_PREVIEW')) {
        file_put_contents($dir.'/compose.html',$html);
        file_put_contents($dir.'/review.html',$review);
    }
    update_user_meta($a, CustomerGroups::META, $other);
    update_user_meta($outside, CustomerGroups::META, $group);
    Broadcasts::control($id, 'start');
    wp_set_current_user(0);
    Broadcasts::tick($id);
    $done = BroadcastStore::get($id);
    $check($sent===[get_userdata($b)->user_email], 'Moved customer skipped and new member not added; delivery intercepted');
    $check($done['recipients'][$a]['status']==='skipped' && $done['recipients'][$a]['skip_reason']==='group_changed', 'Skip reason recorded');
    wp_set_current_user($manager);
    $history = $render(['mailing'=>$id]);
    $check(str_contains($history, esc_html(BroadcastUi::label('group_changed'))) && $xpath($history)->evaluate('string(//tbody/tr[1]/td[3])')===$label, 'History keeps original group and shows reason');
    unset($done['customer_group_labels'],$done['customer_group_filter']);
    foreach ($done['recipients'] as &$row) unset($row['customer_group']);
    unset($row);
    BroadcastStore::save($id, $done);
    $check($xpath($render(['mailing'=>$id]))->query('//thead/tr/th')->length===3, 'Old mailings do not claim historical membership');
    echo "PASS: $checks mailing group checks, 103 matches, all transport intercepted.\n";
} finally {
    $_GET=$originalGet; wp_set_current_user($original);
    foreach ($mailings as $id) { wp_clear_scheduled_hook(Broadcasts::HOOK,[$id]); wp_delete_post($id,true); }
    foreach ($users as $uid) wp_delete_user($uid);
    foreach ($terms as $term) wp_delete_term($term,CustomerGroups::TAXONOMY);
}
