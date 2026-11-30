<?php
declare(strict_types=1);
$target = getenv('TT_BACKUP_INVENTORY_ROOT') ?: '';
if (!preg_match('~^/home/[^/]+/domains/app\.transtradeinternational\.com/public_html$~D', $target)) {
    throw new RuntimeException('Unexpected inspection target.');
}
$dir = dirname($target).'/transtrade_private/backups/.office-transfer-data';
if (realpath($dir) !== $dir) throw new RuntimeException('Unsafe backup path.');
$load = static function(string $file, int $limit): array {
    if (is_link($file) || !is_file($file) || filesize($file) > $limit) throw new RuntimeException('Checkpoint metadata unavailable.');
    return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
};
$state = $load($dir.'/state.json', 65536);
$plan = $load($dir.'/build-plan.json', 16 * 1024 * 1024);
if (($state['state'] ?? null) !== 'failed' || ($state['errorCode'] ?? null) !== 'RuntimeException:backup_lib.php:1127'
    || !is_int($state['failedAt'] ?? null) || $state['failedAt'] < time() - 10800) {
    throw new RuntimeException('The office Data job has moved past the failed checkpoint.');
}
$file = $dir.'/build.zip';
if (is_link($file) || !is_file($file)) throw new RuntimeException('Unfinished ZIP unavailable.');
$stream = fopen($file, 'rb');
if (!$stream) throw new RuntimeException('Unfinished ZIP could not be opened.');
$limit = filesize($file);
$start = (int)$plan['zip']['offset'];
if ($start > $limit || $limit - $start > 4 * 1024 * 1024 + 65536) throw new RuntimeException('Unexpected partial archive length.');
$index = (int)$plan['index'];
$offset = (int)$plan['offset'];
$chunks = 0;
try {
    if (fseek($stream, $start) !== 0) throw new RuntimeException('Invalid checkpoint offset.');
    while (ftell($stream) < $limit) {
        $header = fread($stream, 30);
        if (strlen($header) !== 30 || substr($header, 0, 4) !== "PK\x03\x04") throw new RuntimeException('Unexpected partial ZIP header.');
        $part = unpack('x8/vmethod/x8/Vbytes/x4/vname/vextra', $header);
        if ($part['method'] !== 0 || $part['name'] > 60 || $part['extra'] !== 0) throw new RuntimeException('Unexpected partial ZIP entry.');
        $name = fread($stream, $part['name']);
        $expected = 'Encrypted/'.str_pad((string)($plan['counter'] + $chunks), 6, '0', STR_PAD_LEFT).'.bin';
        if ($name !== $expected || ftell($stream) + $part['bytes'] > $limit || fseek($stream, $part['bytes'], SEEK_CUR) !== 0) {
            throw new RuntimeException('Partial ZIP did not match checkpoint.');
        }
        $size = (int)$plan['files'][$index]['identity']['size'];
        $offset += min(1048576, $size - $offset);
        if ($offset >= $size) {
            $index++;
            $offset = 0;
        }
        $chunks++;
    }
} finally {
    fclose($stream);
}
$source = $plan['files'][$index] ?? null;
if (!$source || !str_starts_with($source['path'], dirname($target).'/transtrade_private/')) throw new RuntimeException('Unexpected source path.');
$expected = $source['identity'];
clearstatcache(true, $source['path']);
$current = is_file($source['path']) && !is_link($source['path']) ? stat($source['path']) : false;
$fields = [];
foreach (['dev','ino','size','mtime','ctime'] as $field) {
    if (!$current || $current[$field] !== $expected[$field]) $fields[] = $field;
}
$logical = $source['logical'][0] ?? '';
$staged = dirname($source['path']) === $dir && preg_match('/^build-source-[0-9]+$/D', basename($source['path'])) === 1;
$category = str_starts_with($logical,'System_Recovery/private/security-migrations/') ? 'historical-rollback'
    : (str_starts_with($logical,'System_Recovery/private/telegram-reports/') ? 'telegram-delivery' : 'other');
echo 'OFFICE_SOURCE_CHECKPOINT='.json_encode(['failedAt'=>$state['failedAt'],'staged'=>$staged,'fileIndex'=>$index,'offset'=>$offset,'chunksWritten'=>$chunks,'category'=>$category,'exists'=>(bool)$current,'changedFields'=>$fields], JSON_THROW_ON_ERROR).PHP_EOL;
