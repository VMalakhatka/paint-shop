<?php
/** Server-rendered, contextual links. The home banner and navigation have their own rules. */
defined('ABSPATH') || exit;

final class PSU_Cooperation {
    public const OPTION = 'psu_cooperation';
    // The first applicable slot wins. Only these stable identifiers may enter analytics.
    public const KEYS = ['makers', 'schools', 'wholesale', 'promotions'];
    private const MAKER_ROOTS = [
        'f-bi-p-sklu-met-keram-b-vipalu', 'farbi-d-porcelani-ta-in-vipal',
        'tekstil-ni-farbi-ta-aksesuari', 'cernit-2',
    ];

    public static function boot(): void {
        if (is_admin()) {
            require_once __DIR__ . '/cooperation-admin.php';
            PSU_Cooperation_Admin::boot();
        }
    }

    /** Defaults are virtual. No migration or writes on a storefront request. */
    public static function settings(string $key): array {
        $saved = get_option(self::OPTION, []);
        if (isset($saved[$key])) return is_array($saved[$key]) ? $saved[$key] : [];
        $maker = $key === 'makers';
        $page = $maker ? get_page_by_path('dlia-maistriv', OBJECT, 'page') : null;
        $roots = $maker ? get_terms([
            'taxonomy' => 'product_cat', 'slug' => self::MAKER_ROOTS, 'fields' => 'ids',
            'hide_empty' => false, 'hierarchical' => false,
        ]) : [];
        return [
            'enabled' => $maker, 'category' => true, 'product' => true,
            'guest' => true, 'retail' => true, 'wholesale' => false,
            'guest_form' => $maker, 'page' => (int) ($page->ID ?? 0),
            'categories' => is_array($roots) ? array_map('intval', $roots) : [],
            'brands' => [], 'label' => '', 'intro' => '',
        ];
    }

    public static function default_label(string $key): string {
        return match ($key) {
            'makers' => __('Terms for makers', 'paint-shop-ux'),
            'schools' => __('For schools and studios', 'paint-shop-ux'),
            'wholesale' => __('Wholesale terms', 'paint-shop-ux'),
            'promotions' => __('Special offers', 'paint-shop-ux'),
            default => '',
        };
    }

    public static function default_intro(string $key): string {
        return $key === 'makers' ? __('Do you make pieces to order?', 'paint-shop-ux') : '';
    }

    /** Recheck publication and destination on every render, including filtered permalinks. */
    public static function page_url(int $id): string {
        if ($id < 1) return '';
        $page = get_post($id);
        if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '') return '';
        $url = (string) get_permalink($page);
        $target = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        foreach (['scheme', 'host', 'port'] as $part) {
            if (($target[$part] ?? null) !== ($home[$part] ?? null)) return '';
        }
        return $url;
    }

    /** The guest form belongs only to the original makers page, independently of catalog links. */
    public static function guest_enabled(): bool {
        $saved = get_option(self::OPTION, []);
        if (isset($saved['makers']) && empty($saved['makers']['guest_form'])) return false;
        $page = get_page_by_path('dlia-maistriv', OBJECT, 'page');
        return self::page_url((int) ($page->ID ?? 0)) !== '';
    }

    public static function customer_audience($user): string {
        if (!$user->ID) return 'guest';
        $roles = (array) $user->roles;
        $wholesale = function_exists('pc_wholesale_customer_roles')
            ? pc_wholesale_customer_roles() : ['partner', 'opt', 'opt_osn', 'schule'];
        if (!$roles || array_diff($roles, array_merge(['customer'], $wholesale))) return '';
        return array_intersect($roles, $wholesale) ? 'wholesale' : 'retail';
    }

    /** Accept direct categories of one product, or the queried category itself. Never loop catalog products. */
    public static function for_terms(array $directTermIds, string $placement, int $productId = 0): ?array {
        if (!in_array($placement, ['category', 'product'], true) || !$directTermIds) return null;
        $audience = self::customer_audience(wp_get_current_user());
        if ($audience === '') return null;

        $branch = null;
        $brands = null;
        foreach (self::KEYS as $key) {
            $rule = self::settings($key);
            if (empty($rule['enabled']) || empty($rule[$placement]) || empty($rule[$audience])
                || empty($rule['categories']) || empty($rule['page'])) continue;
            if ($key === 'makers' && $audience !== 'guest'
                && get_user_meta(get_current_user_id(), '_pcoe_maker_partner', true) === 'yes') continue;

            if ($branch === null) {
                $branch = [];
                foreach (array_unique(array_map('intval', $directTermIds)) as $id) {
                    if ($id > 0) $branch = array_merge($branch, [$id], get_ancestors($id, 'product_cat', 'taxonomy'));
                }
            }
            if (!array_intersect($branch, (array) $rule['categories'])) continue;
            if (!empty($rule['brands'])) {
                if ($placement !== 'product' || $productId < 1) continue;
                if ($brands === null) {
                    $terms = get_the_terms($productId, 'product_brand');
                    $brands = is_array($terms) ? wp_list_pluck($terms, 'term_id') : [];
                }
                if (!array_intersect($brands, (array) $rule['brands'])) continue;
            }

            $url = self::page_url((int) $rule['page']);
            if ($url !== '') return [
                'key' => $key, 'url' => $url,
                'label' => !empty($rule['label']) ? $rule['label'] : self::default_label($key),
                'intro' => !empty($rule['intro']) ? $rule['intro'] : self::default_intro($key),
            ];
        }
        return null;
    }
}
