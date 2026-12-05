<?php
declare(strict_types=1);
require_once __DIR__.'/../../api/bag_estimates_core.php';
function be_check(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);}
$bs=['bagPurchaseOrders'=>['P1'=>['entity'=>'TTI','poNo'=>'P1','supplier'=>'Example Bags','shipmentId'=>'S1','contractRef'=>'ASAS','issuedAt'=>'2026-09-01','lines'=>[['lineKey'=>'L1','packingSize'=>'40 kg','bagType'=>'Woven','orderedQty'=>1000,'receivedQty'=>400],['lineKey'=>'L2','packingSize'=>'50 kg','bagType'=>'Woven','orderedQty'=>800,'receivedQty'=>300]]]],'journals'=>[],'bagSupplierBills'=>[]];
foreach([['OLD40','40 kg',50,100],['OLD50','50 kg',70,100],['BILLED','40 kg',50,100]] as [$id,$packing,$rate,$quantity]){
 $bs['journals']['J'.$id]=['status'=>'Posted','entity'=>'TTI','date'=>'2026-09-01'];
 $bs['bagSupplierBills'][$id]=['entity'=>'TTI','status'=>'Posted','supplier'=>'Example Bags','sellerInvoice'=>$id,'sellerInvoiceDate'=>'2026-09-01','journalId'=>'J'.$id,'packingSize'=>$packing,'bagType'=>'Woven','bags'=>$quantity,'baseAmount'=>$rate*$quantity,'totalAmount'=>$rate*$quantity*1.18,'gstRate'=>18];
}
$bs['bagSupplierBills']['BILLED']+=['poNo'=>'P1','lineKey'=>'L1'];
$bv=['tt30bags'=>[['id'=>1,'poNo'=>'P1','_ttBridge'=>'exports','_ttBridgeId'=>'contract|1'],['id'=>2,'poNo'=>'P1','_ttBridge'=>'exports','_ttBridgeId'=>'contract|2']],'tt33bagreceipts'=>[['id'=>1,'bagId'=>1,'date'=>'2026-09-15','qty'=>400],['id'=>2,'bagId'=>2,'date'=>'2026-09-15','qty'=>300],['id'=>3,'bagId'=>1,'date'=>'2026-10-15','qty'=>600]]];
$before=[$bs,$bv];$r=bag_estimates_rows($bs,'2026-09-30',$bv);$rows=$r['rows'];
be_check(count($rows)===2,'one estimate per received unbilled packing line');be_check($rows[0]['quantity']===300.&&$rows[0]['grossAmount']===17700.,'40 kg received quantity less posted bill, multiplied by comparable rate and tax');
be_check($rows[1]['quantity']===300.&&$rows[1]['grossAmount']===24780.,'50 kg uses its own comparable rate');be_check($rows[0]['whtAmount']===null&&$rows[0]['sourceKey']==='BAG|P1|L1','unknown withholding is explicit and gross not inflated');
be_check($before===[$bs,$bv],'no book or operational mutation');
be_check(bag_estimates_rows($bs,'2026-09-14',$bv)['rows']===[],'orders and future deliveries are not actual quantities');
$bs['bagSupplierBills']['BILLED']['bags']=400;be_check(count(bag_estimates_rows($bs,'2026-09-30',$bv)['rows'])===1,'actual bill automatically retires received estimate');
$bs['bagSupplierBills']['BILLED']['status']='Cancelled';be_check(bag_estimates_rows($bs,'2026-09-30',$bv)['rows'][0]['quantity']===400.,'cancelled actual bill restores estimate');
$bs['bagPurchaseOrders']['P1']['lines'][1]['brand']='GHAZAL';
$bs['bagSupplierBills']['OLD50']['brand']='MEGA';
$comparable=bag_estimates_rows($bs,'2026-09-30',$bv)['rows'][1];
be_check($comparable['grossAmount']===24780.&&str_contains($comparable['rateSource'],'MEGA'),
    'A comparable posted bill with the same supplier and bag specification supplies the estimate, with the source brand visible');
