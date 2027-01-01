<?php
declare(strict_types=1);
require __DIR__.'/../../api/customer_receivables_core.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function candidate(string $entity,string $invoice,float $amount,string $type='CUSTOMER_EXPORT_SALE'):array{return ['id'=>$invoice,'entity'=>$entity,'candidateType'=>$type,'transactionCurrency'=>'USD','transactionAmount'=>$amount,'journalId'=>'J-'.$invoice,'meta'=>['contractRef'=>'C-'.$entity,'commercialInvoiceNo'=>$invoice,'invoiceStage'=>'Final','customer'=>'Buyer '.$entity]];}
function lot(string $entity,string $invoice,float $amount,string $status='Final'):array{return ['id'=>'LOT-'.$invoice,'kind'=>'lot','seller'=>$entity,'contractRef'=>'C-'.$entity,'commercial'=>['saved'=>true,'status'=>$status,'invoiceNo'=>$invoice,'date'=>'2026-10-08','lastInvoiceValue'=>$amount],'tgdocs'=>['saved'=>true,'invoiceValue'=>999999],'customs'=>['saved'=>true,'invoiceValue'=>888888]];}
$root=['contracts'=>[['ref'=>'C-TG','seller'=>'TG','currency'=>'USD','customer'=>'TG Buyer'],['ref'=>'C-TTI','seller'=>'TTI','currency'=>'USD','customer'=>'TTI Buyer'],['ref'=>'C-BRM','seller'=>'BRM','currency'=>'USD','customer'=>'BRM Buyer']],'shipments'=>[lot('TG','TG-1',1000),lot('TTI','TTI-1',800),lot('TTI','TTI-2',200),lot('BRM','BRM-1',400),lot('TG','DRAFT',123,'Draft')]];
$store=['exportCandidates'=>['TG-1'=>candidate('TG','TG-1',1000),'TTI-1'=>candidate('TTI','TTI-1',700),'PACK'=>candidate('TTI','PACK',999999,'TG_PAKISTAN_INTERCOMPANY')],'exportReceipts'=>[
 ['entity'=>'TTI','status'=>'Accounts Approved / Posted','transactionCurrency'=>'USD','allocations'=>[['targetType'=>'EXPORT_RECEIVABLE','targetId'=>'TTI-1','foreignAmount'=>100]],'invoiceUtilisations'=>[['source'=>'TG PACK CUSTOMS','lotId'=>'LOT-TTI-1','currency'=>'USD','amount'=>999999]]],
 ['entity'=>'TTI','status'=>'Reversed for Amendment','transactionCurrency'=>'USD','allocations'=>[['targetType'=>'EXPORT_RECEIVABLE','targetId'=>'TTI-1','foreignAmount'=>400]]],
 ['entity'=>'BRM','status'=>'Accounts Approved / Posted','transactionCurrency'=>'USD','allocations'=>[['targetType'=>'UNAPPLIED_ADVANCE','contractRef'=>'C-BRM','foreignAmount'=>400]]],
 ['entity'=>'TTI','status'=>'Accounts Approved / Posted','transactionCurrency'=>'USD','allocations'=>[],'invoiceUtilisations'=>[['source'=>'CUSTOMS','lotId'=>'LOT-TTI-2','currency'=>'USD','amount'=>50]]],
 ],'tgBankTransactions'=>[
 ['kind'=>'Receipt','receiptType'=>'EXPORT_RECEIVABLE','sourceCandidateId'=>'TG-1','currency'=>'USD','settlementAmountNative'=>200],
 ['kind'=>'Receipt','receiptType'=>'EXPORT_RECEIVABLE','sourceCandidateId'=>'TG-1','currency'=>'USD','settlementAmountNative'=>900,'status'=>'Reversed for Amendment'],
 ['kind'=>'Receipt','receiptType'=>'CUSTOMER_ADVANCE','contractRef'=>'C-TG','currency'=>'USD','settlementAmountNative'=>9999]
 ],'tgAdvanceApplications'=>[['candidateId'=>'TG-1','amountNative'=>100]]];
