<?php
declare(strict_types=1);

function tt_report_workload_route(): string {
    $route = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
    return preg_match('/^[a-zA-Z0-9_.-]{1,80}$/D', $route) ? $route : 'unknown';
}

/** One expensive report or backup batch per application installation. */
function tt_report_workload_lock(int $waitMilliseconds = 0, string $stage = '', ?array &$lastHolder = null) {
    if (!is_dir(TT_DATA_DIR)) tt_ensure_data_dir();
    $path = TT_DATA_DIR.'/.report-workload.lock';
    if (is_link($path)) throw new RuntimeException('Unsafe report workload lock.');
    $lock = @fopen($path, 'c+b');
    if (!$lock) throw new RuntimeException('Report workload lock is unavailable.');
    $deadline = hrtime(true) + $waitMilliseconds * 1000000;
    do {
        if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            $holder = json_encode([
                'route' => tt_report_workload_route(),
                'stage' => in_array($stage, ['queued', 'building', 'verifying'], true) ? $stage : '',
                'startedAt' => time(),
            ]);
            if (@ftruncate($lock, 0) && @rewind($lock)) {
                @fwrite($lock, $holder);
                @fflush($lock);
            }
            return $lock;
        }
        if (!$wouldBlock || hrtime(true) >= $deadline) break;
        usleep(50000);
    } while (true);
    if ($wouldBlock && $waitMilliseconds > 0) {
        // The holder can change while this request is waking up. Treat this
        // record as the last observed owner, rather than proof of causation.
        $holder = json_decode((string)@stream_get_contents($lock, 256, 0), true);
        if (is_array($holder) && isset($holder['startedAt']) && time() - (int)$holder['startedAt'] <= 300) {
            $lastHolder = $holder;
        }
    }
    fclose($lock);
    return null;
}

/** Emit at most one busy diagnostic per minute across PHP workers. */
function tt_report_workload_log_busy(int $waitMs, ?array $holder): void {
    $path = TT_DATA_DIR.'/.report-workload-busy-log.lock';
    if (is_link($path)) return;
    $stamp = @fopen($path, 'c+b');
    if (!$stamp) return;
    try {
        if (!flock($stamp, LOCK_EX | LOCK_NB)) return;
        $now = time();
        if ($now - (int)stream_get_contents($stamp, 20) < 60) return;
        if (!ftruncate($stamp, 0) || !rewind($stamp) || !fwrite($stamp, (string)$now)) return;
        error_log('TT_REPORT_WORKLOAD_BUSY '.json_encode([
            'route' => tt_report_workload_route(),
            'waitMs' => $waitMs,
            'lastObservedHolder' => $holder,
        ]));
    } finally {
        fclose($stamp);
    }
}

/** Retain the admission lock through JSON encoding and response completion. */
function tt_require_report_capacity(): void {
    if (session_status()===PHP_SESSION_ACTIVE) tt_release_read_session();
    $started = hrtime(true);
    $holder = null;
    $lock = tt_report_workload_lock(2500, '', $holder);
    $waitMs = (int)round((hrtime(true)-$started)/1000000);
    if (!$lock) {
        tt_report_workload_log_busy($waitMs, $holder);
        // The app is healthy but intentionally limits concurrent report work.
        http_response_code(429);
        header('X-TT-Report-Busy: 1');
        header('Content-Type: application/json; charset=UTF-8');
        header_remove('ETag');
        header('Cache-Control: private, no-store');
        header('Retry-After: 3');
        echo json_encode(['ok'=>false,'error'=>'Another report or a backup batch is using the server. Please retry in a few seconds.']);
        exit;
    }
    register_shutdown_function(static function () use ($lock, $started, $waitMs): void {
        fclose($lock);
        $elapsedMs = (int)round((hrtime(true)-$started)/1000000);
        // Slow-only, bounded metadata; never log query parameters, session or book contents.
        if ($elapsedMs >= 2000) {
            error_log('TT_REPORT_WORKLOAD '.json_encode([
                'route'=>tt_report_workload_route(), 'elapsedMs'=>$elapsedMs, 'waitMs'=>$waitMs,
                'status'=>http_response_code(), 'peakBytes'=>memory_get_peak_usage(true)
            ]));
        }
    });
}
