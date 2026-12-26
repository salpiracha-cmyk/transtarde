<?php
declare(strict_types=1);

require dirname(__DIR__).'/auth_store.php';
require_once __DIR__.'/accounts_shipment_source.php';
require_once __DIR__.'/export_fi_delete_core.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');

function tt_export_fi_delete_response(array $result, int $status = 200): never {
    http_response_code($status);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    $user = tt_require_login();
    if (!in_array($user['role'] ?? '', ['Super Admin','Director'], true) || !tt_user_can_open_module($user, 'Exports') ||
        !tt_user_can_module_action($user, 'Exports', 'fi', 'Delete')) {
        tt_export_fi_delete_response(['ok'=>false, 'error'=>'FI deletion requires Director or Super Admin access.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        tt_export_fi_delete_response(['ok'=>false, 'error'=>'Method not allowed.'], 405);
    }
    $intent = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($intent) || !tt_verify_csrf((string)($intent['csrf'] ?? ''))) {
        tt_export_fi_delete_response(['ok'=>false, 'error'=>'Refresh the page and sign in before deleting.'], 419);
    }
    $confirmed = tt_fi_advice_read_json(TT_DATA_DIR.'/receipt-history-invoice-references.json');
    $path = TT_DATA_DIR.'/accounts.json';
    $accounts = null;
    try {
        $books = [];
        if (is_file($path)) {
            $accounts = fopen($path, 'rb');
            if (!$accounts || !flock($accounts, LOCK_SH)) throw new RuntimeException('Accounts source unavailable.');
            $books = json_decode((string)stream_get_contents($accounts), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($books)) throw new RuntimeException('Accounts source is invalid.');
        }
        // Match the Accounts-to-Exports lock order used by receipt synchronisation.
        // Hold the shared lock so a posting cannot change the eligibility check before deletion.
        tt_mutate_exports_root(static fn(array $root): array => tt_export_fi_delete($root, $books, $confirmed, $user, $intent), $user, 'Exports');
    } finally {
        if (is_resource($accounts)) fclose($accounts);
    }
    tt_export_fi_delete_response(['ok'=>true, 'id'=>$intent['id']]);
} catch (DomainException $error) {
    tt_export_fi_delete_response(['ok'=>false, 'error'=>$error->getMessage()], 409);
} catch (Throwable $error) {
    error_log('FI deletion: '.$error->getMessage());
    tt_export_fi_delete_response(['ok'=>false, 'error'=>'Deletion could not be confirmed. Retry the same FI or refresh the register.'], 503);
}
