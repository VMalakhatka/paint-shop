<?php
namespace PaintCore\PCOE;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

defined('ABSPATH') || exit;

/** Private, current-customer catalogue. No Folio calls or order writes. */
class PriceList
{
    public static function can_access(): bool
    {
        return is_user_logged_in() && function_exists('pc_wholesale_customer_can_access')
            && pc_wholesale_customer_can_access();
    }

    public static function render(): void
    {
        if (!self::can_access() || !class_exists(Spreadsheet::class)) return;
        $url = add_query_arg(['action' => 'pcoe_price_list', '_wpnonce' => wp_create_nonce('pcoe_price_list')], admin_url('admin-ajax.php'));
        ?>
        <div class="pcoe-price-list">
            <button type="button" class="button pcoe-price-list-download" data-url="<?php echo esc_url($url); ?>"
                data-pending="<?php echo esc_attr__('Preparing the full price list…', 'pc-order-import-export'); ?>"
                data-error="<?php echo esc_attr__('Could not download the price list. Please try again.', 'pc-order-import-export'); ?>">
                <?php esc_html_e('Download full price list (XLSX)', 'pc-order-import-export'); ?>
            </button>
            <a href="<?php echo esc_url(is_cart() ? wc_get_account_endpoint_url('orders') : wc_get_cart_url()); ?>">
                <?php echo esc_html(is_cart() ? __('Import to draft', 'pc-order-import-export') : __('Import to cart', 'pc-order-import-export')); ?>
            </a>
            <span class="pcoe-price-list-status" role="status" aria-live="polite"></span>
        </div>
        <?php
    }

    /** Resolve selling locations by Folio codes, never by editable warehouse names. */
    public static function location_ids(): array
    {
        $ids = [];
        $covered = [];
        $mapping = function_exists('lavka_get_locations_mapping_for_java') ? lavka_get_locations_mapping_for_java() : [];
        foreach ($mapping as $location) {
            if (array_intersect(['1', '5'], array_map('strval', $location['codes'] ?? []))) {
                $ids[] = (int) $location['id'];
                $covered = array_merge($covered, array_intersect(['1', '5'], array_map('strval', $location['codes'])));
            }
        }
        return count(array_unique($covered)) === 2 ? array_values(array_unique($ids)) : [];
    }

    public static function stock(\WC_Product $product, array $locations): ?float
    {
        if (!$locations) return null;
        return self::stock_total($locations, $product->get_id(), self::stock_parent($product),
            static fn($id, $key) => get_post_meta($id, $key, true));
    }

    public static function stock_parent(\WC_Product $product): int
    {
        return $product->is_type('variation') && $product->get_manage_stock() === 'parent'
            ? (int) $product->get_parent_id() : 0;
    }

    public static function stock_blocked(int $id, int $parent): bool
    {
        return function_exists('pc_stock_sale_blocked') && (pc_stock_sale_blocked($id) || ($parent && pc_stock_sale_blocked($parent)));
    }

    public static function stock_total(array $locations, int $id, int $parent, callable $read): ?float
    {
        return self::stock_blocked($id, $parent) ? 0.0 : self::sum_locations($locations, $id, $parent, $read);
    }

    /** Sum previously checked products without loading product metadata again. */
    public static function sum_locations(array $locations, int $id, int $parent, callable $read): ?float
    {
        $total = 0.0;
        foreach ($locations as $location) {
            $key = '_stock_at_' . $location;
            $raw = $read($id, $key);
            if ($raw === '' && $parent) $raw = $read($parent, $key);
            if ($raw === '' || !is_numeric($raw)) return null;
            $total += max(0, (float) $raw);
        }
        return $total;
    }

    public static function eligible(\WC_Product $product): bool
    {
        if (!in_array($product->get_type(), ['simple', 'variation'], true)
            || $product->get_status() !== 'publish' || $product->get_sku() === '') return false;
        $parent = $product->is_type('variation') ? wc_get_product($product->get_parent_id()) : $product;
        return $parent && $parent->get_status() === 'publish'
            && in_array($parent->get_catalog_visibility(), ['visible', 'catalog'], true);
    }

