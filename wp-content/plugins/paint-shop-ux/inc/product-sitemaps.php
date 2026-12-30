<?php
/** Rank Math file cache integrity for this shop's /p/{slug}/ permalinks. */
defined('ABSPATH') || exit;

final class PSU_Product_Sitemaps {
    public const EVENT = 'psu_verify_product_sitemaps';
    public const REPORT = 'psu_product_sitemap_health';
    private const LIMIT = 512;

    /** Same site-scoped XML keys as Rank Math Cache::get_storage_key (no HTML or unrelated maps). */
    public static function key(int $page): string {
        return self::site_key(home_url(), $page);
    }

    private static function site_key(string $home, int $page, string $type = 'product'): string {
        return 'rank_math_' . md5(($page ? "{$type}_{$page}_" : '1_1_') . $home) . '.xml';
    }

    /** The registry is read/modify/write. Parallel warmers can leave unregistered XML on disk. */
    public static function register_files($allow, $type) {
        if (!$allow || !in_array($type, ['product', 'product_cat', 'product_brand', '1'], true)) return $allow;
        $cache = \RankMath\Sitemap\Cache::class;
        $directory = $cache::get_cache_directory();
        $files = (array) $cache::cached_files();
        $missing = [];
        $home = home_url();
        $last = $type === '1' ? 0 : self::LIMIT;
        // List once instead of issuing hundreds of filesystem calls per save.
        $names = @scandir($directory, SCANDIR_SORT_NONE);
        if (!$names) return $allow;
        $names = array_fill_keys($names, true);
        for ($i = $last ? 1 : 0; $i <= $last; $i++) {
            $name = self::site_key($home, $i, $type);
            if (isset($names[$name]) && ($files[$name] ?? null) !== $type
                && is_file($directory . $name) && !is_link($directory . $name)) $missing[$name] = $type;
        }
        if ($missing) $cache::cached_files($missing + (array) $cache::cached_files());
        return $allow;
    }

