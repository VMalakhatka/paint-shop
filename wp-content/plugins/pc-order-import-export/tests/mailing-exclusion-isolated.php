<?php
/** Run using wp eval-file on the isolated WooCommerce installation. */
use PaintCore\PCOE\Broadcasts;
use PaintCore\PCOE\BroadcastStore;
use PaintCore\PCOE\CustomerSubscriptions;
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'pcoe_isolated' || !str_starts_with(ABSPATH, '/private/tmp/pcoe-waitlist-')) throw new RuntimeException('Disposable database only');

$check = static function ($ok, string $message) {
    if (!$ok) throw new RuntimeException($message);
};
$create_user = static function (string $role) {
    $name = wp_generate_uuid4();
    $id = wp_insert_user(['user_login'=>$name, 'user_email'=>$name.'@example.invalid', 'role'=>$role, 'user_pass'=>wp_generate_password()]);
    if (is_wp_error($id)) throw new RuntimeException('Fixture creation failed');
    return $id;
};
$manager = $create_user('shop_manager');
$a = $create_user('customer');
$b = $create_user('customer');
$city = wp_generate_uuid4();
foreach ([$a,$b] as $user) update_user_meta($user, 'billing_city', $city);
wp_set_current_user($manager);
$manual = ['users'=>[$a,$b], 'role'=>'customer', 'city'=>$city];
$filtered = ['all_filtered'=>'1', 'role'=>'customer', 'city'=>$city];
$campaign = Broadcasts::create($manual + ['kind'=>'text','subject'=>'Fixture','message'=>'Fixture','request_key'=>wp_generate_uuid4()]);
Broadcasts::control($campaign, 'start');
$mails = [];
add_filter('pre_wp_mail', static function ($pre, $mail) use (&$mails) {
    $mails[] = $mail['to'];
    return true;
}, PHP_INT_MAX, 2);
$check(has_action('admin_post_pcoe_customer_mailing_exclusion') !== false, 'Manager form handler registered');
ob_start();
CustomerSubscriptions::summary($a);
$form = ob_get_clean();
$check(str_contains($form,'pcoe_customer_mailing_exclusion') && str_contains($form,'name="_wpnonce"'), 'Targeted manager form rendered');
class MailingTestRedirect extends Exception {}
remove_all_filters('wp_redirect');
add_filter('wp_redirect', static function ($url) { throw new MailingTestRedirect($url); });
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['excluded'=>'1','customer_id'=>(string)$a,'_wpnonce'=>wp_create_nonce('pcoe_mailing_exclusion_'.$a)];
$_REQUEST=$_POST;
try { do_action('admin_post_pcoe_customer_mailing_exclusion'); } catch (MailingTestRedirect $e) {
    $check(str_contains($e->getMessage(),'#pcoe-customer-subscriptions'),'Redirect to saved settings');
}
foreach ([$manual,$filtered] as $selection) {
    $recipients = Broadcasts::recipients($selection);
    $check(array_keys($recipients['rows'])===[$b] && $recipients['skipped']===1, 'Excluded customer omitted from selection');
}
wp_set_current_user($a);
$_POST=['pcoe_mail_preferences'=>'1'];
Broadcasts::save_preferences($a);
$check(!Broadcasts::allowed($a),'Customer settings save preserves manager exclusion');
try { CustomerSubscriptions::set_manager_excluded($a, false); } catch (RuntimeException $expected) {}
$check(CustomerSubscriptions::manager_excluded($a), 'Customer cannot override the manager');
wp_set_current_user(0);
Broadcasts::tick($campaign);
$d = BroadcastStore::get($campaign);
$check($d['status']==='finished' && $d['recipients'][$a]['status']==='skipped' && $d['recipients'][$b]['status']==='accepted','Existing queue skips blocked customer and finishes for others');
$check($mails===[get_userdata($b)->user_email],'Only the eligible recipient reaches transport');
wp_set_current_user($manager);
$check(wp_mail(get_userdata($a)->user_email, 'Fixture service message', 'Fixture') && count($mails)===2, 'Transactional transport remains accessible');
update_user_meta($a, Broadcasts::OPT_OUT, '1');
CustomerSubscriptions::set_manager_excluded($a,false);
$check(!CustomerSubscriptions::manager_excluded($a) && !Broadcasts::allowed($a),'Clearing manager exclusion preserves customer unsubscribe');
delete_user_meta($a, Broadcasts::OPT_OUT);
$check(Broadcasts::allowed($a),'Eligibility restored after independent exclusions are cleared');
echo "PASS: manager form, selection, queued delivery, account permissions and independent consent. Mail intercepted.\n";
