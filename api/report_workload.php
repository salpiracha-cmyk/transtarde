<?php
declare(strict_types=1);

/** One expensive report or backup batch per application installation. */
function tt_report_workload_lock(int $waitMilliseconds = 0) {
    if (!is_dir(TT_DATA_DIR)) tt_ensure_data_dir();
    $path = TT_DATA_DIR.'/.report-workload.lock';
    if (is_link($path)) throw new RuntimeException('Unsafe report workload lock.');
    $lock = @fopen($path, 'c+b');
    if (!$lock) throw new RuntimeException('Report workload lock is unavailable.');
    $deadline = hrtime(true) + $waitMilliseconds * 1000000;
    do {
        if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) return $lock;
        if (!$wouldBlock || hrtime(true) >= $deadline) break;
        usleep(50000);
    } while (true);
    fclose($lock);
    return null;
}

/** Retain the admission lock through JSON encoding and response completion. */
function tt_require_report_capacity(): void {
    if (session_status()===PHP_SESSION_ACTIVE) tt_release_read_session();
    $started = hrtime(true);
    $lock = tt_report_workload_lock(2500);
    $waitMs = (int)round((hrtime(true)-$started)/1000000);
    if (!$lock) {
        http_response_code(503);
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
            $route = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
            if (!preg_match('/^[a-zA-Z0-9_.-]{1,80}$/D', $route)) $route = 'unknown';
            error_log('TT_REPORT_WORKLOAD '.json_encode([
                'route'=>$route, 'elapsedMs'=>$elapsedMs, 'waitMs'=>$waitMs,
                'status'=>http_response_code(), 'peakBytes'=>memory_get_peak_usage(true)
            ]));
        }
    });
}
