<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;
$id=absint($_GET['mailing']??0);
if($id):
$d=BroadcastStore::get($id);$counts=array_count_values(array_column($d['recipients'],'status'));
$hasGroupSnapshot=isset($d['customer_group_labels']);
$retryPreparation = BroadcastRecovery::can_retry($d);
$revision = (int)($d['preparation_revision'] ?? 0);
?>
<section class="pcoe-card">
<h3><?php echo esc_html($d['subject']); ?></h3>
<?php if($d['status']==='preparing' && !empty($_GET['preparation_requested'])): ?><p role="status"><?php esc_html_e('File preparation has been queued. Refresh the status to see completed files.','pc-order-import-export'); ?></p><?php endif; ?>
<?php if(isset($d['subscription_audience'])): ?><p><?php echo esc_html(CustomerSubscriptions::topics()[$d['subscription_audience']['topic']]); ?></p><?php endif; ?>
<p><strong><?php echo esc_html(BroadcastUi::label($d['status'])); ?></strong> · <?php echo esc_html(sprintf(__('Recipients: %s','pc-order-import-export'),count($d['recipients']))); ?></p>
<?php if(!empty($d['customer_group_filter'])): ?>
<p><?php esc_html_e('Customer group','pc-order-import-export'); ?> · <strong><?php echo esc_html($d['customer_group_labels'][$d['customer_group_filter']]??'—'); ?></strong></p>
<?php endif; ?>
<?php if ($d['error']):
    $message = $d['error'];
    if ($retryPreparation && $message === __('File preparation was interrupted. Create a new mailing.','pc-order-import-export')) {
        $message = __('Excel preparation stopped before the file was saved. The server reported no further details.', 'pc-order-import-export');
    }
?>
<div class="notice notice-error inline" role="alert">
    <p><?php echo esc_html($message); ?></p>
    <?php if ($retryPreparation): ?>
    <p><strong><?php esc_html_e('No emails were sent. The queue is stopped.', 'pc-order-import-export'); ?></strong></p>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($retryPreparation): ?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('pcoe_broadcast');
    wp_nonce_field('pcoe_retry_preparation_'.$id.'_'.$revision, '_retry_nonce', false);
    BroadcastUi::hidden('action', 'pcoe_broadcast');
    BroadcastUi::hidden('operation', 'retry_preparation');
    BroadcastUi::hidden('mailing', $id);
    BroadcastUi::hidden('revision', $revision); ?>
    <p><?php esc_html_e('The message and recipients will be kept. After preparation, check the files and start sending manually.', 'pc-order-import-export'); ?></p>
    <button class="button button-primary"><?php esc_html_e('Retry preparation', 'pc-order-import-export'); ?></button>
</form>
<?php elseif (!empty($d['preparation_retried']) && in_array($d['status'], ['preparing','ready'], true)): ?>
<p><strong><?php esc_html_e('Automatic sending is off after a retry. Check the files before starting the mailing.', 'pc-order-import-export'); ?></strong></p>
<?php endif; ?>
<div style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html($d['message']); ?></div>
<?php if($d['kind']!=='text'): ?><p><?php echo esc_html(CommercialOffer::format_label($d['format']??'price')); ?></p><?php endif; ?>
<?php if($d['source']): ?><p><?php echo esc_html(sprintf(__('Document selection: warehouse %1$s, date %2$s, document ID %3$s','pc-order-import-export'),$d['source']['warehouse'],$d['source']['date'],$d['source']['document'])); ?></p><?php endif; ?>
<?php if (!empty($d['auto_send']) && !$retryPreparation): ?>
<p><strong><?php echo esc_html($d['status'] === 'ready'
    ? __('Automatic start expired after 24 hours. Review the files and start manually.', 'pc-order-import-export')
    : __('Automatic sending selected for this price list', 'pc-order-import-export')); ?></strong></p>
