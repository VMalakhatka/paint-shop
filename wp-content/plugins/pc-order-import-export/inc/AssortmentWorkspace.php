<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

final class AssortmentWorkspace {
    public const PAGE_SIZE = 25;

    public static function hooks(): void {
        add_action('init', static function () {
            register_post_type(AssortmentDelivery::TYPE,['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'supports'=>[]]);
        });
        add_filter('woocommerce_account_menu_items', static function ($items) {
            if (self::wholesale(get_current_user_id())) {
                $logout = $items['customer-logout'] ?? null;
                unset($items['customer-logout']);
                $items['pcoe-assortment'] = __('Assortment report','pc-order-import-export');
                if ($logout) $items['customer-logout'] = $logout;
            }
            return $items;
        });
        add_filter('woocommerce_get_endpoint_url',static fn($url,$endpoint) => $endpoint === 'pcoe-assortment' ? self::url(get_current_user_id(),false) : $url,10,2);
        add_filter('woocommerce_account_menu_item_classes', static function ($classes,$endpoint) {
            if (isset($_GET['pcoe_assortment'])) {
                $classes = array_diff($classes, ['is-active']);
                if ($endpoint === 'pcoe-assortment') $classes[] = 'is-active';
            }
            return $classes;
        },10,2);
        add_action('template_redirect',static function () {
            if (is_account_page() && isset($_GET['pcoe_assortment']) && is_user_logged_in()) {
                nocache_headers();
                remove_action('woocommerce_account_content','woocommerce_account_content');
                add_action('woocommerce_account_content',static fn() => self::render(get_current_user_id(),false));
            }
        });
        add_action('woocommerce_login_form_end', static function () {
            if (isset($_GET['pcoe_assortment'],$_GET['assortment_report'])) {
                echo '<input type="hidden" name="redirect" value="'.esc_url(self::url(0,false,absint($_GET['assortment_report']))).'">';
            }
        });
        add_action('admin_post_pcoe_assortment',[self::class,'post']);
    }

    public static function wholesale(int $user): bool {
        return $user > 0 && !user_can($user,'manage_woocommerce') && PartnerCatalog::allowed($user);
    }

    public static function url(int $user, bool $manager, int $report = 0): string {
        $url = $manager ? add_query_arg('view','assortment',ManagerWorkspace::url($user))
                        : add_query_arg('pcoe_assortment',1,wc_get_page_permalink('myaccount'));
        return $report ? add_query_arg('assortment_report',$report,$url) : $url;
    }

    private static function fields(int $user, bool $manager, int $report = 0): void {
        $request = wp_generate_uuid4();
        wp_nonce_field('pcoe_assortment:'.$user.':'.$report.':'.$request);
        foreach (['action'=>'pcoe_assortment','customer_id'=>$user,'manager'=>(int)$manager,'report'=>$report,'request'=>$request] as $name=>$value) {
            echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }
    }

    public static function post(): void {
        $actor = get_current_user_id();
        $user = absint($_POST['customer_id'] ?? 0);
        $manager = ($_POST['manager'] ?? '') === '1';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$actor || ($manager ? !current_user_can('manage_woocommerce') : $actor !== $user)) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'pc-order-import-export'), '', ['response'=>403]);
        }
        $report = absint($_POST['report'] ?? 0);
        $request = sanitize_text_field(wp_unslash($_POST['request'] ?? ''));
        check_admin_referer('pcoe_assortment:'.$user.':'.$report.':'.$request);
        try {
            if ($manager) ManagerWorkspace::customer($user);
            $operation = $_POST['operation'] ?? '';
            if ($operation === 'build' && !$report) {
                $report = AssortmentDelivery::prepare($user,sanitize_key($_POST['scope'] ?? ''),absint($_POST['days'] ?? 0));
                $url = self::url($user,$manager,$report);
            } else {
                if ($operation === 'download_xlsx') {
                    AssortmentWorkbook::download($user,$report);
                    exit;
                } elseif ($manager && in_array($operation, ['email','email_xlsx'], true)) {
                    AssortmentDelivery::email($user,$report,$operation === 'email_xlsx');
                    $url = add_query_arg('assortment_sent',1,self::url($user,true,$report));
                } elseif ($operation === 'draft') {
                    $id = AssortmentDelivery::draft($user,$report,(array)($_POST['quantity'] ?? []),$request);
                    $url = $manager ? ManagerWorkspace::url($user,$id) : wc_get_endpoint_url('view-order',$id,wc_get_page_permalink('myaccount'));
                } else throw new \RuntimeException(__('Invalid request.', 'pc-order-import-export'));
            }
            wp_safe_redirect($url,303);
            exit;
        } catch (\RuntimeException $e) {
            wp_die(esc_html($e->getMessage()), '', ['back_link'=>true,'response'=>400]);
        }
    }

    public static function scope_label(string $scope, string $role): string {
        if ($scope === 'network') return __('Whole network, including retail','pc-order-import-export');
        return sprintf(__('My price group (%s)', 'pc-order-import-export'), translate_user_role(wp_roles()->get_names()[$role] ?? $role));
    }

    public static function render(int $user, bool $manager): void {
        if ($manager ? !current_user_can('manage_woocommerce') : $user !== get_current_user_id()) return;
        echo '<section class="pcoe-card"><h2>'.esc_html__('Assortment report','pc-order-import-export').'</h2>';
        try {
            if ($manager) {
                $customer = ManagerWorkspace::customer($user);
                echo '<p><a href="'.esc_url(ManagerWorkspace::url($user)).'">'.esc_html($customer->display_name).'</a> · '.esc_html($customer->user_email).'</p>';
            }
            $context = AssortmentReport::context($user);
            $id = absint($_GET['assortment_report'] ?? 0);
            $data = $id ? AssortmentDelivery::read($user,$id) : [];
            echo '<p>'.esc_html__('Products other customers bought from us, with no positive net purchases on your Folio account in the same period. Returns are deducted.', 'pc-order-import-export').'</p>';
            $help = $manager ? ManagerHelp::url('assortment-report') : wc_get_endpoint_url('yak-zamovyty','',wc_get_page_permalink('myaccount')).'#assortment-report';
            echo '<p><a href="'.esc_url($help).'">'.esc_html__('How it works','pc-order-import-export').'</a></p>';
            $action = esc_url(admin_url('admin-post.php'));
            echo '<form method="post" action="'.$action.'">';
            self::fields($user,$manager);
            echo '<label>'.esc_html__('Compare with','pc-order-import-export').' <select name="scope">';
            $labels = ['group'=>self::scope_label('group',$context['role']),'network'=>self::scope_label('network',$context['role'])];
            foreach ($labels as $value=>$label) echo '<option value="'.esc_attr($value).'" '.selected($data['scope'] ?? 'group',$value,false).'>'.esc_html($label).'</option>';
            echo '</select></label> <label>'.esc_html__('Period','pc-order-import-export').' <select name="days">';
            foreach ([30,90,180,365] as $days) echo '<option value="'.$days.'" '.selected($data['days'] ?? 90,$days,false).'>'.esc_html(sprintf(__('%s days','pc-order-import-export'),$days)).'</option>';
            echo '</select></label> <button class="button" name="operation" value="build">'.esc_html__('Generate report','pc-order-import-export').'</button></form>';
            if ($data) {
                echo '<h3>'.esc_html($labels[$data['scope']].' · '.$data['from'].' – '.$data['end']).'</h3>';
                $note = isset($data['shares'])
                    ? __('Shares are based on all units and sales value for the selected group or network during the period, after returns. A dash means the total is zero or negative.', 'pc-order-import-export')
                    : __('Generate the report again to see turnover shares and export Excel.', 'pc-order-import-export');
                echo '<p>'.esc_html($note).'</p>';
                self::table($user,$manager,$id,$data);
            }
        } catch (\RuntimeException $e) { echo '<p role="alert">'.esc_html($e->getMessage()).'</p>'; }
        echo '</section>';
    }

    private static function table(int $user, bool $manager, int $id, array $data): void {
        $products = $data['products'];
        $offset = min(count($products),absint($_GET['assortment_offset'] ?? 0));
        [$rows,$next] = BroadcastPricing::scope($user, static function () use ($products,$offset) {
            $rows = [];
            $index = 0;
            foreach ($products as $productId=>$sku) {
                if ($index++ < $offset) continue;
                $p = AssortmentDelivery::product($productId,$sku);
                if (!$p) continue;
                if (count($rows) === self::PAGE_SIZE) return [$rows,$index-1];
                $rows[] = ['id'=>$productId,'sku'=>$sku,'name'=>$p->get_name(),'url'=>$p->get_permalink(),
                    'price'=>$p->get_price() === '' ? '—' : wc_price(wc_get_price_to_display($p)),
                    'can_draft'=>AssortmentDelivery::can_draft($p)];
            }
            return [$rows,null];
        });
        if (!$rows && !$offset) {
            echo '<p>'.esc_html__('No matching catalogue products for this period.','pc-order-import-export').'</p>';
            return;
        }
        $action = esc_url(admin_url('admin-post.php'));
        if (isset($data['shares']) && $rows) {
            echo '<form method="post" action="'.$action.'">';
            self::fields($user,$manager,$id);
            echo '<button class="button" name="operation" value="download_xlsx">'.esc_html__('Download the full report (Excel)','pc-order-import-export').'</button>';
            if ($manager && get_post_meta($id,'_pcoe_assortment_mail_xlsx',true) === 'accepted') {
                echo ' <span role="status">'.esc_html__('The mail service accepted the Excel report.','pc-order-import-export').'</span>';
            } elseif ($manager && AssortmentDelivery::can_email($user)) {
                echo ' <button class="button" name="operation" value="email_xlsx">'.esc_html__('Email Excel to the customer','pc-order-import-export').'</button>';
            }
            echo '</form>';
        }
        if ($manager && $rows) {
            echo '<form method="post" action="'.$action.'">';
            self::fields($user,true,$id);
            if (get_post_meta($id,'_pcoe_assortment_mail',true) === 'accepted') {
                echo '<p role="status">'.esc_html__('The mail service accepted the report link.','pc-order-import-export').'</p>';
            } elseif (AssortmentDelivery::can_email($user)) {
                echo '<button class="button" name="operation" value="email">'.esc_html__('Email the full report link to the customer','pc-order-import-export').'</button>';
            } else echo '<p>'.esc_html__('Email is unavailable for this customer. You can save the selection as a draft.','pc-order-import-export').'</p>';
            echo '</form>';
        }
        if ($rows) {
            echo '<form method="post" action="'.$action.'">';
            self::fields($user,$manager,$id);
            echo '<div style="overflow-x:auto"><table class="shop_table widefat"><thead><tr>';
            foreach ([__('SKU','pc-order-import-export'),__('Product','pc-order-import-export'),__('Your price','pc-order-import-export'),__('Share of units sold','pc-order-import-export'),__('Share of sales value','pc-order-import-export'),__('Quantity for draft','pc-order-import-export')] as $label) echo '<th scope="col">'.esc_html($label).'</th>';
            echo '</tr></thead><tbody>';
            foreach ($rows as $row) {
                echo '<tr><td>'.esc_html($row['sku']).'</td><td><a href="'.esc_url($row['url']).'">'.esc_html($row['name']).'</a></td><td>'.wp_kses_post($row['price']).'</td>';
                foreach (['quantity','amount'] as $key) {
                    $share = $data['shares'][$row['id']][$key] ?? null;
                    echo '<td>'.esc_html($share === null ? '—' : number_format_i18n($share*100,4).' %').'</td>';
                }
                echo '<td>';
                if ($row['can_draft']) echo '<input type="number" min="0" step="1" style="width:6em" name="quantity['.(int)$row['id'].']" aria-label="'.esc_attr($row['sku'].' · '.__('Quantity for draft','pc-order-import-export')).'">';
                echo '</td></tr>';
            }
            echo '</tbody></table></div><button class="button" name="operation" value="draft">'.esc_html__('Save selected products to a new draft','pc-order-import-export').'</button></form>';
        }
        if ($offset) echo '<a href="'.esc_url(self::url($user,$manager,$id)).'">'.esc_html__('First page','pc-order-import-export').'</a> ';
        if ($next !== null) echo '<a href="'.esc_url(add_query_arg('assortment_offset',$next,self::url($user,$manager,$id))).'">'.esc_html__('Next page','pc-order-import-export').'</a>';
    }
}
