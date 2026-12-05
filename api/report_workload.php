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
    $lock = tt_report_workload_lock(2500);
    if (!$lock) {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        header_remove('ETag');
        header('Cache-Control: private, no-store');
        header('Retry-After: 3');
        echo json_encode(['ok'=>false,'error'=>'Another report or a backup batch is using the server. Please retry in a few seconds.']);
        exit;
    }
    register_shutdown_function(static function () use ($lock): void { fclose($lock); });
}