<?php endif; ?>
<?php if (!empty($d['stock_at'])): ?>
<p><?php echo esc_html(sprintf(__('Stock fixed for all files on %s', 'pc-order-import-export'), wp_date(get_option('date_format').' H:i', $d['stock_at']))); ?></p>
<?php endif; ?>
<?php if ($d['groups']): ?>
<p><?php echo esc_html(sprintf(__('Price groups: %d', 'pc-order-import-export'), count($d['groups']))); ?></p>
<?php if (count($d['groups']) > 1 && !array_filter($d['groups'], static fn($g)=>empty($g['ready']))): ?>
<p><strong><?php esc_html_e('Why there are several files', 'pc-order-import-export'); ?></strong><br>
<?php echo implode('<br>', array_map('esc_html', BroadcastUi::split_reasons($d['groups']))); ?></p>
<?php endif; endif; ?>
<?php if($d['status']==='preparing'): ?><p><?php esc_html_e('During preparation, groups with identical file contents are merged. The group count may decrease; each recipient still receives a separate email.','pc-order-import-export'); ?></p><?php endif; ?>
<?php if(isset($d['photo_progress'])): $progress=$d['photo_progress']; ?><p><?php echo esc_html(sprintf(__('Photos checked: %1$s of %2$s. Unavailable after retry: %3$s.','pc-order-import-export'),count($progress['done']),$progress['total'],count(array_filter($progress['done'],static fn($s)=>$s==='unavailable')))); ?></p><?php endif; ?>
<?php foreach($d['groups'] as $key=>$group): ?>
<p><?php echo esc_html($group['label'].' · '.$group['count'].' · '.sprintf(__('Price example: %s','pc-order-import-export'),get_userdata($group['user'])->display_name??'')); ?> —
<?php if($group['ready']): $url=wp_nonce_url(add_query_arg(['action'=>'pcoe_broadcast_file','mailing'=>$id,'group'=>$key],admin_url('admin-post.php')),'pcoe_broadcast_file_'.$id); ?>
<a href="<?php echo esc_url($url); ?>"><?php esc_html_e('Download price preview','pc-order-import-export'); ?></a> · <?php echo esc_html(sprintf(__('Products: %1$s. Prepared: %2$s','pc-order-import-export'),$group['products'],wp_date(get_option('date_format').' H:i',strtotime($group['at'])))); ?>
<?php if(($d['format']??'price')==='offer')echo ' · '.esc_html(sprintf(__('Embedded photos: %1$s of %2$s. Other rows contain product links.','pc-order-import-export'),$group['photos']??0,$group['products'])); ?>
<?php else: echo esc_html($d['status']==='preparing' ? BroadcastUi::label('preparing') : __('File not prepared','pc-order-import-export'));
    if (($d['format'] ?? '') === 'offer') echo ' · '.esc_html(sprintf(__('Selected products: %d', 'pc-order-import-export'), count(BroadcastSelection::group_ids($group,$d))));
endif; ?></p>
<?php endforeach; ?>
<?php if (isset($d['recovery_skus'])): ?>
<p><?php echo esc_html(sprintf(__('Selected products from the original mailing: %d.', 'pc-order-import-export'), $d['recovery_skus']['matched'])); ?></p>
<?php if ($d['recovery_skus']['missing']): ?><p><?php esc_html_e('SKUs outside the original selection or missing from the catalogue:', 'pc-order-import-export'); ?> <?php echo esc_html(implode(', ', $d['recovery_skus']['missing'])); ?></p><?php endif; ?>
<?php endif; ?>
<?php if (BroadcastRecovery::available($d)): ?>
<details<?php if ($d['status'] === 'error') echo ' open'; ?>>
    <summary><?php esc_html_e('Narrow this offer by SKU', 'pc-order-import-export'); ?></summary>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <?php wp_nonce_field('pcoe_broadcast'); BroadcastUi::hidden('action','pcoe_broadcast'); BroadcastUi::hidden('operation','recover_offer'); BroadcastUi::hidden('mailing',$id); ?>
    <label><?php esc_html_e('SKUs, one per line','pc-order-import-export'); ?><br><textarea name="skus" rows="4" class="large-text" required></textarea></label>
    <p><?php esc_html_e('Select products from this offer. Previously checked photos are reused. Review the new Excel file before sending.', 'pc-order-import-export'); ?></p>
    <button class="button button-primary"><?php esc_html_e('Prepare offer for these SKUs','pc-order-import-export'); ?></button>
