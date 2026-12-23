<?php
namespace PaintCore\PCOE;
defined('ABSPATH') || exit;

/** Scope catalogue reads to a customer without touching authentication or their cart. */
final class BroadcastPricing {
    private const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;

    public static function scope(int $user, callable $fn) {
        $previous=$GLOBALS['current_user']??null; $customer=WC()->customer; $session=WC()->session;
        $allow=static fn()=>true; $switched=false;
        try {
            $GLOBALS['current_user']=get_userdata($user);
            if(!$GLOBALS['current_user'])throw new \RuntimeException('Customer unavailable');
            WC()->customer=new \WC_Customer($user); WC()->session=null;
            $switched=switch_to_locale(get_user_locale($user));
            add_filter('rp_customer_price_context',$allow);
            return $fn();
        } finally {
            remove_filter('rp_customer_price_context',$allow);
            if($switched)restore_previous_locale();
            $GLOBALS['current_user']=$previous; WC()->customer=$customer; WC()->session=$session;
        }
    }

    public static function group(int $user, bool $saleSchedule = true): string {
        return self::scope($user,static function()use($user,$saleSchedule){
            $context=[wp_get_current_user()->roles,get_user_locale($user),get_woocommerce_currency(),
                WC()->customer->get_is_vat_exempt(),wc_tax_enabled()?WC()->customer->get_taxable_address():[],
                get_option('woocommerce_tax_display_shop'),get_option('woocommerce_prices_include_tax')];
            // The reviewed providers depend on roles, not the user ID. Unknown extensions
            // get their own file rather than risking a different customer's prices.
            if(!self::shared_providers($saleSchedule))$context[]=$user;
            return hash('sha256',wp_json_encode($context));
        });
    }

    private static function shared_providers(bool $saleSchedule): bool {
        global $wp_filter;
        $allowed=['Automattic\\WooCommerce\\Blocks\\Shipping\\ShippingController::filter_taxable_address','vp_role_price_override','WC_Deprecated_Filter_Hooks::maybe_handle_deprecated_hook',
            'Wpcpu_Frontend::get_price','Wpcpu_Frontend::get_regular_price','Wpcpu_Frontend::get_sale_price'];
        $hooks=['woocommerce_get_price','woocommerce_get_regular_price','woocommerce_get_sale_price','woocommerce_get_tax_class','woocommerce_get_tax_status','wpcpu_get_price','wpcpu_get_regular_price','wpcpu_get_sale_price',
            'wpcpu_get_price_role','wpcpu_ignore','wpcpu_use_wc_decimal_separator','rp_role_price_meta_prefix',
            'woocommerce_get_price_including_tax','woocommerce_get_price_excluding_tax','woocommerce_customer_taxable_address',
            'woocommerce_customer_get_is_vat_exempt','woocommerce_currency','woocommerce_adjust_non_base_location_prices','woocommerce_matched_rates','woocommerce_rate_percent','woocommerce_base_tax_rates','woocommerce_get_tax_location','woocommerce_matched_tax_rates',
            'woocommerce_find_rates','woocommerce_tax_round','woocommerce_calc_tax','woocommerce_price_inc_tax_amount','woocommerce_price_ex_tax_amount','woocommerce_product_is_taxable'];
        foreach(['price','regular_price','sale_price','tax_status','tax_class'] as $property)
            foreach(['woocommerce_product_get_','woocommerce_product_variation_get_'] as $prefix)$hooks[]=$prefix.$property;
        foreach($hooks as $hook)foreach(($wp_filter[$hook]->callbacks??[]) as $callbacks)foreach($callbacks as $callback){
            $fn=$callback['function'];
            $name=is_string($fn)?$fn:(is_array($fn)?(is_object($fn[0])?get_class($fn[0]):$fn[0]).'::'.$fn[1]:'unknown');
            // Woo checks the product's sale dates, with no customer dependency. Legacy keys must stay reproducible.
            if ($saleSchedule && $hook === 'woocommerce_product_get_price'
                && $name === 'Automattic\\WooCommerce\\Internal\\ScheduledSalePriceReconciler::reconcile_price') continue;
            if(!in_array($name,$allowed,true))return false;
        }
        return true;
    }

