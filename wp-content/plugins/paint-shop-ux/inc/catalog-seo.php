<?php
/** Presentation only. Never write product data, core settings or Rank Math metadata. */
defined('ABSPATH') || exit;

final class PSU_Catalog_SEO {
    private const SUFFIX = '/\s+[-–—]\s*\|\s*$/uD';

    private static function context(): string {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)
            || is_search() || is_feed() || is_404() || is_preview()) return '';
        if (is_singular('product')) return 'product';
        return is_tax(['product_cat', 'product_brand']) ? 'term' : '';
    }

    private static function clean(string $value): string {
        $value = preg_replace(self::SUFFIX, '', $value) ?? $value;
        return trim(preg_replace('/[\s|\p{Z}]+/u', ' ', $value) ?? $value);
    }

    /** Repair only the broken generated suffix. Keep explicit SEO titles and pagination intact. */
    public static function title($title) {
        if (!is_string($title) || !preg_match(self::SUFFIX, $title)) return $title;
        $kind = self::context();
        if (!$kind) return $title;
        $id = get_queried_object_id();
        if (!$id || ($kind === 'product' ? get_post_meta($id, 'rank_math_title', true)
            : get_term_meta($id, 'rank_math_title', true))) return $title;
        $label = self::clean($title);
        if ($label === '') return $title;
        if ($kind === 'term') {
            $term = get_queried_object();
            if (($term->taxonomy ?? '') === 'product_cat' && !empty($term->parent)) {
                $parent = get_term($term->parent, 'product_cat');
                $name = self::clean($parent->name ?? '');
                if ($name !== '' && !str_contains($label, $name)) $label .= ' — ' . $name;
            }
        }
        return $label . ' — ' . __('Lavka Khudozhnyka', 'paint-shop-ux');
    }

    /** Check GS1 length, prefix and modulo 10. A passing code still needs manufacturer verification. */
    public static function valid_gtin($code, string $key = 'gtin'): bool {
        if (!is_string($code) && !is_int($code)) return false;
        $code = (string) $code;
        $n = strlen($code);
        if (!in_array($n, [8, 12, 13, 14], true) || !preg_match('/^[0-9]+$/D', $code)
            || trim($code, '0') === '' || ($key !== 'gtin' && $key !== 'gtin' . $n)) return false;
        // GTIN-12 has an implied leading zero. The first digit of GTIN-14 is an indicator.
        $prefix = $n === 14 ? substr($code, 1) : ($n === 12 ? '0' . $code : $code);
        if (preg_match('/^(?:02|04|05|2|98|99)/', $prefix)) return false;
        $sum = 0;
        for ($i = 0; $i < $n; ++$i) $sum += (int) $code[$n - $i - 1] * ($i % 2 ? 3 : 1);
        return $sum % 10 === 0;
    }

    private static function codes(array &$node): void {
        foreach ($node as $key => &$value) {
            if (in_array($key, ['gtin','gtin8','gtin12','gtin13','gtin14'], true)) {
                if (is_array($value)) {
                    $value = array_values(array_filter($value, static fn($v) => self::valid_gtin($v, $key)));
                    if (!$value) unset($node[$key]);
                } elseif (!self::valid_gtin($value, $key)) unset($node[$key]);
            } elseif (is_array($value)) {
                self::codes($value);
            }
        }
    }

    private static function image($image): bool {
        if (is_string($image)) return (bool) preg_match('~^https?://[^\s/]+/~i', $image)
            && !str_contains($image, 'woocommerce-placeholder');
        if (!is_array($image)) return false;
        if (!array_is_list($image)) return self::image($image['url'] ?? $image['contentUrl'] ?? null);
        foreach ($image as $item) if (self::image($item)) return true;
        return false;
    }

    private static function price($offers): bool {
        if (!$offers || !is_array($offers)) return false;
        if (array_is_list($offers)) {
            foreach ($offers as $offer) if (self::price($offer)) return true;
            return false;
        }
        $price = $offers['price'] ?? $offers['lowPrice'] ?? null;
        return (is_numeric($price) && (float) $price > 0)
            || self::price($offers['priceSpecification'] ?? null);
    }

    /** An incomplete card stays public. Its real product markup returns on the next complete render. */
    private static function product(array $node): array {
        if (!self::image($node['image'] ?? null) || !self::price($node['offers'] ?? null)) return [];
        if (isset($node['name']) && is_string($node['name'])) $node['name'] = self::clean($node['name']);
        self::codes($node);
        return $node;
    }

    public static function woo($node) {
        return is_array($node) && self::context() === 'product' ? self::product($node) : $node;
    }

    public static function graph($graph) {
        if (!is_array($graph) || !($kind = self::context())) return $graph;
        $removed = [];
        foreach ($graph as $key => $node) {
            if (!is_array($node)) continue;
            $types = (array) ($node['@type'] ?? []);
            if (in_array('Product', $types, true)) {
                // A taxonomy landing page must not advertise its first loop item as the main product.
                $filtered = $kind === 'product' ? self::product($node) : [];
                if ($filtered) $graph[$key] = $filtered;
                else {
                    if (isset($node['@id'])) $removed[] = $node['@id'];
                    unset($graph[$key]);
                }
            } elseif (array_intersect(['ItemPage', 'CollectionPage', 'WebPage'], $types) && isset($node['name'])) {
                $graph[$key]['name'] = self::title($node['name']);
            }
        }
        if ($removed) {
            foreach ($graph as $key => $node) {
                if (in_array($node['mainEntity']['@id'] ?? null, $removed, true)) unset($graph[$key]['mainEntity']);
            }
        }
        return $graph;
    }
}

add_filter('rank_math/frontend/title', [PSU_Catalog_SEO::class, 'title'], 98);
add_filter('rank_math/json_ld', [PSU_Catalog_SEO::class, 'graph'], 110);
add_filter('woocommerce_structured_data_product', [PSU_Catalog_SEO::class, 'woo'], 110);
