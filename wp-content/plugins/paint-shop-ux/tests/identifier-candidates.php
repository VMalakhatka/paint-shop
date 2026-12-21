<?php
/** Offline identifier lookup with SQLite, a shared cache and simulated MariaDB collation weights. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
function verify($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_filter(...$args) {}
function add_action($name, $callable, ...$args) { $GLOBALS['hooks'][$name][] = $callable; }
function wp_salt($scheme) { return 'offline'; }
function wp_using_ext_object_cache() { return $GLOBALS['shared']; }
function wp_cache_get_last_changed($group) { return (string) $GLOBALS['generation']; }
function wp_cache_set_last_changed($group) { ++$GLOBALS['generation']; }
function wp_cache_get($key, $group) { return $GLOBALS['cache'][$key] ?? false; }
function wp_cache_set($key, $value, $group, $ttl) {
    verify($group === 'psu_identifier_candidates' && $ttl > 0 && $ttl <= 120, 'cache scope');
    $GLOBALS['cache'][$key] = $value;
    $GLOBALS['ttl'][$key] = $ttl;
}
function wp_cache_set_multiple($values, $group, $ttl) {
    foreach ($values as $key => $value) wp_cache_set($key, $value, $group, $ttl);
}
function wp_cache_add($key, $value, $group, $ttl) {
    if (isset($GLOBALS['cache'][$key])) return false;
    wp_cache_set($key, $value, $group, $ttl);
    return true;
}
function get_post_type($id) { return $id === 18 ? 'product_variation' : 'product'; }
function wp_get_post_parent_id($id) { return 12; }
$generation = 1;
$shared = true;
$wpdb = new class {
    public $postmeta = 'meta', $last_error = '', $db, $reads = 0, $builds = 0, $probes = 0, $fallbacks = 0;
    public $server = '10.6.19-MariaDB', $cut = false, $fail = false, $collation = true, $race = false;
    function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->sqliteCreateCollation('codes', static fn($a,$b) => strcmp(self::weight($a), self::weight($b)));
        $this->db->sqliteCreateFunction('WEIGHT_STRING', static fn($s) => mb_strtolower(str_replace("\u{a0}",' ',$s)));
        // Force hash collisions for every code. The SQL equality must still distinguish them.
        $this->db->sqliteCreateFunction('CRC32', static fn($s) => 995);
        $this->db->sqliteCreateFunction('MOD', static fn($a,$b) => $a % $b);
        $this->db->sqliteCreateFunction('CHAR_LENGTH','strlen');
        $this->db->exec('CREATE TABLE meta(meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT COLLATE codes)');
    }
    static function weight($s) { return rtrim(mb_strtolower(str_replace("\u{a0}",' ',$s))); }
    function db_server_info() { return $this->server; }
    function db_version() { return '10.6.19'; }
    function prepare($sql, ...$args) {
        if (is_array($args[0])) $args = $args[0];
        return preg_replace_callback('/%[sd]/',function($m) use (&$args) {
            $value = array_shift($args);
            return $m[0] === '%d' ? (int)$value : $this->db->quote($value);
        },$sql);
    }
    function get_var($sql) {
        ++$this->reads;
        verify(str_contains($sql, 'COLLATION(meta_value)') && str_contains($sql, 'WEIGHT_STRING('), 'collation guard');
        return $this->collation ? '995' : null;
    }
    function get_results($sql, $format) {
        ++$this->reads;
        ++$this->builds;
        verify(substr_count($sql, 'UNION ALL') === 7 && $format === ARRAY_A, 'all eight fields');
        if ($this->fail) { $this->last_error = 'simulated failure'; return []; }
        if ($this->race) ++$GLOBALS['generation'];
        $sql = str_replace('LEFT(GROUP_CONCAT(meta_id), 1536)', 'SUBSTR(GROUP_CONCAT(meta_id), 1, 1536)', $sql);
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        if ($this->cut) $rows[0]['candidates'] = '1';
        return $rows;
    }
    function get_col($sql) {
        ++$this->reads;
        $this->last_error = '';
        if (str_contains($sql, 'identifier_matches')) ++$this->fallbacks;
        else { ++$this->probes; verify(str_contains($sql, 'meta_id IN ('), 'indexed verification'); }
        return $this->db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
};
require dirname(__DIR__,3).'/mu-plugins/psu-search-filters.php';
$add = $wpdb->db->prepare('INSERT INTO meta(post_id,meta_key,meta_value) VALUES(?,?,?)');
foreach (psu_searchable_identifier_meta_keys() as $i => $key) $add->execute([100+$i,$key,'ABC-'.$i]);
foreach ([[18,'_sku','Проба Т'],[12,'_ean','0012345678905'],[18,'_gtin','0012345678905'],[19,'_other','ABC-1'],[20,'_sku','AB C-1']] as $row) $add->execute($row);
$find = 'psu_find_exact_identifier_product_ids';
verify(!$find('нове слово'), 'first miss');
$before = $wpdb->reads;
verify(!$find('нове слово') && $wpdb->reads === $before, 'shared AJAX and GET miss');
foreach (psu_searchable_identifier_meta_keys() as $i => $key) verify($find('abc-'.$i) === [100+$i], $key);
verify($find("ПРОБА т\u{a0}") === [12], 'parent with pasted trailing space');
verify($find('0012345678905') === [12] && !$find('12345678905'), 'leading zero and parent deduplication');
verify($find('AB C-1') === [20], 'interior space matters despite collision');
verify($wpdb->builds === 1 && !$wpdb->fallbacks && $wpdb->probes === 13, 'one build for all distinct queries');
verify(!str_contains(serialize($cache),'нове слово') && !str_contains(serialize($cache),'0012345678905'), 'no raw search or catalogue codes');
foreach ($cache as $key => $part) if (isset($part['until'])) $cache[$key]['until'] = time()+8;
verify(!$find('uncached') && end($ttl) <= 8,'no extended negative cache');
PSU_Identifier_Lookup::changed(1,1,'_price');
verify($generation === 1, 'price not in candidate cache');
$add->execute([111,'_gtin','нове слово']);
PSU_Identifier_Lookup::changed(1,111,'_gtin');
verify($find('нове слово') === [111] && $wpdb->fallbacks === 1, 'fresh code during build lease');
$wpdb->db->exec("UPDATE meta SET meta_value='new' WHERE post_id=111");
PSU_Identifier_Lookup::changed(1,111,'_gtin');
$cache = [];
verify(!$find('нове слово') && $find('new') === [111] && $wpdb->builds === 2, 'changed version');
$wpdb->db->exec('DELETE FROM meta WHERE post_id=111');
PSU_Identifier_Lookup::changed(1,111,'_gtin');
verify(!$find('new'), 'deleted identifier');
foreach (['cut','fail','race','collation','server','disabled'] as $fault) {
    $cache = [];
    $before = $wpdb->fallbacks;
    $wpdb->cut = $fault === 'cut';
    $wpdb->fail = $fault === 'fail';
    $wpdb->race = $fault === 'race';
    $wpdb->collation = $fault !== 'collation';
    $wpdb->server = $fault === 'server' ? 'MySQL' : '10.6.19-MariaDB';
    $shared = $fault !== 'disabled';
    verify($find('ABC-7') === [107] && $wpdb->fallbacks === $before+1, 'safe fallback on '.$fault);
}
$shared = true;
$cache = [];
for ($i=0; $i<51; ++$i) $add->execute([300+$i,'_sku','many']);
$before = $wpdb->fallbacks;
verify(count($find('many')) === 50 && $wpdb->fallbacks === $before+1, 'legacy result limit and ordering');
echo "Identifier candidates, live equality, expiry, overlap and safe fallbacks passed\n";
