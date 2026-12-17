<?php
namespace Paint\NovaPoshta\Admin;
use Paint\NovaPoshta\Infrastructure\{BusinessDirectory, DispatchPoints, ManagerPreparation};
defined('ABSPATH') || exit;

final class DispatchPointPicker
{
    public static function assets(): void
    {
        $locations = [];
        foreach (BusinessDirectory::locations() as $id=>$sender) {
            $locations[$id] = DispatchPoints::choices((int)$id, $sender);
        }
        wp_enqueue_script('pnpm-dispatch', PNPM_URL.'assets/dispatch-points.js', [], PNPM_VERSION, true);
        wp_enqueue_style('pnpm-dispatch', PNPM_URL.'assets/dispatch-points.css', [], PNPM_VERSION);
        wp_localize_script('pnpm-dispatch', 'pnpmDispatch', [
            'url'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('pnpm_dispatch_points'), 'locations'=>$locations,
            'primary'=>__('Warehouse default', 'paint-nova-poshta-multishipping'),
            'loading'=>__('Checking sender branches…', 'paint-nova-poshta-multishipping'),
            'failed'=>__('Could not verify the sender branch. Search again or choose another branch.', 'paint-nova-poshta-multishipping'),
            'none'=>__('No active branches found. Check the number or address.', 'paint-nova-poshta-multishipping'),
            'updated'=>__('Saved branches updated. The warehouse default is unchanged.', 'paint-nova-poshta-multishipping'),
        ]);
    }

    public static function ajax(): void
    {
        check_ajax_referer('pnpm_dispatch_points', 'nonce');
        if (!ManagerPreparation::allowed()) wp_send_json_error(null, 403);
        try {
            $input = wp_unslash($_POST);
            foreach (['command','location','query','page'] as $key) {
                if (!is_string($input[$key] ?? null)) wp_send_json_error(null, 400);
            }
            if (!ctype_digit($input['location']) || !ctype_digit($input['page'])) wp_send_json_error(null, 400);
            wp_send_json_success((new DispatchPoints())->request($input['command'], (int)$input['location'],
                sanitize_text_field($input['query']), (int)$input['page']));
        } catch (\Throwable $e) {
            wp_send_json_error(null, 400);
        }
    }

    public static function render(array $sender = []): void
    {
        $e = static fn(string $s): string => esc_html(RegistryPage::t($s));
        ?>
        <div class="pnpm-dispatch" hidden data-ref="<?=esc_attr($sender['handover_warehouse_ref'] ?? '')?>" data-label="<?=esc_attr($sender['handover_warehouse_label'] ?? '')?>">
            <label><strong><?=$e('Sender branch for this TTN')?></strong>
                <select name="dispatch_ref"></select>
            </label>
            <div class="pnpm-dispatch-address"></div>
            <div class="pnpm-dispatch-actions">
                <button type="button" class="button" data-dispatch="remember" hidden><?=$e('Save branch for this warehouse')?></button>
                <button type="button" class="button-link-delete" data-dispatch="forget" hidden><?=$e('Remove from saved branches')?></button>
            </div>
            <p class="description"><?=$e('This choice applies to this shipment only. Saving a branch adds it to the warehouse list without changing the default.')?></p>
            <details>
                <summary><?=$e('Find another sender branch')?></summary>
                <div class="pnpm-dispatch-actions">
                    <label><?=$e('Branch number or address')?><input type="text" autocomplete="off"></label>
                    <button type="button" class="button" data-dispatch="search"><?=$e('Search branches')?></button>
                </div>
                <div class="pnpm-dispatch-results"></div>
                <button type="button" class="button" data-dispatch="more" hidden><?=$e('Show more branches')?></button>
            </details>
            <div role="status"></div>
        </div>
        <?php
    }
}
