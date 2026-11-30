<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/backup_lib.php';

function tt_permissions_history_restore(string $path, string $password, ?string $output = null): array {
    $before = tt_backup_build_identity($path);
    $zip = new TT_SimpleZipReader($path, TT_BACKUP_MAX_ARCHIVE_BYTES);
    try {
        $manifest = json_decode((string)$zip->get('backup-manifest.json'), true, 64, JSON_THROW_ON_ERROR);
        $encryption = $manifest['encryption'] ?? [];
        $salt = base64_decode((string)($encryption['salt'] ?? ''), true);
        $entries = $manifest['encryptedEntries'] ?? null;
        if (($manifest['application'] ?? '') !== 'Transtrade' || ($manifest['type'] ?? '') !== 'permissions_migration_history'
            || ($manifest['scope'] ?? '') !== 'permissions-history' || ($manifest['schema'] ?? 0) !== TT_BACKUP_SCHEMA
            || ($encryption['algorithm'] ?? '') !== 'AES-256-GCM' || ($encryption['kdf'] ?? '') !== 'PBKDF2-HMAC-SHA256'
            || ($encryption['iterations'] ?? 0) !== 200000 || $salt === false || strlen($salt) !== 16
            || !is_array($entries) || !$entries || count($entries) !== ($manifest['recoveryFileCount'] ?? 0)) {
            throw new InvalidArgumentException('Choose a verified permissions migration history ZIP.');
        }
        $key = tt_backup_derive_key($password, $salt, 200000);
        $sizes = [];
        foreach ($entries as $logical => $entry) {
            $prefix = 'System_Recovery/private/';
            $rel = str_starts_with($logical, $prefix) ? substr($logical, strlen($prefix)) : '';
            if (!tt_backup_is_permissions_history($rel) || empty($entry['chunks'])) {
                throw new InvalidArgumentException('Invalid permissions history entry.');
            }
            $stream = $output === null ? fopen('php://temp/maxmemory:16777216','w+b') : fopen($output.'/'.basename($rel), 'x+b');
            if (!$stream) throw new RuntimeException('Could not stage permissions history recovery.');
            try {
                if ($output !== null) chmod($output.'/'.basename($rel), 0600);
                tt_backup_decrypt_entry($zip, $entry, $key, $stream);
                if (!fflush($stream) || !rewind($stream)) throw new RuntimeException('Could not read restored history.');
                $digest = hash_init('sha256');
                $size = hash_update_stream($digest, $stream);
                if ($size !== $entry['size'] || !hash_equals($entry['sha256'], hash_final($digest))) {
                    throw new RuntimeException('Restored history failed its integrity check.');
                }
                $sizes[$rel] = $size;
            } finally { fclose($stream); }
        }
        if (tt_backup_build_identity($path) !== $before) throw new RuntimeException('The history ZIP changed during recovery.');
        return $sizes;
    } finally { $zip->close(); }
}