    /** Keyset pagination includes the whole public catalogue, including zero stock. */
    public static function products(): \Generator
    {
        global $wpdb;
        $after = 0;
        do {
            $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish'
                 AND post_type IN ('product', 'product_variation') ORDER BY ID LIMIT 250", $after
            )));
            if (!$ids) break;
            _prime_post_caches($ids, true, true);
            foreach ($ids as $id) {
                $after = $id;
                $product = wc_get_product($id);
                if ($product && self::eligible($product)) yield $product;
            }
            // Bound product-meta memory without evicting the shared persistent cache.
            if (wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
        } while (count($ids) === 250);
    }

    public static function headers(): array
    {
        $role = wp_get_current_user()->roles[0] ?? '';
        $role_name = wp_roles()->roles[$role]['name'] ?? $role;
        return [
            __('SKU', 'pc-order-import-export'), __('GTIN', 'pc-order-import-export'),
            __('Name', 'pc-order-import-export'), __('Supplier', 'pc-order-import-export'),
            __('Category', 'pc-order-import-export'),
            sprintf(__('Your price (%1$s), %2$s', 'pc-order-import-export'), translate_user_role($role_name), get_woocommerce_currency()),
            __('Stock: Kyiv + Odesa', 'pc-order-import-export'),
            __('Order quantity', 'pc-order-import-export'), __('Product information', 'pc-order-import-export'),
        ];
    }

    /** Build a compact tree before writing cells; keep no WC_Product objects between batches. */
    public static function catalogue_rows(iterable $products, array $locations, ?array $frozenStock = null): \Generator
    {
        if (!class_exists('PSU_Category_Menu')) throw new \RuntimeException('Category visibility unavailable');
        $visibility = \PSU_Category_Menu::index();
        if (is_wp_error($visibility)) throw new \RuntimeException('Category visibility unavailable');
        $terms = get_terms(['taxonomy'=>'product_cat', 'hide_empty'=>false, 'orderby'=>'name', 'order'=>'ASC', 'menu_order'=>false]);
        if (is_wp_error($terms)) throw new \RuntimeException('Category tree unavailable');
        $index = []; $paths = []; $children = []; $buckets = []; $used = [];
        foreach ($terms as $term) {
            if (!isset($visibility['visible'][$term->term_id]) || isset($visibility['blocked'][$term->term_id])) continue;
            $index[$term->term_id] = $term;
            $children[(int)$term->parent][] = (int)$term->term_id;
        }
        foreach ($index as $id => $term) {
            $path = []; $next = $id;
            while ($next && isset($index[$next]) && !isset($path[$next])) {
                $path[$next] = $next;
                $next = (int)$index[$next]->parent;
            }
            if ($next) throw new \RuntimeException('Invalid category ancestry');
            $paths[$id] = array_reverse(array_values($path));
        }
        $category_rank = array_flip(array_keys($index));
        $suppliers = function_exists('psu_catalog_supplier_terms') ? psu_catalog_supplier_terms(false) : [];
        $supplier_rank = array_flip(array_map('intval', wp_list_pluck($suppliers, 'term_id')));
        $seen = [];
        foreach ($products as $product) {
            if (isset($seen[$product->get_id()])) continue;
            $seen[$product->get_id()] = true;
            $parent_id = $product->get_parent_id() ?: $product->get_id();
            $categories = get_the_terms($parent_id, 'product_cat');
            if (is_wp_error($categories)) throw new \RuntimeException('Product categories unavailable');
            $assigned = array_map('intval', wp_list_pluck($categories ?: [], 'term_id'));
            $assigned = array_values(array_filter($assigned, static fn($id) => isset($paths[$id])));
            // Never move products from hidden-only branches into a public fallback group.
            if (!$assigned) continue;
            $category = (int)get_post_meta($parent_id, '_yoast_wpseo_primary_product_cat', true);
            if (!in_array($category, $assigned, true) || !isset($paths[$category])) {
                $category = 0;
                foreach ($assigned as $id) {
                    if (!isset($paths[$id])) continue;
                    $depth = count($paths[$id]);
                    $best_depth = count($paths[$category] ?? []);
                    if ($depth > $best_depth || ($depth === $best_depth && $category_rank[$id] < ($category_rank[$category] ?? PHP_INT_MAX))) $category = $id;
                }
            }
            foreach ($paths[$category] ?? [] as $id) $used[$id] = true;
            $brands = get_the_terms($parent_id, 'product_brand');
            $brands = !$brands || is_wp_error($brands) ? [] : $brands;
            $rank = count($supplier_rank);
            foreach ($brands as $brand) $rank = min($rank, $supplier_rank[$brand->term_id] ?? count($supplier_rank));
            $price = $product->get_price();
            $buckets[$category][] = [
                'values' => [
                    $product->get_sku(),
                    function_exists('psu_product_display_barcode') ? psu_product_display_barcode($product) : '',
                    $product->get_name(), implode(', ', wp_list_pluck($brands, 'name')),
                    implode(' / ', array_map(static fn($id) => $index[$id]->name, $paths[$category] ?? [])),
                    $price !== '' && is_numeric($price) ? wc_get_price_to_display($product, ['price'=>(float)$price]) : null,
                    $frozenStock === null ? self::stock($product, $locations) : ($frozenStock[$product->get_id()] ?? null), null,
                    $product->is_type('variation') ? $product->get_permalink() : get_permalink($parent_id),
                ],
                'brand_ids' => wp_list_pluck($brands, 'term_id'),
                'rank' => $rank,
                'id' => $product->get_id(),
            ];
        }
        foreach ($buckets as &$items) {
            usort($items, static fn($a, $b) => ($a['rank'] <=> $b['rank']) ?: strnatcasecmp($a['values'][2], $b['values'][2]) ?: ($a['id'] <=> $b['id']));
        }
        unset($items);
        $walk = static function (int $id, int $depth) use (&$walk, $index, $children, $used, $buckets): \Generator {
            yield ['heading'=>$id ? $index[$id]->name : __('Other products', 'pc-order-import-export'), 'depth'=>$depth];
            foreach ($buckets[$id] ?? [] as $item) yield ['values'=>$item['values'], 'depth'=>$depth + 1, 'product_id'=>$item['id'], 'category_id'=>$id, 'brand_ids'=>$item['brand_ids']];
            foreach ($children[$id] ?? [] as $child) {
                if (isset($used[$child])) yield from $walk($child, $depth + 1);
            }
        };
        try {
            foreach ($children[0] ?? [] as $root) {
                if (isset($used[$root])) yield from $walk($root, 0);
            }
        } finally {
            // Break the recursive closure's reference to all catalogue buckets before writing XLSX.
            $walk = null;
        }
    }

    public static function workbook(iterable $products, array $locations): Spreadsheet
    {
        return self::from_rows(self::headers(), self::catalogue_rows($products, $locations));
    }

    /** Shared renderer for the account download and frozen manager mailing files. */
    public static function from_rows(array $headers, iterable $entries): Spreadsheet
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(11);
        $book->getProperties()->setCreator(get_bloginfo('name'))->setTitle(__('Full price list', 'pc-order-import-export'));
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Lavka');
        $sheet->fromArray($headers, null, 'A1');
        $row = 1; $headings = [];
        foreach ($entries as $entry) {
            $row++;
            $sheet->getRowDimension($row)->setOutlineLevel(min(7, $entry['depth']));
            if (isset($entry['heading'])) {
                $headings[$row] = $entry['depth'];
                $sheet->mergeCells('C' . $row . ':I' . $row);
                $sheet->setCellValueExplicit('C' . $row, $entry['heading'], DataType::TYPE_STRING);
                continue;
            }
            $values = $entry['values'];
            foreach (array_slice($values, 0, 5) as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row], $value, DataType::TYPE_STRING);
            }
            if ($values[5] !== null) $sheet->setCellValue('F' . $row, $values[5]);
            if ($values[6] !== null) $sheet->setCellValue('G' . $row, $values[6]);
            $sheet->setCellValueExplicit('I' . $row, __('View product', 'pc-order-import-export'), DataType::TYPE_STRING);
            $sheet->getCell('I' . $row)->getHyperlink()->setUrl($values[8]);
        }
        $sheet->freezePane('D2');
        $sheet->setShowSummaryBelow(false);
        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '800000']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(38);
        foreach (['A'=>22, 'B'=>20, 'C'=>65, 'D'=>23, 'E'=>35, 'F'=>23, 'G'=>23, 'H'=>18, 'I'=>23] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        if ($row > 1) {
            $sheet->getStyle('A2:I' . $row)->getAlignment()->setVertical('center');
            $sheet->getStyle('C2:E' . $row)->getAlignment()->setWrapText(true);
            $sheet->getStyle('F2:F' . $row)->getNumberFormat()->setFormatCode('0.00');
            $sheet->getStyle('G2:H' . $row)->getNumberFormat()->setFormatCode('0.###');
            $sheet->getStyle('H2:H' . $row)->getFill()->setFillType('solid')->getStartColor()->setRGB('FFF2B3');
            $sheet->getStyle('I2:I' . $row)->getFont()->getColor()->setRGB('1766A0');
            $validation = $sheet->getCell('H2')->getDataValidation();
            $validation->setType('decimal')->setOperator('greaterThanOrEqual')->setFormula1('0')
                ->setAllowBlank(true)->setShowErrorMessage(true)->setErrorStyle('stop')
                ->setError(__('Enter a quantity of zero or more.', 'pc-order-import-export'))->setSqref('H2:H' . $row);
        }
        foreach ($headings as $number => $depth) {
            $sheet->getStyle('A' . $number . ':I' . $number)->applyFromArray([
                'font'=>['bold'=>true, 'size'=>$depth === 0 ? 14 : 11, 'color'=>['rgb'=>$depth === 0 ? 'FFFFFF' : '263A40']],
                'fill'=>['fillType'=>'solid', 'startColor'=>['rgb'=>$depth === 0 ? '800000' : ($depth === 1 ? 'D9B3B3' : 'F2E6E6')]],
            ]);
            $sheet->getStyle('C' . $number)->getAlignment()->setIndent(min(7, $depth));
            $sheet->getRowDimension($number)->setRowHeight($depth === 0 ? 29 : 24);
        }
        $sheet->getHeaderFooter()->setOddHeader('&L' . get_bloginfo('name') . '&R' . wp_date('Y-m-d H:i'));
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        // Supplier is internal sorting data, not a customer-facing export column.
        // Preserve the shared row schema used by commercial offers and frozen mailings.
        $sheet->removeColumn('D');
        $sheet->freezePane('D2');
        return $book;
    }

    public static function handle(): void
    {
        if (!self::can_access()) wp_send_json_error(['msg' => __('Access denied.', 'pc-order-import-export')], 403);
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), 'pcoe_price_list')) {
            wp_send_json_error(['msg' => __('Security check failed (bad nonce).', 'pc-order-import-export')], 403);
        }
        $path = null;
        try {
            if (!class_exists(Spreadsheet::class)) throw new \RuntimeException('XLSX unavailable');
            $locations = self::location_ids();
            if (!$locations) throw new \RuntimeException('Selling locations are not mapped');
            wp_raise_memory_limit('admin');
            wc_set_time_limit(180);
            $path = wp_tempnam('lavka-price-list-');
            if (!$path) throw new \RuntimeException('Temporary file unavailable');
            register_shutdown_function(static function () use ($path) { if (file_exists($path)) @unlink($path); });
            $entries = iterator_to_array(self::catalogue_rows(self::products(), $locations), false);
            BroadcastXlsx::save($path, self::headers(), $entries);
            unset($entries);
            nocache_headers();
            header('Cache-Control: private, no-store, max-age=0');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="lavka-price-list-' . wp_date('Y-m-d') . '.xlsx"');
            header('X-Content-Type-Options: nosniff');
            readfile($path);
        } catch (\Throwable $e) {
            if ($path) @unlink($path);
            error_log('PCOE price list: ' . $e->getMessage());
            wp_send_json_error(['msg' => __('Could not download the price list. Please try again.', 'pc-order-import-export')], 500);
        } finally {
            if ($path && file_exists($path)) @unlink($path);
        }
        exit;
    }
}
