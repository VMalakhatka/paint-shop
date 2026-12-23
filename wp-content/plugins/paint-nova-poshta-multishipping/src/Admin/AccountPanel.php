<?php
namespace Paint\NovaPoshta\Admin;
use Paint\NovaPoshta\Infrastructure\{AccountDispatch,AccountDrafts,ApiClient,BusinessDirectory,CourierStorage,ManagerPreparation,RecipientDirectory,StoreTransfer};
use Paint\NovaPoshta\Registry\Service;
defined('ABSPATH') || exit;

final class AccountPanel
{
    private const ADDRESS=['LastName','FirstName','MiddleName','phone','delivery','city_query','city','point_query','point','house','flat','note'];

    private static function e(string $s): string { return esc_html(RegistryPage::t($s)); }

    public static function link(): void
    {
        if (!ManagerPreparation::allowed() || ($_GET['page'] ?? '')!=='pcoe-customers') return;
        $id=absint($_GET['customer_id'] ?? 0);
        if (!$id || !get_user_meta($id,'_folio_partner_short_name',true)) return;
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=pnpm-courier&customer_id='.$id.'#pnpm-accounts')).'">'.self::e('Customer shipment by Folio documents').'</a></p>';
        if (!CourierStorage::accountsReady()) return;
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT s.ttn_number,s.request_snapshot,s.response_snapshot
            FROM {$wpdb->prefix}pnpm_shipments s
            WHERE s.source='folio_account' AND s.status='np_created'
                AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(s.request_snapshot),s.request_snapshot,'{}'),'$.customer'))=%s
            ORDER BY s.id DESC LIMIT 5",(string)$id),ARRAY_A);
        foreach ($rows as $row) {
            $plan=json_decode($row['request_snapshot'],true);
            if ((int)($plan['customer'] ?? 0)!==$id || ($plan['documents'][0]['partner'] ?? '')!==get_user_meta($id,'_folio_partner_short_name',true)) continue;
            $result=json_decode($row['response_snapshot'],true);
            $number=esc_html($row['ttn_number']);
            if (!empty($result['registry_id'])) $number='<a href="'.esc_url(admin_url('admin.php?page=pnpm-registry&id='.(int)$result['registry_id'])).'">'.$number.'</a>';
            echo '<p>'.self::e('TTN').' '.$number.' · '.TransferPanel::documentLabel($plan).' · '.esc_html($plan['to']).'</p>';
        }
    }

    private static function customers(string $code,string $current): array
    {
        if (!$code) return [];
        if ($current!=='' && ctype_digit($current) && ($user=get_userdata((int)$current)) &&
            trim((string)get_user_meta($user->ID,'_folio_partner_short_name',true))===$code) {
            return [['ref'=>(string)$user->ID,'label'=>$user->display_name.' · #'.$user->ID]];
        }
        $users=get_users(['meta_key'=>'_folio_partner_short_name','meta_value'=>$code,'number'=>50,'fields'=>['ID','display_name']]);
        $rows=[];
        foreach ($users as $u) {
            if (trim((string)get_user_meta($u->ID,'_folio_partner_short_name',true))===$code)
                $rows[]=['ref'=>(string)$u->ID,'label'=>$u->display_name.' · #'.$u->ID];
        }
        return $rows;
    }

    public static function request(string $cmd,array $post): array
    {
        Service::authorize();
        if (!CourierStorage::accountsReady()) throw new \RuntimeException('Initialize courier storage before continuing.');
        $fields=array_merge(self::ADDRESS,['numbers','document_type','document_ids','origin','payer','customer','partner','date_from','date_to','handover','dispatch_ref',
            'cod_enabled','cod_amount','cod_service','cod_fee_payer']);
        $input=array_intersect_key($post,array_flip($fields));
        foreach ($input as $k=>$v) {
            if (!is_string($v) || strlen($v)>($k==='numbers'?4096:1024)) throw new \InvalidArgumentException('Invalid preparation request.');
            $input[$k]=sanitize_text_field($v);
        }
        if ($cmd==='account_customers') return ['items'=>self::customers($input['partner'] ?? '',$input['customer'] ?? '')];
        if ($cmd==='account_create' && ($post['agreed'] ?? '')==='1') return (new StoreTransfer())->create((string)($post['token'] ?? ''),true);
        $draft=$post['draft'] ?? '';
        $revision=$post['revision'] ?? '';
        $scope=$post['scope'] ?? '';
        if (!is_string($draft) || !is_string($revision) || !is_string($scope) || ($scope!=='' && !ctype_digit($scope))) {
            throw new \InvalidArgumentException('Invalid preparation request.');
        }
        if ($cmd==='account_draft_open') return AccountDrafts::open($draft,(int)$scope);
        if ($cmd==='account_draft_remove') {
            AccountDrafts::remove($draft,$revision,(int)$scope);
            return ['removed'=>true];
        }
        if ($cmd==='account_draft_save' || ($cmd==='account_preview' && $draft!=='')) {
            $raw=$post['packages'] ?? '';
            if (!is_string($raw) || strlen($raw)>4096 || array_sum(array_map('strlen',$input))>4096
                || !ctype_digit($input['customer'] ?? '') || ((int)$scope && (int)$scope!==(int)$input['customer'])) {
                throw new \InvalidArgumentException('Invalid preparation request.');
            }
            $input['packages']=sanitize_textarea_field($raw);
            if ($cmd==='account_draft_save') return AccountDrafts::save($draft,$revision,$input);
            $input['draft']=$draft;
            $input['revision']=$revision;
            AccountDrafts::check($input);
        }
        $partner=AccountDispatch::customer($input);
        $id=(int)$input['customer'];
        $key='_pnpm_folio_destinations_'.hash('sha256',$partner);
        $api=new ApiClient();
        $service=new AccountDispatch($api);
        if ($cmd==='account_cities') {
            $items=(new RecipientDirectory($api))->searchCities($input['city_query'] ?? '');
            if (is_wp_error($items)) throw new \RuntimeException('Choose a city from the Nova Poshta list.');
            return ['items'=>$items];
        }
        if ($cmd==='account_points') return ['items'=>$service->points($input)];
        if ($cmd==='account_documents') return ['items'=>AccountDispatch::catalogue($input)];
        if ($cmd==='account_invoices') {
            $verified=AccountDispatch::invoices($input);
            $items=[];
            foreach ($verified['documents'] as $d) $items[]=['number'=>$d['number'],'date'=>$d['date'],'warehouse'=>$d['warehouse'],'amount'=>$d['values']['document_amount']];
            $limit=($input['cod_enabled'] ?? '0')==='1'
                ? number_format(array_sum(array_column($verified['documents'],'collection_limit'))/100,2,'.','') : null;
            return ['items'=>$items,'total'=>$verified['total'],'declared'=>$verified['declared'],'collection_limit'=>$limit];
        }
        if ($cmd==='account_preview') {
            $input['kind']='customer';
            $input['boxes']=$post['boxes'] ?? [];
            if (!is_array($input['boxes']) || !array_is_list($input['boxes'])) throw new \InvalidArgumentException('Invalid preparation request.');
            foreach ($input['boxes'] as $box) {
                if (!is_array($box) || count($box)!==4 || count(array_filter($box,'is_scalar'))!==4)
                    throw new \InvalidArgumentException('Invalid preparation request.');
            }
            return (new StoreTransfer())->preview($input);
        }
        // Legacy dispatch-only addresses may include private notes or third-party recipients.
        // Never expose or migrate these through the customer address book.
        $old=get_user_meta($id,$key,true);
        $book=is_array($old)?$old:[];
        if ($cmd==='account_save') {
            $r=$service->destination($input)['recipient'];
            $data=array_intersect_key($input,array_flip(self::ADDRESS));
            if ($data['delivery']==='branch') unset($data['house'],$data['flat'],$data['note']);
            $hash=hash('sha256',wp_json_encode([$r,$data['city'],$data['point']]));
            $entry=['ref'=>$hash,'label'=>implode(' · ',[$r['name'],$r['city_label'],$r['address']]),'data'=>$data];
            $book=[$hash=>$entry]+$book;
            if (count($book)>20) throw new \RuntimeException('Remove an old address before adding another one.');
        } elseif ($cmd==='account_remove' && is_string($post['key'] ?? null) && isset($book[$post['key']])) {
            unset($book[$post['key']]);
        } elseif ($cmd!=='account_book') throw new \InvalidArgumentException('Invalid preparation request.');
        if ($cmd!=='account_book' && $old!==$book) {
            $saved=metadata_exists('user',$id,$key) ? update_user_meta($id,$key,wp_slash($book),$old) : add_user_meta($id,$key,wp_slash($book),true);
            if (!$saved) throw new \RuntimeException('The record changed. Reload before saving.');
        }
        $response = ['items'=>array_values($book)];
        if ($cmd === 'account_book' && class_exists(\Paint\NovaPoshta\Checkout\AddressBook::class)) {
            $response['shared'] = \Paint\NovaPoshta\Checkout\AddressBook::config($id, 'folio');
        }
        return $response;
    }

    private static function field(string $name,string $label,string $value='',string $type='text'): void
    {
        echo '<label>'.self::e($label).'<input autocomplete="off" type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'"></label>';
    }

    public static function render(): void
    {
        $id=absint($_GET['customer_id'] ?? 0);
        $partner=$id?(string)get_user_meta($id,'_folio_partner_short_name',true):'';
        $today=current_time('Y-m-d');
        ?>
        <details id="pnpm-accounts" <?= $partner!==''?'open':'' ?> data-customer="<?=esc_attr($id)?>">
        <summary><strong><?=self::e('Customer shipment by Folio documents')?></strong></summary>
        <p><?=self::e('Select up to 20 accounts or expense documents for one customer and one dispatch location. Cash on delivery is optional. No Woo order or automatic courier call.')?></p>
        <fieldset id="pnpm-account-fields">
            <div class="pnpm-draft-bar">
                <label for="pnpm-drafts"><strong><?=self::e('Saved shipment drafts')?></strong></label>
                <div class="pnpm-fields">
                    <select id="pnpm-drafts">
                        <option value=""><?=self::e('Choose a draft')?></option>
                        <?php foreach (AccountDrafts::items($id) as $draft): ?>
                            <option value="<?=esc_attr($draft['ref'])?>" data-revision="<?=esc_attr($draft['revision'])?>"><?=esc_html($draft['label'])?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="button" data-account="draft-open"><?=self::e('Open draft')?></button>
                    <button type="button" class="button" data-account="draft-new"><?=self::e('New shipment')?></button>
                    <button type="button" class="button-link-delete" data-account="draft-remove"><?=self::e('Delete draft')?></button>
                </div>
                <p><?=self::e('Select documents or enter boxes to start autosaving. Shipment managers can reopen drafts on this site.')?></p>
                <p id="pnpm-draft-notice" aria-hidden="true"></p>
            </div>
            <div class="pnpm-fields">
                <label><?=self::e('Folio partner code')?><input name="partner" value="<?=esc_attr($partner)?>" list="pnpm-account-partners" autocomplete="off"></label>
                <datalist id="pnpm-account-partners"></datalist>
                <button type="button" class="button" data-account="customers" <?= $partner!==''?'hidden':'' ?>><?=self::e('Find customers')?></button>
                <label><?=self::e('Customer')?><select name="customer"></select></label>
                <label><?=self::e('Dispatch location')?><select name="origin"><option value="">—</option>
                <?php foreach (BusinessDirectory::locations() as $key=>$row): ?><option value="<?=esc_attr($key)?>"><?=esc_html($row['name'])?></option><?php endforeach;?>
                </select></label>
                <label><?=self::e('Handover')?><select name="handover"><option value="doors"><?=self::e('Courier pickup')?></option><option value="branch"><?=self::e('Hand over at a branch')?></option></select></label>
            </div>
            <?php DispatchPointPicker::render(); ?>
            <section class="pnpm-doc-picker" aria-labelledby="pnpm-doc-title">
                <h3 id="pnpm-doc-title"><?=self::e('Folio shipment documents')?></h3>
                <div class="pnpm-fields">
                    <label><?=self::e('Document type')?><select name="document_type">
                        <option value="ACCOUNT"><?=self::e('Account')?></option>
                        <option value="EXPENSE"><?=self::e('Expense document')?></option>
                    </select></label>
                    <?php self::field('date_from','From date',(new \DateTimeImmutable($today))->modify('-180 days')->format('Y-m-d'),'date');
                    self::field('date_to','To date',$today,'date'); ?>
                    <button type="button" class="button" data-account="documents"><?=self::e('Load documents')?></button>
                </div>
                <p><?=self::e('Select complete documents of one type. If the dispatch location is empty, the first selection sets it.')?></p>
                <p id="pnpm-doc-status" role="status"></p>
                <div class="pnpm-scroll">
                    <table id="pnpm-doc-table" class="widefat striped" hidden>
                        <thead><tr>
                        <?php foreach (['Document number','Document date','Dispatch location','Amount, UAH','Operation type','Source information','Additional information','Internal ID'] as $heading): ?>
                            <th scope="col"><?=self::e($heading)?></th>
                        <?php endforeach; ?>
                        </tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
                <p id="pnpm-doc-total" aria-live="polite"></p>
                <input type="hidden" name="document_ids" value="">
                <div class="pnpm-fields">
                    <?php self::field('numbers','Document numbers separated by commas'); ?>
                    <button type="button" class="button-link" data-account="clear-documents" hidden><?=self::e('Clear selection')?></button>
                    <button type="button" class="button" data-account="invoices"><?=self::e('Verify documents and full value')?></button>
                </div>
            </section>
            <div id="pnpm-account-invoices" aria-live="polite"></div>
            <section id="pnpm-folio-cod" aria-labelledby="pnpm-folio-cod-title">
                <h3 id="pnpm-folio-cod-title"><?=self::e('Cash on delivery')?></h3>
                <label><input type="checkbox" name="cod_enabled" value="1"> <?=self::e('Collect payment from the recipient')?></label>
                <div id="pnpm-folio-collection" hidden>
                    <div class="pnpm-fields">
                        <label><?=self::e('Amount to collect, UAH')?>
                            <input name="cod_amount" type="text" inputmode="decimal" maxlength="12" autocomplete="off">
                        </label>
                        <label class="pnpm-service"><?=self::e('Payment return service')?>
                            <select name="cod_service">
                                <option value=""><?=self::e('Choose a payment return service')?></option>
                                <option value="payment_control"><?=self::e('NovaPay payment control (FOP)')?></option>
                                <option value="money_transfer"><?=self::e('Separate money transfer')?></option>
                            </select>
                        </label>
                        <label hidden><?=self::e('Money transfer fee payer')?>
                            <select name="cod_fee_payer">
                                <option value=""><?=self::e('Choose the money transfer fee payer')?></option>
                                <option value="Recipient"><?=self::e('Recipient')?></option>
                                <option value="Sender"><?=self::e('Sender')?></option>
                            </select>
                        </label>
                    </div>
                    <p class="description"><?=self::e('Check all advances and payments, including those on related accounts. Enter only the unpaid amount for this shipment. Delivery and fees are separate. The full declared value stays unchanged.')?></p>
                </div>
            </section>
            <h3><?=self::e('Recipient')?></h3>
            <div id="pnpm-account-book"></div>
            <div class="pnpm-fields">
                <label><?=self::e('Private dispatch addresses')?><select name="book"></select></label>
                <button type="button" class="button" data-account="use"><?=self::e('Use address')?></button>
                <button type="button" class="button" data-account="remove"><?=self::e('Remove address')?></button>
            </div>
            <div class="pnpm-fields">
                <?php self::field('LastName','Last name');self::field('FirstName','First name');self::field('MiddleName','Patronymic');self::field('phone','Recipient phone'); ?>
            </div>
            <div class="pnpm-fields">
                <label><?=self::e('Delivery payment')?><select name="payer"><option value="Recipient"><?=self::e('Recipient')?></option><option value="Sender"><?=self::e('Sender')?></option></select></label>
                <label><?=self::e('Delivery')?><select name="delivery"><option value="branch"><?=self::e('Branch')?></option><option value="address"><?=self::e('Street address')?></option></select></label>
                <?php self::field('city_query','City'); ?>
                <button class="button" type="button" data-account="cities"><?=self::e('Find city')?></button>
                <label><?=self::e('Settlement')?><select name="city"></select></label>
            </div>
            <div class="pnpm-fields">
                <?php self::field('point_query','Branch number or street name'); ?>
                <button class="button" type="button" data-account="points"><?=self::e('Find branch or street')?></button>
                <label><?=self::e('Branch or street')?><select name="point"></select></label>
            </div>
            <div class="pnpm-fields" id="pnpm-account-door" hidden>
                <?php self::field('house','House');self::field('flat','Apartment or office');self::field('note','Address comment'); ?>
            </div>
            <button type="button" class="button" data-account="save"><?=self::e('Save for shipment managers only')?></button>
            <section class="pnpm-pack" aria-labelledby="pnpm-pack-title">
                <h3 id="pnpm-pack-title"><?=self::e('Packed boxes')?></h3>
                <template id="pnpm-pack-row">
                    <div class="pnpm-pack-row">
                        <strong></strong>
                        <?php foreach (['weight'=>'Weight, kg','length'=>'Length, cm','width'=>'Width, cm','height'=>'Height, cm'] as $key=>$title): ?>
                            <label><?=self::e($title)?><input type="text" inputmode="decimal" autocomplete="off" maxlength="12" data-measure="<?=esc_attr($key)?>"></label>
                        <?php endforeach; ?>
                        <div class="pnpm-draft-actions">
                            <button type="button" class="button" data-pack="copy"><?=self::e('Copy box')?></button>
                            <button type="button" class="button-link-delete" data-pack="remove"><?=self::e('Remove box')?></button>
                        </div>
                    </div>
                </template>
                <div id="pnpm-pack-editor">
                    <div id="pnpm-pack-rows"></div>
                    <div class="pnpm-draft-actions">
                        <button type="button" class="button" data-pack="add"><?=self::e('Add packed box')?></button>
                        <button type="button" class="button-link" data-pack="paste"><?=self::e('Paste a list of boxes')?></button>
                    </div>
                </div>
                <div id="pnpm-pack-list" hidden>
                    <label><?=self::e('One line per box. Weight in kg, length × width × height in cm.')?>
                    <textarea name="packages" rows="5" class="large-text" placeholder="<?=self::e('Example: 8 kg, 40 × 30 × 22 cm')?>"></textarea></label>
                    <button type="button" class="button" data-pack="edit"><?=self::e('Edit boxes in separate fields')?></button>
                </div>
                <p id="pnpm-account-count" role="status"></p>
            </section>
            <div class="pnpm-draft-actions">
                <button type="button" class="button" data-account="draft-save"><?=self::e('Save preparation')?></button>
                <button type="button" class="button button-primary" data-account="preview"><?=self::e('Check shipment preview')?></button>
                <span role="status" id="pnpm-draft-status"></span>
            </div>
            <details><summary><?=self::e('Open a local preparation file')?></summary>
                <p><?=self::e('A JSON file contains personal data. Store it privately and check all fields after opening.')?></p>
                <input type="file" accept=".json,application/json" id="pnpm-account-file">
                <button type="button" class="button" data-account="export"><?=self::e('Download preparation')?></button>
            </details>
        </fieldset>
        <div id="pnpm-account-review" hidden>
            <div></div>
            <p><label><input type="checkbox" id="pnpm-account-agree"> <?=self::e('I checked the recipient, boxes, declared value, delivery payer, payments and COD settings. Create the recipient, address if needed and one real TTN.')?></label></p>
            <button class="button button-primary" type="button" data-account="create" disabled><?=self::e('Create customer TTN')?></button>
        </div>
        <p id="pnpm-account-result" role="status"></p>
        </details>
        <?php
    }
}