function tt_permissions_history_create(string $password): array {
    $lock = tt_backup_work_lock();
    if (!$lock) throw new RuntimeException('An archive job is active.');
    $previousUmask = umask(0077);
    try {
        foreach (['.office-transfer', '.office-transfer-data', '.office-transfer-software'] as $scope) {
            $state = tt_backup_dir().'/'.$scope.'/state.json';
            if (!is_link($state) && is_file($state)) {
                $job = json_decode((string)file_get_contents($state), true, 32, JSON_THROW_ON_ERROR);
                if (($job['state'] ?? '') === 'preparing') throw new RuntimeException('An office backup is in progress.');
            }
        }
        $private = realpath(TT_DATA_DIR);
        if ($private === false || is_link(TT_DATA_DIR)) throw new RuntimeException('Private storage is unavailable.');
        $sourceDir = $private.'/security-migrations';
        if (realpath($sourceDir) !== $sourceDir || is_link($sourceDir) || !is_dir($sourceDir)) {
            throw new RuntimeException('The permissions history folder is unavailable.');
        }
        $files = $identities = [];
        foreach (new DirectoryIterator($sourceDir) as $file) {
            $rel = 'security-migrations/'.$file->getFilename();
            if (!tt_backup_is_permissions_history($rel) || !$file->isFile() || $file->isLink()) continue;
            $files[$rel] = $file->getPathname();
            $identities[$rel] = tt_backup_build_identity($files[$rel]);
        }
        if (!$files) throw new RuntimeException('No eligible permissions history is available.');
        ksort($files);
        $folder = tt_backup_permissions_history_path();
        if ($folder === null || (!is_dir($folder) && !mkdir($folder, 0700)) || realpath($folder) !== $folder || is_link($folder)) {
            throw new RuntimeException('The private archive folder is unavailable.');
        }
        $archive = $folder.'/permissions-migration-history.zip';
        $receipt = $folder.'/verified.json';
        if (file_exists($archive) || is_link($archive) || is_link($receipt) || file_exists($folder.'/offsite.sha256')) {
            throw new RuntimeException('Existing permissions history archive is held for reuse.');
        }
        tt_backup_build_init($folder, 'permissions-history', static fn() => [[], [], $files, [], []]);
        do {
            $candidate = tt_backup_build_step($folder, $password, 4194304);
            if ($candidate === null) usleep(2000000);
        } while ($candidate === null);
        $verifiedIdentity = tt_backup_build_identity($candidate);
        $restored = tt_permissions_history_restore($candidate, $password);
        if (count($restored) !== count($files)) throw new RuntimeException('Incomplete history restore.');
        foreach ($files as $rel => $path) {
            if (($restored[$rel] ?? -1) !== $identities[$rel]['size'] || tt_backup_build_identity($path) !== $identities[$rel]) {
                throw new RuntimeException('The original history changed before verification finished.');
            }
        }
        $sha = hash_file('sha256', $candidate);
        if ($sha === false || tt_backup_build_identity($candidate) !== $verifiedIdentity
            || !chmod($candidate, 0600) || !rename($candidate, $archive)) {
            throw new RuntimeException('Could not publish the verified history archive.');
        }
        $record = ['sha256' => $sha, 'archive' => tt_backup_build_identity($archive), 'sources' => $identities];
        $tmp = tempnam($folder, '.receipt-');
        if ($tmp === false) throw new RuntimeException('Could not stage the history receipt.');
        try {
            $bytes = json_encode($record, JSON_THROW_ON_ERROR);
            if (!chmod($tmp, 0600) || file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $receipt)) {
                throw new RuntimeException('Could not save the history receipt.');
            }
        } finally { if (is_file($tmp)) unlink($tmp); }
        unlink($folder.'/build-plan.json');
        return ['restoredAndVerified' => count($restored), 'sourceBytes' => array_sum($restored),
            'archiveBytes' => $record['archive']['size'], 'sha256' => $sha];
    } finally { umask($previousUmask); fclose($lock); }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

try {
    $action = $argv[1] ?? '';
    if ($action === 'create' && count($argv) === 2) {
        require dirname(__DIR__).'/auth_store.php';
        require dirname(__DIR__).'/office_backup_auth.php';
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $password = tt_backup_password_get();
        if ($password === null) throw new RuntimeException('The managed backup password is unavailable.');
        $result = tt_permissions_history_create($password);
    } elseif ($action === 'recover' && count($argv) === 4) {
        $password = rtrim((string)fgets(STDIN, 1024), "\r\n");
        $parent = realpath(dirname($argv[3]));
        $name = basename($argv[3]);
        if ($parent === false || $name === '' || $name === '.' || $name === '..' || $name === '/') {
            throw new InvalidArgumentException('Use a new recovery folder with an existing parent.');
        }
        $output = $parent.'/'.$name;
        $stage = $parent.'/.permissions-history-recovery-'.bin2hex(random_bytes(8));
        if (file_exists($output) || is_link($output) || !mkdir($stage, 0700)) {
            throw new RuntimeException('Could not reserve a new recovery folder.');
        }
        try {
            $restored = tt_permissions_history_restore($argv[2], $password, $stage);
            if (file_exists($output) || is_link($output) || !rename($stage, $output)) throw new RuntimeException('Could not publish history recovery.');
            $result = ['restoredAndVerified' => count($restored)];
        } finally {
            if (is_dir($stage)) {
                foreach (new DirectoryIterator($stage) as $file) if (!$file->isDot()) unlink($file->getPathname());
                rmdir($stage);
            }
        }
    } else {
        throw new InvalidArgumentException('Use create on the host or recover <ZIP> <new-folder> with the backup password on stdin.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