$before=serialize([$store,$root]);$result=tt_customer_receivables($store,$root,['TTI','BRM','TG']);$rows=array_column($result['rows'],null,'reference');
check(count($rows)===4,'Four buyer invoices, no pack or duplicate recognition candidate');
check($rows['TG-1']['amount']===700.0,'TG receipt and applied advance counted once; reversed receipt excluded');
check($rows['TTI-1']['amount']===700.0,'Latest buyer CI overrides stale candidate value and receipt reduces it');
check($rows['TTI-2']['amount']===150.0,'Direct FI advance applies only to committed lot');
check($rows['BRM-1']['amount']===400.0,'Unapplied contract advances cannot clear an arbitrary invoice');
check(count($result['drafts'])===1,'Drafts are separate');
check(array_sum(array_column($result['rows'],'amount'))===1950.0,'Group total from customer invoices only');
check($before===serialize([$store,$root]),'Reads create no financial postings');
$limited=tt_customer_receivables($store,$root,['TG']);check(count($limited['rows'])===1&&$limited['rows'][0]['entity']==='TG','Entity permissions do not leak other books');
$store['tgBankTransactions'][]=['kind'=>'Receipt','receiptType'=>'EXPORT_RECEIVABLE','sourceCandidateId'=>'TG-1','currency'=>'USD','settlementAmountNative'=>700];check(!in_array('TG-1',array_column(tt_customer_receivables($store,$root,['TG'])['rows'],'reference'),true),'Fully paid invoices excluded');
echo "Customer receivable source, group, receipt and permission tests passed\n";

$draft=candidate('TG','RETIRED-DRAFT',100);$draft['journalId']=null;$draft['meta']['contractRef']='QA-RETIRED';$draft['meta']['invoiceStage']='Draft';$retiredRoot=['deletedShipments'=>[['contractRef'=>'QA-RETIRED','qaCleanup'=>true,'deletedAt'=>'2026-09-25T00:00:00Z']]];
$archiveBooks=['exportCandidates'=>[$draft['id']=>$draft]];$original=serialize([$retiredRoot,$archiveBooks]);check(tt_cr_retired_draft($draft,$retiredRoot,$archiveBooks),'Exact unposted retired test draft remains active');check(tt_customer_receivables($archiveBooks,$retiredRoot,['TG'])['drafts']===[],'Retired test draft remains in receivables');check(serialize([$retiredRoot,$archiveBooks])===$original,'Archival projection changed source records');
foreach([array_replace_recursive($draft,['journalId'=>'REAL-POST']),array_replace_recursive($draft,['pendingValuation'=>true]),array_replace_recursive($draft,['meta'=>['carryForwardShipmentId'=>'CARRY']]),array_replace_recursive($draft,['meta'=>['invoiceStage'=>'Final']]),array_replace_recursive($draft,['meta'=>['contractRef'=>'OTHER-REAL-CONTRACT']])] as $real)check(!tt_cr_retired_draft($real,$retiredRoot),'Genuine/posted/final/carry-forward/unrelated invoice hidden');
check(!tt_cr_retired_draft($draft,['deletedShipments'=>[['contractRef'=>'QA-RETIRED','qaCleanup'=>true,'restoredAt'=>'2026-10-01']]]),'Restored test contract remains archived');check(!tt_cr_retired_draft($draft,$retiredRoot+['contracts'=>[['ref'=>'QA-RETIRED']]]),'Recreated active contract remains archived');check(!tt_cr_retired_draft($draft,['deletedShipments'=>[['contractRef'=>'QA-RETIRED']]]),'Ordinary deleted shipment treated as owner QA cleanup');
foreach([['exportReceipts'=>[['allocations'=>[['targetId'=>'RETIRED-DRAFT','foreignAmount'=>1]]]]],['tgBankTransactions'=>[['sourceCandidateId'=>'RETIRED-DRAFT','settlementAmountNative'=>1]]],['tgAdvanceApplications'=>[['candidateId'=>'RETIRED-DRAFT','amountNative'=>1]]]] as $funded)check(!tt_cr_retired_draft($draft,$retiredRoot,$funded),'Funded draft was hidden');
echo "PASS exact existing QA-cleanup tombstones retire only unposted/unfunded drafts; original data, posted/final/carry-forward/funded/restored/recreated/unrelated invoices preserved\n";

