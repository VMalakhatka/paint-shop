<?php
/** Synthetic HPOS-style order, in-memory user metadata, read-only carrier fixture. */
namespace Paint\NovaPoshta\Infrastructure {
    final class ApiClient {
        public function call($model, $method, $data) {
            if ($method !== 'getWarehouses') throw new \LogicException('Unexpected carrier request');
            return ['success'=>true,'data'=>[$GLOBALS['point']]];
        }
    }
}
namespace PaintCore\PCOE {
    final class ManagerWorkspace {
        public static function customer(int $id) {
            if ($id !== 8) throw new \RuntimeException('Not a customer');
        }
    }
}
namespace {
    use Paint\NovaPoshta\Infrastructure\DeliveryAddresses as Book;
    use Paint\NovaPoshta\Checkout\CheckoutIntegration as Checkout;
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit;
    define('ABSPATH',__DIR__);
    define('MINUTE_IN_SECONDS',60);
    foreach (['Domain/ExternalShipmentPolicy','Infrastructure/RecipientIdentity','Infrastructure/RecipientDirectory','Infrastructure/WarehouseDirectory',
              'Infrastructure/DeliveryAddresses','Checkout/CheckoutIntegration','Checkout/AddressBook'] as $file) {
        require dirname(__DIR__).'/src/'.$file.'.php';
    }
    function add_action(...$args){}
    function add_filter(...$args){}
    require dirname(__DIR__,3).'/mu-plugins/pc-folio-order-link.php';
    function __($v,$domain){return $GLOBALS['messages'][$v]??$v;}
    function get_current_user_id(){return $GLOBALS['actor'];}
    function current_user_can($cap){return $cap==='manage_woocommerce' && get_current_user_id()===9;}
    function wp_create_nonce($v){return 'test';}
    function wp_json_encode($v){return json_encode($v,JSON_THROW_ON_ERROR);}
    function wp_slash($v){return $v;}
    function wp_unslash($v){return $v;}
    function wp_generate_uuid4(){static $i=0;return sprintf('00000000-0000-4000-8000-%012d',++$i);}
    function get_user_meta($id,$key,$single){return $GLOBALS['meta'][$id][$key]??'';}
    function update_user_meta($id,$key,$value){$GLOBALS['meta'][$id][$key]=$value;return true;}
    function wp_cache_delete(...$args){}
    function is_wp_error($v){return $v instanceof WP_Error;}
    function get_transient($k){return $GLOBALS['cache'][$k]??false;}
    function sanitize_text_field($v){return trim(strip_tags($v));}
    function sanitize_key($v){return $v;}
    function WC(){return $GLOBALS['woo'];}
    class WP_Error {
        public $messages=[];
        public function __construct(...$args){}
        public function add($code,...$args){$this->messages[]=$code;}
    }
    class WC_Order {
        public $shipping=[], $metadata=[];
        public function get_customer_id(){return 8;}
        public function get_address($type){return $type==='shipping' ? $this->shipping : [];}
        public function set_address($value,$type){if ($type==='shipping') $this->shipping=$value;}
        public function get_meta($key){return $this->metadata[$key]??'';}
        public function update_meta_data($k,$v){$this->metadata[$k]=$v;}
        public function __call($fn,$args){
            if (preg_match('/^(get|set)_(customer_id|currency|prices_include_tax|payment_method|payment_method_title|customer_note)$/D',$fn)) return '';
            if (!str_starts_with($fn,'set_shipping_')) throw new \LogicException('Unexpected order change '.$fn);
            $this->shipping[substr($fn,13)]=$args[0];
        }
    }
    $wpdb=new class {
        public $usermeta='test'; public $locked=false;
        function prepare($sql,...$a){return $sql;}
        function get_var($sql){
            if (str_contains($sql,'RELEASE_LOCK')) {$this->locked=false;return 1;}
            if ($this->locked) return 0;
            $this->locked=true;return 1;
        }
    };
    $woo=(object)['session'=>new class {
        public $data=[];
        public function get($key,$default=null){return $this->data[$key]??$default;}
    }];
    if (($argv[1]??'')==='--ui') {
        define('PNPM_URL','/');
        define('PNPM_VERSION','test');
        function wp_enqueue_style(...$a){}
        function wp_enqueue_script(...$a){}
        function wp_localize_script($handle,$object,$data){echo wp_json_encode($data);}
        function admin_url($v){return '/'.$v;}
        if (!empty($argv[2])) $messages=json_decode(file_get_contents($argv[2]),true);
        (new \ReflectionMethod(\Paint\NovaPoshta\Checkout\AddressBook::class,'assets'))->invoke(null);
        exit;
    }
    function check($ok,$label){if (!$ok) throw new \LogicException($label);echo "PASS $label\n";}
    function deny($fn,$label){try{$fn();}catch(\RuntimeException $e){check(true,$label);return;}check(false,$label);}
    $actor=8;
    $city=wp_generate_uuid4();
    $point=['CityRef'=>$city,'Ref'=>wp_generate_uuid4(),'WarehouseStatus'=>'Working','Description'=>'Пункт №7'];
    $cache['pnpm_city_'.md5($city)]=['ref'=>$city,'label'=>'Місто'];
    $input=['op'=>'save','first'=>'Олена','last'=>'Приклад','phone'=>'000 000 00 00','city_ref'=>$city,
        'city_label'=>'Forged','point_ref'=>$point['Ref'],'delivery_type'=>'branch','preferred'=>'1','label'=>'Магазин'];
    deny(fn()=>Book::change(7,false,$input),'Owner isolation');
    deny(fn()=>Book::change(8,true,$input),'Manager capability');
    deny(fn()=>Book::change(8,false,['phone'=>'12']+$input),'Invalid phone');
    deny(fn()=>Book::change(8,false,['city_ref'=>'bad']+$input),'Unknown city');
    deny(fn()=>Book::change(8,false,['delivery_type'=>'parcel_locker']+$input),'Wrong pickup type');
    $first=Book::change(8,false,$input);
    $id=$first['id'];
    $version=$first['book']['revision'];
    $row=$first['book']['entries'][$id];
    check($first['book']['preferred']===$id && $row['city_label']==='Місто' && $row['point_label']==='Пункт №7' &&
        $row['phone']==='380000000000','Canonical recipient and default');
    $actor=9;
    deny(fn()=>Book::change(7,true,$input),'Manager cannot address non-customer');
    $cache=[];
    $second=Book::change(8,true,['revision'=>$version,'delivery_type'=>'address','address'=>'Тестова, 1','preferred'=>'0']+$input);
    check(count($second['book']['entries'])===2 && $second['book']['preferred']===$id,'Second store, same recipient, expired search');
    deny(fn()=>Book::change(8,true,['revision'=>$version,'op'=>'remove','id'=>$id]),'Concurrent edit rejected');
    check(!$wpdb->locked,'Lock released');
    $pick=['pnpm_book_id'=>$id,'pnpm_book_revision'=>$second['book']['revision']];
    $chosen=Book::selection(8,$pick,true);
    $order=new WC_Order;
    Book::apply($order,$chosen);
    check($order->shipping['first_name']==='Олена' && $order->metadata['_pnpm_recipient']['point_ref']===$point['Ref'],'Draft shipping snapshot');
    $point['Description']='Пункт №7 (інша адреса)';
    deny(fn()=>Book::selection(8,$pick,true),'Changed pickup label requires review');
    $point['Description']='Пункт №7';
    $point['WarehouseStatus']='Closed';
    deny(fn()=>Book::selection(8,$pick,true),'Closed branch');
    $point['WarehouseStatus']='Working';
    $actor=8;
    $_POST=$pick;
    $state=[];
    foreach (['city_label','city_ref','delivery_type','point_label','point_ref'] as $key) $state[$key]=$row[$key];
    foreach ($state as $k=>$v) $_POST['pnpm_'.$k]=$v;
    $woo->session->data=['pnpm_recipient'=>$state,'pnpm_quote'=>['policy'=>['total'=>1],'recipient'=>$state]];
    $request=['shipping_method'=>['pnpm_nova_poshta:1']];
    $checkout=Checkout::create();
    $errors=new WP_Error;
    $checkout->validate($request,$errors);
    check(!$errors->messages,'Checkout validation with saved phone');
    $placed=new WC_Order;
    $checkout->saveOrder($placed,$request);
    check($placed->shipping===$order->shipping,'Checkout and manager use the same shipping fields');
    $_POST['pnpm_point_ref']='wrong';
    $checkout->validate($request,$errors);
    check(in_array('pnpm_saved_address',$errors->messages,true),'Checkout selection cannot be mixed with another address');
    $edit=Book::change(8,false,['id'=>$id,'first'=>'Марія','revision'=>$second['book']['revision']]+$input);
    check($order->shipping['first_name']==='Олена','Previous order stays unchanged');
    foreach (['manager'=>$order,'customer'=>$placed] as $path=>$parent) {
        $child=new WC_Order;
        pc_folio_copy_order_customer_data($parent,$child);
        check($child->shipping===$order->shipping && $child->metadata===['_pnpm_recipient'=>$order->get_meta('_pnpm_recipient')],
            'Warehouse child keeps reviewed recipient and point only ('.$path.')');
    }
    deny(fn()=>Book::selection(8,$pick,false),'Stale choice rejected');
    $new=Book::change(8,false,['op'=>'prefer','id'=>$second['id'],'revision'=>$edit['book']['revision']]);
    check($new['book']['preferred']===$second['id'],'Default changed');
    $removed=Book::change(8,false,['op'=>'remove','id'=>$second['id'],'revision'=>$new['book']['revision']]);
    check($removed['book']['preferred']==='' && count($removed['book']['entries'])===1,'Delete without silent substitute');
    $point['CategoryOfWarehouse']='Postomat';
    $locker=Book::change(8,false,['revision'=>$removed['book']['revision'],'delivery_type'=>'parcel_locker']+$input);
    check($locker['book']['entries'][$locker['id']]['delivery_type']==='parcel_locker','Parcel locker');
}