</form>
</details>
<?php endif; ?>
<?php if($d['missing']): ?><p role="alert"><?php esc_html_e('These document SKUs are missing or not published on the site and will not be included:','pc-order-import-export'); ?> <?php echo esc_html(implode(', ',$d['missing'])); ?></p><?php endif; ?>
<?php if($d['skipped']): ?><p><?php echo esc_html(sprintf(__('Excluded before preparation (email, unsubscribe or interests): %s','pc-order-import-export'),$d['skipped'])); ?></p><?php endif; ?>
<p><?php esc_html_e('Each customer receives a separate email. Prices are fixed at preparation time. Accepted by the mail service does not prove inbox delivery. Unknown results are never retried automatically.','pc-order-import-export'); ?></p>
<?php
if($d['status']==='preparing')BroadcastUi::action($id,'prepare',__('Continue preparing files','pc-order-import-export'));
if($d['status']==='ready')BroadcastUi::action($id,'start',__('Start mailing','pc-order-import-export'),true);
if($d['status']==='paused')BroadcastUi::action($id,'resume',__('Resume mailing','pc-order-import-export'),true);
if($d['status']==='running')BroadcastUi::action($id,'pause',__('Pause mailing','pc-order-import-export'));
if($d['status']==='finished' && !empty($counts['failed']))BroadcastUi::action($id,'retry',__('Retry only failed emails','pc-order-import-export'),true);
if(!in_array($d['status'],['finished','cancelled'],true))BroadcastUi::action($id,'cancel',__('Cancel remaining emails','pc-order-import-export'));
?>
<p><a class="button" href="<?php echo esc_url(BroadcastUi::url($id)); ?>"><?php esc_html_e('Refresh status','pc-order-import-export'); ?></a> <a class="button" href="<?php echo esc_url(BroadcastUi::url()); ?>"><?php esc_html_e('New mailing','pc-order-import-export'); ?></a></p>
<div class="pcoe-scroll" style="max-height:420px"><table class="widefat striped"><thead><tr>
<th scope="col"><?php esc_html_e('Customer','pc-order-import-export'); ?></th><th scope="col"><?php esc_html_e('Email','pc-order-import-export'); ?></th>
<?php if($hasGroupSnapshot): ?><th scope="col"><?php esc_html_e('Customer group','pc-order-import-export'); ?></th><?php endif; ?>
<th scope="col"><?php esc_html_e('Status','pc-order-import-export'); ?></th></tr></thead><tbody>
<?php foreach($d['recipients'] as $r): ?><tr><td><?php echo esc_html($r['name']); ?></td><td><?php echo esc_html($r['email']); ?></td>
<?php if($hasGroupSnapshot): ?><td class="pcoe-directory-group"><?php echo esc_html($d['customer_group_labels'][$r['customer_group']??'']??__('No group','pc-order-import-export')); ?></td><?php endif; ?>
<td><?php echo esc_html($r['status'] === 'pending' && in_array($d['status'], ['error','cancelled'], true)
    ? __('Not sent', 'pc-order-import-export') : BroadcastUi::label($r['skip_reason']??$r['status'])); ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php return; endif;
