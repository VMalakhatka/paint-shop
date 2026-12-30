<?php
namespace Automattic\WooCommerce\Admin\API { class Options {} }
namespace {
    define('ABSPATH', __DIR__);
    function is_user_logged_in() { return $GLOBALS['logged']; }
    class Lavka_Delivery_Health {
        static function ajax_rejected($code) {
            if (!Lavka_Ajax_Rejections::valid($code) || strlen($code)>24) throw new Exception('invalid');
            $GLOBALS['metrics'][] = $code;
        }
    }
    class WP_Error {
        public $status = 500, $code = 'woocommerce_rest_cannot_view';
        function get_error_data() { return $this->status; }
        function get_error_code() { return $this->code; }
        function add_data($data) { $this->status = $data; }
    }
    class Request {
        public $route='/wc-admin/options', $method='GET', $options=null;
        function get_method() { return $this->method; }
        function get_route() { return $this->route; }
        function get_param($k) { return $this->options; }
    }
    require dirname(__DIR__).'/ajax-rejections.php';
    $handler = ['permission_callback'=>[new \Automattic\WooCommerce\Admin\API\Options(), 'get_item_permissions_check']];
    foreach ([['session',true,'same-origin'],['same',false,'same-origin'],['other',false,'']] as [$expected,$logged,$origin]) {
        $_SERVER['HTTP_SEC_FETCH_SITE'] = $origin;
        $metrics = [];
        $out = Lavka_Ajax_Rejections::options_error(new WP_Error(), $handler, new Request());
        if ($out->status !== ['status'=>400] || $metrics!==['woo_options_'.$expected]) throw new Exception('classification');
    }
    $metrics = [];
    foreach (['PUT','POST','route','list','forbidden','server','callback','success'] as $variant) {
        $request = new Request();
        $e = new WP_Error();
        if (in_array($variant,['PUT','POST'])) $request->method = $variant;
        if ($variant==='list') $request->options='some_setting';
        if ($variant==='route') $request->route='/wc/v3/orders';
        if ($variant==='forbidden') $e->status=['status'=>403];
        if ($variant==='server') $e->code='unrelated';
        if ($variant==='success') $e=new stdClass();
        $before=clone $e;
        $out = Lavka_Ajax_Rejections::options_error($e,$variant==='callback'?[]:$handler,$request);
        if ($out!==$e || $out!=$before || $metrics) throw new Exception($variant);
    }
    echo "PASS: Woo options GET classification and exclusions\n";
}
