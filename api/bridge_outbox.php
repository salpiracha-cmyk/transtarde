<?php
declare(strict_types=1);

require dirname(__DIR__).'/auth_store.php';
require_once __DIR__.'/arrival_withdrawal_core.php';
require_once __DIR__.'/exmill_queue_core.php';
require_once __DIR__.'/local_sales_scope.php';
require_once __DIR__.'/export_permission_policy.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

const BO_FILE = TT_DATA_DIR.'/accounts.json';

function bo_out(array $value, int $status = 200): never {
    http_response_code($status);
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function bo_can_write(array $user, string $module): bool {
    if (($user['role'] ?? '') === 'Super Admin') {
        return true;
    }
    $permission = $user['permissions'][$module] ?? null;
    if ($permission === 'all') {
        return true;
    }
    if (!is_array($permission)) {
        return false;
    }
    if (in_array('Create', $permission, true) || in_array('Edit', $permission, true)) {
        return true;
    }
    foreach ($permission as $actions) {
        if (is_array($actions) && (in_array('Create', $actions, true) || in_array('Edit', $actions, true))) {
            return true;
        }
    }
    return false;
}

function bo_kind(string $kind): string {
    if (!in_array($kind, ['accountEvent', 'exportCandidate', 'localSaleCandidate', 'localPaymentCandidate', 'loadingProgramme', 'exMillLifting'], true)) {
        bo_out(['ok' => false, 'error' => 'Unsupported bridge handoff type.'], 422);
    }
    return $kind;
}

function bo_module(string $kind): string {
    return ($kind === 'exportCandidate' || $kind === 'loadingProgramme') ? 'Exports' : 'Mill';
}

function bo_entity(string $kind, array $body): string {
    $field = $kind === 'exportCandidate' ? 'sellerEntity' : 'entity';
    $entity = strtoupper(trim((string)($body[$field] ?? '')));
    if (!in_array($entity, ['TTI', 'BRM', 'TG'], true)) {
        bo_out(['ok' => false, 'error' => 'A valid legal entity is required for this handoff.'], 422);
    }
    if (($kind === 'localSaleCandidate' || $kind === 'localPaymentCandidate') && $entity === 'TG') {
        bo_out(['ok' => false, 'error' => 'Local Milling handoffs cannot post to TG.'], 422);
    }
    return $entity;
}

function bo_byproduct_allowed(array $user,array $item,bool $write,array $values): bool {
    $kind=(string)($item['kind']??'');$body=(array)($item['body']??[]);
    if(!in_array($kind,['localSaleCandidate','localPaymentCandidate'],true))return false;
    $entity=(string)($item['entity']??'');
    $source=lss_byproduct_source($values,(string)($body['sourceKey']??''),$kind==='localSaleCandidate'?'loads':'pay',$entity);
    if(!$source||!os_location($user,(string)($source['sale']['millName']??'')))return false;
    foreach($write?['Create','Edit']:['View'] as $action)
        if(tt_user_can_module_action($user,'Mill','local',$action)&&tt_user_business_entity($user,$entity,$action))return true;
    return false;
}

function bo_export_allowed(array $user, array $body, string $entity): bool {
    $companies = [$entity];
    if ($entity === 'TG' && (float)($body['tgInternalValue'] ?? 0) > 0) $companies[] = strtoupper((string)($body['pakistanExporter'] ?? ''));
    foreach ($companies as $company) {
        $allowed = false;
        foreach (['Create', 'Edit'] as $action) {
            if (tt_user_can_module_action($user, 'Exports', 'commercial', $action) && tt_user_business_entity($user, $company, $action)) $allowed = true;
        }
        if (!$allowed) return false;
    }
    return true;
}

function bo_export_source_exists(array $body, string $entity): bool {
    $root = ep_operations_root();
    $reference = (string)($body['contractRef'] ?? '');
    foreach ((array)($root['contracts'] ?? []) as $contract) {
        if (($contract['ref'] ?? '') !== $reference || strtoupper((string)($contract['seller'] ?? 'TTI')) !== $entity) continue;
        foreach ((array)($root['shipments'] ?? []) as $lot) {
            if (($lot['kind'] ?? '') === 'lot' && ($lot['contractRef'] ?? '') === $reference
                && ($body['sourceKey'] ?? '') === 'EXPORT|'.($lot['id'] ?? '')) return true;
        }
    }
    return false;
}

function bo_authorize(array $user,string $module,string $entity,bool $write,array $item=[],?array $values=null): void {
    if (($item['kind'] ?? '') === 'exportCandidate') {
        if (!bo_export_allowed($user, $item['body'], $entity)) bo_out(['ok'=>false,'error'=>'Commercial invoice permission for each linked company is required.'],403);
        return;
    }
    if(!empty($item['body']['byProductSale'])){
        if(!bo_byproduct_allowed($user,$item,$write,$values??tt_inv_read_values()))
            bo_out(['ok'=>false,'error'=>'Mill Local Sales access to this saved transaction is required.'],403);
        return;
    }
    if (!bo_can_write($user, $module)) {
        bo_out(['ok' => false, 'error' => $module.' Create or Edit permission required.'], 403);
    }
    $allowed = $write
        ? (tt_user_can_access_entity($user, $entity, 'Create') || tt_user_can_access_entity($user, $entity, 'Edit'))
        : tt_user_can_access_entity($user, $entity, 'View');
    if (!$allowed) {
        bo_out(['ok' => false, 'error' => 'You do not have permission for this legal entity.'], 403);
    }
}

function bo_read_locked(int $lock, callable $callback): mixed {
    tt_ensure_data_dir();
    $handle = fopen(BO_FILE, $lock === LOCK_EX ? 'c+' : 'r');
    if ($handle === false || !flock($handle, $lock)) {
        throw new RuntimeException('Accounts bridge storage unavailable.');
    }
    try {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $store = $raw ? json_decode($raw, true) : null;
        if (!is_array($store)) {
            $store = ['revision' => 0];
        }
        if (!isset($store['bridgeOutbox']) || !is_array($store['bridgeOutbox'])) {
            $store['bridgeOutbox'] = [];
        }
        $result = $callback($store);
        if ($lock === LOCK_EX) {
            $store['revision'] = (int)($store['revision'] ?? 0) + 1;
            $encodedAccounts=json_encode($store,JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);rewind($handle);if(!ftruncate($handle,0)||fwrite($handle,$encodedAccounts)!==strlen($encodedAccounts)||!fflush($handle))throw new RuntimeException('Accounts storage could not be written.');
        }
        return ['result' => $result, 'revision' => (int)($store['revision'] ?? 0)];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

try {
    $user = tt_require_login();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $read = bo_read_locked(LOCK_SH, static fn(array $store):array=>$store['bridgeOutbox']);
        $values=null;
        $visible=(static function(array $itemsIn) use ($user,&$values): array {
            $items = [];
            $confirmed = [];
            foreach ($itemsIn as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $module = (string)($item['module'] ?? '');
                $entity = (string)($item['entity'] ?? '');
                $ownExport = ($item['kind'] ?? '') === 'exportCandidate'
                    && (int)($item['userId'] ?? 0) === (int)$user['id']
                    && bo_export_allowed($user, $item['body'], $entity);
                if (!$ownExport && (!empty($item['body']['byProductSale']) ? !bo_byproduct_allowed($user,$item,false,$values??=tt_inv_read_values()) : (!bo_can_write($user, $module) || !tt_user_can_access_entity($user, $entity, 'View')))) {
                    continue;
                }
                if (($item['status'] ?? 'Pending') === 'Posted') {
                    $confirmed[] = array_intersect_key($item,array_flip(['key','kind','body']));
                } elseif (!eq_draft($item)) {
                    $items[] = $item;
                }
            }
            usort($items, static fn(array $a, array $b): int => strcmp((string)($a['createdAt'] ?? ''), (string)($b['createdAt'] ?? '')));
            return ['items'=>$items,'confirmed'=>$confirmed];
        })($read['result']);
        bo_out(['ok' => true, 'revision' => $read['revision']] + $visible);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        bo_out(['ok' => false, 'error' => 'Method not allowed.'], 405);
    }

    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 256 * 1024) {
        bo_out(['ok' => false, 'error' => 'Bridge handoff is too large.'], 413);
    }
    $input = json_decode($raw, true);
    if (!is_array($input) || !tt_verify_csrf((string)($input['csrf'] ?? ''))) {
        bo_out(['ok' => false, 'error' => 'Your session expired. Refresh and try again.'], 419);
    }

    $action = (string)($input['action'] ?? '');
    $key = trim((string)($input['key'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9|._:-]{8,240}$/', $key)) {
        bo_out(['ok' => false, 'error' => 'A stable bridge key is required.'], 422);
    }

    if ($action === 'enqueue') {
        tt_guard_withdrawn_arrival($input['body']??[]);
        $kind = bo_kind((string)($input['kind'] ?? ''));
        $body = is_array($input['body'] ?? null) ? $input['body'] : [];
        if (eq_draft(['kind'=>$kind,'body'=>$body])) bo_out(['ok'=>false,'error'=>'Container-number-only saves are loading drafts. Complete the saved container in Mill; its native save posts Accounts once.'],422);
        $module = bo_module($kind);
        $entity = bo_entity($kind, $body);
        bo_authorize($user,$module,$entity,true,compact('kind','body','entity'));
        if ($kind === 'exportCandidate' && ($key !== $entity.'|EXPORT_CANDIDATE|'.($body['sourceKey'] ?? '') || !bo_export_source_exists($body, $entity)))
            bo_out(['ok'=>false,'error'=>'The handoff must match a saved shipment lot and selling company.'],403);
        $fingerprint = hash('sha256', json_encode([$kind, $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $written = bo_read_locked(LOCK_EX, function(array &$store) use ($user, $key, $kind, $body, $module, $entity, $fingerprint): array {
            $old = $store['bridgeOutbox'][$key] ?? null;
            if (is_array($old)) {
                if (hash_equals((string)($old['fingerprint'] ?? ''), $fingerprint)) {
                    return $old;
                }
                $history = is_array($old['versions'] ?? null) ? $old['versions'] : [];
                $history[] = [
                    'fingerprint' => (string)($old['fingerprint'] ?? ''),
                    'body' => is_array($old['body'] ?? null) ? $old['body'] : [],
                    'status' => (string)($old['status'] ?? 'Pending'),
                    'postedAt' => (string)($old['postedAt'] ?? ''),
                    'result' => is_array($old['result'] ?? null) ? $old['result'] : [],
                    'supersededAt' => gmdate('c'),
                ];
                $old['kind'] = $kind;
                $old['body'] = $body;
                $old['module'] = $module;
                $old['entity'] = $entity;
                $old['status'] = 'Pending';
                $old['tries'] = 0;
                $old['lastError'] = '';
                $old['fingerprint'] = $fingerprint;
                $old['versions'] = $history;
                $old['updatedAt'] = gmdate('c');
                unset($old['postedAt'], $old['postedBy'], $old['result']);
                $store['bridgeOutbox'][$key] = $old;
                return $old;
            }
            $item = [
                'key' => $key,
                'kind' => $kind,
                'body' => $body,
                'module' => $module,
                'entity' => $entity,
                'status' => 'Pending',
                'tries' => 0,
                'lastError' => '',
                'fingerprint' => $fingerprint,
                'createdAt' => gmdate('c'),
                'createdBy' => (string)($user['full_name'] ?? $user['username'] ?? 'Staff'),
                'userId' => (int)($user['id'] ?? 0),
            ];
            $store['bridgeOutbox'][$key] = $item;
            return $item;
        });
        bo_out(['ok' => true, 'item' => $written['result'], 'revision' => $written['revision']]);
    }

    if (in_array($action, ['mark_sent','record_failure'], true) && !str_contains($key, '|EXPORT_CANDIDATE|')) {
        $values = tt_inv_read_values();
    } else {
        $values = null;
    }

    if ($action === 'mark_sent') {
        $result = is_array($input['result'] ?? null) ? $input['result'] : [];
        $fingerprint = (string)($input['fingerprint'] ?? '');
        $written = bo_read_locked(LOCK_EX, function(array &$store) use ($user, $key, $result, $fingerprint, $values): array {
            $item = $store['bridgeOutbox'][$key] ?? null;
            if (!is_array($item)) {
                bo_out(['ok' => false, 'error' => 'Bridge handoff not found.'], 404);
            }
            bo_authorize($user,(string)$item['module'],(string)$item['entity'],true,$item,$values);
            if ($fingerprint !== '' && !hash_equals((string)($item['fingerprint'] ?? ''), $fingerprint))
                bo_out(['ok'=>false,'error'=>'The handoff changed while Accounts was confirming it.'],409);
            if (($item['status'] ?? '') === 'Posted') {
                return $item;
            }
            if (($item['kind'] ?? '') === 'exportCandidate') {
                $candidateId = $item['entity'].'|CUSTOMER_EXPORT_SALE|'.$item['body']['sourceKey'];
                if (($result['candidate'] ?? '') !== $candidateId || !isset($store['exportCandidates'][$candidateId]))
                    bo_out(['ok'=>false,'error'=>'Accounts has not confirmed the candidate for this shipment.'],409);
            }
            $store['bridgeOutbox'][$key]['status'] = 'Posted';
            $store['bridgeOutbox'][$key]['postedAt'] = gmdate('c');
            $store['bridgeOutbox'][$key]['postedBy'] = (string)($user['full_name'] ?? $user['username'] ?? 'Staff');
            $store['bridgeOutbox'][$key]['result'] = $result;
            return $store['bridgeOutbox'][$key];
        });
        bo_out(['ok' => true, 'item' => $written['result'], 'revision' => $written['revision']]);
    }

    if ($action === 'record_failure') {
        $message = substr(trim((string)($input['error'] ?? 'Automatic Accounts handoff failed.')), 0, 500);
        $written = bo_read_locked(LOCK_EX, function(array &$store) use ($user, $key, $message, $values): array {
            $item = $store['bridgeOutbox'][$key] ?? null;
            if (!is_array($item)) {
                bo_out(['ok' => false, 'error' => 'Bridge handoff not found.'], 404);
            }
            bo_authorize($user,(string)$item['module'],(string)$item['entity'],true,$item,$values);
            $store['bridgeOutbox'][$key]['tries'] = (int)($item['tries'] ?? 0) + 1;
            $store['bridgeOutbox'][$key]['lastError'] = $message;
            $store['bridgeOutbox'][$key]['lastTriedAt'] = gmdate('c');
            return $store['bridgeOutbox'][$key];
        });
        bo_out(['ok' => true, 'item' => $written['result'], 'revision' => $written['revision']]);
    }

    bo_out(['ok' => false, 'error' => 'Unknown bridge outbox action.'], 422);
} catch (DomainException $e) {
    bo_out(['ok'=>false,'error'=>$e->getMessage()],422);
} catch (Throwable $error) {
    error_log('Accounts bridge outbox failed: '.$error->getMessage());
    bo_out(['ok' => false, 'error' => 'Accounts bridge handoff could not be updated.'], 500);
}
