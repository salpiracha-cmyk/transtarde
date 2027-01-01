<?php
declare(strict_types=1);
require_once __DIR__.'/report_workload.php';
require_once __DIR__.'/fi_credit_advice_link.php';
require_once __DIR__.'/contract_save_patch.php';
require_once __DIR__.'/operations_policy.php';
require_once __DIR__.'/operations_read_policy.php';
require_once __DIR__.'/commodity_weights_core.php';
require_once __DIR__.'/exmill_corn_core.php';
require_once __DIR__.'/local_sales_posting_core.php';
require_once __DIR__.'/pohanch_receipt_core.php';
require_once __DIR__.'/native_loading_handoff.php';

require dirname(__DIR__) . '/auth_store.php';
require dirname(__DIR__) . '/backup_lib.php';
require_once dirname(__DIR__) . '/inventory_reconciliation.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Keep the upload limit unchanged. The stored Exports root also contains legacy artwork
// which is sent to the browser by reference and restored only after a request is accepted.
function operations_restore_write_artwork(string $key,string $value,array $values): string {
    $limit=($key==='transtrade_export_v3_operational'?32:16)*1024*1024;
    if(str_contains($value,TT_INV_ARTWORK_URL))$value=tt_inv_restore_artwork($value,tt_inv_public_values($values)['values'],$limit);
    if(strlen($value)>$limit)throw new InvalidArgumentException('Saved artwork makes the shared workspace too large to update.');
    return $value;
}

function operations_bag_order_read(array $user,array $values): array {
    if (($_GET['bag_orders']??'')!=='1' || !tt_user_can_module_action($user,'Mill','newbags','View')) return [];
    require_once __DIR__.'/bag_inventory_core.php';
    $rows=[];
    foreach (bti_bag_order_catalog($values) as $row) {
        if (!isset($row['entity'])||!in_array($row['entity'],['TTI','BRM'],true)||($row['sourceKind']??'')==='OTHER_EXPORTER') continue;
        if (!tt_user_business_entity($user,$row['entity'])||!os_location($user,(string)($row['millName']??$row['mill']??''))) continue;
        $rows[]=$row;
    }
    return ['issuedBagOrders'=>json_decode(tt_inv_artwork_json(tt_inv_json($rows)),true,512,JSON_THROW_ON_ERROR)];
}

function operations_respond(array $data, int $status = 200,bool $productionSaved=false): never {
    operations_social_after_save($data,$status,$productionSaved);
    if(($_GET['asset_refs']??'')==='1'){
        if(isset($data['values']))foreach($data['values']as$key=>$json)if(is_string($json))$data['values'][$key]=tt_inv_artwork_json($json);
        if(isset($data['value'])&&is_string($data['value']))$data['value']=tt_inv_artwork_json($data['value']);
    }
    http_response_code($status);
    $body=json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    header('Vary: Accept-Encoding');
    // Keep the exact shared-state contract; reduce only its transfer size.
    $accept=(string)($_SERVER['HTTP_ACCEPT_ENCODING']??'');
    if(function_exists('gzencode')&&!ini_get('zlib.output_compression')&&
       preg_match('/(?:^|,)\\s*gzip(?:\\s*;\\s*q=([0-9.]+))?\\s*(?:,|$)/i',$accept,$match)&&
       (!isset($match[1])||(float)$match[1]>0)){
        $compressed=gzencode($body,6);
        if($compressed!==false&&strlen($compressed)<strlen($body)){
            header('Content-Encoding: gzip');$body=$compressed;
        }
    }
    echo $body;
    exit;
}

function operations_labour_posting(string $key,string $before,string $after,array $actor): array {
    if($key!=='tt38labourbills'||$before===$after)return [];
    require_once __DIR__.'/mill_labour_posting.php';
    $results=ml_post_appended_labour($before,$after,$actor);
    return $results?['labourPostings'=>$results]:[];
}

/** Save acknowledgements have the same visibility boundary as operational GETs. */
function operations_related(array $values,array $meta,array $actor,array $keys): array {
    if(!$keys)return [];
    $visible=os_project($actor,$values,$meta);$values=$visible['values'];$meta=$visible['meta'];
    $out=[];foreach($keys as $key)if(isset($values[$key]))$out[$key]=['value'=>(string)$values[$key],'version'=>$meta[$key]['version']??null];return $out;
}
/** The load is already durable. A bookkeeping failure must never invite a second stock entry. */
function operations_local_sales_postings(string $key,string $before,string $after,array $user): array {
    if($key==='tt35exportersale'){
        require_once __DIR__.'/fellow_dispatch_recognition.php';
        try{return ['fellowDispatchPostings'=>fd_auto_recognize($before,$after,$user)];}
        catch(Throwable $error){error_log('Fellow dispatch accounting after physical save: '.$error->getMessage());return ['fellowDispatchPostingPending'=>true];}
    }
    if($key!=='tt35localsales')return [];
    $old=array_column(tt_inv_rows([$key=>$before?:'[]'],$key),null,'id');
    $ids=[];
    foreach(tt_inv_rows([$key=>$after],$key) as $sale){
        $id=(string)($sale['id']??'');
        if($id===''||($old[$id]??null)===$sale)continue;
        foreach((array)($sale['loads']??[]) as $load){
            if(empty($load['autoRecognitionRequested']))continue;
            $ids[]=$id;
            break;
        }
    }
    try{return ['localSalesPostings'=>ls_auto_recognize($ids,$user)];}
    catch(Throwable $error){
        error_log('Local Sale posting after saved dispatch: '.$error->getMessage());
        return ['localSalesPostingPending'=>true];
    }
}
function operations_public_value(string $key,string $value,array $actor=[],array $context=[]): string {
    $context[$key]=$value;$visible=os_project($actor,$context);
    if(!array_key_exists($key,$visible['values']))throw new DomainException('This source has no public operational representation.');
    return (string)$visible['values'][$key];
}

function operations_social_after_save(array $data, int $status,bool $productionSaved=false): void {
    if($status>=300||empty($data['ok'])||($_SERVER['REQUEST_METHOD']??'GET')!=='POST'||!isset($data['revision']))return;
    // Intermediate wizard saves must not launch a full social-report scan.
    // Keep the durable audit and let normal issued/started events dispatch.
    if(isset($data['contractReceipt']['auditId'])&&is_string($data['value']??null)){
        $root=json_decode($data['value'],true);
        foreach((array)($root['audits']??[]) as $audit){
            if(($audit['id']??null)!==$data['contractReceipt']['auditId'])continue;
            if(($audit['area']??'')==='Sales Contract'&&($audit['action']??'')==='Draft updated')return;
            break;
        }
    }
    if(!is_file(TT_DATA_DIR.'/telegram-dispatch.json')&&!is_file(TT_DATA_DIR.'/discord-alerts.json'))return;
    if(!function_exists('fastcgi_finish_request')&&!function_exists('litespeed_finish_request'))return;
    register_shutdown_function(static function()use($productionSaved): void {
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();
        elseif(function_exists('litespeed_finish_request'))litespeed_finish_request();
        try {
            require_once __DIR__.'/telegram_dispatch_core.php';
            if(!empty(tt_social_dispatch_all(discordFirst:$productionSaved)['errors']))error_log('Social media background delivery requires retry.');
        } catch(Throwable) { error_log('Social media background delivery requires retry.'); }
    });
}


function operations_key_allowed(string $key): bool {
    return $key === 'transtrade_export_v3_operational'
        || (bool)preg_match('/^tt[0-9]{2}[a-z0-9_]{2,60}$/', $key);
}

function operations_validate_exmill_completion(string $instructionsJson, string $loadsJson): void {
    $instructions=json_decode($instructionsJson,true);$loads=json_decode($loadsJson,true);
    if(!is_array($instructions))throw new InvalidArgumentException('Invalid Ex-Mill instructions.');
    if(!is_array($loads))$loads=[];
    foreach($instructions as $instruction){
        if(!is_array($instruction)||empty($instruction['loadingComplete']))continue;
        $expected=(int)($instruction['totalContainers']??0);$matched=[];$numbers=[];
        foreach($loads as $load){
            if(!is_array($load)||(string)($load['instructionId']??'')!==(string)($instruction['id']??''))continue;
            if((string)($load['shipmentId']??'')!==(string)($instruction['shipmentId']??'')||(string)($load['contractRef']??'')!==(string)($instruction['contractRef']??'')||(string)($load['lotRef']??'')!==(string)($instruction['lotRef']??''))throw new InvalidArgumentException('Ex-Mill container identity does not match its Contract, Lot and Shipment.');
            if(empty($load['serverPosted'])||!preg_match('/^[A-Z]{4}[0-9]{6}-?[0-9]$/',(string)($load['container']??''))||trim((string)($load['truck']??''))===''||trim((string)($load['seal']??''))===''||(float)($load['kg']??0)<=0||(tt_exmill_bulk($instruction)?(float)($load['bags']??0)!==0.:(float)($load['bags']??0)<=0)||(string)($load['issue']??'')!=='OK')throw new InvalidArgumentException('Save complete details for every Ex-Mill container before Loading Complete.');
            $number=str_replace('-','',(string)$load['container']);if(isset($numbers[$number]))throw new InvalidArgumentException('Duplicate Ex-Mill container in this instruction.');$numbers[$number]=true;$matched[]=$load;
        }
        if($expected<1||count($matched)!==$expected||(string)($instruction['allocationStatus']??'')!=='LINKED'||empty($instruction['sourceSodaId'])||empty($instruction['localSodaId']))throw new InvalidArgumentException('Loading Complete requires every instructed container and the existing SODA link.');
    }
}

