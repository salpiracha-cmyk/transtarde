<?php
declare(strict_types=1);
require __DIR__.'/../../api/fi_credit_advice_link.php';
function check(bool $value,string $message): void {if(!$value)throw new RuntimeException($message);}
$fi=['id'=>'F1','number'=>'FI-100','exporter'=>'TTI','customer'=>'TRANS GRAINS FOODSTUFF TRADING L.L.C','date'=>'2026-10-01','currency'=>'USD','value'=>100000,'allocations'=>[['amount'=>40000]]];
$receipt=['id'=>'ER1','entity'=>'TTI','remitter'=>'TG','date'=>'2026-10-03','transactionCurrency'=>'USD','foreignAmount'=>99990,'pkrBankCredit'=>27000000,'realizationRate'=>280,'bankAdviceRef'=>'ADVICE1','journalId'=>'J1','status'=>'Accounts Approved / Posted'];
$journal=['id'=>'J1','entity'=>'TTI','status'=>'Posted','meta'=>['receiptId'=>'ER1'],'narration'=>'Original narration','totalDebit'=>28000000,'totalCredit'=>28000000];
$root=['fi'=>[$fi]];$store=['revision'=>7,'exportReceipts'=>['ER1'=>$receipt],'journals'=>['J1'=>$journal,'CHG'=>array_replace($journal,['id'=>'CHG']),'TG'=>array_replace($journal,['id'=>'TG','entity'=>'TG'])]];
$links=tt_fi_advice_matches($root,$store);check($links['F1']['status']==='Matched','Two-day, ten-dollar match');check($links['F1']['amountDifference']===10.0,'Difference retained, not absorbed');
$projected=tt_fi_advice_project($store,$root);check($projected['exportReceipts']['ER1']['fiTag']['fiNumber']==='FI-100','Advice gets FI tag');
foreach(['J1','CHG','TG'] as $key)check($projected['journals'][$key]['fiTag']['receiptId']==='ER1','Main, charges and TG mirror get same tag');
check($projected['revision']===7&&$projected['journals']['J1']['narration']==='Original narration'&&$projected['journals']['J1']['totalDebit']===28000000,'Read projection never posts, alters narration or balances');
check(!isset($store['exportReceipts']['ER1']['fiTag'])&&$root['fi'][0]['allocations'][0]['amount']===40000,'Sources and FI utilisation unchanged');
foreach(['date'=>'2026-10-04','foreignAmount'=>99989.99,'entity'=>'BRM','remitter'=>'OTHER CUSTOMER','transactionCurrency'=>'AED','status'=>'Reversed for Amendment','replacementReceiptId'=>'ER2'] as $key=>$value){$other=$store;$other['exportReceipts']['ER1'][$key]=$value;check(tt_fi_advice_matches($root,$other)['F1']['status']!=='Matched','Mismatch rejected: '.$key);}
foreach(['date'=>'2026-02-30','value'=>0,'exporter'=>'','customer'=>'','cancelled'=>true] as $key=>$value){$other=$root;$other['fi'][0][$key]=$value;$result=tt_fi_advice_matches($other,$store);check(($result['F1']['status']??'')!=='Matched','Invalid FI rejected: '.$key);}
$other=$store;$other['journals']['J1']['status']='Reversed';check(tt_fi_advice_matches($root,$other)['F1']['status']!=='Matched','Reversed main journal rejected');
$other=$store;$other['exportReceipts']['ER2']=array_replace($receipt,['id'=>'ER2']);check(tt_fi_advice_matches($root,$other)['F1']['status']==='Ambiguous','Duplicate possible advices never guessed');
$other=$root;$other['fi'][]=array_replace($fi,['id'=>'F2','number'=>'FI-101']);$duplicates=tt_fi_advice_matches($other,$store);check($duplicates['F1']['status']==='Ambiguous'&&$duplicates['F2']['status']==='Ambiguous','Advice never tagged to two possible FIs');
$other=$store;$other['exportReceipts']['ER1']['date']='2026-09-29';check(tt_fi_advice_matches($root,$other)['F1']['status']==='Matched','Date tolerance works in both directions');
$other=$store;$other['exportReceipts']['ER1']['status']='Reversed for Amendment';$removed=tt_fi_advice_project($other,$root);check(!isset($removed['journals']['J1']['fiTag']),'Amendment removes old tag automatically');
$other=$root;$other['fi'][0]['value']=100020;check(!isset(tt_fi_advice_project($store,$other)['exportReceipts']['ER1']['fiTag']),'FI total amendment rechecks match');
$other=$root;$other['fi'][0]['currency']='EUR';$books=$store;$books['exportReceipts']['ER1']['transactionCurrency']='EUR';check(tt_fi_advice_matches($other,$books)['F1']['status']!=='Matched','USD tolerance never applied as EUR or PKR ten units');
$books['exportReceipts']['ER1']['foreignAmount']=100000;check(tt_fi_advice_matches($other,$books)['F1']['status']==='Matched','Other currencies match exact foreign amounts');
$other=$root;$other['fi'][0]['customer']='Amt Enterprise';$books=$store;$books['exportReceipts']['ER1']['remitter']='AMT ENTERPRISE';check(tt_fi_advice_matches($other,$books)['F1']['status']==='Matched','Direct buyer matches case-insensitively');
check(str_contains(tt_fi_advice_label($links['F1']),'01-10-2026'),'Displayed dates DD-MM-YYYY');
echo "Automatic FI/credit advice matching, ambiguity, amendment and read-only projection checks passed.\n";