$contract=['ref'=>'XA-01','seller'=>'TG','issued'=>true,'customerId'=>'BUYER','customer'=>'Old name','currency'=>'AED','incoterm'=>'CIF',
    'packings'=>[['brand'=>'A','size'=>50,'contractRate'=>400],['brand'=>'B','size'=>25,'price'=>475,'freight'=>20,'insurance'=>5]]];
$one=['number'=>'TEST100001-4','truck'=>'TR-1','seal'=>'S1','brand'=>'A','packSize'=>50,'netKg'=>28000,'millNetKg'=>27100,'bags'=>550,'loadedDate'=>'2026-10-08'];
$two=array_replace($one,['number'=>'TEST100002-0','seal'=>'S2','brand'=>'B','packSize'=>25,'millNetKg'=>26000,'loadedDate'=>'2026-10-09']);
$loaded=['id'=>'LOT-A','lotId'=>'XA-01/L01','kind'=>'lot','seller'=>'TG','contractRef'=>'XA-01','buyer'=>'Incorrect lot display','containers'=>2,'millActuals'=>[$one,$two]];
$estimateRoot=['contracts'=>[$contract],'customers'=>[['id'=>'BUYER','name'=>'Contract customer']],'shipments'=>[$loaded]];
$estimate=tt_customer_receivables([],$estimateRoot,['TG'],'2026-10-09',true);
check($estimate['rows']===[]&&count($estimate['provisional'])===1,'One provisional balance with no final invoice');
$provisional=$estimate['provisional'][0];
check($provisional['label']==='Contract customer'&&$provisional['currency']==='AED'&&$provisional['date']==='2026-10-09','Customer, currency and last loading date come from committed sources');
check($provisional['quantityMT']===53.1&&$provisional['amount']===23840.0,'Use physical net tonnes by packing at the saved contract rate');
check(tt_customer_receivables([],$estimateRoot,['TTI'],'2026-10-09',true)['provisional']===[],'TG provisional balance must stay in TG books');
check(tt_customer_receivables([],$estimateRoot,['TG'],'2026-10-08',true)['provisional']===[],'Partial loading excluded in an earlier statement');
check(tt_customer_receivables([],$estimateRoot,['TG'])['provisional']===[],'Posted reports do not include provisional amounts');
foreach([['containers'=>3],['cancelled'=>true],['millActuals'=>[$one,array_replace($two,['millNetKg'=>0])]],['millActuals'=>[$one,array_replace($two,['seal'=>''])]],['millActuals'=>[$one,array_replace($two,['number'=>$one['number']])]]] as $change){
    $changed=$estimateRoot;$changed['shipments']=[array_replace($loaded,$change)];
    check(tt_customer_receivables([],$changed,['TG'],'',true)['provisional']===[],'Incomplete, duplicate and cancelled loads must not generate receivables');
}
$draftDoc=['saved'=>true,'status'=>'Draft','date'=>'2026-10-10','invoiceNo'=>'BUYER-CI','currency'=>'AED','lastInvoiceValue'=>24000.0];
$estimateRoot['shipments'][0]['commercial']=$draftDoc;
check(count(tt_customer_receivables([],$estimateRoot,['TG'],'',true)['provisional'])===1,'Draft remains provisional at the loading value');
$estimateRoot['shipments'][]=array_replace($loaded,['id'=>'LOT-B','lotId'=>'XA-01/L02']);
$estimateRoot['shipments'][0]['commercial']['status']='Final';
$final=tt_customer_receivables([],$estimateRoot,['TG'],'2026-10-10',true);
check(count($final['rows'])===1&&$final['rows'][0]['reference']==='BUYER-CI'&&$final['rows'][0]['amount']===24000.0,'Exact issued invoice replaces its estimate even before Accounts queues a candidate');
check(count($final['provisional'])===1&&$final['provisional'][0]['reference']==='XA-01/L02','Finalizing one lot preserves the other lot estimate');
check(count(tt_customer_receivables([],$estimateRoot,['TG'],'2026-10-09',true)['provisional'])===2,'An earlier statement keeps estimates from before the invoice date');
$candidate=['entity'=>'TG','candidateType'=>'CUSTOMER_EXPORT_SALE','sourceKey'=>'EXPORT|LOT-B','transactionCurrency'=>'AED','transactionAmount'=>23990,
    'meta'=>['contractRef'=>'XA-01','lotRef'=>'XA-01/L02','commercialInvoiceNo'=>'BUYER-CI-2','commercialInvoiceDate'=>'2026-10-11','invoiceStage'=>'Final']];