function operations_can_write(array $user, string $module, string $key=''): bool {
    if (($user['role'] ?? '') === 'Super Admin') return true;
    if(in_array($module,['Mill','Milling'],true)&&$key==='tt40instructionseen')return tt_user_can_module_action($user,'Mill','instructions','View')||tt_user_can_module_action($user,'Mill','export','View');
    $permissions = (array)($user['permissions'] ?? []);
    $permissionName = strcasecmp($module, 'Milling') === 0 ? 'Mill' : $module;
    $granted = $permissions[$permissionName] ?? [];
    if ($granted === 'all') return true;
    if (!is_array($granted)) return false;
    foreach (['Create','Edit'] as $action) if (in_array($action,$granted,true)) return true;
    foreach ($granted as $actions) if (is_array($actions) && (in_array('Create',$actions,true)||in_array('Edit',$actions,true))) return true;
    return false;
}

function operations_env(string $name): string {
    $constant = 'TT_' . $name;
    if (defined($constant)) return (string)constant($constant);
    $value = getenv($constant);
    return $value === false ? '' : $value;
}

function operations_db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $host = operations_env('DB_HOST');
    $name = operations_env('DB_NAME');
    $user = operations_env('DB_USER');
    $pass = operations_env('DB_PASS');
    if ($host === '' || $name === '' || $user === '') {
        throw new RuntimeException('MySQL is not configured.');
    }
    $pdo = new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return $pdo;
}

