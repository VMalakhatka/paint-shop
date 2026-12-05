<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** Present the saved operation and its actual Woo results without creating anything. */
final class ManagerOrderFlow {
    public static function labels(string $mode): array {
        return $mode==='accounts'
            ? [__('Create customer order with Folio reservation','pc-order-import-export'), __('I checked the available quantities, shortages, customer prices and warehouses and confirm this customer order.','pc-order-import-export')]
            : [__('Save only the non-accounting Folio document','pc-order-import-export'), __('I understand that the whole list will be saved without checking or reserving stock and will remain a Woo draft.','pc-order-import-export')];
    }

    public static function can_apply(array $response,string $mode): bool {
        if ($mode==='non_accounting') return true;
        foreach ($response['documents']??[] as $doc) if (($doc['accounting_enabled']??false)===true) return true;
        return false;
    }

    public static function summary(array $response,string $mode,array $preference): void {
        [$title]=self::labels($mode);
        echo '<h3>'.esc_html($title).'</h3>';
        if ($mode==='accounts') {
            $term=!empty($preference['term_id'])?get_term($preference['term_id'],'location'):null;
            if ($term && !is_wp_error($term) && $preference['mode']!=='auto') echo '<p>'.esc_html(sprintf(__('Website warehouse group: %s','pc-order-import-export'),$term->name)).'</p>';
            echo '<p>'.esc_html__('Reserved quantities become customer Woo orders linked to accounting Folio accounts. Shortages stay separate and are not ready for assembly. After creation, request customer confirmation from the reserved orders below.','pc-order-import-export').'</p>';
            if (!self::can_apply($response,$mode)) echo '<p class="pcoe-warning">'.esc_html__('No quantities are available for reservation. Customer order creation is unavailable; check stock or change the selected warehouse group and preview again.','pc-order-import-export').'</p>';
        } else echo '<p class="pcoe-warning">'.esc_html__('This action saves the entire list in one non-accounting document on the configured warehouse. It does not check stock, split by availability or create a reserved Woo order.','pc-order-import-export').'</p>';
        ManagerWorkspace::documents_table($response);
    }

    public static function non_accounting_only(\WC_Order $order): bool {
        $command=ManagerWorkspace::command($order);
        if ($command) return ($command['status']??'')==='complete' && ($command['payload']['folio_account_header']['accountingEnabled']??null)===false;
        return (bool)self::customer_draft_account($order);
    }

    /** Evidence saved by DraftFolioWorkflow when the customer records the whole draft. */
    public static function customer_draft_account(\WC_Order $order): array {
        if ($order->get_meta('_pcoe_folio_non_accounting_mode') !== 'whole_draft'
            || ManagerWorkspace::command($order) || $order->get_meta('_folio_child_order_ids')) return [];
        $result = pc_folio_get_order_documents_result($order);
        $documents = $result['documents'] ?? [];
        if (($result['ok'] ?? null) !== true || ($result['preview_only'] ?? null) !== false || !empty($result['errors'])
            || (int)($result['woo_order_id'] ?? 0) !== $order->get_id() || !is_array($documents) || count($documents) !== 1) return [];
        $document = reset($documents);
        if (!is_array($document) || ($document['accounting_enabled'] ?? $document['accountingEnabled'] ?? null) !== false) return [];
        $link = pc_folio_get_single_document_link($document);
        $saved = pc_folio_get_order_document_link($order);
        $warehouse = (int)($document['folio_warehouse_id'] ?? $document['warehouseId'] ?? 0);
        if ($link['document_type'] !== 'non_accounting_account' || (int)$link['document_id'] <= 0 || $link['document_number'] === ''
            || $saved['document_type'] !== $link['document_type'] || $saved['document_id'] !== $link['document_id'] || $saved['document_number'] !== $link['document_number']
            || $warehouse <= 0 || $warehouse !== (int)$order->get_meta('_pcoe_folio_non_accounting_warehouse_id')) return [];
        return ['id'=>(int)$link['document_id'], 'number'=>$link['document_number'], 'warehouse'=>$warehouse];
    }

