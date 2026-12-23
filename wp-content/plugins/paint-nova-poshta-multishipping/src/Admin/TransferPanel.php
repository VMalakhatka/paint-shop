<?php
namespace Paint\NovaPoshta\Admin;
use Paint\NovaPoshta\Domain\CashOnDelivery;
use Paint\NovaPoshta\Infrastructure\{BusinessDirectory,CarrierWriteFailure,CourierStorage,StoreTransfer,TransferInvoices};
use Paint\NovaPoshta\Registry\{Catalog,Schema,Service};
defined('ABSPATH') || exit;

final class TransferPanel
{
    private static function e(string $text): string { return esc_html(RegistryPage::t($text)); }

    public static function labels(): array
    {
        return array_map([RegistryPage::class,'t'],[
            'docLoading'=>'Loading Folio documents…',
            'docNone'=>'No documents found. Check the type, dates and dispatch location.',
            'docCustomer'=>'Choose a customer linked to this Folio partner.',
            'docUsed'=>'Already linked or reserved',
            'docBlocked'=>'Check document amount',
            'docOther'=>'Different dispatch location',
            'docLimit'=>'Select up to 20 documents.',
            'docReload'=>'Some selected documents are no longer available. Clear the selection and check the list again.',
            'docPeriod'=>'Select a valid period of up to 366 days.',
            'added'=>'Added','updated'=>'Updated','skipped'=>'Skipped','weight'=>'Weight, kg','places'=>'Places','kg'=>'kg',
            'none'=>'No transfer documents found. Check the type, partner and dates.','selected'=>'Selected documents','amount'=>'Selected document total, UAH',
            'account'=>'Account','expense'=>'Expense document',
            'declared'=>'Declared value, UAH','estimate'=>'Estimated delivery, UAH','branch'=>'Hand over at a branch',
            'doors'=>'Courier pickup','cash'=>'Cash','noncash'=>'Cashless payment','sender'=>'Sender','recipient'=>'Recipient',
            'loadingRoute'=>'Loading store addresses and contacts…',
            'routeError'=>'Could not read the Nova Poshta directory. Load the addresses and contacts again.',
            'differentStores'=>'Choose different dispatch and receiving locations.',
            'pending'=>'Check transfer history before trying again.','imported'=>'Nova Poshta drafts refreshed',
            'boxFields'=>'Enter the weight and all three dimensions for box',
            'boxError'=>'Check each package line. Enter weight and three dimensions for 1–20 boxes.',
            'choose'=>'Choose a customer and a directory entry. Check the search text if it is missing.',
            'confirmRemove'=>'Remove this preferred address from this customer?',
            'saved'=>'Address book updated.','invalid'=>'Check the preparation file and all selected fields.',
            'codLimit'=>'Maximum collection after linked payments, UAH',
            'codMissing'=>'Check the documents and enter the amount to collect.',
            'warehouse'=>'Folio warehouse code','customer'=>'Customer','date'=>'Document date',
            'empty'=>'Select an address, contact and transfer documents.',
            'draftSaving'=>'Saving preparation…','draftSaved'=>'Preparation saved on the site.',
            'draftDirty'=>'Unsaved changes.','draftError'=>'Preparation was not saved. Keep this page open and try again.',
            'draftOpened'=>'Draft opened. Check the recipient, documents and boxes before creating the TTN.',
            'draftChoose'=>'Choose a draft','draftDiscard'=>'Discard unsaved changes and replace the form?',
            'draftDelete'=>'Delete this draft from the site for all shipment managers?',
            'draftRemoved'=>'Draft deleted.','draftSelectCustomer'=>'Select a customer before saving.',
            'draftRestore'=>'Check the city and branch or street again. Your draft is still saved.',
        ]);
    }

    /** AJAX nonce and role checked by CourierPage. No carrier payload accepted from the browser. */
    public static function request(string $command,array $post): array
    {
        Service::authorize();
        $transfer=new StoreTransfer();
        $input=array_intersect_key($post,array_flip(['origin','destination','address','contact','payment','handover','dispatch_ref',
            'partner','date_from','date_to','document_type','documents','boxes']));
        foreach ($input as $key=>$value) {
            if ($key==='boxes' || $key==='documents') continue;
            if (!is_string($value) || strlen($value)>256) throw new \InvalidArgumentException('Invalid preparation request.');
            $input[$key]=sanitize_text_field($value);
        }
        if ($command==='transfer_create' && ($post['agreed'] ?? '')==='1') return $transfer->create((string)($post['token'] ?? ''));
        if ($command==='transfer_register') return ['registry'=>$transfer->register(absint($post['id'] ?? 0))];
        if ($command==='transfer_partners') return (new Catalog())->partners(['q'=>$input['partner'] ?? '']);
        if ($command==='transfer_invoices') return ['items'=>(new TransferInvoices())->listing($input)];
        if ($command==='transfer_route' && isset($input['origin'],$input['destination'])) return $transfer->choices($input);
        if ($command==='transfer_preview') return $transfer->preview($input);
        throw new \InvalidArgumentException('Invalid preparation request.');
    }

