<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** Explicit review or a manager-authorized standard price list. Durable per-recipient outcomes. Never sends on a GET. */
final class Broadcasts {
    public const HOOK='pcoe_broadcast_tick';
    public const PREPARE_HOOK='pcoe_broadcast_prepare';
    public const OPT_OUT='_pcoe_broadcast_opt_out';
    public static function hooks(): void {
        add_action('init',[BroadcastStore::class,'register']);
        add_action('before_delete_post',[BroadcastStore::class,'delete_files']);
        add_action(self::HOOK,[self::class,'tick']);
        add_action(self::PREPARE_HOOK,static fn(int $id)=>self::tick($id,true));
        add_action('admin_post_pcoe_customer_mailing_exclusion',[CustomerSubscriptions::class,'post_mailing_exclusion']);
        add_action('admin_post_pcoe_broadcast',[BroadcastUi::class,'post']);
        add_action('wp_ajax_pcoe_broadcast_receipts',[BroadcastUi::class,'receipts']);
        add_action('admin_post_pcoe_broadcast_file',[BroadcastUi::class,'download']);
        add_action('woocommerce_edit_account_form',[self::class,'preferences']);
        add_action('woocommerce_save_account_details',[self::class,'save_preferences']);
    }
    public static function allowed(int $user): bool {
        return self::subscribed_customer($user) && !CustomerSubscriptions::manager_excluded($user);
    }
    private static function subscribed_customer(int $user): bool {
        $u=get_userdata($user);
        return $u && array_intersect(ManagerWorkspace::customer_roles(),$u->roles)
            && !user_can($user,'manage_woocommerce') && !get_user_meta($user,self::OPT_OUT,true);
    }
    private static function email(string $email): bool { return !preg_match('/[\r\n]/',$email) && is_email($email); }
    /** Both the first 100 matches and the final audience must use the same filters. */
    public static function directory(array $input, int $limit): array {
        $role=sanitize_key($input['role']??'');
        if($role && !in_array($role,ManagerWorkspace::customer_roles(),true))throw new \RuntimeException('Invalid customer role');
        $group=array_key_exists('customer_group',$input) ? $input['customer_group'] : '';
        $labels=CustomerGroups::labels();
        // An invalid or deleted group must never broaden a mailing to all customers.
        if(!is_string($group) || ($group!=='' && !isset($labels[$group]))) {
            throw new \RuntimeException(__('Unknown customer group.','pc-order-import-export'));
        }
        $filters=['search'=>sanitize_text_field($input['search']??''),'role'=>$role,
            'city'=>sanitize_text_field($input['city']??''),'customer_group'=>$group];
        return ManagerWorkspace::directory($filters['search'],$role,$filters['city'],1,$limit,'',$group)
            + ['filters'=>$filters,'customer_group_labels'=>$labels];
    }
    public static function recipients(array $input): array {
        $directory=self::directory($input,2001);
        $groupFilter=$directory['filters']['customer_group'];
        if($directory['total']>2000)throw new \RuntimeException(__('Narrow the filters to no more than 2000 customers.','pc-order-import-export'));
        $selected=array_map('absint',(array)($input['users']??[]));$all=($input['all_filtered']??'')==='1';
        $rows=[];$seen=[];$skipped=0;
        foreach($directory['users'] as $u){
            if(!$all && !in_array($u->ID,$selected,true))continue;
            $customerGroup=(string)get_user_meta($u->ID,CustomerGroups::META,true);
            if($groupFilter!=='' && $groupFilter!==$customerGroup){$skipped++;continue;}
            if(!self::allowed($u->ID) || !self::email($u->user_email)){$skipped++;continue;}
            $address=strtolower($u->user_email);
            if(isset($seen[$address])){if(isset($rows[$seen[$address]])){unset($rows[$seen[$address]]);$skipped++;}$skipped++;continue;}
            $seen[$address]=$u->ID;
            $rows[$u->ID]=['email'=>$u->user_email,'name'=>$u->display_name,'status'=>'pending','customer_group'=>$customerGroup];
        }
        if(!$rows)throw new \RuntimeException(__('Select customers with valid email addresses who receive mailings.','pc-order-import-export'));
        return ['rows'=>$rows,'skipped'=>$skipped,'customer_group_filter'=>$groupFilter,
            'customer_group_labels'=>array_intersect_key($directory['customer_group_labels'],array_flip(array_column($rows,'customer_group')))];
    }
    /** Only an explicit opt-in on a new full standard price list authorizes a background start. */
    private static function automatic(array $data): bool {
        return ($data['kind'] ?? '') === 'price' && ($data['format'] ?? '') === 'price'
            && ($data['auto_send'] ?? false) === true && ($data['pricing_version'] ?? 0) === 2;
    }