$bs['bagSupplierBills']['OLD50']['packingSize']='25 kg';
$missing=bag_estimates_rows($bs,'2026-09-30',$bv)['rows'][1];
be_check($missing['amount']===null&&!$missing['excluded']&&$missing['reviewRequired']&&str_contains($missing['label'],'GHAZAL'),
    'a different packing does not supply the rate and the unpriced receipt remains visible for review');
require_once __DIR__.'/../../api/group_management_core.php';
$reviewed=gm_cashflow_review([$missing],[$missing['id']=>['stamp'=>gm_cashflow_stamp($missing),'bagRate'=>72.5]],true);
be_check($reviewed['rows'][0]['amount']===-21750.,'entered gross price is multiplied by the unbilled receipt count on the server');
$bv['tt33bagreceipts'][]=$bv['tt33bagreceipts'][0];be_check(bag_estimates_rows($bs,'2026-09-30',$bv)['rows'][0]['quantity']===400.,'duplicate receipt ID not counted twice');
$bv['tt33bagreceipts']=[];$r=bag_estimates_rows($bs,'2026-09-30',$bv);be_check(!$r['rows']&&count($r['warnings'])>0,'undated snapshot received quantity never backdated');
echo "PASS automatic bag estimates: actual dated receipts, packing-specific history, partial bills, cancellation, no guessed WHT, missing-evidence holds and immutable sources\n";

$outsideOrder=['poNo'=>'P2','supplier'=>'Example Bags','issuedAt'=>'2026-10-01T10:00:00+05:00',
    'lines'=>[['brand'=>'GHAZAL','type'=>'Woven','size'=>50,'unit'=>'KG']]];
$site='Khan Rice Mills, Punjab';
$cargo=['number'=>'ABCU123456-7','location'=>$site,'brand'=>'GHAZAL','packing'=>'50 KG Woven','bags'=>540,'date'=>'2026-10-03'];
$lot=['id'=>'OUT','kind'=>'lot','seller'=>'TTI','contractRef'=>'OUT',
    'loadingPlan'=>['allocations'=>[['name'=>$site,'type'=>'Ex-Mill','packIndex'=>0]]],
    'millActuals'=>[$cargo],'bl'=>['draftSaved'=>true,'date'=>'2026-10-03','containers'=>[$cargo]]];
$own=['id'=>'OWN','kind'=>'lot','seller'=>'TTI','contractRef'=>'OUT',
    'loadingPlan'=>['allocations'=>[['name'=>'TTI Rice Mills','type'=>'Own Mill']]],'millActuals'=>[
        array_replace($cargo,['number'=>'ABCU123457-8','location'=>'TTI Rice Mills'])]];
$catalog=[['ref'=>'OUT','seller'=>'TTI','packingUnit'=>'KG','packings'=>[['size'=>50,'brand'=>'GHAZAL']]]];
$outsideValues=['transtrade_export_v3_operational'=>['contracts'=>$catalog,'shipments'=>[
    ['id'=>'PROC','seller'=>'TTI','contractRef'=>'OUT','bagOrders'=>[$outsideOrder]],$lot,$own]],
    'tt30bags'=>[['id'=>31,'poNo'=>'P2','poLineKey'=>'L1','_ttBridge'=>'exports','contractRef'=>'OUT',
        'brand'=>'GHAZAL','size'=>'50 KG','mill'=>$site,'supplier'=>'Example Bags','received'=>0]],
    'tt40exinstructions'=>[['id'=>'EXT','_ttBridge'=>'exports','shipmentId'=>'OUT','contractRef'=>'OUT','entity'=>'TTI',
        'brand'=>'GHAZAL','packing'=>'50 KG Woven','mill'=>$site]],
    'tt35exload'=>[['instructionId'=>'EXT','container'=>'ABCU1234567','date'=>'2026-10-03','bags'=>540,
        'serverPosted'=>true,'kg'=>27000]]];