    public static function verify_customer_draft_account(\WC_Order $order, array $expected): void {
        if ($expected !== self::customer_draft_account($order)) OrderExecution::fail();
        if (!$expected) return;
        $live = OrderExecution::document($order, ['type'=>'ACCOUNT','id'=>$expected['id']]);
        $info = ltrim((string)($live['information'] ?? ''));
        if (DraftPurpose::current($order)==='preorder' || mb_stripos($info,'ПРД')===0) {
            throw new \RuntimeException(__('Reconcile the existing preorder account before automatic conversion.','pc-order-import-export'));
        }
        if (($live['accounted'] ?? null) !== false || (string)($live['documentNumber'] ?? '') !== $expected['number']
            || (int)($live['warehouseId'] ?? 0) !== $expected['warehouse']) {
            throw new \RuntimeException(__('The linked Folio account changed. Check its number, warehouse and accounting status before creating reserved orders.', 'pc-order-import-export'));
        }
    }

    public static function orders(\WC_Order $order,array $result): void {
        if (!current_user_can('manage_woocommerce')) return;
        $command=ManagerWorkspace::command($order);
        if ($command && ($command['status']??'')!=='complete') return;
        $keys=pc_folio_order_documents_meta_keys();
        $ids=array_filter(array_map('absint',(array)$order->get_meta($keys['child_order_ids'])));
        if (!$ids) $ids=[$order->get_id()];
        $documents=[];foreach ($result['documents']??[] as $doc) $documents[(int)($doc['document_id']??0)]=$doc;
        $rows=[];
        foreach ($ids as $id) {
            $child=wc_get_order($id);
            if (!$child || (int)$child->get_customer_id()!==(int)$order->get_customer_id() || ($id!==$order->get_id() && (int)$child->get_parent_id()!==$order->get_id())) continue;
            $link=pc_folio_get_order_document_link($child);$doc=$documents[(int)($link['document_id']??0)]??null;
            if (!$doc) continue;
            $reserved=($doc['accounting_enabled']??false)===true;
            $rows[]=[$child,$doc,$reserved];
        }
        if (!$rows) return;
        echo '<h3>'.esc_html__('Customer orders and confirmation','pc-order-import-export').'</h3>';
        echo '<p>'.esc_html__('Open a reserved order to review or request customer confirmation. If confirmation emails were selected during creation, check their results in the original draft before sending again. The customer chooses delivery and payment preferences in the confirmation.','pc-order-import-export').'</p>';
        echo '<div class="pcoe-scroll"><table class="widefat striped"><thead><tr><th>'.esc_html__('Woo order','pc-order-import-export').'</th><th>'.esc_html__('Folio warehouse','pc-order-import-export').'</th><th>'.esc_html__('Result','pc-order-import-export').'</th><th>'.esc_html__('Next action','pc-order-import-export').'</th></tr></thead><tbody>';
        foreach ($rows as [$child,$doc,$reserved]) {
            if ($reserved) {
                $label = pc_folio_is_waiting_transfer_document($doc) ? __('Awaiting transfer — not ready for picking','pc-order-import-export') : __('Reserved stock','pc-order-import-export');
            } else {
                $label = ($doc['document_type'] ?? '') === 'non_accounting_account' ? __('Non-accounting document', 'pc-order-import-export') : __('Shortage — not ready for assembly','pc-order-import-export');
            }
            echo '<tr><td><a href="'.esc_url(ManagerWorkspace::url($child->get_customer_id(),$child->get_id())).'">#'.esc_html($child->get_order_number()).'</a><br>'.esc_html(wc_get_order_status_name($child->get_status())).'</td><td>'.esc_html(pc_folio_warehouse_label($doc['folio_warehouse_id']??0)).'</td><td>'.esc_html($label).'</td><td>';
            if ($reserved && ($child->has_status('processing') || pc_folio_is_waiting_transfer_document($doc))) echo '<a class="button" href="'.esc_url(CustomerApproval::url(['order_id'=>$child->get_id()])).'">'.esc_html__('Request customer confirmation','pc-order-import-export').'</a>';
            else echo esc_html__('Review this order separately','pc-order-import-export');
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