function operations_install(PDO $db): void {
    // Existing production reads must not execute DDL or acquire schema locks.
    try {
        foreach(['tt_operation_records','tt_operation_history','tt_export_documents'] as $table)$db->query('SELECT 1 FROM '.$table.' LIMIT 0');
        return;
    } catch(PDOException $e) {
        if($e->getCode()!=='42S02')throw $e;
    }
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS tt_operation_records (
        storage_key VARCHAR(96) NOT NULL PRIMARY KEY,
        payload LONGTEXT NOT NULL,
        version BIGINT UNSIGNED NOT NULL DEFAULT 1,
        updated_at DATETIME(6) NOT NULL,
        updated_by VARCHAR(160) NOT NULL,
        updated_by_user BIGINT NULL,
        updated_by_module VARCHAR(32) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS tt_operation_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        storage_key VARCHAR(96) NOT NULL,
        version BIGINT UNSIGNED NOT NULL,
        payload_sha256 CHAR(64) NOT NULL,
        updated_at DATETIME(6) NOT NULL,
        updated_by VARCHAR(160) NOT NULL,
        updated_by_user BIGINT NULL,
        updated_by_module VARCHAR(32) NOT NULL,
        INDEX idx_operation_history_key_version (storage_key, version),
        INDEX idx_operation_history_time (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS tt_export_documents (
        id CHAR(32) NOT NULL PRIMARY KEY,
        contract_ref VARCHAR(100) NOT NULL,
        lot_ref VARCHAR(100) NOT NULL DEFAULT '',
        category VARCHAR(64) NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        stored_name VARCHAR(80) NOT NULL UNIQUE,
        mime_type VARCHAR(100) NOT NULL,
        file_size BIGINT UNSIGNED NOT NULL,
        uploaded_at DATETIME(6) NOT NULL,
        uploaded_by VARCHAR(160) NOT NULL,
        uploaded_by_user BIGINT NULL,
        deleted_at DATETIME(6) NULL,
        INDEX idx_export_documents_lot (contract_ref, lot_ref, category),
        INDEX idx_export_documents_uploaded (uploaded_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        // Production may intentionally revoke CREATE after operations_schema.sql is run.
        $db->query('SELECT storage_key FROM tt_operation_records LIMIT 1');
        $db->query('SELECT storage_key FROM tt_operation_history LIMIT 1');
        $db->query('SELECT id FROM tt_export_documents LIMIT 1');
    }
}

/** A validator is bound to the authenticated actor, source versions and projection code. */
function operations_read_tag(array $user,mixed $source): string {
    $auth=TT_DATA_DIR.'/auth.json';
    return '"'.hash('sha256',json_encode([$user,$source,hash_file('sha256',__FILE__),hash_file('sha256',__DIR__.'/operations_scope.php'),is_file($auth)?hash_file('sha256',$auth):null],JSON_THROW_ON_ERROR)).'"';
}
function operations_not_modified(string $tag): bool {
    header('ETag: '.$tag);
    return trim((string)($_SERVER['HTTP_IF_NONE_MATCH']??''))===$tag;
}

function operations_list_by_identity(array $rows, string $identity): array {
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $key = (string)($row[$identity] ?? '');
        if ($key === '') $key = hash('sha256', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $out[$key] = $row;
    }
    return $out;
}

function operations_union_rows(array $current, array $incoming, array $identities): array {
    $identity = '';
    foreach ($identities as $candidate) {
        foreach (array_merge($current, $incoming) as $row) {
            if (is_array($row) && isset($row[$candidate]) && (string)$row[$candidate] !== '') {
                $identity = $candidate;
                break 2;
            }
        }
    }
    if ($identity === '') {
        $seen = [];
        foreach (array_merge($current, $incoming) as $row) {
            $hash = hash('sha256', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $seen[$hash] = $row;
        }
        return array_values($seen);
    }
    return array_values(array_replace(
        operations_list_by_identity($current, $identity),
        operations_list_by_identity($incoming, $identity)
    ));
}

function operations_mill_actual_key(array $row): string {
    foreach (['number', 'container', 'containerNo', 'id'] as $field) {
        $value = trim((string)($row[$field] ?? ''));
        if ($value === '') continue;
        if ($field !== 'id') $value = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value));
        if ($value !== '') return $value;
    }
    return hash('sha256', json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function operations_mill_actual_complete_score(array $row): int {
    $score = 0;
    foreach (['number', 'container', 'containerNo', 'seal', 'bags', 'netKg', 'documentNetKg', 'millNetKg', 'weight', 'kg'] as $field) {
        $value = $row[$field] ?? null;
        if (is_numeric($value) ? (float)$value > 0 : trim((string)$value) !== '') $score++;
    }
    if (!empty($row['contributions']) && is_array($row['contributions'])) $score += count($row['contributions']);
    return $score;
}

function operations_merge_mill_actuals(array $current, array $incoming): array {
    $merged = [];
    foreach (array_merge($current, $incoming) as $row) {
        if (!is_array($row)) continue;
        $key = operations_mill_actual_key($row);
        $rowScore = operations_mill_actual_complete_score($row);
        if (!isset($merged[$key])) {
            $merged[$key] = $row;
            continue;
        }
        $existing = $merged[$key];
        $preferIncoming = $rowScore >= operations_mill_actual_complete_score($existing);
        $base = $preferIncoming ? $existing : $row;
        $overlay = $preferIncoming ? $row : $existing;
        foreach ($overlay as $field => $value) {
            if (is_array($value)) {
                if (!empty($value)) $base[$field] = $value;
                continue;
            }
            if (is_numeric($value)) {
                if ((float)$value != 0.0 || !isset($base[$field])) $base[$field] = $value;
                continue;
            }
            if (trim((string)$value) !== '' || !isset($base[$field])) $base[$field] = $value;
        }
        if (empty($base['number'])) $base['number'] = $base['container'] ?? $base['containerNo'] ?? '';
        if (empty($base['netKg'])) $base['netKg'] = $base['documentNetKg'] ?? $base['millNetKg'] ?? $base['weight'] ?? $base['kg'] ?? 0;
        $merged[$key] = $base;
    }
    return array_values($merged);
}

function operations_export_reset_marker(): string {
    return '';
}

function operations_reset_export_payload(string $json): array {
    // Historical cleanup is permanently disabled. Operational records may only
    // be removed through an explicit, record-scoped deletion workflow.
    return [$json, false];
    $root = json_decode($json, true);
    if (!is_array($root)) return [$json, false];
    $settings = (array)($root['settings'] ?? []);
    if (($settings['exportOperationalReset'] ?? '') === operations_export_reset_marker()) return [$json, false];
    foreach (['customers', 'suppliers', 'fi', 'contracts', 'shipments', 'accountsReceipts', 'alerts', 'deletedShipments'] as $key) $root[$key] = [];
    $root['millSync'] = ['newExportBags'=>[], 'productionInstructions'=>[], 'exportLoading'=>[]];
    $root['audits'] = [[
        'id'=>'AUD-EXPORT-RESET-20260914',
        'at'=>gmdate('c'),
        'user'=>'System',
        'area'=>'Exports',
        'action'=>'Operational data reset approved by Super Admin',
        'detail'=>'All user-entered and bulk-test Export operational data cleared. Module code, users, permissions, settings and shared master definitions preserved.'
    ]];
    $settings['exportOperationalReset'] = operations_export_reset_marker();
    $root['settings'] = $settings;
    return [json_encode($root, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), true];
}

function operations_reset_export_documents(?PDO $db = null): void {
    $base = rtrim((string)TT_DATA_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'export_documents';
    $stored = [];
    if ($db instanceof PDO) {
        try {
            $rows = $db->query('SELECT stored_name FROM tt_export_documents WHERE deleted_at IS NULL')->fetchAll();
            foreach ($rows as $row) $stored[] = basename((string)($row['stored_name'] ?? ''));
            $db->exec('UPDATE tt_export_documents SET deleted_at=UTC_TIMESTAMP(6) WHERE deleted_at IS NULL');
        } catch (Throwable $e) {
            error_log('Export document reset DB cleanup: ' . $e->getMessage());
        }
    }
    $index = $base . DIRECTORY_SEPARATOR . 'index.json';
    if (is_file($index)) {
        $rows = json_decode((string)file_get_contents($index), true);
        if (is_array($rows)) {
            foreach ($rows as &$row) {
                if (!is_array($row) || !empty($row['deleted_at'])) continue;
                $stored[] = basename((string)($row['stored_name'] ?? ''));
                $row['deleted_at'] = gmdate('c');
            }
            unset($row);
            file_put_contents($index, json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
        }
    }
    foreach (array_unique(array_filter($stored)) as $name) {
        $path = $base . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) && !@unlink($path)) error_log('Export reset could not remove protected file ' . $name);
    }
}

function operations_apply_export_reset_file(string $path, array $user): void {
    return;
    if (!is_file($path)) return;
    $preview = json_decode((string)file_get_contents($path), true);
    $old = is_array($preview) ? (string)($preview['values']['transtrade_export_v3_operational'] ?? '') : '';
    [, $needed] = operations_reset_export_payload($old);
    if (!$needed) return;
    tt_maybe_auto_backup();
    $handle = fopen($path, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) throw new RuntimeException('Shared operational storage is unavailable.');
    $changed = false;
    try {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $store = $raw ? json_decode($raw, true) : null;
        if (!is_array($store)) $store = ['revision'=>0, 'values'=>[], 'meta'=>[]];
        [$value, $changed] = operations_reset_export_payload((string)($store['values']['transtrade_export_v3_operational'] ?? ''));
        if ($changed) {
            $key = 'transtrade_export_v3_operational';
            $store['values'][$key] = $value;
            $store['revision'] = (int)($store['revision'] ?? 0) + 1;
            $version = (int)($store['meta'][$key]['version'] ?? 0) + 1;
            $store['meta'][$key] = ['version'=>$version, 'updatedAt'=>gmdate('c'), 'updatedBy'=>'System reset approved by Super Admin', 'userId'=>(int)($user['id'] ?? 0), 'module'=>'Exports'];
            rewind($handle);
            if (!ftruncate($handle, 0)) throw new RuntimeException('Shared operational storage could not be reset.');
            if (fwrite($handle, json_encode($store, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('Shared operational storage could not be reset.');
            fflush($handle);
        }
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    if ($changed) operations_reset_export_documents();
}

function operations_apply_export_reset_db(PDO $db, array $user): void {
    return;
    $db->beginTransaction();
    $changed = false;
    try {
        $select = $db->prepare('SELECT payload, version FROM tt_operation_records WHERE storage_key=? FOR UPDATE');
        $select->execute(['transtrade_export_v3_operational']);
        $row = $select->fetch();
        if ($row) {
            [$value, $changed] = operations_reset_export_payload((string)$row['payload']);
            if ($changed) {
                tt_maybe_auto_backup();
                $version = (int)$row['version'] + 1;
                $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
                $update = $db->prepare('UPDATE tt_operation_records SET payload=?,version=?,updated_at=?,updated_by=?,updated_by_user=?,updated_by_module=? WHERE storage_key=?');
                $update->execute([$value, $version, $now, 'System reset approved by Super Admin', (int)($user['id'] ?? 0), 'Exports', 'transtrade_export_v3_operational']);
                $history = $db->prepare('INSERT INTO tt_operation_history (storage_key,version,payload_sha256,updated_at,updated_by,updated_by_user,updated_by_module) VALUES (?,?,?,?,?,?,?)');
                $history->execute(['transtrade_export_v3_operational', $version, hash('sha256', $value), $now, 'System reset approved by Super Admin', (int)($user['id'] ?? 0), 'Exports']);
            }
        }
        $db->commit();
    if($key==='transtrade_export_v3_operational')try{tt_receipt_invoice_sync();}catch(Throwable $linkError){error_log('Invoice narration link: '.$linkError->getMessage());}
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if ($changed) operations_reset_export_documents($db);
}

function operations_validate_lot_reopening(string $oldJson, string $incomingJson, array $user, string $sourceModule): void {
    if (!in_array($sourceModule, ['Exports', 'Super Admin'], true) || $oldJson === '') return;
    $old = json_decode($oldJson, true); $next = json_decode($incomingJson, true);
    $lots = []; foreach (($old['shipments'] ?? []) as $lot) if (($lot['kind'] ?? '') === 'lot' && !empty($lot['completed'])) $lots[(string)($lot['id'] ?? '')] = $lot;
    foreach (($next['shipments'] ?? []) as $lot) {
        if (!isset($lots[(string)($lot['id'] ?? '')]) || !empty($lot['completed'])) continue;
        if (!in_array(($user['role'] ?? ''),['Super Admin','Director'],true)) operations_respond(['ok'=>false,'error'=>'Only Directors or Super Admin can reopen a completed lot.'],403);
        if (trim((string)($lot['reopenReason'] ?? '')) === '' || ($lot['reopenedAt'] ?? '') === ($lots[(string)$lot['id']]['reopenedAt'] ?? '')) operations_respond(['ok'=>false,'error'=>'A new reopening reason and recorded action are required.'],422);
    }
}

/** A cached bridge may omit newer server events, but cannot add or alter one. */
function operations_history_subset(array $saved,mixed $incoming): bool {
    if (!is_array($incoming)) return false;
    $identities=['id','receiptNo','reference'];$indexed=[];$unkeyed=[];
    $identity=static function(array $row) use($identities): string {
        foreach($identities as $field)if(isset($row[$field])&&(is_string($row[$field])||is_int($row[$field]))&&(string)$row[$field]!=='')return $field.':'.(string)$row[$field];
        return '';
    };
    foreach($saved as $row){if(!is_array($row)){$unkeyed[]=$row;continue;}$id=$identity($row);if($id==='')$unkeyed[]=$row;else $indexed[$id][]=$row;}
    foreach($incoming as $row){$id=is_array($row)?$identity($row):'';$matches=$id===''?$unkeyed:($indexed[$id]??[]);$found=false;
        foreach($matches as $prior)if(operations_same_value($prior,$row)){$found=true;break;}
        if(!$found)return false;
    }
    return true;
}

/** Derived HS autofill runs after the contract write has passed its permissions. */
function operations_sync_contract_hs_codes(array $current,array $merged): array {
    $previous=operations_list_by_identity((array)($current['contracts']??[]),'id');
    $contracts=operations_list_by_identity((array)($merged['contracts']??[]),'ref');
    $shipments=operations_list_by_identity((array)($current['shipments']??[]),'id');
    $key=static fn($code)=>str_replace('.','',trim((string)$code));
    foreach($merged['shipments']??[] as $index=>$shipment){
        $contract=$contracts[(string)($shipment['contractRef']??'')]??null;
        if(!$contract||!is_array($shipment['customs']??null))continue;
        $code=trim((string)($contract['hsCode']??''));
        $prior=$previous[(string)($contract['id']??'')]??null;
        $customs=$shipment['customs'];
        if($prior&&$key($prior['hsCode']??'')!==$key($code)){
            $customs['hsCode']=$code;
            $customs['hsCodeContractSource']=$code;
        }elseif($code!==''&&$key($shipments[(string)($shipment['id']??'')]['customs']['hsCode']??'')!==$key($customs['hsCode']??'')){
            // A manual Customs edit is valid until the next contract-code change.
            $customs['hsCodeContractSource']=$code;
        }
        $merged['shipments'][$index]['customs']=$customs;
    }
    return $merged;
}

function operations_merge_export(string $currentJson, string $incomingJson, string $sourceModule, array $actor = [],array $replacedBagPos=[]): string {
    $current = json_decode($currentJson, true);
    $incoming = json_decode($incomingJson, true);
    if (in_array($sourceModule, ['Accounts','Mill','Milling'], true) && (!is_array($current) || !isset($current['contracts'], $current['shipments']) || !is_array($current['contracts']) || !is_array($current['shipments']))) throw new DomainException('Exports must initialize its records before another module can add updates.');
    if (!is_array($current)) {
        if (!is_array($incoming)) return $incomingJson;
        elq_validate_new_shipments([], $incoming);
        elq_sync_processes($incoming);
        return json_encode($incoming, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    if (!is_array($incoming)) return $currentJson;
    $applyTombstones = static function (array $merged) use ($current, $incoming, $sourceModule, $actor): array {
        $authoritative = strcasecmp($sourceModule, 'Exports') === 0 || strcasecmp($sourceModule, 'Super Admin') === 0;
        // Omission is not deletion. Retain immutable, identity-based cancellation
        // markers so old browser copies cannot resurrect a cancelled contract,
        // while a new contract may legitimately reuse its released reference.
        $cancellations = (array)($current['cancelledContracts'] ?? []);
        $known = operations_list_by_identity($cancellations, 'id');
        foreach ($authoritative ? (array)($incoming['cancelledContracts'] ?? []) : [] as $marker) {
            if (!is_array($marker)) throw new DomainException('Invalid contract cancellation.');
            $id = (string)($marker['id'] ?? '');
            if (isset($known[$id])) {
                if (!operations_same_value($known[$id], $marker)) throw new DomainException('Contract cancellation history cannot be changed.');
                continue;
            }
            $contractId = (string)($marker['contractId'] ?? '');
            $contracts = operations_list_by_identity((array)($current['contracts'] ?? []), 'id');
            $contract = $contracts[$contractId] ?? null;
            if ($id === '' || !$contract || (string)($marker['contractRef'] ?? '') !== (string)($contract['ref'] ?? '') || trim((string)($marker['reason'] ?? '')) === '' || !strtotime((string)($marker['cancelledAt'] ?? ''))) throw new DomainException('Cancellation requires a saved contract, date and reason.');
            if ($actor && !tt_user_business_entity($actor, (string)($contract['seller'] ?? 'TTI'), 'View')) throw new DomainException('This contract is outside your company access.');
            if ($actor && (string)($marker['cancelledBy'] ?? '') !== (string)($actor['full_name'] ?? $actor['username'] ?? 'User')) throw new DomainException('The cancellation actor must match the signed-in user.');
            $ref = (string)$contract['ref'];$processIds = [];
            foreach (array_merge((array)($current['shipments'] ?? []), (array)($incoming['shipments'] ?? [])) as $shipment) {
                if (!is_array($shipment) || ($shipment['contractRef'] ?? '') !== $ref) continue;
                if (($shipment['kind'] ?? '') === 'lot' || !empty($shipment['bagOrders']) || !empty($shipment['production']['sentToMill']) || !empty($shipment['loading']['lots']) || !empty($shipment['millActuals'])) throw new DomainException('Reverse or delete downstream shipment work before cancelling this contract.');
                $processIds[(string)($shipment['id'] ?? '')] = true;
            }
            foreach ((array)($current['accountsReceipts'] ?? []) as $receipt) if (is_array($receipt) && ($receipt['contractRef'] ?? '') === $ref) throw new DomainException('Review the linked Accounts receipts before cancelling this contract.');
            foreach ((array)($current['fi'] ?? []) as $fi) foreach ((array)($fi['allocations'] ?? []) as $allocation) if (is_array($allocation) && ($allocation['contractRef'] ?? '') === $ref) throw new DomainException('Reverse the linked FI allocations before cancelling this contract.');
            $submitted = array_values(array_unique(array_map('strval', (array)($marker['processIds'] ?? []))));
            $expected = array_keys($processIds);sort($submitted);sort($expected);
            if ($submitted !== $expected) throw new DomainException('The shipment list changed. Reload before cancelling this contract.');
            $known[$id] = $marker;$cancellations[] = $marker;
        }
        if ($cancellations || array_key_exists('cancelledContracts', $incoming)) $merged['cancelledContracts'] = $cancellations;
        $cancelledIds = [];$cancelledProcesses = [];
        foreach ($cancellations as $marker) {
            if (!is_array($marker)) continue;
            $cancelledIds[(string)($marker['contractId'] ?? '')] = true;
            foreach ((array)($marker['processIds'] ?? []) as $id) $cancelledProcesses[(string)$id] = true;
        }
        $merged['contracts'] = array_values(array_filter((array)($merged['contracts'] ?? []), static fn($row) => is_array($row) && !isset($cancelledIds[(string)($row['id'] ?? '')])));
        $merged['shipments'] = array_values(array_filter((array)($merged['shipments'] ?? []), static fn($row) => is_array($row) && !isset($cancelledProcesses[(string)($row['id'] ?? '')]) && !isset($cancelledProcesses[(string)($row['parentProcessId'] ?? '')])));
        $currentTombstones = (array)($current['deletedShipments'] ?? []);
        $incomingTombstones = (array)($incoming['deletedShipments'] ?? []);
        $tombstones = $authoritative
            ? operations_union_rows($currentTombstones, $incomingTombstones, ['id', 'contractRef'])
            : $currentTombstones;
        // A stale browser may still hold the deletion marker from before a
        // contract reference was legitimately reused. Restoration is a
        // permanent server decision: never let that browser reactivate the
        // marker by submitting an older copy without restoredAt.
        $restoredByRef = [];
        foreach ($currentTombstones as $row) {
            if (!is_array($row) || empty($row['restoredAt'])) continue;
            $ref = trim((string)($row['contractRef'] ?? ''));
            if ($ref !== '' && empty($row['processId'])) $restoredByRef[$ref] = $row;
        }
        foreach ($tombstones as &$row) {
            if (!is_array($row) || !empty($row['restoredAt'])) continue;
            $ref = trim((string)($row['contractRef'] ?? ''));
            if ($ref === '' || !empty($row['processId']) || !isset($restoredByRef[$ref])) continue;
            $row['restoredAt'] = $restoredByRef[$ref]['restoredAt'];
            $row['restoredBy'] = $restoredByRef[$ref]['restoredBy'] ?? 'Server';
            $row['restoredReason'] = $restoredByRef[$ref]['restoredReason'] ?? 'Contract reference legitimately reused after deletion';
        }
        unset($row);
        // A deletion marker protects a deleted shipment from being resurrected by
        // an old browser. It must not permanently reserve the contract reference.
        // A genuinely recreated Sales Contract has both a live contract row and a
        // new creation audit after the deletion time, which an old browser cannot
        // manufacture. Retire only that stale marker and preserve its history.
        $liveContractRefs = [];
        foreach ((array)($merged['contracts'] ?? []) as $contract) {
            if (!is_array($contract)) continue;
            $ref = trim((string)($contract['ref'] ?? ''));
            if ($ref !== '') $liveContractRefs[$ref] = true;
        }
        $recreatedAt = [];
        foreach ($authoritative ? (array)($merged['audits'] ?? []) : [] as $audit) {
            if (!is_array($audit)) continue;
            $area = (string)($audit['area'] ?? '');
            $action = (string)($audit['action'] ?? '');
            if (!preg_match('/^Sales Contract(?: Import)?$/i', $area)) continue;
            if (!preg_match('/^(?:Created|Draft created after Buyer & Reference|Reviewed contract saved and workflow started)$/i', $action)) continue;
            $ref = trim((string)($audit['detail'] ?? ''));
            if ($ref === '' || !isset($liveContractRefs[$ref])) continue;
            $at = strtotime((string)($audit['at'] ?? '')) ?: 0;
            if ($at > (int)($recreatedAt[$ref] ?? 0)) $recreatedAt[$ref] = $at;
        }
        foreach ($tombstones as &$row) {
            if (!is_array($row) || !empty($row['restoredAt'])) continue;
            $ref = trim((string)($row['contractRef'] ?? ''));
            if ($ref === '' || !empty($row['processId']) || !isset($recreatedAt[$ref])) continue;
            $deletedAt = strtotime((string)($row['deletedAt'] ?? '')) ?: PHP_INT_MAX;
            if ($recreatedAt[$ref] <= $deletedAt) continue;
            $row['restoredAt'] = gmdate('c', $recreatedAt[$ref]);
            $row['restoredReason'] = 'Contract reference legitimately reused after deletion';
        }
        unset($row);
        $merged['deletedShipments'] = $tombstones;
        $ids = [];$refs = [];$qaRefs = [];
        foreach ($tombstones as $row) {
            if (!is_array($row) || !empty($row['restoredAt'])) continue;
            $id = (string)($row['processId'] ?? $row['id'] ?? '');
            $ref = (string)($row['contractRef'] ?? '');
            if ($id !== '') $ids[$id] = true;
            if ($ref !== '' && (empty($row['processId']) || !empty($row['qaCleanup']))) $refs[$ref] = true;
            if ($ref !== '' && !empty($row['qaCleanup'])) $qaRefs[$ref] = true;
        }
        $merged['shipments'] = array_values(array_filter((array)($merged['shipments'] ?? []), static function ($row) use ($ids, $refs): bool {
            if (!is_array($row)) return false;
            return !isset($ids[(string)($row['id'] ?? '')]) && !isset($ids[(string)($row['parentProcessId'] ?? '')]) && !isset($refs[(string)($row['contractRef'] ?? '')]);
        }));
        $merged['contracts'] = array_values(array_filter((array)($merged['contracts'] ?? []), static function ($row) use ($qaRefs): bool {
            return is_array($row) && !isset($qaRefs[(string)($row['ref'] ?? '')]);
        }));
        return $merged;
    };

    if (strcasecmp($sourceModule, 'Accounts') === 0) {
        // Canonical receipt posting uses export_receipts.php. No browser bridge
        // owns receipt or Export history mutations through this shared root.
        foreach (['accountsReceipts','alerts','audits'] as $field) {
            if (array_key_exists($field,$incoming) && !operations_history_subset((array)($current[$field] ?? []),$incoming[$field])) {
                throw new DomainException('Use the owning workflow to change receipt or Export history records.');
            }
        }
        return $currentJson;
    }

    if (strcasecmp($sourceModule, 'Mill') === 0 || strcasecmp($sourceModule, 'Milling') === 0) {
        $merged = $current;
        $currentShipments = operations_list_by_identity((array)($current['shipments'] ?? []), 'id');
        foreach ((array)($incoming['shipments'] ?? []) as $incomingShipment) {
            if (!is_array($incomingShipment)) continue;
            $id = (string)($incomingShipment['id'] ?? '');
            if ($id === '' || !isset($currentShipments[$id])) continue;
            $currentShipments[$id]['millActuals'] = operations_merge_mill_actuals(
                (array)($currentShipments[$id]['millActuals'] ?? []),
                (array)($incomingShipment['millActuals'] ?? [])
            );
        }
        $merged['shipments'] = array_values($currentShipments);
        // A Mill bridge submits physical facts, never trusted event records.
        // Existing identities are immutable. Browser observations use a narrow typed, attributed report;
        // derive trusted audit events from accepted physical facts below.
        foreach (['accountsReceipts','audits'] as $field) {
            if (array_key_exists($field,$incoming) && !operations_history_subset((array)($current[$field] ?? []),$incoming[$field])) {
                throw new DomainException('Milling cannot change receipt or Export audit records.');
            }
        }
        $savedAlerts=operations_list_by_identity((array)($current['alerts'] ?? []),'id');
        $observations=[];$contractRefs=[];
        foreach($currentShipments as $shipment)if(isset($shipment['contractRef']))$contractRefs[(string)$shipment['contractRef']]=true;
        foreach ((array)($incoming['alerts'] ?? []) as $alert) {
            if (!is_array($alert)) throw new DomainException('Invalid Milling bridge observation.');
            $id=(string)($alert['id'] ?? '');
            if (isset($savedAlerts[$id])) {
                if (!operations_same_value($savedAlerts[$id],$alert)) throw new DomainException('Saved Export alerts cannot be amended by Milling.');
                continue;
            }
            if (($alert['area'] ?? '') !== 'MILL ACTUALS' || !in_array($alert['kind'] ?? '',['Mill Update','Mill Conflict','Container Limit','Migration Review'],true)) {
                throw new DomainException('Only Milling loading observations belong to this bridge.');
            }
            if (!operations_icon_write($actor,'Mill','export')) throw new DomainException('Mill Export Loading write permission is required for observations.');
            $ref=(string)($alert['contractRef'] ?? '');$message=$alert['message'] ?? null;
            if (!isset($contractRefs[$ref]) || !is_string($message) || trim($message)==='' || strlen($message)>2000) throw new DomainException('A loading observation needs a known contract and a bounded message.');
            // Caller IDs, actors, timestamps and arbitrary extra fields have no
            // authority. Preserve warnings as explicitly attributed reports.
            $observations[]=['contractRef'=>$ref,'kind'=>$alert['kind'],'message'=>$message];
            if(count($observations)>100)throw new DomainException('Too many loading observations in one update.');
        }
        $merged['alerts']=(array)($current['alerts'] ?? []);
        $merged['audits']=(array)($current['audits'] ?? []);
        foreach($observations as $observation){
            $by=(string)($actor['full_name'] ?? $actor['username'] ?? 'Milling bridge');
            $message='Reported by '.$by.': '.$observation['message'];
            $duplicate=false;
            foreach($merged['alerts'] as $saved)if(($saved['source']??'')==='Milling observation'&&($saved['userId']??null)===(int)($actor['id']??0)&&($saved['contractRef']??'')===$observation['contractRef']&&($saved['kind']??'')===$observation['kind']&&($saved['message']??'')===$message){$duplicate=true;break;}
            if($duplicate)continue;
            $merged['alerts'][]=['id'=>'MILL-OBS-'.bin2hex(random_bytes(12)),'area'=>'MILL ACTUALS',
                'contractRef'=>$observation['contractRef'],'kind'=>$observation['kind'],'message'=>$message,
                'createdAt'=>gmdate('c'),'createdBy'=>$by,'userId'=>(int)($actor['id']??0),'seen'=>false,'source'=>'Milling observation'];
        }
        $priorShipments=operations_list_by_identity((array)$current['shipments'],'id');
        foreach ($currentShipments as $id=>$shipment) {
            $prior=$priorShipments[$id];
            if (operations_same_value($prior['millActuals'] ?? [],$shipment['millActuals'] ?? [])) continue;
            $at=gmdate('c');$eventId='MILL-'.bin2hex(random_bytes(12));
            $by=(string)($actor['full_name'] ?? $actor['username'] ?? 'Milling bridge');
            $merged['alerts'][]=['id'=>$eventId,'area'=>'MILL ACTUALS','contractRef'=>$shipment['contractRef'] ?? '',
                'shipmentId'=>$id,'kind'=>'Mill Update','message'=>'Milling loading details updated.',
                'createdAt'=>$at,'createdBy'=>$by,'userId'=>(int)($actor['id'] ?? 0),'seen'=>false,'source'=>'Server'];
            $merged['audits'][]=['id'=>$eventId,'area'=>'MILL ACTUALS','action'=>'Loading details updated',
                'detail'=>(string)($shipment['contractRef'] ?? ''),'shipmentId'=>$id,'at'=>$at,
                'by'=>$by,'userId'=>(int)($actor['id'] ?? 0),'source'=>'Server'];
        }
        return json_encode($applyTombstones($merged), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // A second browser must not start another process for the same contract.
    // Existing duplicate records remain untouched for explicit review.
    $currentProcesses = [];
    foreach ((array)($current['shipments'] ?? []) as $row) {
        if (!is_array($row) || ($row['kind'] ?? '') === 'lot' || !empty($row['cancelled'])) continue;
        $ref = (string)($row['contractRef'] ?? '');$id = (string)($row['id'] ?? '');
        if ($ref !== '' && $id !== '') $currentProcesses[$ref][$id] = true;
    }
    $deletedProcesses = [];
    foreach ((array)($incoming['deletedShipments'] ?? []) as $row) if (is_array($row) && empty($row['restoredAt'])) $deletedProcesses[(string)($row['processId'] ?? '')] = true;
    foreach ((array)($incoming['shipments'] ?? []) as $row) {
        if (!is_array($row) || ($row['kind'] ?? '') === 'lot' || !empty($row['cancelled'])) continue;
        $ref = (string)($row['contractRef'] ?? '');$id = (string)($row['id'] ?? '');
        if ($ref === '' || $id === '' || empty($currentProcesses[$ref]) || isset($currentProcesses[$ref][$id])) continue;
        foreach ($currentProcesses[$ref] as $existingId => $_) if (!isset($deletedProcesses[$existingId])) throw new InvalidArgumentException('A shipment already exists for '.$ref.'. Refresh before starting another one.');
    }
    // Export clients may have opened before another device or a protected
    // recovery added records. Merge every identified collection so a later
    // save cannot replace the server's complete business history with that
    // client's older partial copy. Incoming rows still replace matching IDs;
    // explicit shipment tombstones are applied below.
    $merged = $incoming;
    $deletedFi = (array)($current['deletedFi'] ?? []);
    if ($deletedFi) {
        foreach ((array)($incoming['fi'] ?? []) as $fi) {
            if (isset($deletedFi[$fi['id'] ?? ''])) throw new DomainException('This FI was deleted. Refresh the register before saving.');
            foreach (($fi['transfers'] ?? []) as $transfer) {
                if (isset($deletedFi[$transfer['fromId'] ?? '']) || isset($deletedFi[$transfer['toId'] ?? ''])) {
                    throw new DomainException('A transfer references a deleted FI. Refresh the register before saving.');
                }
            }
        }
        foreach ((array)($incoming['shipments'] ?? []) as $shipment) {
            foreach (($shipment['customs']['fiAllocations'] ?? []) as $reference) {
                if (isset($deletedFi[$reference['fiId'] ?? ''])) throw new DomainException('A Customs allocation references a deleted FI. Refresh the register before saving.');
            }
        }
        $merged['deletedFi'] = $deletedFi;
    }
    $merged['customers'] = operations_union_rows((array)($current['customers'] ?? []), (array)($incoming['customers'] ?? []), ['id', 'code', 'name']);
    $merged['suppliers'] = operations_union_rows((array)($current['suppliers'] ?? []), (array)($incoming['suppliers'] ?? []), ['id', 'code', 'name']);
    $merged['contracts'] = operations_union_rows((array)($current['contracts'] ?? []), (array)($incoming['contracts'] ?? []), ['id', 'ref']);
    $merged['fi'] = operations_union_rows((array)($current['fi'] ?? []), (array)($incoming['fi'] ?? []), ['id', 'number']);
    $merged['accountsReceipts'] = operations_union_rows((array)($current['accountsReceipts'] ?? []), (array)($incoming['accountsReceipts'] ?? []), ['id', 'receiptNo', 'reference']);
    $merged['shipments'] = operations_union_rows((array)($current['shipments'] ?? []), (array)($incoming['shipments'] ?? []), ['id', 'lotId']);
    $merged['millSync'] = (array)($incoming['millSync'] ?? []);
    foreach (['newExportBags', 'productionInstructions', 'exportLoading'] as $key) {
        if($key!=='newExportBags'){
            $merged['millSync'][$key]=operations_union_rows((array)($current['millSync'][$key]??[]),(array)($incoming['millSync'][$key]??[]),['id','shipmentId','lotId','contractRef']);
            continue;
        }
        $rows=[];
        $prior=(array)($current['millSync'][$key]??[]);
        if($replacedBagPos)$prior=array_filter($prior,static fn($row)=>!isset($replacedBagPos[$row['contractRef']??''][$row['poNo']??'']));
        foreach(array_merge($prior,(array)($incoming['millSync'][$key]??[])) as $row)if(is_array($row))$rows[os_identity($row)]=$row;
        $merged['millSync'][$key]=array_values($rows);
    }
    $currentShipments = operations_list_by_identity((array)($current['shipments'] ?? []), 'id');
    foreach ((array)($merged['shipments'] ?? []) as &$shipment) {
        if (!is_array($shipment)) continue;
        $id = (string)($shipment['id'] ?? '');
        if ($id === '' || !isset($currentShipments[$id])) continue;
        $shipment['millActuals'] = operations_merge_mill_actuals(
            (array)($shipment['millActuals'] ?? []),
            (array)($currentShipments[$id]['millActuals'] ?? [])
        );
    }
    unset($shipment);
    // Exports submits the complete operational document against an exact
    // baseVersion. Its alert list is therefore authoritative: retaining alerts
    // omitted by that document makes acknowledged/deleted alerts impossible to
    // clear. Concurrent writers are still protected by the version check above,
    // while Accounts and Milling keep their additive alert merge branches.
    $merged['alerts'] = array_values((array)($incoming['alerts'] ?? []));
    $merged['audits'] = ep_merge_audits((array)($current['audits'] ?? []), (array)($incoming['audits'] ?? []));
    $merged = $applyTombstones(operations_sync_contract_hs_codes($current,$merged));
    elq_validate_new_shipments($current, $merged);
    elq_sync_processes($merged);
    return json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * Hostinger-compatible persistence when no MySQL credentials are configured.
 * It uses the existing private operations.json shared by Mill and Accounts,
 * while preserving V3 revision checks and module-aware Export merging.
 */
function operations_file_fallback(array $user): never {
    $path = rtrim((string)TT_DATA_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'operations.json';
    tt_ensure_data_dir();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!is_file($path)) operations_respond(['ok'=>true,'revision'=>0,'serverNow'=>gmdate('c')]+os_project($user,[]));
        tt_require_report_capacity();
        $handle = fopen($path, 'r');
        if ($handle === false || !flock($handle, LOCK_SH)) throw new RuntimeException('Shared operational storage is unavailable.');
        try { $raw = stream_get_contents($handle); }
        finally { flock($handle, LOCK_UN); fclose($handle); }
        $store = $raw ? json_decode($raw, true) : null;
        if (!is_array($store)) $store = ['revision'=>0,'values'=>[],'meta'=>[]];
        if(operations_not_modified(operations_read_tag($user,[$store,($_GET['asset_refs']??'')==='1']))){http_response_code(304);exit;}
        operations_respond(['ok'=>true,'revision'=>(int)($store['revision']??0),'serverNow'=>gmdate('c')]+os_project($user,(array)($store['values']??[]),(array)($store['meta']??[]))+operations_bag_order_read($user,(array)($store['values']??[])));
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') operations_respond(['ok'=>false,'error'=>'Method not allowed.'],405);
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 16 * 1024 * 1024) operations_respond(['ok'=>false,'error'=>'Operational update is too large.'],413);
    $body = json_decode($raw, true);
    if (!is_array($body) || !tt_verify_csrf((string)($body['csrf']??''))) operations_respond(['ok'=>false,'error'=>'Your session expired. Refresh and try again.'],419);
    $key=(string)($body['key']??''); $value=$body['value']??null; $baseVersion=max(0,(int)($body['baseVersion']??0)); $sourceModule=trim((string)($body['sourceModule']??''));
    $arrivalBefore=$key==='tt30slips'&&in_array($sourceModule,['Mill','Milling'],true)&&is_array($body['arrivalBefore']??null)?$body['arrivalBefore']:null;
    $contractChanges=operations_contract_input($body,$key,$sourceModule);
    $contractRequest=operations_contract_request($body,$contractChanges);
    $nativeLoading=nlh_request($body,$key,$sourceModule);
    if($contractChanges!==null||$nativeLoading!==null)$value='{}';
    if (!operations_key_allowed($key) || !is_string($value)) operations_respond(['ok'=>false,'error'=>'Invalid operational update.'],422);
    json_decode($value,true); if (json_last_error()!==JSON_ERROR_NONE) operations_respond(['ok'=>false,'error'=>'Operational data must be valid JSON.'],422);
    if (!in_array($sourceModule,['Exports','Mill','Milling','Accounts','Super Admin'],true)) operations_respond(['ok'=>false,'error'=>'Invalid source module.'],422);
    if (!operations_can_write($user,$sourceModule,$key)) operations_respond(['ok'=>false,'error'=>'Create or Edit permission is required for this module.'],403);
    operations_validate_key_module($user,$sourceModule,$key);
    $fellowSodaLock=operations_guard_fellow_soda($key,'[]',$value);
    if(in_array($key,TT_INV_PRIVATE_KEYS,true))operations_respond(['ok'=>false,'error'=>'Reconciliation is maintained by the server; open the Accounts or Directors report.'],403);
    if($key===TT_INV_CONFIRMATIONS && !tt_inv_has_action($user,'Mill',['stock','export'],'Create') && !tt_inv_has_action($user,'Mill',['stock','export'],'Edit'))operations_respond(['ok'=>false,'error'=>'Stock confirmation permission required.'],403);
    tt_maybe_auto_backup();
    $pohanchHandoff = $key === 'tt30slips' ? pr_handoff_lock() : null;
    $handle=fopen($path,'c+'); if ($handle===false || !flock($handle,LOCK_EX)) throw new RuntimeException('Shared operational storage is unavailable.');
    $conflict=false;$localSalesLock=null;
    try {
        rewind($handle); $store=json_decode(stream_get_contents($handle)?:'null',true);
        if (!is_array($store)) $store=['revision'=>0,'values'=>[],'meta'=>[]];
        $old=(string)($store['values'][$key]??''); $keyVersion=(int)($store['meta'][$key]['version']??0);
        $sourceValues=(array)($store['values']??[]);
        $visible=$contractRequest===null?null:os_root_projection($user,os_root($sourceValues));
        $receipt=$visible===null?null:operations_contract_receipt($visible,$contractRequest);
        if($receipt!==null){
            $value=$old;
        }elseif($nativeLoading===null&&$baseVersion!==$keyVersion&&($baseVersion>$keyVersion||$visible===null||!operations_contract_can_rebase($contractChanges,$contractRequest,$visible))){
            $conflict=true;
        }else{
            $value=$contractRequest!==null?operations_contract_candidate($contractChanges,$contractRequest,$sourceValues,$user):
                ($contractChanges===null?operations_restore_write_artwork($key,$value,$sourceValues):operations_expand_contract_changes($contractChanges,$sourceValues,$user));
            if($nativeLoading!==null)[$value,$nativeReceipt]=nlh_project($user,$nativeLoading,$sourceValues);
            else $value=os_prepare_write($user,$key,$value,(array)($store['values']??[]));
            $value=operations_instruction_ack($user,$key,$old,$value,(array)($store['values']??[]));
            $value=operations_duplicate_prepare($user,$key,$old,$value,(array)($store['values']??[]));
            operations_validate_export_bridge($key,$old,$value,$sourceModule,(string)($store['values']['transtrade_export_v3_operational']??''));
            operations_validate_mill_cash($user,$sourceModule,$key,$old,$value,(array)($store['values']??[]));
            operations_validate_brand_bags($user,$sourceModule,$key,$old,$value);
            operations_validate_setup_actions($user,$sourceModule,$key,$old,$value);
            operations_validate_instruction_owner($sourceModule,$key,$old,$value);
            operations_validate_row_actions($user,$sourceModule,$key,$old,$value);
            operations_validate_quarantine($user,$key,$old,$value,(array)($store['values']??[]));
            operations_validate_pohanch_identity($key,$old,$value);
            if ($key==='transtrade_export_v3_operational' && $nativeLoading===null) { operations_validate_export_permissions($user,$sourceModule,$old,$value); operations_validate_lot_reopening($old,$value,$user,$sourceModule); $value=operations_merge_export($old,$value,$sourceModule,$user,operations_replaced_bag_pos($contractChanges)); }
            if($contractRequest!==null){
                $receipt=operations_contract_receipt(json_decode($value,true,512,JSON_THROW_ON_ERROR),$contractRequest);
                if($receipt===null)throw new DomainException('This contract could not be committed. Review the saved contract and its linked records.');
            }
            if ($key==='tt30ship') tt_validate_corn_loading($value,$old);
            if ($key==='tt40exinstructions') operations_validate_exmill_completion($value,(string)($store['values']['tt35exload']??'[]'));
            if ($key==='tt35exload' && $sourceModule!=='Exports')tt_exmill_corn_loads($value,(string)($store['values']['tt40exinstructions']??'[]'),$old);
            if ($key==='tt35exload' && $sourceModule!=='Exports') operations_validate_exmill_completion((string)($store['values']['tt40exinstructions']??'[]'),$value);
            $now=gmdate('c');$beforeValues=(array)($store['values']??[]);
            $printOnly=operations_pohanch_print_only($key,$old,$value);
            if($key==='tt30slips'){
                $value=pr_stamp_receipt_requests($old,$value,$arrivalBefore,$user);
                if(!$printOnly)pr_validate_amendments($old,$value);
            }
            if($key==='tt35localsales'){
                $value=lsc_mark_dispatches($old,$value,$user);
                $localSalesLock=lsc_lock_source_amendment($old,$value);
            }
            if(!$printOnly)$value=tt_inv_prepare_write($beforeValues,$key,$value,$user,$now);
            $nextValues=$beforeValues;$nextValues[$key]=$value;
            if($arrivalBefore!==null&&!$printOnly)$nextValues=operations_pohanch_arrival_effect($user,$beforeValues,$nextValues,$arrivalBefore);
            $nextValues=operations_duplicate_effects($beforeValues,$nextValues,$user,$key);
            if($key==='tt30prod'){require_once __DIR__.'/production_save_core.php';$nextValues=ps_effects($beforeValues,$nextValues,$user,$now);}
            if(!$printOnly&&in_array($key,TT_INV_SOURCE_KEYS,true))$nextValues=tt_inv_reconcile($nextValues,$now);
            foreach($nextValues as$changedKey=>$changedValue){
                if(($beforeValues[$changedKey]??'')===$changedValue)continue;
                $store['values'][$changedKey]=$changedValue;$store['revision']=(int)($store['revision']??0)+1;
                $ver=(int)($store['meta'][$changedKey]['version']??0)+1;
                $store['meta'][$changedKey]=['version'=>$ver,'updatedAt'=>$now,'updatedBy'=>(string)($user['full_name']??$user['username']??'Staff'),'userId'=>(int)($user['id']??0),'module'=>$changedKey===$key?$sourceModule:'System'];
            }
            $keyVersion=(int)($store['meta'][$key]['version']??0);
            if($nextValues!==$beforeValues){
                if($key==='tt30slips'&&!$printOnly)pr_stage_receipt_retry($arrivalBefore,(string)$nextValues[$key]);
                $encoded=json_encode($store,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                rewind($handle);if(!ftruncate($handle,0)||fwrite($handle,$encoded)!==strlen($encoded))throw new RuntimeException('Shared operational storage could not be written.');fflush($handle);unset($encoded);
            }
        }
        $revision=(int)($store['revision']??0);
    } finally { lsc_unlock($localSalesLock);flock($handle,LOCK_UN); fclose($handle);lsc_unlock($fellowSodaLock); }
    if ($conflict) operations_respond(['ok'=>false,'conflict'=>true,'error'=>$contractRequest!==null?(($contractRequest['kind']??'')==='bagOrder'?'This Bag Order or its packing requirements changed. Reopen it before applying your edits.':'This contract or a linked record changed. Reopen it to review the latest saved version before applying your edits.'):'A newer shared update is available. Refresh before saving again.','keyVersion'=>$keyVersion],409);
    if(isset($nativeReceipt))operations_respond(['ok'=>true,'revision'=>$revision,'keyVersion'=>$keyVersion,'nativeLoading'=>$nativeReceipt]);
    if($key==='transtrade_export_v3_operational'&&tt_receipt_invoice_source_changed($old,(string)($store['values'][$key]??$value)))try{tt_receipt_invoice_sync();}catch(Throwable $linkError){error_log('Invoice narration link: '.$linkError->getMessage());}
    pr_try_saved_receipt($key,$arrivalBefore,$printOnly??false,(string)($store['values'][$key]??$value));
    operations_respond(['ok'=>true,'revision'=>$revision,'keyVersion'=>$keyVersion,'updatedAt'=>gmdate('c'),'value'=>operations_public_value($key,(string)($store['values'][$key]??$value),$user,(array)$store['values']), 'related'=>operations_related($store['values'],$store['meta'],$user,$key===TT_INV_CONFIRMATIONS?['tt32stockadj']:($arrivalBefore!==null?['tt30queue']:(in_array($key,['tt30prod','tt32stockadj'],true)?['tt36bagissues','tt30prodaudit','tt32labourfeed']:[])))]+(empty($receipt)?[]:['contractReceipt'=>$receipt])+operations_labour_posting($key,$old,(string)($store['values'][$key]??$value),$user) + operations_local_sales_postings($key,$old,(string)($store['values'][$key]??$value),$user),200,$key==='tt30prod');
}

try {
    $user = tt_require_login();
    if ($_SERVER['REQUEST_METHOD']==='GET' && !operations_can_read($user)) operations_respond(['ok'=>false,'error'=>'Application module access is required to read operational records.'],403);
    if ($_SERVER['REQUEST_METHOD']==='GET') tt_release_read_session();
    if (operations_env('DB_HOST') === '' || operations_env('DB_NAME') === '' || operations_env('DB_USER') === '') {
        operations_file_fallback($user);
    }
    $db = operations_db();
    operations_install($db);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $db->beginTransaction();
        $versions=$db->query('SELECT storage_key,version,updated_at FROM tt_operation_records ORDER BY storage_key')->fetchAll();
        $tag=operations_read_tag($user,[$versions,($_GET['asset_refs']??'')==='1']);
        if(operations_not_modified($tag)){$db->commit();http_response_code(304);exit;}
        tt_require_report_capacity();
        $values = $meta = [];
        $revision = 0;
        // Keep the consistent read and complete projection, but avoid a second
        // in-memory copy of all payloads in PDO and a fetchAll() row array.
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $records = $db->query('SELECT storage_key, payload, version, updated_at, updated_by, updated_by_user, updated_by_module FROM tt_operation_records');
            try {
                while ($row = $records->fetch()) {
                    $key = (string)$row['storage_key'];
                    $values[$key] = (string)$row['payload'];
                    $version = (int)$row['version'];
                    $revision = max($revision, $version);
                    $meta[$key] = [
                        'version' => $version,
                        'updatedAt' => (string)$row['updated_at'],
                        'updatedBy' => (string)$row['updated_by'],
                        'userId' => $row['updated_by_user'] === null ? null : (int)$row['updated_by_user'],
                        'module' => (string)$row['updated_by_module'],
                    ];
                }
            } finally {
                $records->closeCursor();
            }
        } finally {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        $db->commit();
        operations_respond(['ok'=>true,'revision'=>$revision,'serverNow'=>gmdate('c')]+os_project($user,$values,$meta)+operations_bag_order_read($user,$values));
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') operations_respond(['ok' => false, 'error' => 'Method not allowed.'], 405);

    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 16 * 1024 * 1024) operations_respond(['ok' => false, 'error' => 'Operational update is too large.'], 413);
    $body = json_decode($raw, true);
    if (!is_array($body) || !tt_verify_csrf((string)($body['csrf'] ?? ''))) operations_respond(['ok' => false, 'error' => 'Your session expired. Refresh and try again.'], 419);
    $key = (string)($body['key'] ?? '');
    $value = $body['value'] ?? null;
    $baseVersion = max(0, (int)($body['baseVersion'] ?? 0));
    $sourceModule = trim((string)($body['sourceModule'] ?? ''));
    $arrivalBefore=$key==='tt30slips'&&in_array($sourceModule,['Mill','Milling'],true)&&is_array($body['arrivalBefore']??null)?$body['arrivalBefore']:null;
    $contractChanges=operations_contract_input($body,$key,$sourceModule);
    $contractRequest=operations_contract_request($body,$contractChanges);
    $nativeLoading=nlh_request($body,$key,$sourceModule);
    if($contractChanges!==null||$nativeLoading!==null)$value='{}';
    if (!operations_key_allowed($key) || !is_string($value)) operations_respond(['ok' => false, 'error' => 'Invalid operational update.'], 422);
    json_decode($value, true);
    if (json_last_error() !== JSON_ERROR_NONE) operations_respond(['ok' => false, 'error' => 'Operational data must be valid JSON.'], 422);
    if (!in_array($sourceModule, ['Exports', 'Mill', 'Milling', 'Accounts', 'Super Admin'], true)) {
        operations_respond(['ok' => false, 'error' => 'Invalid source module.'], 422);
    }
    if (!operations_can_write($user, $sourceModule, $key)) {
        operations_respond(['ok' => false, 'error' => 'Create or Edit permission is required for this module.'], 403);
    }

    operations_validate_key_module($user,$sourceModule,$key);
    $fellowSodaLock=operations_guard_fellow_soda($key,'[]',$value);
    if(in_array($key,TT_INV_PRIVATE_KEYS,true))operations_respond(['ok'=>false,'error'=>'Reconciliation is maintained by the server; open the Accounts or Directors report.'],403);
    if($key===TT_INV_CONFIRMATIONS && !tt_inv_has_action($user,'Mill',['stock','export'],'Create') && !tt_inv_has_action($user,'Mill',['stock','export'],'Edit'))operations_respond(['ok'=>false,'error'=>'Stock confirmation permission required.'],403);
    tt_maybe_auto_backup();
    $pohanchHandoff = $key === 'tt30slips' ? pr_handoff_lock() : null;
    $inventoryLock=false;
    if(in_array($key,array_merge(TT_INV_SOURCE_KEYS,['tt30bags','tt33bagreceipts','tt38labourbills']),true)){
        $lock=$db->prepare('SELECT GET_LOCK(?,10)');$lock->execute(['tt_inventory_'.substr(hash('sha256',operations_env('DB_NAME')),0,24)]);
        if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Inventory is being saved; retry.');$inventoryLock=true;
    }
    if(in_array($key,['tt30queue','tt30directoralerts'],true)){$pair=$db->prepare('SELECT GET_LOCK(?,10)');$pair->execute(['tt_duplicate_'.substr(hash('sha256',operations_env('DB_NAME')),0,24)]);if((int)$pair->fetchColumn()!==1)throw new RuntimeException('Duplicate-trip decisions are being saved; retry.');}
    $db->beginTransaction();
    $select = $db->prepare('SELECT payload, version FROM tt_operation_records WHERE storage_key = ? FOR UPDATE');
    $select->execute([$key]);
    $existing = $select->fetch();
    $oldPayload = $existing ? (string)$existing['payload'] : '';
    $version = $existing ? (int)$existing['version'] : 0;
    $visible=$contractRequest===null?null:os_root_projection($user,os_root([$key=>$oldPayload]));
    $receipt=$visible===null?null:operations_contract_receipt($visible,$contractRequest);
    if($receipt!==null){
        $db->rollBack();
        operations_respond(['ok'=>true,'keyVersion'=>$version,'value'=>operations_public_value($key,$oldPayload,$user),'contractReceipt'=>$receipt]);
    }
    if ($nativeLoading===null&&$baseVersion !== $version&&($baseVersion>$version||$visible===null||!operations_contract_can_rebase($contractChanges,$contractRequest,$visible))) {
        $db->rollBack();
        operations_respond([
            'ok' => false,
            'conflict' => true,
            'error' => $contractRequest!==null?(($contractRequest['kind']??'')==='bagOrder'?'This Bag Order or its packing requirements changed. Reopen it before applying your edits.':'This contract or a linked record changed. Reopen it to review the latest saved version before applying your edits.'):'A newer shared update is available. Refresh before saving again.',
            'keyVersion' => $version,
        ], 409);
    }
    if(str_contains($value,TT_INV_ARTWORK_URL)){
        $referenceValues=[];
        foreach($db->query('SELECT storage_key,payload FROM tt_operation_records')->fetchAll()as$row)$referenceValues[(string)$row['storage_key']]=(string)$row['payload'];
        $value=operations_restore_write_artwork($key,$value,$referenceValues);
    }
    // The large Export root is needed only if linked rows are being removed.
    // Ordinary instruction saves must not read it for every bridge key.
    $exportRoot = static function () use ($db): string {
        static $json;
        if ($json !== null) return $json;
        $rootRead=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key = ? LOCK IN SHARE MODE');
        $rootRead->execute(['transtrade_export_v3_operational']);
        return $json=(string)($rootRead->fetchColumn()?:'');
    };
    $scopeValues=[];
    if($nativeLoading!==null){
        $loadingRead=$db->query("SELECT payload FROM tt_operation_records WHERE storage_key = 'tt30ship'");
        $scopeValues=[$key=>$oldPayload,'tt30ship'=>(string)($loadingRead->fetchColumn()?:'[]')];
    }else foreach($db->query('SELECT storage_key,payload FROM tt_operation_records')->fetchAll() as $r)$scopeValues[(string)$r['storage_key']]=(string)$r['payload'];
    if($contractRequest!==null)$value=operations_contract_candidate($contractChanges,$contractRequest,$scopeValues,$user);
    elseif($contractChanges!==null)$value=operations_expand_contract_changes($contractChanges,$scopeValues,$user);
    if($nativeLoading!==null)[$value,$nativeReceipt]=nlh_project($user,$nativeLoading,$scopeValues);
    else $value=os_prepare_write($user,$key,$value,$scopeValues);
    $value=operations_instruction_ack($user,$key,$oldPayload,$value,$scopeValues);
    $value=operations_duplicate_prepare($user,$key,$oldPayload,$value,$scopeValues);
    operations_validate_export_bridge($key, $oldPayload, $value, $sourceModule, $exportRoot);
    $cashValues=[];
    if(in_array($key,['tt30petty','tt33pettyexp'],true)){
        $cashSource=$key==='tt30petty'?'tt37usedbags':'tt37processingexpenses';
        $cashRead=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key = ? LOCK IN SHARE MODE');
        $cashRead->execute([$cashSource]);$cashValues[$cashSource]=(string)($cashRead->fetchColumn()?:'[]');
    }
    operations_validate_mill_cash($user,$sourceModule,$key,$oldPayload,$value,$cashValues);
    operations_validate_brand_bags($user,$sourceModule,$key,$oldPayload,$value);
    operations_validate_setup_actions($user,$sourceModule,$key,$oldPayload,$value);
    operations_validate_instruction_owner($sourceModule,$key,$oldPayload,$value);
    operations_validate_row_actions($user,$sourceModule,$key,$oldPayload,$value);
    operations_validate_quarantine($user,$key,$oldPayload,$value,$scopeValues);
    operations_validate_pohanch_identity($key,$oldPayload,$value);
    if ($key === 'transtrade_export_v3_operational' && $nativeLoading===null) {
        operations_validate_export_permissions($user,$sourceModule,$oldPayload,$value);
        operations_validate_lot_reopening($oldPayload, $value, $user, $sourceModule);
        $value = operations_merge_export($oldPayload, $value, $sourceModule,$user,operations_replaced_bag_pos($contractChanges));
    }
    if($contractRequest!==null){
        $receipt=operations_contract_receipt(json_decode($value,true,512,JSON_THROW_ON_ERROR),$contractRequest);
        if($receipt===null)throw new DomainException('This contract could not be committed. Review the saved contract and its linked records.');
    }
    if ($key === 'tt30ship') tt_validate_corn_loading($value,$oldPayload);
    if ($key === 'tt40exinstructions') {
        $readLoads=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key = ?');
        $readLoads->execute(['tt35exload']);
        operations_validate_exmill_completion($value,(string)($readLoads->fetchColumn()?:'[]'));
    }
    if ($key === 'tt35exload' && $sourceModule !== 'Exports') {
        $readInstructions=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key = ?');
        $readInstructions->execute(['tt40exinstructions']);
        $instructionsPayload=(string)($readInstructions->fetchColumn()?:'[]');tt_exmill_corn_loads($value,$instructionsPayload,$oldPayload);
        operations_validate_exmill_completion($instructionsPayload,$value);
    }
    $nowIso=gmdate('c');$beforeValues=[];
    if(in_array($key,array_merge(TT_INV_SOURCE_KEYS,['tt30bags','tt33bagreceipts']),true))foreach($db->query('SELECT storage_key,payload FROM tt_operation_records')->fetchAll()as$row)$beforeValues[(string)$row['storage_key']]=(string)$row['payload'];
    else $beforeValues[$key]=$oldPayload;
    if($key==='tt30queue')foreach(['tt30queue','tt30directoralerts'] as $dependentKey)if(isset($scopeValues[$dependentKey]))$beforeValues[$dependentKey]=$scopeValues[$dependentKey];
    $productionMeta=[];
    if($key===TT_INV_CONFIRMATIONS){
        $select->execute(['tt32stockadj']);$adjustmentRow=$select->fetch();
        $productionMeta['tt32stockadj']=['version'=>(int)($adjustmentRow['version']??0)];
    }
    if($arrivalBefore!==null){
        $select->execute(['tt30queue']);
        $arrivalRow=$select->fetch();
        $beforeValues['tt30queue']=(string)($arrivalRow['payload']??'[]');
        $productionMeta['tt30queue']=['version'=>(int)($arrivalRow['version']??0)];
    }
    if($key==='tt30prod'){
        $dependent=$db->query("SELECT storage_key,payload,version FROM tt_operation_records WHERE storage_key IN ('tt30prodaudit','tt36bagissues') ORDER BY storage_key FOR UPDATE");
        foreach($dependent->fetchAll() as $row){$beforeValues[$row['storage_key']]=$row['payload'];$productionMeta[$row['storage_key']]=['version'=>(int)$row['version']];}
    }
    $printOnly=operations_pohanch_print_only($key,$oldPayload,$value);
    if($key==='tt30slips'){
        $value=pr_stamp_receipt_requests($oldPayload,$value,$arrivalBefore,$user);
        if(!$printOnly)pr_validate_amendments($oldPayload,$value);
    }
    if($key==='tt35localsales'){
        $value=lsc_mark_dispatches($oldPayload,$value,$user);
        $localSalesLock=lsc_lock_source_amendment($oldPayload,$value);
    }
    if(!$printOnly)$value=tt_inv_prepare_write($key==='tt38labourbills'?array_replace($scopeValues,$beforeValues):$beforeValues,$key,$value,$user,$nowIso);
    $nextValues=$beforeValues;$nextValues[$key]=$value;
    if($arrivalBefore!==null&&!$printOnly)$nextValues=operations_pohanch_arrival_effect($user,$beforeValues,$nextValues,$arrivalBefore);
    $nextValues=operations_duplicate_effects($beforeValues,$nextValues,$user,$key);
    if($key==='tt30prod'){require_once __DIR__.'/production_save_core.php';$nextValues=ps_effects($beforeValues,$nextValues,$user,$nowIso);}
    if(!$printOnly&&in_array($key,TT_INV_SOURCE_KEYS,true))$nextValues=tt_inv_reconcile($nextValues,$nowIso);
    $now=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    $name=(string)($user['full_name']??$user['username']??'Staff');$userId=isset($user['id'])?(int)$user['id']:null;
    foreach($nextValues as$changedKey=>$changedValue){
        if(($beforeValues[$changedKey]??'')===$changedValue)continue;
        $select->execute([$changedKey]);$record=$select->fetch();$newVersion=(int)($record['version']??0)+1;
        if($changedKey===$key)$version=$newVersion;
        if(in_array($changedKey,['tt30prodaudit','tt36bagissues','tt32labourfeed','tt30queue','tt32stockadj'],true))$productionMeta[$changedKey]=['version'=>$newVersion];
        $writer=$changedKey===$key?$sourceModule:'System';
        $upsert=$db->prepare('INSERT INTO tt_operation_records (storage_key,payload,version,updated_at,updated_by,updated_by_user,updated_by_module) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),version=VALUES(version),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),updated_by_user=VALUES(updated_by_user),updated_by_module=VALUES(updated_by_module)');
        $upsert->execute([$changedKey,$changedValue,$newVersion,$now,$name,$userId,$writer]);
        $history=$db->prepare('INSERT INTO tt_operation_history (storage_key,version,payload_sha256,updated_at,updated_by,updated_by_user,updated_by_module) VALUES (?,?,?,?,?,?,?)');
        $history->execute([$changedKey,$newVersion,hash('sha256',$changedValue),$now,$name,$userId,$writer]);
    }
    if($key==='tt30slips'&&!$printOnly)pr_stage_receipt_retry($arrivalBefore,(string)$nextValues[$key]);
    $db->commit();lsc_unlock($localSalesLock??null);lsc_unlock($fellowSodaLock??null);
    if(isset($nativeReceipt))operations_respond(['ok'=>true,'revision'=>$version,'keyVersion'=>$version,'nativeLoading'=>$nativeReceipt]);
    if($key==='transtrade_export_v3_operational'&&tt_receipt_invoice_source_changed($oldPayload,(string)($nextValues[$key]??$value)))try{tt_receipt_invoice_sync();}catch(Throwable $linkError){error_log('Invoice narration link: '.$linkError->getMessage());}
    if($inventoryLock){$release=$db->prepare('SELECT RELEASE_LOCK(?)');$release->execute(['tt_inventory_'.substr(hash('sha256',operations_env('DB_NAME')),0,24)]);$inventoryLock=false;}
    pr_try_saved_receipt($key,$arrivalBefore,$printOnly,(string)($nextValues[$key]??$value));
    operations_respond(['ok' => true, 'revision' => $version, 'keyVersion' => $version, 'updatedAt' => gmdate('c'), 'value' => operations_public_value($key,(string)($nextValues[$key]??$value),$user,array_replace($scopeValues,$nextValues)), 'related'=>operations_related(array_replace($scopeValues,$nextValues),$productionMeta,$user,$key===TT_INV_CONFIRMATIONS?['tt32stockadj']:($arrivalBefore!==null?['tt30queue']:(in_array($key,['tt30prod','tt32stockadj'],true)?['tt36bagissues','tt30prodaudit','tt32labourfeed']:[])))]+(empty($receipt)?[]:['contractReceipt'=>$receipt])+operations_labour_posting($key,$oldPayload,(string)($nextValues[$key]??$value),$user) + operations_local_sales_postings($key,$oldPayload,(string)($nextValues[$key]??$value),$user),200,$key==='tt30prod');
} catch (DomainException|InvalidArgumentException $e) {
    if(isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();
    lsc_unlock($localSalesLock??null);
    operations_respond(['ok'=>false,'error'=>$e->getMessage()],$e instanceof DomainException?403:422);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    lsc_unlock($localSalesLock??null);
    error_log('Transtrade operations API: ' . $e->getMessage());
    operations_respond(['ok' => false, 'error' => 'The shared operational update could not be completed.'], 500);
}
