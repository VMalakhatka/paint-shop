<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;
$customer_id = absint($_GET['customer_id'] ?? 0);
$order_id = absint($_GET['order_id'] ?? 0);
$search = sanitize_text_field(wp_unslash($_GET['customer_search'] ?? ''));
$user = null; $order = null; $error = '';
try {
    if ($customer_id) $user = ManagerWorkspace::customer($customer_id);
    if ($order_id && $user) $order = ManagerWorkspace::order($order_id, $customer_id);
} catch (\Throwable $e) { $error = $e->getMessage(); }
$form_fields = static function (string $operation) use ($customer_id, $order): void {
    echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '"><input type="hidden" name="customer_id" value="' . esc_attr($customer_id) . '">';
    echo '<input type="hidden" name="request_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
    if ($order) echo '<input type="hidden" name="order_id" value="' . esc_attr($order->get_id()) . '"><input type="hidden" name="revision" value="' . esc_attr(ManagerWorkspace::revision($order)) . '">';
};
?>
<div class="wrap pcoe-manager">
<h1><?php esc_html_e('Customer workspace', 'pc-order-import-export'); ?></h1>
<?php ManagerHelp::link(($_GET['view'] ?? '') === 'messages' ? 'queue' : 'overview'); ?>
<p><?php esc_html_e('Select a customer, prepare a draft and review Folio accounts by warehouse.', 'pc-order-import-export'); ?></p>
<?php $messages_tab = ($_GET['view'] ?? '') === 'messages'; $mailings_tab = ($_GET['view'] ?? '') === 'mailings'; $orders_tab = !$customer_id && ($_GET['view'] ?? '') === 'orders'; ?>
<nav class="nav-tab-wrapper">
<a class="nav-tab <?php echo !$orders_tab && !$messages_tab && !$mailings_tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(ManagerWorkspace::url(0)); ?>"><?php esc_html_e('Customers', 'pc-order-import-export'); ?></a>
<a class="nav-tab <?php echo $orders_tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('view', 'orders', ManagerWorkspace::url(0))); ?>"><?php esc_html_e('Orders', 'pc-order-import-export'); ?></a>
<a class="nav-tab <?php echo $messages_tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(Conversations::url([],true)); ?>"><?php esc_html_e('Conversations', 'pc-order-import-export'); ?></a>
<a class="nav-tab <?php echo $mailings_tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(BroadcastUi::url()); ?>"><?php esc_html_e('Mailings', 'pc-order-import-export'); ?></a>
<?php if (current_user_can("edit_shop_coupons")): ?><a class="nav-tab" href="<?php echo esc_url(admin_url("edit.php?post_type=shop_coupon")); ?>"><?php esc_html_e("Promotion coupons", "pc-order-import-export"); ?></a><?php endif; ?>
</nav>
<p><a class="button" href="<?php echo esc_url(ManagerHelp::url()); ?>" target="_blank" rel="noopener noreferrer"><?php ManagerHelp::load(); esc_html_e('Manager guide', 'pcoe-manager-help'); ?></a></p>
<?php if ($mailings_tab) { BroadcastUi::render(); echo '</div>'; return; } ?>
<?php if (($_GET['view'] ?? '') === 'customer-import') { FolioCustomerImportUi::render(); echo '</div>'; return; } ?>
<?php if (($_GET['view'] ?? '') === 'excel-contacts' && FolioCustomerImport::allowed()) { ContactImportUi::render(); echo '</div>'; return; } ?>
<?php if ($messages_tab) {
    if (!apply_filters('pcoe_manager_messages_view', false)) Conversations::render();
    echo '</div>';
    return;
} ?>
<?php if ($orders_tab) { require __DIR__ . '/manager-orders-view.php'; echo '</div>'; return; } ?>
<?php if ($error): ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
<div id="pcoe-manager-status" role="status" aria-live="polite"></div>
<?php if ($user && !$error && ($_GET['view'] ?? '') === 'assortment') { AssortmentWorkspace::render($customer_id,true); echo '</div>'; return; } ?>
<?php if (!$user):
$role = sanitize_key($_GET['customer_role'] ?? '');
$city = sanitize_text_field(wp_unslash($_GET['customer_city'] ?? ''));
$folio_types = ManagerWorkspace::folio_organization_types();
$folio_type = sanitize_text_field(wp_unslash($_GET['customer_folio_type'] ?? ''));
$folio_type = isset($folio_types[$folio_type]) ? $folio_type : '';
$directory_page = max(1, absint($_GET['customers_page'] ?? 1));
$group = sanitize_key($_GET['customer_group'] ?? '');
$directory = ManagerWorkspace::directory($search, $role, $city, $directory_page, 25, $folio_type, $group);
$role_names = wp_roles()->get_names();
$directory_url = add_query_arg(['page' => ManagerWorkspace::PAGE, 'customer_search' => $search, 'customer_role' => $role, 'customer_city' => $city, 'customer_folio_type' => $folio_type, 'customer_group'=>$group], admin_url('admin.php'));
?>
<section class="pcoe-card">
<?php if (FolioCustomerImport::allowed()): ?><p><a class="button" href="<?php echo esc_url(FolioCustomerImportUi::url()); ?>"><?php esc_html_e('Import customers from Folio', 'pc-order-import-export'); ?></a> <a class="button" href="<?php echo esc_url(ContactImportUi::url()); ?>"><?php esc_html_e('Excel contacts', 'pc-order-import-export'); ?></a></p><?php endif; ?>
<?php CustomerGroups::createForm(); ?>
<form method="get" class="pcoe-directory-filters">
<input type="hidden" name="page" value="<?php echo esc_attr(ManagerWorkspace::PAGE); ?>">
<label for="pcoe-search"><?php esc_html_e('Find customer by name, company or email', 'pc-order-import-export'); ?><input id="pcoe-search" name="customer_search" type="search" value="<?php echo esc_attr($search); ?>"></label>
<label for="pcoe-role"><?php esc_html_e('Customer role', 'pc-order-import-export'); ?><select id="pcoe-role" name="customer_role"><option value=""><?php esc_html_e('All roles', 'pc-order-import-export'); ?></option><?php foreach (ManagerWorkspace::customer_roles() as $key): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($role, $key); ?>><?php echo esc_html(translate_user_role($role_names[$key] ?? $key)); ?></option><?php endforeach; ?></select></label>
<?php CustomerGroups::select('customer_group',$group,true); ?>
<label for="pcoe-folio-type"><?php esc_html_e('Folio organization type', 'pc-order-import-export'); ?><select id="pcoe-folio-type" name="customer_folio_type"><option value=""><?php esc_html_e('All organization types', 'pc-order-import-export'); ?></option><?php foreach ($folio_types as $key => $label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($folio_type, $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
<label for="pcoe-city"><?php esc_html_e('City', 'pc-order-import-export'); ?><select id="pcoe-city" name="customer_city"><option value=""><?php esc_html_e('All cities', 'pc-order-import-export'); ?></option><?php foreach ($directory['cities'] as $value): ?><option <?php selected($city, $value); ?> value="<?php echo esc_attr($value); ?>"><?php echo esc_html($value); ?></option><?php endforeach; ?></select></label>
<div class="pcoe-actions"><button class="button button-primary"><?php esc_html_e('Filter customers', 'pc-order-import-export'); ?></button><a class="button" href="<?php echo esc_url(ManagerWorkspace::url(0)); ?>"><?php esc_html_e('Reset filters', 'pc-order-import-export'); ?></a></div>
</form>
<p><?php echo esc_html(sprintf(__('Customers found: %s', 'pc-order-import-export'), number_format_i18n($directory['total']))); ?></p>
<p class="description"><?php esc_html_e('City comes from the customer billing address in WooCommerce.', 'pc-order-import-export'); ?></p>
<p class="description"><?php esc_html_e('Folio organization type comes from the saved customer link. This list includes site customers; a Folio organization needs a linked WordPress account to appear here.', 'pc-order-import-export'); ?></p>
<?php if (!$directory['users']): ?><p><?php esc_html_e('No customers found.', 'pc-order-import-export'); ?></p><?php else: ?>
<div class="pcoe-scroll"><table class="widefat striped"><thead><tr>
<th scope="col"><?php esc_html_e('WooCommerce customer', 'pc-order-import-export'); ?></th>
<th scope="col"><?php esc_html_e('Folio customer:', 'pc-order-import-export'); ?></th>
<th scope="col"><?php esc_html_e('Customer role', 'pc-order-import-export'); ?></th>
<th scope="col"><?php esc_html_e('Customer group', 'pc-order-import-export'); ?></th>
<th scope="col"><?php esc_html_e('City', 'pc-order-import-export'); ?></th>
</tr></thead><tbody>
<?php
$group_labels = CustomerGroups::labels();
$no_group = __('No group', 'pc-order-import-export');
foreach ($directory['users'] as $match):
$customer_group = (string) get_user_meta($match->ID, CustomerGroups::META, true);
$folio_name = trim((string) get_user_meta($match->ID, '_folio_partner_name', true));
$folio_short = trim((string) get_user_meta($match->ID, '_folio_partner_short_name', true));
$match_folio_type = trim((string) get_user_meta($match->ID, '_folio_partner_type', true));
?><tr><td><a href="<?php echo esc_url(ManagerWorkspace::url($match->ID)); ?>"><strong><?php echo esc_html($match->display_name); ?></strong></a><br><?php echo esc_html(get_user_meta($match->ID, 'billing_company', true)); ?><br><?php echo esc_html($match->user_email); ?></td>
<td><?php echo esc_html($folio_name ?: ($folio_short ?: __('Not linked to Folio', 'pc-order-import-export'))); ?><?php if ($folio_short && $folio_short !== $folio_name): ?><br><span class="description"><?php echo esc_html($folio_short); ?></span><?php endif; ?><?php if ($folio_short && $match_folio_type !== ''): ?><br><span class="description"><?php echo esc_html($folio_types[$match_folio_type] ?? $match_folio_type); ?></span><?php endif; ?></td>
<td><?php echo esc_html(implode(', ', array_map(static fn($r) => translate_user_role($role_names[$r] ?? $r), array_intersect($match->roles, ManagerWorkspace::customer_roles())))); ?></td>
<td class="pcoe-directory-group"><?php echo esc_html($group_labels[$customer_group] ?? $no_group); ?></td>
<td><?php echo esc_html(get_user_meta($match->ID, 'billing_city', true) ?: '—'); ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<nav class="pcoe-actions">
<?php if ($directory_page > 1): ?><a class="button" href="<?php echo esc_url(add_query_arg('customers_page', $directory_page - 1, $directory_url)); ?>"><?php esc_html_e('Previous page', 'pc-order-import-export'); ?></a><?php endif; ?>
<?php if ($directory_page * 25 < $directory['total']): ?><a class="button" href="<?php echo esc_url(add_query_arg('customers_page', $directory_page + 1, $directory_url)); ?>"><?php esc_html_e('Next page', 'pc-order-import-export'); ?></a><?php endif; ?></nav>
<?php endif; ?></section>
<?php else: ?><a class="button" href="<?php echo esc_url(ManagerWorkspace::url(0)); ?>"><?php esc_html_e('All customers', 'pc-order-import-export'); ?></a><?php endif; ?>
<?php if ($user):
$context = function_exists('pc_folio_balance_user_context') ? pc_folio_balance_user_context($customer_id, false) : [];
?>
<section class="pcoe-card pcoe-customer-heading">
<h2><?php echo esc_html($user->display_name); ?></h2>
<?php if (current_user_can('edit_user', $user->ID)): ?>
<p><a class="button" href="<?php echo esc_url(get_edit_user_link($user->ID)); ?>"><?php esc_html_e('Edit User'); ?></a> <?php ManagerHelp::link('register-wholesale'); ?></p>
<?php endif; ?>
<p><a class="button" href="<?php echo esc_url(Conversations::url(['new_customer'=>$customer_id,'new_order'=>$order?$order->get_id():0],true)); ?>"><?php esc_html_e('Write to customer', 'pc-order-import-export'); ?></a></p>
<p><?php echo esc_html(get_user_meta($customer_id, 'billing_company', true)); ?> · <?php echo esc_html($user->user_email); ?></p>
<p><?php esc_html_e('Folio customer:', 'pc-order-import-export'); ?> <strong><?php echo esc_html($context['name'] ?? ''); ?> <?php echo esc_html($context['short_name'] ?? ''); ?></strong></p>
<p><?php esc_html_e('Price role:', 'pc-order-import-export'); ?> <?php $roles = wp_roles()->get_names(); echo esc_html(translate_user_role($roles[$user->roles[0] ?? ''] ?? '')); ?></p>
<p><?php esc_html_e('The draft belongs to this customer. Manager actions are recorded separately.', 'pc-order-import-export'); ?></p>
<nav class="pcoe-actions"><a href="<?php echo esc_url(ManagerWorkspace::url($customer_id)); ?>" class="button"><?php esc_html_e('Customer drafts and orders', 'pc-order-import-export'); ?></a>
<?php if ($context): ?><a href="#pcoe-folio-documents" class="button"><?php esc_html_e('Folio documents', 'pc-order-import-export'); ?></a>
<a class="button" href="<?php echo esc_url(pc_folio_balance_admin_url($customer_id)); ?>"><?php esc_html_e('Customer balance', 'pc-order-import-export'); ?></a><?php endif; ?></nav>
<?php if (!$context): ?><p class="pcoe-warning"><?php esc_html_e('Link the customer to Folio in the user profile before preparing Folio documents. Drafts are available now.', 'pc-order-import-export'); ?></p><?php endif; ?>
</section>
<?php if (AssortmentWorkspace::wholesale($customer_id)): ?><p><a class="button" href="<?php echo esc_url(AssortmentWorkspace::url($customer_id,true)); ?>"><?php esc_html_e('Assortment report','pc-order-import-export'); ?></a></p><?php endif; ?>
<?php CustomerInternalNotes::summary($customer_id); CustomerSubscriptions::summary($customer_id, $order_id); ?>
<?php CustomerManagers::render($customer_id); ?>
<?php if (!$order): ?>
<section class="pcoe-card"><h2><?php esc_html_e('New customer draft', 'pc-order-import-export'); ?></h2>
<?php if (class_exists(\Paint\NovaPoshta\Checkout\AddressBook::class)) \Paint\NovaPoshta\Checkout\AddressBook::render($customer_id, 'draft'); ?>
<form data-pcoe-manager><?php $form_fields('new'); ?>
<label><?php esc_html_e('Draft title', 'pc-order-import-export'); ?><input name="title" type="text" maxlength="200"></label>
<?php DraftPurpose::field(); ?>
<button class="button button-primary"><?php esc_html_e('Create empty draft', 'pc-order-import-export'); ?></button></form>
<hr>
<form data-pcoe-manager enctype="multipart/form-data"><?php $form_fields('import'); ?>
<label><?php esc_html_e('Import Excel or CSV', 'pc-order-import-export'); ?><input type="file" name="file" accept=".csv,.xls,.xlsx" required></label>
<label><?php esc_html_e('Draft title', 'pc-order-import-export'); ?><input name="title" type="text" maxlength="200"></label>
<?php DraftPurpose::field(); ?>
<p class="description"><?php esc_html_e('Up to 10 MB and 2000 rows. File prices are kept for reference; Folio preparation uses current customer prices.', 'pc-order-import-export'); ?></p>
<button class="button"><?php esc_html_e('Import into customer draft', 'pc-order-import-export'); ?></button>
<a href="<?php echo esc_url(content_url('/mu-plugins/pc-wholesale-help/assets/wholesale-order-template.xlsx')); ?>"><?php esc_html_e('Download Excel template', 'pc-order-import-export'); ?></a>
</form><div data-import-report></div></section>
<section class="pcoe-card"><h2 data-pcoe-help="orders"><?php esc_html_e('Customer drafts and orders', 'pc-order-import-export'); ?></h2>
<?php
$page = max(1, absint($_GET['orders_page'] ?? 1));
$list = wc_get_orders(['customer_id' => $customer_id, 'limit' => 25, 'page' => $page, 'paginate' => true, 'orderby' => 'date', 'order' => 'DESC']);
?>
<div class="pcoe-scroll"><table class="widefat striped"><thead><tr><th><?php esc_html_e('Order', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Draft title', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Status', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Amount', 'pc-order-import-export'); ?></th></tr></thead><tbody>
<?php foreach ($list->orders as $row): ?><tr><td><a href="<?php echo esc_url(ManagerWorkspace::url($customer_id, $row->get_id())); ?>">#<?php echo esc_html($row->get_order_number()); ?></a><br><?php echo esc_html($row->get_date_created() ? wc_format_datetime($row->get_date_created()) : ''); ?></td><td><?php echo esc_html($row->get_meta('_pc_draft_title')); ?></td><td><?php echo esc_html(wc_get_order_status_name($row->get_status())); ?></td><td><?php echo wp_kses_post($row->get_formatted_order_total()); ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<div class="pcoe-actions"><?php if ($page > 1): ?><a class="button" href="<?php echo esc_url(add_query_arg('orders_page', $page - 1, ManagerWorkspace::url($customer_id))); ?>"><?php esc_html_e('Previous page', 'pc-order-import-export'); ?></a><?php endif; ?>
<?php if ($page < $list->max_num_pages): ?><a class="button" href="<?php echo esc_url(add_query_arg('orders_page', $page + 1, ManagerWorkspace::url($customer_id))); ?>"><?php esc_html_e('Next page', 'pc-order-import-export'); ?></a><?php endif; ?></div>
</section>
<?php else:
$editable = ManagerWorkspace::editable($order);
$command = ManagerWorkspace::command($order);

?>
<?php if (ManagerQuickOrder::eligible($order) && $context): ?><p class="pcoe-actions"><a class="button button-primary" href="#pcoe-place-order"><?php esc_html_e('Go to order preparation','pc-order-import-export'); ?></a></p><?php endif; ?>
<?php OrderExecutionUi::render($order); ?>
<?php ManagerOrderDetails::render($order); ?>
<?php if ($order) PromotionCoupons::render($order); ?>
<section class="pcoe-card"><h2><?php echo esc_html(sprintf(__('Order #%s', 'pc-order-import-export'), $order->get_order_number())); ?></h2>
<div class="pcoe-actions"><a class="button" href="<?php echo esc_url($order->get_edit_order_url()); ?>"><?php esc_html_e('Open WooCommerce order', 'pc-order-import-export'); ?></a>
<?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel'] as $fmt => $label): ?><a class="button" href="<?php echo esc_url(add_query_arg(['action' => 'pcoe_export', 'type' => 'order', 'order_id' => $order->get_id(), 'fmt' => $fmt, '_wpnonce' => wp_create_nonce('pcoe_export')], admin_url('admin-ajax.php'))); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?>
<form data-pcoe-manager><?php $form_fields('copy'); ?><button class="button"><?php esc_html_e('Copy to a new draft', 'pc-order-import-export'); ?></button></form></div>
<?php if ($command): ?><p class="pcoe-warning"><?php echo esc_html(($command['status'] ?? '') === 'complete' ? __('Folio documents were created. This draft is locked against duplicate creation.', 'pc-order-import-export') : __('Operation needs review. Do not submit it again or create a replacement until its Folio result is checked.', 'pc-order-import-export')); ?></p>
<p><?php esc_html_e('Operation ID:', 'pc-order-import-export'); ?> <code><?php echo esc_html($command['token'] ?? ''); ?></code></p><?php endif; ?>
<form data-pcoe-manager><?php $form_fields('save'); ?>
<?php DraftPurpose::field(DraftPurpose::current($order), !$editable); ?>
<label><?php esc_html_e('Draft title', 'pc-order-import-export'); ?><input type="text" name="title" value="<?php echo esc_attr($order->get_meta('_pc_draft_title')); ?>" <?php disabled(!$editable); ?>></label>
<div class="pcoe-scroll"><table class="widefat striped"><thead><tr><th><?php esc_html_e('SKU / product', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Quantity', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Saved unit price', 'pc-order-import-export'); ?></th><th><?php esc_html_e('Amount', 'pc-order-import-export'); ?></th></tr></thead><tbody>
<?php foreach ($order->get_items() as $item_id => $item): $product = $item->get_product(); ?><tr><td><?php echo esc_html($product ? $product->get_sku() : ''); ?><br><?php echo esc_html($item->get_name()); ?></td><td><input aria-label="<?php echo esc_attr($item->get_name()); ?>" type="number" name="quantity[<?php echo esc_attr($item_id); ?>]" value="<?php echo esc_attr($item->get_quantity()); ?>" min="0" max="1000000" step="1" required <?php disabled(!$editable); ?>></td><td><?php echo wp_kses_post(wc_price($item->get_quantity() > 0 ? $item->get_total() / $item->get_quantity() : 0)); ?></td><td><?php echo wp_kses_post(wc_price($item->get_total())); ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php if ($editable): ?><p class="description"><?php esc_html_e('Set quantity to 0 to remove a line. Save changes before previewing.', 'pc-order-import-export'); ?></p>
<div class="pcoe-actions"><label><?php esc_html_e('Add product by SKU', 'pc-order-import-export'); ?><input name="sku" type="text"></label><label><?php esc_html_e('Quantity', 'pc-order-import-export'); ?><input name="add_quantity" type="number" value="1" min="1" max="1000000" step="1"></label></div>
<label><?php esc_html_e('Order note', 'pc-order-import-export'); ?><textarea name="note" rows="3"><?php echo esc_textarea($order->get_customer_note()); ?></textarea></label>
<button class="button button-primary"><?php esc_html_e('Save customer draft', 'pc-order-import-export'); ?></button><?php endif; ?>
</form>
<?php if ($source = $order->get_meta('_pcoe_source_order_id')): ?><p><?php esc_html_e('Source order:', 'pc-order-import-export'); ?> <a href="<?php echo esc_url(ManagerWorkspace::url($customer_id, $source)); ?>">#<?php echo esc_html($source); ?></a></p><?php endif; ?>
</section>
<?php if ($context) ManagerQuickOrder::render($order); ?>
<?php $result=pc_folio_get_order_documents_result($order); if ($result): ?><section class="pcoe-card"><h2 data-pcoe-help="apply"><?php esc_html_e('Saved Folio documents','pc-order-import-export'); ?></h2><?php ManagerWorkspace::documents_table($result); ManagerOrderFlow::orders($order,$result); ?></section>
<?php elseif (!$order->has_status('pc-draft')): CustomerApproval::manager_link($order); endif; ?>
<?php endif; ?>
<?php if ($context && function_exists('pc_folio_documents_render_endpoint')): ?><section id="pcoe-folio-documents" class="pcoe-card"><?php pc_folio_documents_render_endpoint($customer_id); ?></section><?php endif; ?>
<?php endif; ?>
</div>