try {
    $directory=Broadcasts::directory(wp_unslash($_GET),100);
} catch(\RuntimeException $error) {
    echo '<p role="alert">'.esc_html($error->getMessage()).'</p><a class="button" href="'.esc_url(BroadcastUi::url()).'">'.esc_html__('Reset filters','pc-order-import-export').'</a>';
    return;
}
['search'=>$search,'role'=>$role,'city'=>$city,'customer_group'=>$customerGroup]=$directory['filters'];
$roles=wp_roles()->get_names();
?>
<section class="pcoe-card">
<form method="get" class="pcoe-directory-filters" id="pcoe-broadcast-filters">
<?php BroadcastUi::hidden('page',ManagerWorkspace::PAGE);BroadcastUi::hidden('view','mailings'); ?>
<label><?php esc_html_e('Find customer by name, company or email','pc-order-import-export'); ?><br><input type="text" class="regular-text" name="search" value="<?php echo esc_attr($search); ?>"></label>
<label><?php esc_html_e('Customer role','pc-order-import-export'); ?><select name="role"><option value=""><?php esc_html_e('All roles','pc-order-import-export'); ?></option><?php foreach(ManagerWorkspace::customer_roles() as $r): ?><option value="<?php echo esc_attr($r); ?>" <?php selected($role,$r); ?>><?php echo esc_html(translate_user_role($roles[$r]??$r)); ?></option><?php endforeach; ?></select></label>
<?php CustomerGroups::select('customer_group',$customerGroup,true); ?>
<label><?php esc_html_e('City','pc-order-import-export'); ?><select name="city"><option value=""><?php esc_html_e('All cities','pc-order-import-export'); ?></option><?php foreach($directory['cities'] as $c): ?><option value="<?php echo esc_attr($c); ?>" <?php selected($city,$c); ?>><?php echo esc_html($c); ?></option><?php endforeach; ?></select></label>
<div class="pcoe-actions"><button class="button"><?php esc_html_e('Filter customers','pc-order-import-export'); ?></button>
<a href="<?php echo esc_url(BroadcastUi::url()); ?>"><?php esc_html_e('Reset filters','pc-order-import-export'); ?></a></div>
</form>
<p id="pcoe-broadcast-filters-changed" class="pcoe-warning" role="alert" hidden><?php esc_html_e('Apply the changed filters and check the recipient list before preparing the mailing.','pc-order-import-export'); ?></p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="pcoe-broadcast-compose">
<?php wp_nonce_field('pcoe_broadcast');foreach(['action'=>'pcoe_broadcast','operation'=>'create','request_key'=>wp_generate_uuid4()]+$directory['filters'] as $k=>$v)BroadcastUi::hidden($k,$v); ?>
<p><?php echo esc_html(sprintf(__('Customers found: %s','pc-order-import-export'),$directory['total'])); ?></p>
<?php if($customerGroup!==''): ?><p><?php esc_html_e('Customer group','pc-order-import-export'); ?> · <strong><?php echo esc_html($directory['customer_group_labels'][$customerGroup]); ?></strong></p><?php endif; ?>
<label><input type="checkbox" name="all_filtered" value="1"> <?php esc_html_e('Select all matching customers (up to 2000), or tick individual recipients below.','pc-order-import-export'); ?></label>
<div class="pcoe-scroll" style="max-height:280px"><table class="widefat striped"><thead><tr>
<th scope="col"><?php esc_html_e('Customer','pc-order-import-export'); ?></th><th scope="col"><?php esc_html_e('Email','pc-order-import-export'); ?></th>
<th scope="col"><?php esc_html_e('Customer group','pc-order-import-export'); ?></th><th scope="col"><?php esc_html_e('Status','pc-order-import-export'); ?></th>
</tr></thead><tbody>
<?php foreach($directory['users'] as $u): $allowed=Broadcasts::allowed($u->ID);
$groupKey=(string)get_user_meta($u->ID,CustomerGroups::META,true); ?>
<tr><td><label><input type="checkbox" name="users[]" value="<?php echo esc_attr($u->ID); ?>" <?php disabled(!$allowed); ?>> <?php echo esc_html($u->display_name); ?></label></td><td><?php echo esc_html($u->user_email); ?></td>
<td class="pcoe-directory-group"><?php echo esc_html($directory['customer_group_labels'][$groupKey]??__('No group','pc-order-import-export')); ?></td>
<td><?php if(!$allowed)esc_html_e('Excluded from mailings','pc-order-import-export'); ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p><?php esc_html_e('The first 100 matches are shown. Use filters to select individual customers outside this list.','pc-order-import-export'); ?></p>
<p><label><?php esc_html_e('Mailing type','pc-order-import-export'); ?><br><select name="kind" id="pcoe-broadcast-kind">
<?php foreach(['text'=>__('Message only','pc-order-import-export'),'price'=>__('Full price list','pc-order-import-export'),'arrival'=>__('Products from a Folio document','pc-order-import-export')] as $k=>$v): ?><option value="<?php echo esc_attr($k); ?>"><?php echo esc_html($v); ?></option><?php endforeach; ?></select></label></p>
<fieldset style="padding:12px;border:1px solid #ddd"><legend><?php esc_html_e('Subscription audience','pc-order-import-export'); ?></legend>
<p><label><?php esc_html_e('Topic','pc-order-import-export'); ?> <select name="mail_topic"><option value=""><?php esc_html_e('Automatic: news, price list or arrivals by mailing type','pc-order-import-export'); ?></option><?php foreach(CustomerSubscriptions::topics() as $key=>$label): ?><option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label></p>
<p><?php esc_html_e('For an attachment, the brand and category limit the product list. Each recipient\'s interests can narrow it further. For a message without a file, choose what the message is about.','pc-order-import-export'); ?></p>
<p><label><?php esc_html_e('Catalogue brand','pc-order-import-export'); ?> <?php CustomerSubscriptions::select('mail_brand',CustomerSubscriptions::brands(),0,__('No brand specified','pc-order-import-export')); ?></label></p>
<p><label><?php esc_html_e('Category','pc-order-import-export'); ?> <?php CustomerSubscriptions::select('mail_category',CustomerSubscriptions::categories(),0,__('No category specified','pc-order-import-export')); ?></label></p>
<p><?php esc_html_e('Customers who do not match are excluded before preparation. Preferences are checked again before sending.','pc-order-import-export'); ?></p>
</fieldset>
<div id="pcoe-broadcast-file-options" hidden>
<p><label><?php esc_html_e('Excel format','pc-order-import-export'); ?><br><select name="format" id="pcoe-broadcast-format"><?php foreach(['price','offer'] as $format): ?><option value="<?php echo esc_attr($format); ?>"><?php echo esc_html(CommercialOffer::format_label($format)); ?></option><?php endforeach; ?></select></label></p>
<div id="pcoe-broadcast-offer-options" hidden>
<p><?php esc_html_e('A table with category groups and subgroups: SKU, barcode, name, description, customer and retail prices, unit, pack size, stock, a blank order column and photo. Missing photos are replaced with product links. Stock quantities use Kyiv + Odesa, not the quantities in the source document.','pc-order-import-export'); ?></p>
</div></div>
<div id="pcoe-broadcast-receipt" hidden>
<p><label><?php esc_html_e('Document type','pc-order-import-export'); ?><br><select name="document_type" id="pcoe-broadcast-document-type">
<?php foreach(['all'=>__('Receipts and invoices','pc-order-import-export'),'receipt'=>__('Receipts','pc-order-import-export'),'invoice'=>__('Invoices','pc-order-import-export')] as $key=>$label): ?><option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label></p>
<p><?php esc_html_e('Choose an accounted receipt or an invoice, including a non-accounting promotional invoice. Only its products are used; prices and stock come from the site.','pc-order-import-export'); ?></p>
<p><label><?php esc_html_e('Warehouse','pc-order-import-export'); ?><br><select name="warehouse" id="pcoe-broadcast-warehouse" style="min-width:220px;max-width:100%"><option value="">—</option></select></label> <button type="button" class="button" id="pcoe-broadcast-reload"><?php esc_html_e('Reload warehouses','pc-order-import-export'); ?></button></p>
<p><label><?php esc_html_e('Document date','pc-order-import-export'); ?><br><input type="date" name="date" id="pcoe-broadcast-date" value="<?php echo esc_attr(wp_date('Y-m-d')); ?>"></label></p>
<p><label><?php esc_html_e('Receipt or invoice','pc-order-import-export'); ?><br><select name="document" id="pcoe-broadcast-document" style="min-width:220px;max-width:100%"><option value="">—</option></select></label> <button class="button" type="button" id="pcoe-broadcast-more" hidden><?php esc_html_e('Load more documents','pc-order-import-export'); ?></button></p>
<p id="pcoe-broadcast-source-status" role="status"></p></div>
<p><label><?php esc_html_e('Email subject','pc-order-import-export'); ?><br><input type="text" name="subject" maxlength="180" class="large-text" required></label></p>
<p><label><?php esc_html_e('Message to customers','pc-order-import-export'); ?><br><textarea name="message" rows="8" maxlength="10000" class="large-text" required></textarea></label></p>
<p id="pcoe-auto-send-option" hidden><label><input type="checkbox" name="auto_send" value="1" autocomplete="off" disabled>
<strong><?php esc_html_e('Send automatically after preparation without another confirmation', 'pc-order-import-export'); ?></strong></label><br>
<?php esc_html_e('Check the recipients and message now. When all standard price lists are ready, the queue will send the emails even if you close this page.', 'pc-order-import-export'); ?></p>
<p id="pcoe-review-note"><?php esc_html_e('Prepare a preview first. No email is sent until you review the recipients and files and explicitly start the mailing.','pc-order-import-export'); ?></p>
<button type="submit" class="button button-primary" data-auto-label="<?php esc_attr_e('Prepare and send automatically', 'pc-order-import-export'); ?>"><?php esc_html_e('Prepare mailing preview','pc-order-import-export'); ?></button>
</form></section>
<h3><?php esc_html_e('Recent mailings','pc-order-import-export'); ?></h3><ul>
<?php foreach(get_posts(['post_type'=>BroadcastStore::TYPE,'post_status'=>'private','numberposts'=>30]) as $p):$d=BroadcastStore::get($p->ID); ?>
<li><a href="<?php echo esc_url(BroadcastUi::url($p->ID)); ?>"><?php echo esc_html($p->post_title); ?></a> — <?php echo esc_html(BroadcastUi::label($d['status'])); ?></li>
<?php endforeach; ?></ul>
<?php
wp_enqueue_script('pcoe-broadcast',PCOE_URL.'assets/broadcast.js',[],filemtime(PCOE_DIR.'/assets/broadcast.js'),true);
wp_localize_script('pcoe-broadcast','pcoeBroadcast',['url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('pcoe_broadcast'),
    'loading'=>__('Loading documents…','pc-order-import-export'),'loadingWarehouses'=>__('Loading warehouses…','pc-order-import-export'),
    'empty'=>__('No matching receipts or invoices found for this warehouse and date.','pc-order-import-export'),
    'emptyWarehouses'=>__('Folio returned no available warehouses. Reload or contact the administrator.','pc-order-import-export'),
    'receipt'=>__('Receipt','pc-order-import-export'),'invoice'=>__('Invoice','pc-order-import-export'),'nonAccounting'=>__('Non-accounting','pc-order-import-export'),
    'error'=>__('Could not load Folio documents. Try loading again.','pc-order-import-export')]);
