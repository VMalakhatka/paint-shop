<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', __DIR__ . '/');
function add_action(...$ignored) {}
function __($s, $domain) { return $s; }
require dirname(__DIR__) . '/inc/admin-media.php';

$path = tempnam(sys_get_temp_dir(), 'range-status');
$prefix = '2026-11-29 07:36:32.657 [http-nio-8080-exec-6] [  ] INFO  o.e.p.l.s.MsToWpImageSyncService - [sync.ops] ';
try {
    foreach ([
        ['img-sync done processed=77 applied=56 warnings=2', 'No recent range event'],
        ['img-range start from=A to=Z', 'Completion has not been confirmed'],
        ['img-range chunk done size=77 applied+= 33505 warns+= 3012 lastSku=Z', 'Completion has not been confirmed'],
        ['img-range done processed=36877 applied=33505 warnings=3012', 'SKUs processed: 36877. Actions applied: 33505. Warnings: 3012.'],
        ['img-range start from=B to=C', 'Completion has not been confirmed'],
    ] as [$event, $expected]) {
        file_put_contents($path, $prefix . $event . "\n", FILE_APPEND);
        clearstatcache(true, $path);
        if (!str_contains(lts_media_range_log_status($path), $expected)) {
            throw new RuntimeException($event);
        }
    }
} finally { unlink($path); }
echo "Java range status checks passed\n";
