<?php
// CLI fixture for the actual admin markup, without WordPress, network or accounts.
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
define('ABSPATH', __DIR__);
function wp_unslash($s){return $s;}
function add_shortcode(...$a){}
function add_action(...$a){}
function add_filter(...$a){}
function current_user_can($permission){return $permission === 'manage_woocommerce';}
function __($s, $domain=''){return $GLOBALS['messages'][$s] ?? $s;}
function esc_html($s){return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');}
function esc_attr($s){return esc_html($s);}
function esc_html_e($s, $d){echo esc_html(__($s, $d));}
function esc_attr_e($s, $d){esc_html_e($s, $d);}
function wp_date($f){return '2026-12-17';}
function wp_create_nonce($action){return 'test';}
function wp_enqueue_style(...$a){}
function wp_enqueue_script(...$a){}
function wp_localize_script($id,$name,$data){$GLOBALS['config'][$name]=$data;}
function admin_url($s){return '/'.$s;}
function content_url($s){return '/assets/'.$s;}
function plugin_dir_url($s){return '/';}
function sanitize_key($s){return $s;}
if (!empty($argv[1])) $messages=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
require dirname(__DIR__,2).'/pc-folio-customer-balance.php';
$_GET['page'] = PC_FOLIO_DEBTORS_PAGE;
pc_folio_debtors_enqueue_assets();
pc_folio_balance_enqueue_assets_for_context([],1);
ob_start();
pc_folio_debtors_render_page();
$list=ob_get_clean();
ob_start();
pc_folio_balance_render_report(['name'=>'Test', 'short_name'=>'A'],true);
$detail=ob_get_clean();
echo json_encode(compact('config','list','detail'),JSON_THROW_ON_ERROR);
