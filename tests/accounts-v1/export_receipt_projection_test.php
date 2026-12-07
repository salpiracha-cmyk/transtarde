<?php
declare(strict_types=1);

// Exercise the production projection without dispatching the HTTP endpoint.
$code = file_get_contents(__DIR__.'/../../api/export_receipts.php');
$start = strpos($code, 'function er_export_receipt_rows(');
$end = strpos($code, 'function er_write_export_receipts_to_ops(', $start);
if ($start === false || $end === false) throw new RuntimeException('Receipt projection source unavailable');
eval(substr($code, $start, $end - $start));

function check_projection(bool $pass, string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

$receipt = [
    'id'=>'ER-TEST', 'date'=>'2026-07-01', 'transactionCurrency'=>'USD',
    'bankAdviceRef'=>'Fixture only', 'realizationRate'=>280.0,
    'allocations'=>[['contractRef'=>'FIXTURE', 'foreignAmount'=>100.0]],
];
$other = ['_accountsReceiptId'=>'ER-OTHER', 'id'=>'ER-OTHER-1'];
$base = ['accountsReceipts'=>[$other], 'otherOperationalData'=>['keep'=>true]];
$projected = er_merge_export_receipt($base, $receipt);
check_projection(count($projected['accountsReceipts']) === 2, 'Missing receipt should be projected');
$persisted = json_decode(json_encode($projected, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
check_projection(er_merge_export_receipt($persisted, $receipt) === $persisted, 'An identical persisted receipt must not cause a write after a numeric JSON round trip');
$changed = array_replace($receipt, ['bankAdviceRef'=>'Replacement fixture']);
$replacement = er_merge_export_receipt($persisted, $changed);
check_projection($replacement['accountsReceipts'][1]['bankAdviceRef'] === 'Replacement fixture', 'Changed receipt should update');
$reversed = array_replace($receipt, ['status'=>'Reversed for Amendment']);
check_projection(er_merge_export_receipt($replacement, $reversed) === $base, 'Reversal must remove only the linked receipt');
check_projection(er_merge_export_receipt($base, $reversed) === $base, 'Replaying a reversal must not cause a write');

function er_write_export_receipts_to_ops(array $receipt): void { $GLOBALS['fixtureRepairIds'][] = $receipt['id']; }
$GLOBALS['fixtureRepairIds'] = [];
$missing = array_replace($receipt, ['id'=>'ER-MISSING']);
er_reconcile_export_receipts(['exportReceipts'=>[$receipt['id']=>$receipt, $missing['id']=>$missing]], $persisted);
check_projection($GLOBALS['fixtureRepairIds'] === ['ER-MISSING'], 'Opening receipts must repair missing projections only');

echo "PASS receipt projection add, no-op replay, update, reversal and read repair\n";
