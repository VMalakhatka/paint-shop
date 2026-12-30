<?php
/** Restricted support view, no customer data is embedded on the storefront. */
defined('ABSPATH') || exit;
$segments = [
    'all'=>__('All shoppers', 'lavka-customer-analytics'),
    'retail'=>__('Retail and guests', 'lavka-customer-analytics'),
    'wholesale'=>__('Wholesale, partners and schools', 'lavka-customer-analytics'),
];
$devices = [
    'desktop'=>__('Computer', 'lavka-customer-analytics'),
    'mobile'=>__('Phone', 'lavka-customer-analytics'),
    'tablet'=>__('Tablet', 'lavka-customer-analytics'),
];
$issues = Lavka_Checkout_Report::issue_labels();
$issues += [
    'retry'=>__('Checkout retry', 'lavka-customer-analytics'),
    'stock_blocked'=>__('Unavailable at selected warehouse (first affected SKU)', 'lavka-customer-analytics'),
    'stock_switch'=>__('Changed warehouse with unavailable items', 'lavka-customer-analytics'),
    'warehouse_change'=>__('Changed warehouse', 'lavka-customer-analytics'),
    'stock_mode'=>__('Changed allocation mode with unavailable items', 'lavka-customer-analytics'),
    'stock_removed'=>__('Removed an unavailable item', 'lavka-customer-analytics'),
    'stock_cleared'=>__('Warehouse warning cleared, checkout available', 'lavka-customer-analytics'),
    'adjusted'=>__('Quantity adjusted', 'lavka-customer-analytics'),
    'cart_failed'=>__('Cart change not confirmed', 'lavka-customer-analytics'),
    'changed'=>__('Cart changed elsewhere or item missing', 'lavka-customer-analytics'),
    'recovered'=>__('Cart recovered automatically', 'lavka-customer-analytics'),
    'manual'=>__('Cart updated after manual retry', 'lavka-customer-analytics'),
];
$groups = [
    'input'=>__('Check fields', 'lavka-customer-analytics'),
    'technical'=>__('Technical issue', 'lavka-customer-analytics'),
    'stock'=>__('Quantity or availability', 'lavka-customer-analytics'),
    'repair'=>__('Recovery', 'lavka-customer-analytics'),
    'check'=>__('Needs review', 'lavka-customer-analytics'),
];
$url = admin_url('admin.php?page=lca-issues');
?>
<div class="wrap">
<h1><?php esc_html_e('Customer issues', 'lavka-customer-analytics'); ?></h1>
<p><?php esc_html_e('Last 14 days with separate permission. Each row is an event. An order means it was created, regardless of payment. An unconfirmed result does not mean the shopper left.', 'lavka-customer-analytics'); ?></p>
<?php if (!$checkout): ?>
<p><strong><?php esc_html_e('No checkout problems were recorded in this selection. The support log requires separate permission and cannot rule out errors.', 'lavka-customer-analytics'); ?></strong></p>
<?php endif; ?>
<form action="<?php echo esc_url(admin_url('admin.php')); ?>" method="get">
<input type="hidden" name="page" value="lca-issues">
<label><?php esc_html_e('Customer category', 'lavka-customer-analytics'); ?>
<select name="segment"><?php foreach ($segments as $key=>$name): ?>
<option value="<?php echo esc_attr($key); ?>" <?php selected($segment, $key); ?>><?php echo esc_html($name); ?></option>
<?php endforeach; ?></select></label>
<button class="button"><?php esc_html_e('Filter', 'lavka-customer-analytics'); ?></button>
</form>
<h2><?php esc_html_e('Checkout after an error · 14 days', 'lavka-customer-analytics'); ?></h2>
<p><?php esc_html_e('One checkout per support reference, even with multiple errors. Retries may lead to any outcome. The last three columns count created orders, open cases and cases with no linked order 30 minutes after the last problem. A later order or a different tab may be missed.', 'lavka-customer-analytics'); ?></p>
<div tabindex="0" style="overflow:auto">
<table class="widefat striped" style="min-width:720px"><thead><tr>
<th scope="col"><?php esc_html_e('Device', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Checkouts with problems', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Retried', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Order created', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('Waiting for an order', 'lavka-customer-analytics'); ?></th>
<th scope="col"><?php esc_html_e('No linked order after 30 minutes', 'lavka-customer-analytics'); ?></th>
</tr></thead><tbody>
<?php if (!$checkout): ?>
<tr><td colspan="6"><?php esc_html_e('No matching events recorded.', 'lavka-customer-analytics'); ?></td></tr>
<?php endif; ?>
<?php foreach ($checkout as $case): ?>
<tr><th scope="row"><?php echo esc_html($devices[$case['device']] ?? '—'); ?></th>
<?php foreach (['affected','retries','created','waiting','missing'] as $metric): ?>
<td><?php echo (int) $case[$metric]; ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php if ($warehouse): ?>
<h2><?php esc_html_e('Wholesale cart · unique accounts in 14 days', 'lavka-customer-analytics'); ?></h2>
<?php if (!$warehouse['switches'] && !$warehouse['blocked']): ?>
<p><?php esc_html_e('No matching events recorded.', 'lavka-customer-analytics'); ?></p>
<?php else: ?>
<p><?php echo esc_html(sprintf(__('Changed warehouse in the cart: %d. Saw an availability warning: %d.', 'lavka-customer-analytics'), $warehouse['switches'], $warehouse['blocked'])); ?></p>
<?php endif; ?>
<?php if ($warehouse['blocked']): ?>
<p><?php esc_html_e('After a warning in the same tab, within 30 minutes. One account may have several outcomes. An order does not confirm payment.', 'lavka-customer-analytics'); ?></p>
<div tabindex="0" style="overflow:auto">
<table class="widefat striped" style="min-width:640px"><thead><tr>
<th><?php esc_html_e('Changed warehouse', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Changed allocation mode', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Removed an unavailable item', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Checkout became available', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Order created', 'lavka-customer-analytics'); ?></th>
</tr></thead><tbody><tr>
<?php foreach (['changed','modes','removed','cleared','orders'] as $metric): ?>
<td><?php echo (int) $warehouse[$metric]; ?></td>
<?php endforeach; ?>
</tr></tbody></table>
</div>
<?php endif; ?>
<?php endif; ?>
<div tabindex="0" style="overflow:auto;margin-top:1em">
<table class="widefat striped" style="min-width:820px">
<thead><tr>
<th><?php esc_html_e('Date and time', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Shopper', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Event', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('SKU', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Requested → accepted', 'lavka-customer-analytics'); ?></th>
<th><?php esc_html_e('Order outcome', 'lavka-customer-analytics'); ?></th>
</tr></thead>
<tbody>
<?php if (!$rows): ?>
<tr><td colspan="6"><?php esc_html_e('No matching events recorded.', 'lavka-customer-analytics'); ?></td></tr>
<?php endif; ?>
<?php foreach ($rows as $row):
    $id = (int) $row['user_id'];
    $user = $id && current_user_can('list_users') ? get_userdata($id) : false;
    $code = $row['code'];
    $group = match ($code) {
        'contact','address','terms','city','point','phone','phone_missing','name','email','email_missing',
        'saved_address','courier','postcode','ttn'=>'input',
        'directory','connection','cart_failed','review','server','timeout','bad_response','rejected'=>'technical',
        'changed','adjusted','stock_blocked','stock_switch','warehouse_change','stock_removed','stock_mode'=>'stock',
        'manual','recovered','stock_cleared'=>'repair',
        default=>'check',
    };
    $product = (int) $row['product_id'];
    $sku = $product ? get_post_meta($product, '_sku', true) : '';
    $order = $row['linked'] && current_user_can('edit_shop_orders') ? wc_get_order((int) $row['linked']) : false;
    if ($order && (int) $order->get_customer_id() !== $id) $order = false;
?>
<tr>
<td><?php echo esc_html(wp_date('d.m.Y H:i:s', (int) $row['occurred'])); ?><br><code><?php echo esc_html(substr($row['flow_key'], -8)); ?></code></td>
<td><strong><?php echo esc_html($user ? $user->display_name : ($id ? '#' . $id : __('Guest', 'lavka-customer-analytics'))); ?></strong><br>
<?php echo esc_html(($segments[$row['segment']] ?? '—') . ' · ' . ($devices[$row['device']] ?? '—')); ?></td>
<td><strong><?php echo esc_html($issues[$code] ?? $issues['other']); ?></strong><br><?php echo esc_html($groups[$group]); ?></td>
<td><?php echo esc_html($product ? ($sku ?: '#' . $product) : '—'); ?></td>
<td><?php if ($code === 'stock_blocked') {
    echo esc_html(sprintf(__('Saved quantity: %d', 'lavka-customer-analytics'), (int) $row['requested']));
} else echo esc_html((int)$row['requested'] < 0 ? '—' : (int)$row['requested'] . ' → ' . ((int)$row['accepted'] < 0 ? '?' : (int)$row['accepted'])); ?></td>
<td><?php if ($order): ?>
<a href="<?php echo esc_url($order->get_edit_order_url()); ?>"><?php echo esc_html('#' . $order->get_order_number()); ?></a>
<br><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?>
<?php elseif (!$row['linked'] && in_array($code, Lavka_Checkout_Report::ISSUES, true)): ?>
<?php echo esc_html((int) $row['occurred'] > $now-1800
    ? __('Waiting for an order', 'lavka-customer-analytics')
    : __('No linked order after 30 minutes', 'lavka-customer-analytics')); ?>
<?php else: ?>
<?php echo esc_html($row['linked'] ? __('Order created', 'lavka-customer-analytics') : __('No order confirmed', 'lavka-customer-analytics')); ?>
<?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<p>
<?php foreach ([-1=>__('Previous', 'lavka-customer-analytics'), 1=>__('Next', 'lavka-customer-analytics')] as $step=>$text):
    if ($step < 0 ? $page <= 1 : !$more) continue; ?>
<a class="button" href="<?php echo esc_url(add_query_arg(['segment'=>$segment,'paged'=>$page+$step], $url)); ?>"><?php echo esc_html($text); ?></a>
<?php endforeach; ?>
</p></div>
