<?php
declare(strict_types=1);
require_once __DIR__.'/api/report_workload.php';

// Deployment alone does not switch existing installations. Enable only after
// the CLI worker has been scheduled and observed running on the hosting account.
function tt_office_worker_control(?array $value = null): array {
    tt_backup_ensure_dirs();
    $path = tt_backup_dir().'/.office-worker.json';
    if (is_link($path)) throw new RuntimeException('Unsafe worker control.');
    if ($value === null) {
        if (!is_file($path)) return [];
        return json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    }
    $temp = tempnam(tt_backup_dir(), '.worker-');
    if ($temp === false) throw new RuntimeException('Cannot stage worker control.');
    try {
        chmod($temp, 0600);
        $raw = json_encode($value, JSON_THROW_ON_ERROR);
        if (file_put_contents($temp, $raw) !== strlen($raw) || !rename($temp, $path)) throw new RuntimeException('Cannot save worker control.');
    } finally { if (is_file($temp)) unlink($temp); }
    return $value;
}

function tt_office_worker_enabled(): bool {
    return (tt_office_worker_control()['enabled'] ?? false) === true;
}

function tt_office_worker_tick(string $password, int $seconds = 40): bool {
    // This global lock covers initialization, building AND verification. Other
    // archive jobs cannot overlap a worker. Never wait on a web request lock.
    $work = tt_backup_work_lock();
    if (!$work) return false;
    $previousScope = $GLOBALS['ttOfficeBackupScope'] ?? 'full';
    try {
        $control = tt_office_worker_control();
        $control['heartbeatAt'] = time();
        tt_office_worker_control($control);
        if (empty($control['enabled'])) return true;
        $deadline = microtime(true) + max(1, min(40, $seconds));
        foreach (['data', 'software'] as $scope) {
            $GLOBALS['ttOfficeBackupScope'] = $scope;
            $job = tt_office_job_lock(LOCK_EX);
            if (!$job) continue;
            try {
                $m = tt_office_job_read();
                if (($m['state'] ?? '') !== 'preparing' || empty($m['worker'])) continue;
                while (($m['state'] ?? '') === 'preparing' && microtime(true) < $deadline) {
                    // A report already in progress gets this time slice. The next
                    // worker tick resumes from the saved cursor.
                    $stage = (string)($m['stage'] ?? '');
                    $capacity = tt_report_workload_lock(0, $stage);
                    if (!$capacity) return true;
                    $stageStarted = hrtime(true);
                    try {
                        $m = match ($stage) {
                            'queued' => tt_office_job_generate($m, $password),
                            'building' => tt_office_job_build_step($m, $password, 4194304),
                            'verifying' => tt_office_job_verify_step($m, $password, 8),
                            default => throw new RuntimeException('Unexpected office backup stage.'),
                        };
                    } finally {
                        fclose($capacity);
                        $elapsedMs = (int)round((hrtime(true)-$stageStarted)/1000000);
                        if ($elapsedMs >= 5000) {
                            error_log('TT_BACKUP_WORKLOAD '.json_encode([
                                'scope'=>$scope,
                                'stage'=>in_array($stage,['queued','building','verifying'],true)?$stage:'unknown',
                                'elapsedMs'=>$elapsedMs,'peakBytes'=>memory_get_peak_usage(true)
                            ]));
                        }
                    }
                    if (($m['state'] ?? '') === 'preparing') usleep(2000000);
                }
                if (microtime(true) >= $deadline) break;
            } finally { flock($job, LOCK_UN); fclose($job); }
        }
        return true;
    } finally {
        $GLOBALS['ttOfficeBackupScope'] = $previousScope;
        flock($work, LOCK_UN); fclose($work);
    }
}
