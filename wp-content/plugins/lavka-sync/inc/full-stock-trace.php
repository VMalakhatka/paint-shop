<?php
defined('ABSPATH') || exit;

/** One journal row per attempt; progress is evidence, never a lock or a resume cursor. */
final class Lavka_Full_Stock_Trace {
    private $id = 0;
    private $closed = false;
    private $start;
    private $stage = 'ACQUIRED';
    private $page = 0;
    private $pages = 0;
    private $sku = '';
    private $processed = 0;
    private $missing = 0;
    private $completed = 0;
    private $failed = 0;
    private $first_failure = '';

    public function __construct() {
        $this->start = microtime(true);
        try {
            $this->id = lavka_log_write(['action' => 'auto_pull_all', 'status' => 'CHECKPOINT',
                'message' => $this->summary(), 'user_id' => 0]);
        } catch (Throwable $e) {
            error_log('lavka-sync: stock checkpoint insert unavailable');
        }
        register_shutdown_function([$this, 'shutdown']);
    }

    private function summary(): string {
        $sku = wp_html_excerpt(preg_replace('/[\p{C}\p{Zl}\p{Zp}]/u', '?', $this->sku) ?? '', 191);
        return sprintf('stage=%s page=%d/%d confirmedPages=%d confirmedItems=%d failedPages=%d',
            $this->stage, $this->page, $this->pages, $this->completed, $this->processed, $this->failed)
            . ($sku === '' ? '' : ' currentSku=' . $sku)
            . ($this->first_failure === '' ? '' : ' firstFailure=' . $this->first_failure);
    }

    private function persist(string $status, string $reason = '', array $extra = []): void {
        global $wpdb;
        $data = $extra + ['ts' => gmdate('Y-m-d H:i:s'), 'updated' => $this->processed,
            'not_found' => $this->missing, 'duration_ms' => (int)round((microtime(true) - $this->start) * 1000),
            'status' => $status, 'message' => $this->summary() . ($reason === '' ? '' : ' ' . $reason)];
        try {
            if ($this->id) {
                $wpdb->update($wpdb->prefix . 'lavka_sync_logs', $data, ['id' => $this->id]);
            } elseif ($status !== 'CHECKPOINT') {
                lavka_log_write($data + ['action' => 'auto_pull_all', 'user_id' => 0]);
            }
        } catch (Throwable $e) {
            error_log('lavka-sync: stock checkpoint unavailable');
        }
    }

    public function page(int $page, int $pages): void {
        $this->page = $page;
        $this->pages = $pages;
        $this->stage('READ_SKUS');
    }

    public function stage(string $stage): void {
        $this->stage = $stage;
        $this->sku = '';
        $this->persist('CHECKPOINT');
    }

    // Keep the current SKU in memory for the fatal handler, not a DB write per item.
    public function applying(string $sku): void {
        $this->sku = $sku;
    }

    public function pageDone(int $processed, int $missing): void {
        $this->processed += $processed;
        $this->missing += $missing;
        $this->completed++;
        $this->stage('PAGE_DONE');
    }

    public function pageFailed(string $code): void {
        if (++$this->failed === 1) $this->first_failure = $this->page . ':' . $code;
        $this->stage('PAGE_FAILED');
    }

    public function finish(string $message, string $errors): void {
        $this->stage = 'FINISHED';
        $this->sku = '';
        $this->persist($this->failed ? 'ERR' : 'OK', $message, ['errors' => $errors]);
        $this->closed = true;
    }

    public function interrupt(string $reason): void {
        if ($this->closed) return;
        $this->closed = true;
        $this->persist('ERR', $reason);
    }

    public function shutdown(): void {
        if ($this->closed) return;
        $last = error_get_last();
        $reason = 'INTERRUPTED';
        if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            $reason = preg_match('/Maximum execution time of (\d+) seconds exceeded/i', $last['message'], $m)
                ? 'PHP_TIMEOUT_' . $m[1] . 'S' : 'PHP_FATAL_' . (int)$last['type'];
            $reason .= ' at=' . basename($last['file']) . ':' . (int)$last['line'];
        }
        $this->interrupt($reason);
    }
}