$outsideBooks=$before[0];
$outsideBooks['bagPurchaseOrders']=['P2'=>['entity'=>'TTI','poNo'=>'P2','supplier'=>'Example Bags','contractRef'=>'OUT',
    'issuedAt'=>'2026-10-01','lines'=>[['lineKey'=>'L1','brand'=>'GHAZAL','bagType'=>'Woven','packingSize'=>'50 KG','orderedQty'=>550,'receivedQty'=>0]]]];
$outsideBooks['bagSupplierBills']['OLD50']['brand']='GHAZAL';
$accepted=bag_estimates_rows($outsideBooks,'2026-10-03',$outsideValues)['rows'];
be_check(count($accepted)===1&&$accepted[0]['quantity']===540.&&count($accepted[0]['outsideLoadingReceipts'])===1&&
    str_contains($accepted[0]['label'],$site),'The same container in the outside-mill feed, Mill actuals and B/L produces one receipt. TTI still needs its own manual receipt.');
be_check(bag_estimates_rows($outsideBooks,'2026-10-02',$outsideValues)['rows']===[],'Never backdate accepted bags before loading');
$outsideValues['tt30bags'][0]['received']=200;
$outsideValues['tt33bagreceipts']=[['id'=>99,'bagId'=>31,'qty'=>200,'date'=>'2026-10-02']];
$accepted=bag_estimates_rows($outsideBooks,'2026-10-03',$outsideValues)['rows'][0];
be_check($accepted['quantity']===540.&&$accepted['outsideAcceptedQty']===340.,'Manual receipts overlap the confirmed usage and are counted once');
$outsideBooks['bagSupplierBills']['OLD50']['poNo']='P2';
$outsideBooks['bagSupplierBills']['OLD50']['lineKey']='L1';
$outsideBooks['bagSupplierBills']['OLD50']['sellerInvoiceDate']='2026-10-03';
$remaining=bag_estimates_rows($outsideBooks,'2026-10-03',$outsideValues)['rows'][0];
be_check($remaining['quantity']===440.,'A posted invoice replaces only the quantity it covers');
$documentOnly=$outsideValues;
$documentOnly['transtrade_export_v3_operational']['shipments'][0]['seller']='TG';
$documentOnly['transtrade_export_v3_operational']['shipments'][0]['bagOrders'][0]['deliverTo']=$site;
$documentOnly['tt30bags']=[];$documentOnly['tt33bagreceipts']=[];
$documentRows=bag_estimates_rows($outsideBooks,'2026-10-03',$documentOnly)['rows'];
be_check(count($documentRows)===1&&$documentRows[0]['quantity']===440.,
    'The original PO delivery mill and the customs company from its unique lot resolve a historical order without a Mill handoff');
$completeValues=$outsideValues;
$completeValues['transtrade_export_v3_operational']['shipments'][1]['containers']=1;
array_pop($completeValues['transtrade_export_v3_operational']['shipments']);
$complete=bag_estimates_rows($outsideBooks,'2026-10-03',$completeValues)['rows'][0];
$ordered=(float)$outsideBooks['bagPurchaseOrders']['P2']['lines'][0]['orderedQty'];
be_check($complete['quantity']===$ordered-100.,'A complete outside lot accepts the full unbilled order quantity.');
be_check(bag_estimates_rows($outsideBooks,'2026-10-02',$completeValues)['rows'][0]['quantity']===200.,
    'The completed-lot PO allowance starts on the actual loading date.');
$completeValues['transtrade_export_v3_operational']['shipments'][1]['millActuals']=[];
$completeValues['transtrade_export_v3_operational']['shipments'][1]['bl']['containers'][0]['bags']=0;
$completeValues['tt35exload']=[];
$fromBl=bag_estimates_rows($outsideBooks,'2026-10-03',$completeValues)['rows'][0];
be_check($fromBl['quantity']===$complete['quantity'],'The confirmed B/L container can cover the PO before the outside mill sends bag counts.');
$outsideValues['tt35exload'][0]['bags']=550;
$conflicted=obr_receipts($outsideValues);
be_check(empty($conflicted['receipts'])&&count($conflicted['warnings'])===1,'A conflicting saved bag quantity requires review');