check(tt_customer_receivables(['exportCandidates'=>[$candidate]],$estimateRoot,['TG'],'2026-10-11',true)['provisional']===[],'Saved final candidate also supersedes the matching loading estimate');
echo "PASS provisional receivables use complete, scoped physical loads and are replaced once by the matching issued invoice\n";

$cad=['paymentCode'=>'CAD100','advancePct'=>20];
$lc=['paymentCode'=>'LC_SIGHT','advancePct'=>20];
$custom=['paymentCode'=>'CUSTOM','advancePct'=>20];
$scan=['paymentCode'=>'ADV_SCAN','advancePct'=>20,'balanceAdditionalEnabled'=>true,'paymentSectionOverride'=>'100% against scanned copies of documents'];
check(tt_cr_contract_advance_pct($cad)===0.0&&tt_cr_contract_advance_pct($lc)===0.0&&tt_cr_contract_advance_pct($custom)===0.0&&tt_cr_contract_advance_pct($scan)===0.0,'No hidden advance for CAD, LC, legacy custom or full scan payment');
check(tt_cr_contract_advance_pct(['paymentCode'=>'ADV_SCAN','advancePct'=>20])===20.0,'Genuine structured advance preserved');
check(tt_cr_contract_advance_pct($custom+['advancePctExplicit'=>true])===20.0,'Explicit custom advance preserved');
check(tt_cr_contract_advance_pct(['paymentCode'=>'ADV100','advancePct'=>20])===100.0,'100% advance preserved');
check(tt_cr_remaining_advance(1000,20,0,1000)===0.0,'Issued full invoice replaces the advance');
check(tt_cr_remaining_advance(1000,20,0,400)===120.0,'Partial shipment leaves advance only on remaining contract value');
check(tt_cr_remaining_advance(1000,20,200,400)===0.0,'Previously paid full advance cannot reappear');
$invoiceRoot=['contracts'=>[['ref'=>'C-TTI','seller'=>'TTI','currency'=>'USD','customer'=>'Test Buyer','paymentCode'=>'ADV_SCAN','advancePct'=>20]],'shipments'=>[lot('TTI','FIRST',1000),lot('TTI','SECOND',800),lot('TTI','DRAFT',200,'Draft')]];
$one=candidate('TTI','FIRST',1000);$one['journalId']=null;
$two=candidate('TTI','SECOND',800);
$books=['exportCandidates'=>['FIRST'=>$one,'SECOND'=>$two],'exportReceipts'=>[['entity'=>'TTI','transactionCurrency'=>'USD','status'=>'Accounts Approved / Posted','allocations'=>[['targetType'=>'EXPORT_RECEIVABLE','targetId'=>'SECOND','foreignAmount'=>800]]]]];
$projection=tt_cr_receipt_invoice_projection($books,$invoiceRoot,'TTI');
check($projection['issuedTotals']['C-TTI|USD']===1800.0,'Fully settled invoices also suppress obsolete advances');
check(count($projection['pending'])===1&&$projection['pending'][0]['reference']==='FIRST'&&$projection['pending'][0]['amount']===1000.0,'Full pending issued balance, not a draft or advance');
check(tt_cr_receipt_invoice_projection($books,$invoiceRoot,'BRM')['pending']===[],'Pending receipts do not cross companies');
check(tt_cr_receipt_invoice_projection($books,$invoiceRoot,'TTI','2026-10-07')['pending']===[],'An earlier receipt date does not consume a later issued invoice');
echo "PASS issued invoice and true advance projection, no phantom CAD/scan advances\n";
