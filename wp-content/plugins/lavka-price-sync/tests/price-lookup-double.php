<?php
// CLI only. Model the two wpdb operations; price-lookup-wp.php exercises the real SQL.
if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || ABSPATH !== __DIR__) exit;

final class PriceLookupDouble {
    public string $prefix = 'wp_', $postmeta = 'wp_postmeta', $last_error = '';
    public array $prices = [], $lookup = [];
    public int $writes = 0, $reads = 0;
    public ?int $missing = null;
    public bool $failWrite = false, $failRead = false;

    private function ids(string $sql): array {
        if (!str_contains($sql, 'wp_wc_product_meta_lookup')
            || !preg_match('/post_id IN \(([0-9,]+)\)/', $sql, $m)) {
            throw new LogicException('Unexpected price query');
        }
        return array_map('intval', explode(',', $m[1]));
    }

    public function query(string $sql) {
        $this->writes++;
        $this->last_error = $this->failWrite ? 'private write details' : '';
        if ($this->failWrite) return false;
        $changed = 0;
        foreach ($this->ids($sql) as $id) {
            if ($id === $this->missing || !isset($this->prices[$id])) continue;
            if (($this->lookup[$id] ?? null) === $this->prices[$id]) continue;
            $this->lookup[$id] = $this->prices[$id];
            $changed++;
        }
        return $changed;
    }

    public function get_var(string $sql) {
        $this->reads++;
        $this->last_error = $this->failRead ? 'private read details' : '';
        if ($this->failRead) return null;
        $matched = 0;
        foreach ($this->ids($sql) as $id) {
            if ($id !== $this->missing && isset($this->prices[$id])
                && ($this->lookup[$id] ?? null) === $this->prices[$id]) $matched++;
        }
        return (string)$matched;
    }
}

$wpdb = new PriceLookupDouble();
function wp_cache_delete(...$args) {}
function wp_cache_set_posts_last_changed() {}