    public static function create(array $input): int {
        if(!current_user_can('manage_woocommerce'))throw new \RuntimeException('Forbidden');
        $key=(string)($input['request_key']??'');
        if(!preg_match('/^[a-f0-9-]{36}$/i',$key))throw new \RuntimeException('Invalid request');
        return BroadcastStore::lock(static function()use($input,$key){
            $old=get_posts(['post_type'=>BroadcastStore::TYPE,'post_status'=>'private','numberposts'=>1,'author'=>get_current_user_id(),'meta_key'=>'_pcoe_broadcast_request','meta_value'=>$key]);
            if($old)return $old[0]->ID;
            $kind=(string)($input['kind']??'');$subject=trim(sanitize_text_field($input['subject']??''));$text=trim(sanitize_textarea_field($input['message']??''));
            if(!in_array($kind,['text','price','arrival'],true) || !$subject || !$text || mb_strlen($subject)>180 || mb_strlen($text)>10000)throw new \RuntimeException(__('Enter a subject and message, and select the mailing type.','pc-order-import-export'));
            $options=CommercialOffer::options($kind==='text'?[]:$input);
            $automatic = ['pricing_version'=>2, 'auto_send'=>($input['auto_send'] ?? '') === '1'];
            if (isset($input['auto_send']) && !self::automatic($automatic + ['kind'=>$kind, 'format'=>$input['format'] ?? ''])) {
                throw new \RuntimeException(__('Automatic sending is available only for a full standard price list.', 'pc-order-import-export'));
            }
            $audience=CustomerSubscriptions::campaign($input,$kind);
            $recipients=self::recipients($input);$catalogue=BroadcastSources::products($kind,$input);$groups=[];$selections=[];
            if($kind!=='text' && !$catalogue['ids'])throw new \RuntimeException(__('No published products are available for this mailing.','pc-order-import-export'));
            foreach(array_keys($recipients['rows']) as $user){
                $profile=CustomerSubscriptions::profile($user);
                $ids=$kind==='text'?[]:CustomerSubscriptions::products($profile,$audience['topic'],$catalogue['ids']);
                $matches=$kind==='text'?CustomerSubscriptions::matches($profile,$audience['topic'],$audience['brands'],$audience['categories']):(bool)$ids;
                if(!$matches){unset($recipients['rows'][$user]);$recipients['skipped']++;continue;}
                $context=$kind==='text'?'':BroadcastPricing::group($user);
                $keyGroup=$context?hash('sha256',$context.':'.wp_json_encode($ids)):'';
                $recipients['rows'][$user]['group']=$keyGroup;
                $recipients['rows'][$user]['pricing_context']=$context;
                // Bind the audience to the same profile snapshot used to filter products.
                $recipients['rows'][$user]['subscription_fingerprint']=hash('sha256',wp_json_encode($profile));
                if($keyGroup && !isset($groups[$keyGroup]))$groups[$keyGroup]=['user'=>$user,'count'=>0,'ready'=>false,
                    'pricing_context'=>$context,'label'=>implode(', ',get_userdata($user)->roles).' / '.get_user_locale($user)]
                    + BroadcastSelection::reference($ids, $catalogue['ids'], $selections);
                if($keyGroup)$groups[$keyGroup]['count']++;
            }
            if(!$recipients['rows'])throw new \RuntimeException(__('No selected customer subscribes to this topic and product selection.','pc-order-import-export'));
            $data=array_merge($catalogue,$options,$automatic,['status'=>$groups?'preparing':'ready','subject'=>$subject,'message'=>$text,'kind'=>$kind,
                'customer_group_filter'=>$recipients['customer_group_filter'],'customer_group_labels'=>$recipients['customer_group_labels'],
                'subscription_audience'=>$audience,'actor'=>get_current_user_id(),'created_at'=>time(),'ready_at'=>$groups?0:time(),'recipients'=>$recipients['rows'],'skipped'=>$recipients['skipped'],'groups'=>$groups,'error'=>'']);
            if ($selections) $data['selections']=$selections;
            $id=wp_insert_post(['post_type'=>BroadcastStore::TYPE,'post_status'=>'private','post_author'=>get_current_user_id(),'post_title'=>wp_slash($subject)],true);
            if(is_wp_error($id))throw new \RuntimeException(__('Mailing state could not be saved.','pc-order-import-export'));
            BroadcastStore::save($id,$data);update_post_meta($id,'_pcoe_broadcast_request',$key);
            if($groups)self::schedule($id);
            return $id;
        });
    }
    public static function schedule(int $id,int $delay=10): void {
        if(!wp_next_scheduled(self::HOOK,[$id]))wp_schedule_single_event(time()+$delay,self::HOOK,[$id]);
    }
    public static function control(int $id,string $operation): void {
        if(!current_user_can('manage_woocommerce'))throw new \RuntimeException('Forbidden');
        BroadcastStore::lock(static function()use($id,$operation){
            $d=BroadcastStore::get($id);
            if($operation==='pause' && $d['status']==='running')$d['status']='paused';
            elseif($operation==='cancel' && !in_array($d['status'],['finished','cancelled'],true))$d['status']='cancelled';
            elseif(in_array($operation,['start','resume','retry'],true)){
                $expected=['start'=>'ready','resume'=>'paused','retry'=>'finished'][$operation];
                if($d['status']!==$expected || time()-$d['ready_at']>DAY_IN_SECONDS)throw new \RuntimeException(__('The preview expired or the mailing changed. Create a new mailing.','pc-order-import-export'));
                if($operation==='retry'){
                    foreach($d['recipients'] as &$r)if($r['status']==='failed')$r['status']='pending';unset($r);
                }
                $d['status']='running';
            }else throw new \RuntimeException(__('This action is unavailable for the current mailing state.','pc-order-import-export'));
            if ($d['status'] === 'cancelled') unset($d['stock_snapshot']);
            BroadcastStore::save($id,$d);if($d['status']==='cancelled')BroadcastPhotos::delete($id,$d);if($d['status']==='running')self::schedule($id);
        });
    }
    public static function queue_preparation(int $id): void {
        $post=get_post($id);
        if (!$post || $post->post_type!==BroadcastStore::TYPE || $post->post_status!=='private') throw new \RuntimeException(__('Mailing not found.','pc-order-import-export'));
        $args=[$id];
        if (wp_next_scheduled(self::PREPARE_HOOK,$args)) return;
        $result=wp_schedule_single_event(time(),self::PREPARE_HOOK,$args,true);
        if ($result!==true && !(is_wp_error($result) && $result->get_error_code()==='duplicate_event')) {
            throw new \RuntimeException(__('Could not queue file preparation. Refresh the status and try again.','pc-order-import-export'));
        }
    }