    public static function render(): void
    {
        echo '<section id="pnpm-office" class="card">';
        echo '<h2>'.self::e('Nova Poshta account').'</h2><p>'.self::e('Import address TTNs available for pickup for your business. Refresh the list after changes in Nova Poshta. This does not call a courier.').'</p>';
        echo '<button type="button" class="button" data-office="import_drafts">'.self::e('Import TTNs from Nova Poshta').'</button> <span role="status" id="pnpm-import-result"></span>';
        if (!CourierStorage::transfersReady() || !Schema::ready()) {
            echo '<p>'.self::e('Initialize courier storage and the shipment registry to create transfers.').'</p>';
        } else {
            if (CourierStorage::accountsReady()) AccountPanel::render();
            self::form();
            self::history();
        }
        echo '</section>';
    }

    private static function form(): void
    {
        $locations=BusinessDirectory::locations();
        $today=current_time('Y-m-d');
        ?>
        <details id="pnpm-store-transfer">
            <summary><strong><?=self::e('Create a store transfer')?></strong></summary>
            <p><?=self::e('Delivery to your own store address. The sender pays. No WooCommerce order, COD or automatic pickup.')?></p>
            <p><?=self::e('Check the receiving address and contact. The declared value is the document total rounded up to whole hryvnias.')?></p>
            <fieldset id="pnpm-transfer-fields">
                <div class="pnpm-fields">
                <?php foreach (['origin'=>'Dispatch location','destination'=>'Receiving store'] as $name=>$title): ?>
                    <label><?=self::e($title)?><select name="<?=esc_attr($name)?>" required>
                    <option value="">—</option>
                    <?php foreach ($locations as $id=>$row): ?><option value="<?=esc_attr($id)?>"><?=esc_html($row['name'])?></option><?php endforeach; ?>
                    </select></label>
                <?php endforeach; ?>
                    <label><?=self::e('Handover')?><select name="handover">
                        <option value="branch"><?=self::e('Hand over at a branch')?></option>
                        <option value="doors"><?=self::e('Courier pickup')?></option>
                    </select></label>
                    <label><?=self::e('Delivery payment')?><select name="payment">
                        <option value="NonCash"><?=self::e('Cashless payment')?></option><option value="Cash"><?=self::e('Cash')?></option>
                    </select></label>
                    <button class="button" type="button" data-office="transfer_route"><?=self::e('Load store addresses and contacts')?></button>
                </div>
                <?php DispatchPointPicker::render(); ?>
                <p id="pnpm-company" role="status"></p>
                <p id="pnpm-route-warning" hidden>
                    <span role="alert"></span>
                    <a href="<?=esc_url(admin_url('admin.php?page=pnpm-settings'))?>" target="_blank" rel="noopener"><?=self::e('Check sender settings')?></a>
                </p>
                <div class="pnpm-fields">
                    <label><?=self::e('Receiving address')?><select name="address" required></select></label>
                    <label><?=self::e('Receiving contact')?><select name="contact" required></select></label>
                </div>
                <h3><?=self::e('Folio transfer documents')?></h3>
                <?php if (CourierStorage::accountsReady()): ?>
                    <p><?=self::e('Choose accounts if expense documents are not ready. Select up to 20 transfer documents of one type for this store. If a TTN already exists, link the later expense in the registry.')?></p>
                <?php endif; ?>
                <div class="pnpm-fields">
                    <label><?=self::e('Document type')?><select name="document_type" required>
                        <option value="EXPENSE"><?=self::e('Expense document')?></option>
                        <?php if (CourierStorage::accountsReady()): ?>
                            <option value="ACCOUNT"><?=self::e('Account')?></option>
                        <?php endif; ?>
                    </select></label>
                    <label><?=self::e('Folio partner code')?><input name="partner" list="pnpm-transfer-partners" maxlength="32" autocomplete="off" required></label>
                    <datalist id="pnpm-transfer-partners"></datalist>
                    <?php foreach (['date_from'=>'From date','date_to'=>'To date'] as $key=>$title): ?>
                    <label><?=self::e($title)?><input type="date" name="<?=esc_attr($key)?>" max="<?=esc_attr($today)?>" value="<?=esc_attr($today)?>" required></label>
                    <?php endforeach; ?>
                    <button class="button" type="button" data-office="transfer_invoices"><?=self::e('Load documents')?></button>
                </div>
                <div class="pnpm-scroll">
                    <table class="widefat striped" hidden><thead><tr>
                    <?php foreach (['Document number','Document date','Folio warehouse code','Amount, UAH','Operation type','Source information','Additional information'] as $heading) echo '<th>'.self::e($heading).'</th>'; ?>
                    </tr></thead><tbody id="pnpm-transfer-items"></tbody></table>
                </div>
                <p id="pnpm-transfer-total" aria-live="polite"></p>
                <template id="pnpm-box-template">
                    <div class="pnpm-fields pnpm-transfer-box">
                        <?php foreach (['weight'=>'Weight, kg','length'=>'Length, cm','width'=>'Width, cm','height'=>'Height, cm'] as $key=>$title): ?>
                        <label><?=self::e($title)?><input type="number" name="<?=esc_attr($key)?>" min="0.1" max="10000" step="0.001" required></label>
                        <?php endforeach; ?>
                        <button class="button" type="button" data-box="remove"><?=self::e('Remove box')?></button>
                    </div>
                </template>
                <div id="pnpm-transfer-boxes"></div>
                <p><button class="button" type="button" data-box="add"><?=self::e('Add packed box')?></button>
                <button class="button button-primary" type="button" data-office="transfer_preview"><?=self::e('Review transfer')?></button></p>
            </fieldset>
            <div id="pnpm-transfer-review" hidden>
                <div></div>
                <p><label><input id="pnpm-transfer-agree" type="checkbox"> <?=self::e('I checked the addresses, contact, transfer documents, value and boxes. Create one real TTN.')?></label></p>
                <button class="button button-primary" type="button" data-office="transfer_create" disabled><?=self::e('Create transfer TTN')?></button>
            </div>
            <p id="pnpm-transfer-result" role="status"></p>
        </details>
        <?php
    }