    /** Shared source for both product pages and their taxonomy memberships. No stock predicate. */
    public static function eligible_sql(): string {
        global $wpdb;
        $where = PSU_Archive_Sitemap::products('', 'product');
        if (!str_contains($where, 'psu_archive') || !str_contains($where, 'psu_catalog')) {
            throw new RuntimeException('visibility');
        }
        return "p.post_type='product' AND p.post_status='publish' AND p.post_password='' $where
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS m WHERE m.post_id=p.ID
                AND m.meta_key='rank_math_robots' AND m.meta_value LIKE '%noindex%')";
    }

    /** Independent of the cached XML and its registry. */
    public static function catalog(): array {
        global $wpdb;
        $where = self::eligible_sql();
        $size = (int) \RankMath\Helper::get_settings('sitemap.items_per_page');
        if ($size <= 0 || $size > 5000) throw new RuntimeException('page_size');
        $slugs = $wpdb->get_col("SELECT p.post_name FROM {$wpdb->posts} p WHERE $where
            ORDER BY p.post_modified DESC, p.ID DESC");
        if ($wpdb->last_error || !$slugs || count($slugs) > $size * self::LIMIT) throw new RuntimeException('catalog');
        $slugs = array_map('strtolower', $slugs);
        if (in_array('', $slugs, true) || count($slugs) !== count(array_unique($slugs))) throw new RuntimeException('slugs');
        return array_combine(range(1, (int) ceil(count($slugs) / $size)), array_chunk($slugs, $size));
    }

    /** Direct children only. image:loc must never enter the product count. */
    public static function locations(string $xml, bool $index = false): array {
        if (!$xml || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false) throw new RuntimeException('xml');
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('xml');
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $nodes = $xpath->query($index ? '/s:sitemapindex/s:sitemap' : '/s:urlset/s:url');
        if (!$nodes->length) throw new RuntimeException('structure');
        $base = preg_quote(home_url('/'), '~');
        $out = [];
        foreach ($nodes as $node) {
            $loc = $xpath->query('s:loc', $node);
            if ($loc->length !== 1) throw new RuntimeException('loc');
            $url = trim($loc->item(0)->textContent);
            if ($index) {
                if (preg_match("~^{$base}product-sitemap([1-9][0-9]*)?\\.xml$~D", $url, $m)) $out[] = (int) ($m[1] ?? 1);
            } elseif (preg_match("~^{$base}p/([^/?#]+)/$~D", $url, $m)) {
                $out[] = strtolower($m[1]);
            } else {
                throw new RuntimeException('permalink');
            }
        }
        return $out;
    }

    public static function read(int $page): string {
        $path = \RankMath\Sitemap\Cache::get_cache_directory() . self::key($page);
        if (!is_file($path)) return '';
        if (is_link($path) || filesize($path) > 8388608) throw new RuntimeException('file');
        $data = file_get_contents($path);
        if ($data === false) throw new RuntimeException('read');
        return $data;
    }

    /** Compare each boundary as well as the entire union, including within-page repetitions. */
    public static function inspect(array $pages, array $replacement = []): array {
        $registry = (array) \RankMath\Sitemap\Cache::cached_files();
        $seen = $cold = $bad = $lost = [];
        $total = 0;
        foreach ([0 => array_keys($pages)] + $pages as $page => $expected) {
            $xml = $replacement[$page] ?? self::read($page);
            if ($xml === '') {
                $cold[] = $page;
                continue;
            }
            if (($registry[self::key($page)] ?? null) !== ($page ? 'product' : '1')) $lost[] = $page;
            try {
                $actual = self::locations($xml, !$page);
            } catch (RuntimeException $error) {
                $bad[] = $page;
                continue;
            }
            if (count($actual) !== count($expected) || array_diff($expected, $actual)) $bad[] = $page;
            if (!$page) continue;
            $total += count($actual);
            foreach ($actual as $key) $seen[$key] = true;
        }
        $all = array_merge(...array_values($pages));
        $missing = count(array_diff($all, array_keys($seen)));
        return ['expected'=>count($all), 'pages'=>count($pages), 'entries'=>$total, 'unique'=>count($seen),
            'duplicates'=>$total-count($seen), 'missing'=>$missing, 'extra'=>count($seen)+$missing-count($all),
            'cold'=>$cold, 'wrong'=>$bad, 'unregistered'=>$lost];
    }

    /** One deferred check per burst of product saves / successful lock releases. */
    public static function schedule(): void {
        try {
            if (wp_next_scheduled(self::EVENT)) return;
            $result = wp_schedule_single_event(time() + 120, self::EVENT, [], true);
            if (is_wp_error($result) && $result->get_error_code() !== 'duplicate_event') {
                error_log('PSU product sitemap scheduling failed');
            }
        } catch (Throwable $ignored) {
            // Diagnostics must not interrupt a catalog import or sitemap response.
        }
    }

    /** Recheck a cold set as Rank Math warms its XML on normal requests. */
    public static function warmed($old, $new): void {
        if (!is_array($new)) return;
        $added = array_diff_key($new, (array) $old);
        if (in_array('product', $added, true) || in_array('1', $added, true)) self::schedule();
    }

    public static function verify(): void {
        if (!class_exists(\RankMath\Sitemap\Cache::class) || !\RankMath\Helper::is_module_active('sitemap')
            || !\RankMath\Sitemap\Sitemap::is_cache_enabled()
            || apply_filters('rank_math/sitemap/cache_mode', 'file') !== 'file') return;
        if (function_exists('lavka_ecosystem_lock_get') && lavka_ecosystem_lock_get()) {
            self::schedule();
            return;
        }
        try {
            $pages = self::catalog();
            $report = self::inspect($pages);
            $report['state'] = $report['cold'] ? 'partial' : 'ok';
            if ($report['wrong'] || $report['unregistered']) {
                // A concurrent catalog edit must never turn a stale audit into an invalidation.
                if ((function_exists('lavka_ecosystem_lock_get') && lavka_ecosystem_lock_get())
                    || $pages !== self::catalog()) {
                    self::schedule();
                    return;
                }
                $cache = \RankMath\Sitemap\Cache::class;
                foreach (['product', '1'] as $type) self::register_files(true, $type);
                if ($report['wrong']) {
                    // Invalidate a generation together, never a single shifted page. Let the
                    // native XML handler rebuild lazily, without rendering the catalog here.
                    $previous = (array) get_option(self::REPORT, []);
                    $last = (int) ($previous['refreshed_at'] ?? 0);
                    if ($last > time() - HOUR_IN_SECONDS) {
                        // A changed permalink policy or provider must not create an endless purge loop.
                        $report['state'] = 'review';
                    } else {
                        if (array_diff($report['wrong'], [0])) $cache::invalidate_storage('product');
                        $cache::invalidate_storage('1');
                        $report['state'] = 'refresh_requested';
                        $report['refreshed_at'] = time();
                    }
                } else {
                    $report['state'] = self::inspect($pages)['unregistered'] ? 'registry_error' : $report['state'];
                }
            }
        } catch (Throwable $error) {
            $report = ['state'=>'unavailable'];
        }
        $last = (int) (get_option(self::REPORT, [])['refreshed_at'] ?? 0);
        if ($last && $report['state'] !== 'ok') $report['refreshed_at'] ??= $last;
        update_option(self::REPORT, ['checked_at'=>time()] + $report, false);
        if (!in_array($report['state'], ['ok', 'partial'], true)) {
            error_log('PSU product sitemap ' . wp_json_encode($report));
        }
    }
}

add_filter('rank_math/sitemap/invalidate_storage', ['PSU_Product_Sitemaps', 'register_files'], 99, 2);
add_action('lts_catalog_released', ['PSU_Product_Sitemaps', 'schedule'], 10, 0);
add_action('save_post_product', ['PSU_Product_Sitemaps', 'schedule'], 10, 0);
add_action('update_option_rank_math_sitemap_cache_files', ['PSU_Product_Sitemaps', 'warmed'], 10, 2);
add_action(PSU_Product_Sitemaps::EVENT, ['PSU_Product_Sitemaps', 'verify']);