    public static function tick(int $id, bool $prepare_only=false): void {
        $preparation_revision=null;
        try{BroadcastStore::lock(static function()use($id,$prepare_only,&$preparation_revision){
            $d=BroadcastStore::get($id);
            if ($d['status']==='preparing') $preparation_revision=$d['preparation_revision']??0;
            if ($prepare_only && $d['status']!=='preparing') return;
            if(!in_array($d['status'],['preparing','running'],true))return;
            // Schedule recovery before work: a fatal error must not strand the queue.
            self::schedule($id,60);
            if(!user_can($d['actor'],'manage_woocommerce')){$d['status']='paused';$d['error']=__('The sending manager no longer has access.','pc-order-import-export');BroadcastStore::save($id,$d);return;}
            if($d['status']==='preparing'){
                $diagnostic = BroadcastFailure::diagnostic($id, $preparation_revision);
                if ($diagnostic !== '') throw new \RuntimeException($diagnostic);
                BroadcastFailure::begin($id, $preparation_revision);
                BroadcastFailure::stage('photos');
                if(($d['format']??'price')==='offer' && !BroadcastPhotos::prepare($id,$d))return;
                BroadcastFailure::stage('stock');
                if (($d['pricing_version'] ?? 0) === 2 && !isset($d['stock_snapshot'])) {
                    if (isset($d['stock_at'])) throw new \RuntimeException(__('Could not capture stock for the mailing. No emails were sent.', 'pc-order-import-export'));
                    $d['stock_snapshot'] = BroadcastStock::capture($d['ids']);
                    $d['stock_at'] = $d['stock_snapshot']['at'];
                    BroadcastStore::save($id, $d);
                }
                $started=microtime(true);$checked=0;$prepared=[];
                foreach($d['groups'] as $key=>$group)if($group['ready'] && !empty($group['signature']))$prepared[$group['signature']]=$key;
                foreach(array_keys($d['groups']) as $key){
                    $group=$d['groups'][$key];
                    if($group['ready'])continue;
                    if (!empty($group['building'])) throw new \RuntimeException(__('Excel preparation stopped before the file was saved. The server reported no further details.', 'pc-order-import-export'));
                    BroadcastFailure::stage('catalogue');
                    $d['groups'][$key]['building']=true;BroadcastStore::save($id,$d);
                    // This account supplies a shared price snapshot. Its mailing override is checked separately for delivery.
                    if(!self::subscribed_customer($group['user']) || BroadcastPricing::group($group['user'], ($d['pricing_version'] ?? 0) === 2)!==($group['pricing_context']??$key))throw new \RuntimeException(__('Customer pricing conditions changed. Create a new mailing.','pc-order-import-export'));
                    $file=BroadcastPricing::file($group['user'],BroadcastSelection::group_ids($group,$d),$d,$prepared,($d['format']??'price')==='offer'?static fn($product)=>BroadcastPhotos::bytes($id,$product,$d):null);
                    BroadcastFailure::stage('save');
                    if(isset($file['reuse'])){
                        $target=$file['reuse'];
                        // Preserve each recipient's context for the independent pre-send check.
                        foreach($d['recipients'] as &$recipient)if($recipient['group']===$key){
                            $recipient['pricing_context']=$recipient['pricing_context']??$key;$recipient['group']=$target;
                        }unset($recipient);
                        $d['groups'][$target]['count']+=$group['count'];unset($d['groups'][$key]);
                    }else{
                        BroadcastStore::put_file($id,$key,$file);
                        $d['groups'][$key]=array_merge($group,['building'=>false,'ready'=>true,'products'=>$file['count'],
                            'comparison'=>$file['comparison'],'photos'=>$file['photos'],'at'=>$file['at'],'signature'=>$file['signature']]);
                        $prepared[$file['signature']]=$key;
                    }
                    BroadcastStore::save($id,$d);
                    if(++$checked>=10 || microtime(true)-$started>=20)break;
                }
                if ($d['groups'] && !array_filter($d['groups'], static fn($g)=>!$g['ready'])) {
                    $d['status'] = 'ready';
                    $d['ready_at'] = time();
                    unset($d['stock_snapshot']);
                    if (self::automatic($d) && $d['ready_at'] - $d['created_at'] <= DAY_IN_SECONDS) {
                        $d['status'] = 'running';
                        $d['auto_started_at'] = $d['ready_at'];
                    }
                }
                BroadcastStore::save($id,$d);
                if ($d['status'] !== 'preparing') BroadcastPhotos::delete($id,$d);
                // Even a preparation-only click may finish the files. Only a separate delivery tick can send.
                if (in_array($d['status'], ['preparing','running'], true)) self::schedule($id);
                return;
            }
            self::deliver($id,$d);
        });}catch(\Throwable $e){
            if($e->getCode()===423){
                if ($prepare_only) wp_schedule_single_event(time()+60,self::PREPARE_HOOK,[$id]);
                else self::schedule($id,60);
                return;
            }
            // Never erase a sending claim after an unknown failure. A later worker
            // will turn it into unknown instead of automatically repeating the mail.
            try{BroadcastStore::lock(static function()use($id,$e,$prepare_only,$preparation_revision){
                $d=BroadcastStore::get($id);
                // A manager may have narrowed the selection between failure and reacquiring the lock.
                if ($preparation_revision!==null && ($d['status']!=='preparing' || $preparation_revision!==($d['preparation_revision']??0))) return;
                if ($prepare_only && $d['status']!=='preparing') return;
                $d['error']=sanitize_text_field($e->getMessage());
                if($d['status']==='preparing')$d['status']='error';
                elseif($d['status']==='running')$d['status']='paused';
                BroadcastStore::save($id,$d);
            });}catch(\Throwable $ignored){if (!$prepare_only) self::schedule($id,60);}
        } finally {
            if ($preparation_revision !== null) BroadcastFailure::end();
        }
    }
    private static function deliver(int $id,array $d): void {
        $groupFilter=$d['customer_group_filter']??'';
        $groupExists=$groupFilter==='' || isset(CustomerGroups::labels()[$groupFilter]);
        $paths=[];$quota=get_option('_pcoe_broadcast_quota',[]);$window=(int)floor(time()/60);
        if(($quota['window']??0)!==$window)$quota=['window'=>$window,'used'=>0];
        try {
            foreach($d['recipients'] as $user=>&$recipient){
                if($recipient['status']==='sending'){$recipient['status']='unknown';continue;}
                if($recipient['status']!=='pending')continue;
                if($quota['used']>=5)break;
                $u=get_userdata($user);
                if(!self::allowed($user) || !self::subscription_current($user,$recipient) || !$u || $u->user_email!==$recipient['email'] || ($recipient['group'] && BroadcastPricing::group($user, ($d['pricing_version'] ?? 0) === 2)!==($recipient['pricing_context']??$recipient['group']))){
                    $recipient['status']='skipped';continue;
                }
                $attachments=[];
                if($recipient['group']){
                    $group=$recipient['group'];
                    if(!isset($paths[$group])){
                        $bytes=BroadcastStore::bytes(BroadcastStore::file($id,$group));
                        $path=BroadcastStore::temporary_file();
                        $paths[$group]=$path;
                        if(file_put_contents($path,$bytes)!==strlen($bytes))throw new \RuntimeException('Temporary file unavailable');
                    }
                    $attachments[(($d['format']??'price')==='offer'?'commercial-offer':($d['kind']==='arrival'?'arrival':'price-list')).'-'.gmdate('Y-m-d',$d['ready_at']).'.xlsx']=$paths[$group];
                }
                $headers=['Content-Type: text/plain; charset=UTF-8'];$manager=get_userdata($d['actor']);
                if($manager && self::email($manager->user_email))$headers[]='Reply-To: '.$manager->user_email;
                $switched=switch_to_locale(get_user_locale($user));
                try {
                    $body=$d['message'];
                    if($attachments)$body.="\n\n".__('Prices and stock in the attachment were captured when the mailing was prepared. Check current availability before ordering.','pc-order-import-export');
                    $body.="\n\n".__('Mailing preferences: sign in to your account to stop receiving news and price lists.','pc-order-import-export')."\n".wc_get_account_endpoint_url('edit-account').'#pcoe-mail-preferences';
                    $allowed = CustomerSubscriptions::while_mailing_allowed($user, static function () use ($user, &$recipient, &$d, $id, &$quota, $body, $headers, $attachments, $groupFilter, $groupExists) {
                        // The per-customer lock has just refreshed user metadata.
                        if(!$groupExists || ($groupFilter!=='' && get_user_meta($user,CustomerGroups::META,true)!==$groupFilter)){
                            $recipient['status']='skipped';
                            $recipient['skip_reason']='group_changed';
                            return;
                        }
                        if (!self::subscribed_customer($user) || !self::subscription_current($user,$recipient)) {
                            $recipient['status']='skipped';
                            return;
                        }
                        $recipient['status']='sending';$recipient['at']=gmdate('c');BroadcastStore::save($id,$d);
                        $quota['used']++;update_option('_pcoe_broadcast_quota',$quota,false);
                        try{$recipient['status']=wp_mail($recipient['email'],$d['subject'],$body,$headers,$attachments)?'accepted':'failed';}
                        catch(\Throwable $e){$recipient['status']='unknown';}
                        BroadcastStore::save($id,$d);
                    });
                    if (!$allowed) $recipient['status']='skipped';
                } finally {if($switched)restore_previous_locale();}
            }unset($recipient);
            if(!array_filter($d['recipients'],static fn($r)=>in_array($r['status'],['pending','sending'],true)))$d['status']='finished';
            BroadcastStore::save($id,$d);if($d['status']==='running')self::schedule($id,60);
        }finally{foreach($paths as $path)if(is_file($path))unlink($path);}
    }
    public static function subscription_current(int $user,array $recipient): bool {
        if(isset($recipient['subscription_fingerprint']))return hash_equals($recipient['subscription_fingerprint'],CustomerSubscriptions::fingerprint($user));
        // Old prepared campaigns cannot bypass newly saved interests.
        return !is_array(get_user_meta($user,CustomerSubscriptions::META,true));
    }
    public static function preferences(): void {
        echo '<fieldset id="pcoe-mail-preferences"><legend>'.esc_html__('News and price lists','pc-order-import-export').'</legend><input type="hidden" name="pcoe_mail_preferences" value="1"><label><input type="checkbox" name="pcoe_mail_opt_out" value="1" '.checked((bool)get_user_meta(get_current_user_id(),self::OPT_OUT,true),true,false).'> '.esc_html__('Do not email me news and price lists. Order messages remain enabled.','pc-order-import-export').'</label></fieldset>';
        CustomerSubscriptions::fields(get_current_user_id());
    }
    public static function save_preferences(int $user): void {
        CustomerSubscriptions::save($user,wp_unslash($_POST));
        if($user===get_current_user_id() && isset($_POST['pcoe_mail_preferences']))update_user_meta($user,self::OPT_OUT,isset($_POST['pcoe_mail_opt_out'])?'1':'');
    }
}
