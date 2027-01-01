<?php
/** Synthetic HPOS and WP users. No site or mailer. */
namespace Automattic\WooCommerce\Utilities {
    final class OrderUtil {
        public static function custom_orders_table_usage_is_enabled() { return true; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit;
define('WP_CLI',true);
define('ARRAY_A','ARRAY_A');
define('PC_GUEST_CUSTOMER_FOLIO_ID','default');
class WP_CLI {
    public static $output;
    public static function line($json) { self::$output=$json; }
    public static function error($text) { throw new RuntimeException($text); }
}
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_json_encode($v,$flags) { return json_encode($v,$flags); }
function check($ok,$what) { if (!$ok) throw new RuntimeException($what); }
$wpdb = new class {
    public $prefix='test_', $users='users', $usermeta='meta', $last_error='', $queries=[], $too_many=false;
    public function prepare($sql,...$args) { return $sql; }
    public function query($sql) { $this->queries[]=$sql; return 0; }
    public function get_results($sql,$mode) {
        if ($this->too_many) return array_fill(0,6001,[]);
        if (str_contains($sql,'wc_orders')) {
            return [['customer_id'=>6,'billing_email'=>null],['customer_id'=>0,'billing_email'=>'g.h.i@gmail.com']];
        }
        $rows=[];
        foreach (['a.b.c@gmail.com','ab.c@Gmail.com','d.e.f@gmail.com','def@gmail.com','jk.l@example.org',
            'p.q.r@gmail.com','g.hi@gmail.com','u.v.w@gmail.com','u.v.w+list@gmail.com','f.o.o@gmail.com',
            'xyz@gmail.com','a.b.c@example.org'] as $i=>$email) {
            $id=$i+1;
            $rows[]=['ID'=>$id,'customer_only'=>$id!==4,'user_registered'=>$id===2?'2001-01-01':'2099-01-01',
                'profile'=>$id===11,'user_email'=>$email,'special_mapping'=>$id===10];
        }
        return $rows;
    }
};
require dirname(__DIR__).'/audit-registration-accounts.php';
$data=json_decode(WP_CLI::$output,true);
$all=$data['all_time'];
check($wpdb->queries===['START TRANSACTION READ ONLY','ROLLBACK'],'Read only');
check(!str_contains(WP_CLI::$output,'@') && $data['all_roles']===12 && $all['customers']===11,'No identifying output');
check($all['dotted_for_review']===3 && $all['dotted_with_order']===1,'Protect orders, custom mapping and mixed role group');
check($all['with_order']===2 && $all['no_profile_or_order']===8,'HPOS by user and guest email');
check($data['shared_review_group_sizes']===[2] && $all['shared_for_review']===2,'Only consumer Gmail dot equivalents');
check($data['recent']['shared_for_review']===1 && $data['recent']['customers']===10,'Recent window uses full history');
$wpdb->too_many=true;
$stopped=false;
try { Lavka_Registration_Audit::run(); } catch (RuntimeException $error) { $stopped=true; }
check($stopped && array_slice($wpdb->queries,-2)===['START TRANSACTION READ ONLY','ROLLBACK'],'Reject partial results');
echo "PASS: registration audit totals and read-only boundaries\n";
}
