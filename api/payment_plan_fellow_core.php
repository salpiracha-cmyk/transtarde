<?php
declare(strict_types=1);

require_once __DIR__.'/accounts_ledger_visibility.php';

/** Posted local fellow-exporter receivables, keyed by agreement and invoice. */
function pl_fellow_receivables(array $store, string $entity, string $through = '9999-12-31'): array {
    $deals = array_filter((array)($store['exporterDeals'] ?? []), static fn($deal) =>
        ($deal['entity'] ?? '') === $entity && ($deal['direction'] ?? '') === 'SALE' &&
        ($deal['arrangement'] ?? '') === 'EX_MILL' && ($deal['currency'] ?? '') === 'PKR' &&
        !in_array(strtoupper((string)($deal['status'] ?? '')), ['DELETED','CANCELLED'], true));
    if (!$deals) return [];

    $balances = [];
    $unassigned = [];
    foreach (alv_amendment_books($store)['journals'] ?? [] as $journal) {
        if (($journal['entity'] ?? '') !== $entity || ($journal['status'] ?? '') !== 'Posted' || ($journal['date'] ?? '') > $through) continue;
        $original = $store['journals'][$journal['reversalOf'] ?? ''] ?? $journal;
        foreach ($journal['lines'] ?? [] as $line) {
            $dealId = (string)($line['exporterDealId'] ?? '');
            if (($line['account'] ?? '') !== '1230' || !isset($deals[$dealId])) continue;
            $amount = (int)round(((float)($line['debit'] ?? 0) - (float)($line['credit'] ?? 0)) * 100);
            if (array_key_exists('fellowReceivableInvoice', $line)) {
                $invoice = (string)$line['fellowReceivableInvoice'];
                if($invoice===''){$unassigned[$dealId]=($unassigned[$dealId]??0)+$amount;continue;}
            } elseif (($original['sourceType'] ?? '') === 'FELLOW_EXPORTER_SETTLEMENT') {
                $invoice = trim((string)($line['invoiceRef'] ?? ''));
            } else {
                $unassigned[$dealId] = ($unassigned[$dealId] ?? 0) + $amount;
                continue;
            }
            $balances[$dealId][$invoice] = ($balances[$dealId][$invoice] ?? 0) + $amount;
        }
    }

    $rows = [];
    foreach ($balances as $dealId => $invoices) {
        $deal = $deals[$dealId];
        // Old receipts without an invoice ID stay at agreement level. Reserve
        // their credit against each candidate rather than guessing the invoice.
        $unallocated = max(0, -($unassigned[$dealId] ?? 0));
        $dealBalance = array_sum($invoices) + ($unassigned[$dealId] ?? 0);
        $candidateMax=0;
        foreach ($invoices as $invoice => $balance) {
            $available = min($balance - $unallocated, $dealBalance);
            if ($available <= 0) continue;
            $candidateMax=max($candidateMax,$available);
            $invoice = (string)$invoice;
            $id = hash('sha256', json_encode([$dealId, $invoice], JSON_THROW_ON_ERROR));
            $rows[$id] = ['id'=>$id, 'dealId'=>(string)$dealId, 'partyId'=>(string)($deal['partyId'] ?? ''),
                'payer'=>(string)$deal['party'], 'brand'=>(string)($deal['brand'] ?? ''),
                'agreement'=>(string)(($deal['reference'] ?? '') ?: $dealId), 'invoice'=>$invoice,
                'balance'=>$balance / 100, 'available'=>$available / 100, 'agreementBalance'=>$dealBalance / 100];
        }
        // One cheque may settle multiple dispatches. Keep its allocation at the
        // SODA level instead of inventing which invoice was cleared.
        if(count($invoices)>1&&$dealBalance>0&&$dealBalance>$candidateMax){
            $id=hash('sha256',json_encode([$dealId,''],JSON_THROW_ON_ERROR));
            $rows[$id]=['id'=>$id,'dealId'=>(string)$dealId,'partyId'=>(string)($deal['partyId']??''),
                'payer'=>(string)$deal['party'],'brand'=>(string)($deal['brand']??''),
                'agreement'=>(string)(($deal['reference']??'')?:$dealId),'invoice'=>'','isAgreementLevel'=>true,
                'balance'=>array_sum($invoices)/100,'available'=>$dealBalance/100,'agreementBalance'=>$dealBalance/100];
        }
    }
    return $rows;
}