    public static function documentLabel(array $plan): string
    {
        $docs=$plan['documents'] ?? [];
        return self::e(($docs[0]['type'] ?? '')==='ACCOUNT'?'Account':'Expense document').' · '.esc_html(implode(', ',array_column($docs,'number')));
    }

    private static function history(): void
    {
        global $wpdb;
        $rows=$wpdb->get_results("SELECT id,source,status,ttn_number,created_at,request_snapshot,response_snapshot FROM {$wpdb->prefix}pnpm_shipments
            WHERE source IN ('store_transfer','folio_account') AND order_id=0 ORDER BY id DESC LIMIT 30",ARRAY_A);
        if (!$rows) return;
        echo '<details id="pnpm-transfer-history"><summary>'.self::e('Customer shipments, store transfers and labels (latest 30)').'</summary>';
        foreach ($rows as $row) {
            $id=(int)$row['id'];
            $plan=json_decode($row['request_snapshot'],true);
            $result=json_decode((string)$row['response_snapshot'],true);
            echo '<section id="pnpm-transfer-'.$id.'"><h3>'.esc_html(($row['ttn_number'] ?: '#'.$id).' · '.$plan['from'].' → '.$plan['to']).'</h3>';
            echo '<p>'.esc_html(get_date_from_gmt($row['created_at']).' · '.$plan['recipient']['address']).' · '.self::documentLabel($plan).' · '.esc_html($plan['total'].' UAH').'</p>';
            if ($row['source']==='folio_account') {
                echo '<p><a href="'.esc_url(admin_url('admin.php?page=pcoe-customers&customer_id='.(int)$plan['customer'])).'">'.self::e('Customer').' #'.(int)$plan['customer'].'</a> · '.esc_html($plan['recipient']['name'].' · '.$plan['documents'][0]['partner']).'</p>';
            }
            if (!empty($plan['cod_settings']['enabled'])) {
                echo '<p><strong>'.esc_html(implode(' · ',array_slice(CashOnDelivery::summary($plan['cod_settings']),0,2))).'</strong></p>';
            }
            if ($row['status']==='np_created') {
                if (isset($result['registry_id'])) {
                    echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=pnpm-registry&id='.(int)$result['registry_id'])).'">'.self::e('Shipment registry').'</a> ';
                } else {
                    echo '<button type="button" class="button" data-office="transfer_register" data-id="'.$id.'">'.self::e('Save links to the registry only').'</button> <span role="status"></span> ';
                }
                foreach (['document'=>'Download TTN PDF','a4'=>'Download A4 label PDF','zebra'=>'Download Zebra label PDF'] as $format=>$label) {
                    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="pnpm_shipment_pdf"><input type="hidden" name="order_id" value="0"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="format" value="'.esc_attr($format).'">';
                    echo '<input type="hidden" name="_wpnonce" value="'.esc_attr(wp_create_nonce('pnpm_pdf_0_'.$id)).'">';
                    echo '<button class="button" type="submit">'.self::e($label).'</button></form> ';
                }
            } else {
                if (!empty($result['reason'])) echo '<p>'.esc_html(CarrierWriteFailure::message($result)).'</p>';
                echo '<strong>'.self::e('Creation is locked. Check Nova Poshta before taking further action.').'</strong>';
            }
            echo '</section>';
        }
        echo '</details>';
    }
}