// Reopening must not lock/rewrite the Accounts book when its invoice inputs are identical.
$base=['fi'=>[$fi],'contracts'=>[['ref'=>'C1','status'=>'Completed']],
 'shipments'=>[['id'=>'L1','kind'=>'lot','contractRef'=>'C1','seller'=>'TG','completed'=>true,'status'=>'Completed',
 'customs'=>['saved'=>true,'invoiceNo'=>'INV1','currency'=>'USD','fiAllocations'=>[]],
 'tgdocs'=>['saved'=>true,'customsInvoiceNo'=>'TG1']]],'audits'=>[]];
$reopened=$base;$reopened['shipments'][0]=array_replace($base['shipments'][0],['completed'=>false,'status'=>'Open','reopenedAt'=>'2026-10-23','reopenedBy'=>'Director','reopenReason'=>'Correction','reopenHistory'=>[['reason'=>'Correction']]]);$reopened['contracts'][0]['status']='Open';$reopened['audits'][]=['action'=>'Reopened'];
check(!tt_receipt_invoice_source_changed(json_encode($base),json_encode($reopened)),'Status-only reopen skips Accounts linking');
check(tt_fi_advice_project($store,$base)===tt_fi_advice_project($store,$reopened),'Skipped reopening projection produces identical Accounts metadata');
foreach(['customs'=>['saved'=>true,'invoiceNo'=>'INV2'],'tgdocs'=>['saved'=>true,'customsInvoiceNo'=>'TG2'],'cancelled'=>true,'seller'=>'TTI','contractRef'=>'C2','id'=>'L2','futureDocumentField'=>'new'] as $field=>$value){$changed=$reopened;$changed['shipments'][0][$field]=$value;check(tt_receipt_invoice_source_changed(json_encode($base),json_encode($changed)),'Document/party change still links: '.$field);}
$changed=$base;$changed['fi'][0]['status']='Cancelled';check(tt_receipt_invoice_source_changed(json_encode($base),json_encode($changed)),'FI status remains a linking input');
check(tt_receipt_invoice_source_changed('',json_encode($base)),'Initial source still links');
check(tt_receipt_invoice_source_changed('invalid','invalid'),'Invalid snapshots cannot bypass linking');
echo "PASS reopening skips only irrelevant Accounts metadata work\n";

$confirmedRoot = $base;
$confirmedLot = &$confirmedRoot['shipments'][0];
$confirmedLot['customs']['fiAllocations'] = [['fiId'=>'F1','allocationId'=>'A1','amount'=>100000]];
$confirmedLot['tgdocs'] = ['saved'=>true,'customsInvoiceNo'=>'TG1','exporter'=>'TTI','currency'=>'USD'];
$confirmedRoot['fi'][0]['allocations'] = [['id'=>'A1','lotId'=>'L1','contractRef'=>'C1','amount'=>100000]];
$confirmedBooks = $store;
$confirmedBooks['exportReceipts']['ER1'] = array_replace($receipt, [
    'date'=>'2026-07-03','foreignAmount'=>100000,
    'allocations'=>[['targetType'=>'UNAPPLIED_TG','foreignAmount'=>100000]]
]);
$reference = ['entity'=>'TTI','bankAdviceRef'=>'ADVICE1','receiptId'=>'ER1','fiNumber'=>'FI-100'];
$display = tt_confirmed_receipt_invoice_display($confirmedBooks, $confirmedRoot, [$reference], 'TTI');
check($display['ER1'][0]['invoiceRef']==='TG1' && $display['ER1'][0]['amount']===100000.0,'Confirmed historical pairing uses the saved invoice');
check(tt_fi_advice_matches($confirmedRoot,$confirmedBooks)['F1']['status']==='Unmatched','Display pairing does not change normal matching');
check(!isset($confirmedBooks['exportReceipts']['ER1']['invoiceUtilisations']),'Display pairing does not mutate Accounts');
check(tt_confirmed_receipt_invoice_display($confirmedBooks,$confirmedRoot,[array_replace($reference,['bankAdviceRef'=>'WRONG'])],'TTI')===[],'A different receipt cannot inherit a display reference');
check(tt_confirmed_receipt_invoice_display($confirmedBooks,$confirmedRoot,[$reference],'BRM')===[],'Display pairing is company scoped');
$confirmedLot['customs']['saved'] = false;
check(tt_confirmed_receipt_invoice_display($confirmedBooks,$confirmedRoot,[$reference],'TTI')===[],'Unconfirmed Customs changes cannot show a receipt as utilised');