    public static function products(array $ids): \Generator {
        foreach(array_chunk($ids,250) as $batch){
            _prime_post_caches($batch,true,true);
            foreach($batch as $id){$p=wc_get_product($id);if($p && PriceList::eligible($p))yield $p;}
            if(wp_cache_supports('flush_runtime'))wp_cache_flush_runtime();
        }
    }

    /** Update the existing v5 JSON signature one list element at a time. */
    private static function hash_list(\HashContext $hash, iterable $items): void {
        hash_update($hash, '[');
        $separator = '';
        foreach ($items as $item) {
            $json = wp_json_encode($item);
            if ($json === false) throw new \RuntimeException(__('Could not encode the product data for price list comparison.', 'pc-order-import-export'));
            hash_update($hash, $separator);
            hash_update($hash, $json);
            $separator = ',';
        }
        hash_update($hash, ']');
    }

    private static function offer_details(array $rows): \Generator {
        $count = 0;
        foreach ($rows as $row) {
            if (!isset($row['product_id'])) continue;
            $product = wc_get_product($row['product_id']);
            $parent = $product && $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : null;
            foreach ([$product, $parent] as $p) {
                if (!$p) {
                    yield null;
                    continue;
                }
                $regular = $p->get_regular_price('edit');
                yield [$p->get_id(), $p->get_short_description(), $p->get_description(), $p->get_image_id(),
                    $p->get_meta('_edin_izmer'), $p->get_attribute('pa_edin_izmer'),
                    $regular === '' ? null : wc_get_price_to_display($p, ['price'=>(float)$regular])];
            }
            if (++$count % 250 === 0 && wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
        }
    }

    private static function signature(array $rows, string $format): string {
        $hash = hash_init('sha256');
        hash_update($hash, '["grouped-offer-v5-batched-photos",');
        self::hash_list($hash, $rows);
        hash_update($hash, ',');
        self::hash_list($hash, $format === 'offer' ? self::offer_details($rows) : []);
        $tail = wp_json_encode([PriceList::headers(), get_locale(), get_woocommerce_currency(), $format]);
        if ($tail === false) throw new \RuntimeException(__('Could not encode the product data for price list comparison.', 'pc-order-import-export'));
        hash_update($hash, ','.substr($tail, 1));
        return hash_final($hash);
    }

    /** Small comparisons for the manager. Only the complete signature can authorize file reuse. */
    private static function comparison(array $rows): array {
        $prices = [];
        foreach ($rows as $row) {
            if (isset($row['product_id'])) $prices[$row['product_id']] = $row['values'][5];
        }
        ksort($prices, SORT_NUMERIC);
        return [
            'products' => hash('sha256', wp_json_encode(array_keys($prices))),
            'prices' => hash('sha256', wp_json_encode($prices)),
            'locale' => get_locale(), 'currency' => get_woocommerce_currency(),
            'headers' => hash('sha256', wp_json_encode(PriceList::headers())),
        ];
    }

    /** A ZIP containing only visible rows' JPEGs is smaller than the complete workbook. */
    private static function check_photo_size(array $rows, callable $photos): void {
        $stream = fopen('php://temp/maxmemory:131072', 'w+b');
        if (!$stream) throw new \RuntimeException('Temporary file unavailable');
        try {
            $archive = \PhpOffice\PhpSpreadsheet\Writer\ZipStream0::newZipStream($stream);
            $count = 0;
            foreach ($rows as $row) {
                if (!isset($row['product_id'])) continue;
                $id = (int)$row['product_id'];
                $jpeg = $photos($id);
                if ($jpeg !== null) {
                    // Same compressor as the XLSX writer, shorter filenames, no sheet or directory overhead.
                    $archive->addFile((string)$id, $jpeg);
                    if (ftell($stream) > self::MAX_ATTACHMENT_BYTES) {
                        throw new \RuntimeException(__('The photos alone exceed the 8 MB attachment limit. Narrow the offer by SKU or use a standard price list.', 'pc-order-import-export'));
                    }
                }
                if (++$count % 250 === 0 && wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
            }
        } finally {
            fclose($stream);
        }
    }

    /** Persist XLSX bytes privately in WordPress; no public media/upload URL. */
    public static function file(int $user,array $ids,array $options=[], array $prepared=[], ?callable $photos=null): array {
        // A narrowed campaign may retain a larger total. Check its actual output rows before rejecting.
        $check_photos = $photos !== null && ($options['photo_progress']['jpeg_bytes'] ?? PHP_INT_MAX) > self::MAX_ATTACHMENT_BYTES;
        $snapshot = $options['stock_snapshot'] ?? null;
        if (($options['pricing_version'] ?? 0) === 2 &&
            (empty($snapshot['locations']) || !is_array($snapshot['values'] ?? null) || array_diff_key(array_fill_keys($ids, true), $snapshot['values']))) {
            throw new \RuntimeException(__('Could not capture stock for the mailing. No emails were sent.', 'pc-order-import-export'));
        }
        $options=CommercialOffer::options($options);
        return self::scope($user,static function()use($ids,$options,$prepared,$photos,$check_photos,$snapshot){
            if(!ApprovalWorkbook::available())throw new \RuntimeException(__('Excel export is unavailable. Contact the site administrator.','pc-order-import-export'));
            $locations=$snapshot['locations']??PriceList::location_ids();
            if(!$locations)throw new \RuntimeException(__('Selling warehouses are not mapped.','pc-order-import-export'));
            wp_raise_memory_limit('admin');wc_set_time_limit(180);
            $rows=iterator_to_array(PriceList::catalogue_rows(self::products($ids),$locations,$snapshot['values']??null),false);
            $count=count(array_filter($rows,static fn($row)=>isset($row['values'])));
            if(!$count)throw new \RuntimeException(__('No published products are available for this mailing.','pc-order-import-export'));
            $signature=self::signature($rows,$options['format']);
            if(isset($prepared[$signature]))return ['reuse'=>$prepared[$signature]];
            if ($options['format']==='offer' && $check_photos) self::check_photo_size($rows,$photos);
            $comparison=self::comparison($rows);
            BroadcastFailure::stage('excel');
            $offer = $book = null;
            $path=BroadcastStore::temporary_file();
            try {
                if ($options['format'] === 'offer') {
                    $offer = CommercialOffer::workbook($rows, $options['quantity'], $photos);
                    $book = $offer['book'];
                    unset($rows);
                    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
                    $writer->setPreCalculateFormulas(false);
                    $writer->save($path);
                } else {
                    BroadcastXlsx::save($path, PriceList::headers(), $rows);
                    unset($rows);
                }
                clearstatcache(true,$path);
                $size=filesize($path);
                if(!$size)throw new \RuntimeException(__('Could not read the completed Excel file. Check temporary storage and retry preparation.', 'pc-order-import-export'));
                if($size>self::MAX_ATTACHMENT_BYTES)throw new \RuntimeException(__('The attachment exceeds the 8 MB mailing limit.','pc-order-import-export'));
                $bytes=file_get_contents($path);
                if($bytes===false || strlen($bytes)!==$size)throw new \RuntimeException(__('Could not read the completed Excel file. Check temporary storage and retry preparation.', 'pc-order-import-export'));
                return ['signature'=>$signature,'comparison'=>$comparison,'content'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes),'count'=>$count,'photos'=>$offer['photos']??0,'at'=>gmdate('c')];
            } finally {
                if(is_file($path))unlink($path);
                if($photos && $book)foreach($book->getAllSheets() as $sheet)foreach($sheet->getDrawingCollection() as $drawing){
                    if($drawing instanceof \PhpOffice\PhpSpreadsheet\Worksheet\Drawing && is_file($drawing->getPath()))unlink($drawing->getPath());
                }
                $book?->disconnectWorksheets();
            }
        });
    }
}
