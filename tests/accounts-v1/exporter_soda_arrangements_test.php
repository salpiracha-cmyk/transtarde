<?php
declare(strict_types=1);
require __DIR__.'/../../api/directors_trading_core.php';require __DIR__.'/../../api/bank_entries_core.php';require __DIR__.'/../../api/shipment_estimates_core.php';
function tt_next_post_id(array $rows,...$args){return 'POST-'.(count($rows)+1);}
function near($a,$b,$m){if(abs($a-$b)>.005)throw new RuntimeException($m.': '.$a.' != '.$b);}
function yes($v,$m){if(!$v)throw new RuntimeException($m);}
function rejects($f,$m){try{$f();}catch(DomainException){return;}throw new RuntimeException($m);}
$u=['id'=>1,'username'=>'Fixture'];$parties=[['id'=>'HKM','name'=>'Haji Khushi Mohammed'],['id'=>'KHAN','name'=>'Khan Rice Mills']];
$base=['entity'=>'TTI','date'=>'2026-10-01','direction'=>'SALE','arrangement'=>'EX_MILL','partyId'=>'HKM','currency'=>'PKR','price'=>109000,'priceUnit'=>'KG','quantityMT'=>3500,'incoterm'=>'EX_MILL','fx'=>1,'fobEstimateUSDPerMT'=>0,'bankEstimatePct'=>0,'recoveryPct'=>60,'bagRatePKRPerKg'=>1,'terms'=>'HKM handles bags, lifting and collections. Buyer Chaudry Shafiq is narration only.'];
$d=dt_deal($base,$parties)+['id'=>'HK','loadings'=>[],'settlementPosts'=>[],'payments'=>[]];$s=['journals'=>[],'exporterDeals'=>['HK'=>$d],'inventoryCostRates'=>[['id'=>'COST','entity'=>'TTI','product'=>'5% WHITE','effectiveFrom'=>'2026-10-01','costPerKg'=>95,'inventoryAccount'=>'1320']]];
$advance=dt_advance($s,$d,['amountPKR'=>5000000,'bankId'=>'CASH|TTI','reference'=>'HKM-ADV'],$u,'2026-10-01');near(dt_book_balance($s,'HK','2026-10-01'),-5000000,'Advance is a customer credit before sales');yes(count($s['journals'])===1,'One bank receipt only');yes(!in_array('4100',array_column($s['journals'][$advance['postId']]['lines'],'account')),'Advance is not sales income');
$s['exporterDeals']['HK']=$d;$w=dt_working($s,$d,[],'2026-10-02',[]);near($w['rawRequiredBeforeStockMT'],3500/.6,'Raw equivalent is final rice demand divided by recovery');near($w['loadedMT'],0,'Advance does not move stock');
$native=[['ref'=>'HK|MILL|M1','exporterDealId'=>'HK','entity'=>'TTI','displayName'=>'5% WHITE','containers'=>[['id'=>'TRUCK1','date'=>'2026-10-02','net'=>40000],['id'=>'TRUCK2','date'=>'2026-10-02','net'=>20000]]]];
$before=serialize($native);$w=dt_working($s,$d,[],'2026-10-02',$native);near($w['settlementPKR'],60*108000,'Bags estimate deducted once from gross');near($w['remainingMT'],3440,'Saved truck quantities reduce commitment');rejects(fn()=>dt_post_settlement($s,$d,$w,$u,'2026-10-02'),'Unreviewed bags must not post');
$d['bagDeductionPKR']=60000;$d['localReviewHash']=dt_local_review_hash($s,$d,dt_native_state($d,$native,'2026-10-02'));$w=dt_working($s,$d,[],'2026-10-02',$native);rejects(fn()=>dt_post_settlement($s,$d,$w,$u,'2026-10-02'),'Existing local-sale control still requires its exception reason');$post=dt_post_settlement($s,$d,$w,$u,'2026-10-02','Director-reviewed HKM local sale');yes(in_array('4200',array_column($s['journals'][$post['postId']]['lines'],'account')),'Ex-mill belongs to local revenue, not export revenue');near(dt_book_balance($s,'HK','2026-10-02'),1480000,'Net loading value less advance');$revenue=0.;$packing=0.;foreach($s['journals'][$post['postId']]['lines'] as $line){if($line['account']==='4200')$revenue+=$line['credit']-$line['debit'];if($line['account']==='5300')$packing+=$line['debit']-$line['credit'];}near($revenue,60*109000,'Revenue retains bags-inclusive gross sale');near($packing,60000,'HKM bags withholding is packaging consumed');yes($d['loadings']===[],'Local SODA never invents export invoice loadings');yes(serialize($native)===$before,'Posting never repeats stock movement');
$s['exporterDeals']['HK']=$d;$flow=dt_cashflow($s,[],'TTI','2026-10-02',$native)[0];near($flow['loadedForecastOnlyPKR'],0,'Posted loaded amount replaces forecast');near($flow['totalExpectedPKR'],3500*108000-5000000,'Advance counted once in total expected account');rejects(fn()=>dt_post_settlement($s,$d,$w,$u,'2026-10-02'),'Retry must not duplicate revenue or COGS');
$native[0]['containers'][]=['id'=>'TRUCK3','date'=>'2026-10-03','net'=>10000];$w=dt_working($s,$d,[],'2026-10-03',$native);yes(!$w['rows'][0]['expensesComplete'],'Additional truck invalidates review');
rejects(fn()=>dt_deal(array_replace($base,['direction'=>'PURCHASE']),$parties),'Ex-mill purchase rejected');rejects(fn()=>dt_deal(array_replace($base,['recoveryPct'=>101]),$parties),'Impossible recovery rejected');
// Partnership: USD 590 is buyer revenue, never a fabricated supplier purchase rate.
$p=dt_deal(array_replace($base,['arrangement'=>'PARTNERSHIP','direction'=>'PURCHASE','partyId'=>'KHAN','incoterm'=>'CNF','currency'=>'USD','price'=>590,'priceUnit'=>'MT','fx'=>280,'quantityMT'=>100,'contractRef'=>'AMT','freightEstimateUSDPerMT'=>30,'fobEstimateUSDPerMT'=>0,'goodsEstimatePKRPerMT'=>100000,'partnerSharePct'=>50,'terms'=>'50/50 profit and loss. Khan purchases and processes; TTI ships.']),$parties)+['id'=>'KH','loadings'=>[],'settlementPosts'=>[],'payments'=>[]];
$lot=['id'=>'L1','lot'=>'AMT/L01','contract'=>'AMT','pakistanExporter'=>'TTI','quantityMT'=>100,'invoice'=>'INV1','invoiceDate'=>'2026-10-02','invoiceSaved'=>true,'contractPrice'=>590,'currency'=>'USD'];$lots=['L1'=>$lot];$p['loadings'][]=dt_loading([],$p,['date'=>'2026-10-02','asOf'=>'2026-10-03','quantityMT'=>100,'shipmentId'=>'L1'],$lots);$s=['journals'=>[],'exporterDeals'=>['KH'=>$p]];$w=dt_working($s,$p,$lots,'2026-10-03');yes($w['totalProfitPKR']===null,'Unknown supplier cost never becomes zero profit cost');near($w['settlementPKR'],10000000,'Supplier payable estimate comes from goods estimate');rejects(fn()=>dt_post_settlement($s,$p,$w,$u,'2026-10-03'),'Missing supplier cost blocks final posting');
$p['loadings'][0]['supplierGoodsCostPKR']=10000000;
$s['supplierBills']=['F'=>['entity'=>'TTI','billDate'=>'2026-10-02','status'=>'Outstanding','supplierPayableTotal'=>840000,'category'=>'FREIGHT','sourceRecord'=>['shipmentId'=>'L1']],'O'=>['entity'=>'TTI','billDate'=>'2026-10-02','status'=>'Paid','supplierPayableTotal'=>100000,'category'=>'OTHER','sourceRecord'=>['shipmentId'=>'L1']]];
$s['exportCandidates']=['INV'=>['transactionAmount'=>59000,'meta'=>['contractRef'=>'AMT','lotRef'=>'L1']]];$s['exportReceipts']=[['id'=>'R','entity'=>'TTI','date'=>'2026-10-03','status'=>'Posted','realizationRate'=>280,'allocations'=>[['targetId'=>'INV','foreignAmount'=>59000]],'deductions'=>[['amount'=>20000]]]];
$p['loadings'][0]['expensesComplete']=true;$p['loadings'][0]['reviewHash']=dt_source_hash($s,$p['loadings'][0],$lots,'2026-10-03');$w=dt_working($s,$p,$lots,'2026-10-03');near($w['totalProfitPKR'],59000*280-840000-100000-20000-10000000,'Paid and unpaid shipment charges plus goods cost deducted exactly once');near($w['settlementPKR'],10000000,'Supplier receives full goods cost; profit share not automatically posted');$post=dt_post_settlement($s,$p,$w,$u,'2026-10-03');near(dt_book_balance($s,'KH','2026-10-03'),-10000000,'Goods payable in Khan account');
$s['supplierBills']['F']['supplierPayableTotal']=940000;$w=dt_working($s,$p,$lots,'2026-10-03');yes(!$w['rows'][0]['expensesComplete'],'Changed unpaid bill invalidates settlement review');near($w['totalProfitPKR'],59000*280-940000-100000-20000-10000000,'Profit responds to unpaid bill amendment');
yes(count(dt_soda_account($s,$p,'2026-10-03'))===1,'SODA account shows original goods settlement');
// Loaded estimates are distinct from unloaded commitments and actual receipt journals.
$localState=['journals'=>[],'exporterDeals'=>['HK'=>dt_deal($base,$parties)+['id'=>'HK','loadings'=>[],'settlementPosts'=>[],'payments'=>[]]]];$source=dt_loaded_cashflow(['rows'=>[],'warnings'=>[]],$localState,[],['tt35exportersale'=>json_encode($native)],'2026-10-03');near($source['rows'][0]['amount'],70*108000,'Loaded HKM forecast automatically enters cash flow');yes(count($source['rows'])===1,'One SODA forecast only');
echo "PASS ex-mill advances, actual truck quantities, net bags, stock cost, no duplicate stock/invoice, reviewed settlement, cashflow replacement, raw recovery and partnership paid/unpaid costs/profit\n";
// The main cash flow must retain posted exporter receivables and customer advances,
// while preserving its existing exclusions for personal/staff controls.
$cashBooks=['journals'=>[],'exporterDeals'=>['HK'=>dt_deal($base,$parties)+['id'=>'HK','loadings'=>[],'settlementPosts'=>[],'payments'=>[]]],'inventoryCostRates'=>[['id'=>'COST','entity'=>'TTI','product'=>'5% WHITE','effectiveFrom'=>'2026-10-01','costPerKg'=>95,'inventoryAccount'=>'1320']]];$cd=$cashBooks['exporterDeals']['HK'];
$cashOps=['tt35exportersale'=>json_encode([array_replace($native[0],['containers'=>array_slice($native[0]['containers'],0,2)])])];
dt_advance($cashBooks,$cd,['amountPKR'=>5000000,'bankId'=>'CASH|TTI','reference'=>'CASHFLOW-ADV'],$u,'2026-10-01');$cashBooks['exporterDeals']['HK']=$cd;
$flow=gm_cashflow_source($cashBooks,'2026-10-02',[],[],$cashOps);$included=array_values(array_filter($flow['rows'],static fn($r)=>empty($r['excluded'])&&($r['exporterDealId']??'')==='HK'));near(array_sum(array_column($included,'amount')),1480000,'Main cash flow automatically nets saved partial loading and actual advance');yes(count($included)===1&&$included[0]['postedAmount']===-5000000.,'The net row includes the original advance once');yes($included[0]['estimateStatus']==='ESTIMATE'&&str_contains($included[0]['label'],'partial loading')&&count($included[0]['estimateLines'])===2,'Two per-truck estimates explain the partial-loading balance');
$cd['bagDeductionPKR']=60000;$cn=dt_native_state($cd,json_decode($cashOps['tt35exportersale'],true),'2026-10-02');$cd['localReviewHash']=dt_local_review_hash($cashBooks,$cd,$cn);$cw=dt_working($cashBooks,$cd,[],'2026-10-02',json_decode($cashOps['tt35exportersale'],true));dt_post_settlement($cashBooks,$cd,$cw,$u,'2026-10-02','Reviewed local SODA');$cashBooks['exporterDeals']['HK']=$cd;
$flow=gm_cashflow_source($cashBooks,'2026-10-02',[],[],$cashOps);$included=array_values(array_filter($flow['rows'],static fn($r)=>empty($r['excluded'])&&($r['exporterDealId']??'')==='HK'));near(array_sum(array_column($included,'amount')),1480000,'Posting replaces estimate without losing the actual party balance');yes(count($included)===1&&str_contains($included[0]['label'],'FINAL / POSTED'),'Final amount has a clear SODA narration and no duplicate estimate');
dt_payment($cashBooks,$cd,['amountPKR'=>1480000,'bankId'=>'CASH|TTI','reference'=>'CASHFLOW-BALANCE'],$u,'2026-10-02');$cashBooks['exporterDeals']['HK']=$cd;$flow=gm_cashflow_source($cashBooks,'2026-10-02',[],[],$cashOps);$included=array_filter($flow['rows'],static fn($r)=>empty($r['excluded'])&&($r['exporterDealId']??'')==='HK');near(array_sum(array_column($included,'amount')),0,'Final receipt removes the settled receivable');
$issued=json_decode($cashOps['tt35exportersale'],true);$issued[0]['containers'][0]['gatePass']='GP-123';$repeat=gm_cashflow_source($cashBooks,'2026-10-02',[],[],['tt35exportersale'=>json_encode($issued)]);near(array_sum(array_column(array_filter($repeat['rows'],static fn($r)=>empty($r['excluded'])&&($r['exporterDealId']??'')==='HK'),'amount')),0,'Issuing/reprinting a gate pass does not create another cash-flow amount');
echo "PASS main cash flow: partial loading estimate, actual advance, final replacement, balance receipt and gate-pass non-duplication\n";
$instructionChoices=['mills'=>[['id'=>'M1','name'=>'Own Mill']],'stocks'=>[]];$pd=dt_deal(array_replace($base,['product'=>'White rice 5% broken']),$parties)+['id'=>'PLAN','loadings'=>[],'settlementPosts'=>[],'payments'=>[]];$plan=['productionMillId'=>'M1','productionStockName'=>'5% WHITE','brand'=>'HKM BRAND','specificationMode'=>'FULL','fullSpecification'=>'White rice, maximum 5% broken; moisture as agreed.','productionNotes'=>'HKM supplies the bags.','productionBagTareGrams'=>80];$issued=dt_production_instruction($pd,$plan,$instructionChoices,[],'2026-10-02');yes($issued['productionReady']&&$issued['productionMillName']==='Own Mill'&&$issued['brand']==='HKM BRAND','Accounts/Directors issues the plan with assigned mill and brand');yes($issued['fullSpecification']===$plan['fullSpecification'],'Full mill specification is retained');rejects(fn()=>dt_production_instruction($pd,array_replace($plan,['productionMillId'=>'OTHER']),$instructionChoices,[],'2026-10-02'),'Different mill rejected');
rejects(fn()=>dt_production_instruction($pd,array_replace($plan,['fullSpecification'=>'']),$instructionChoices,[],'2026-10-02'),'A full specification cannot be blank');$brief=dt_production_instruction($pd,array_replace($plan,['specificationMode'=>'BRIEF','fullSpecification'=>'']),$instructionChoices,[],'2026-10-02');yes($brief['specificationMode']==='BRIEF','Brief specification uses the saved SODA product');
$already=[['ref'=>'PLAN|MILL|M1','exporterDealId'=>'PLAN','entity'=>'TTI','millName'=>'Own Mill','brand'=>'HKM BRAND','stockSourceName'=>'5% WHITE','displayName'=>'5% WHITE','containers'=>[['id'=>'P1','date'=>'2026-10-02','net'=>1000]]]];rejects(fn()=>dt_production_instruction($issued,array_replace($plan,['productionStockName'=>'OTHER']),$instructionChoices,$already,'2026-10-02'),'Dispatched stock cannot be silently reassigned');echo "PASS Director production instruction: assigned mill/brand/output, brief/full specification, exact routing and historical dispatch protection\n";

$typed=dt_production_instruction($pd,array_replace($plan,['productionVariety'=>'IRRI-6 Parboil Rice']),$instructionChoices,[],'2026-10-02');
yes($typed['productionStockName']==='IRRI-6 Parboiled / Sella Rice — HKM BRAND','Structured variety generates canonical branded stock');
yes($typed['product']===$pd['product']&&$typed['fullSpecification']===$plan['fullSpecification'],'Variety does not erase SODA quality specification');
rejects(fn()=>dt_production_instruction($pd,array_replace($plan,['productionVariety'=>'5% broken']),$instructionChoices,[],'2026-10-02'),'Quality cannot substitute for structured variety');
echo "PASS structured instruction variety, canonical stock and retained specification\n";


$exposureDate='2026-10-05';
$khan=dt_deal(array_replace($base,['arrangement'=>'PARTNERSHIP','direction'=>'PURCHASE','partyId'=>'KHAN','incoterm'=>'FOB','currency'=>'USD','price'=>590,'fx'=>280,'quantityMT'=>54,'contractRef'=>'AMT','goodsEstimatePKRPerMT'=>101,'partnerSharePct'=>50,'billingWeightBasis'=>'NET']),$parties)+['id'=>'KHAN-OUT'];
$cargo=['number'=>'KHIU100001-1','loadingDate'=>'2026-10-04','location'=>'Khan Rice Mills, Punjab','netKg'=>27000,'grossKg'=>27200];
$shipment=['id'=>'LOT-X','kind'=>'lot','contractRef'=>'AMT','lotId'=>'AMT/L01','seller'=>'TTI','millActuals'=>[$cargo],'bl'=>['draftSaved'=>true,'rows'=>[$cargo,array_replace($cargo,['number'=>'KHIU100002-2'])]]];
$root=['contracts'=>[['ref'=>'AMT','seller'=>'TTI','currency'=>'USD','incoterm'=>'FOB','packings'=>[['price'=>590]]]],'shipments'=>[$shipment]];
$books=['exporterDeals'=>[$khan['id']=>$khan]];
$rows=fe_exposure_rows($books,$root,[],'TTI',$exposureDate);
yes(count($rows)===2&&$rows[0]['quantityKg']===54000.&&$rows[0]['amount']===null,'Mill and B/L count each container once, and ambiguous legacy PKR/MT rate is held');
yes(!fe_exposure_rows($books,$root,[],'BRM',$exposureDate),'Different company cannot inherit the payable');
$unassigned=$root;$unassigned['shipments'][0]['seller']='TG';
yes(!fe_exposure_rows($books,$unassigned,[],'TTI',$exposureDate),'A TG shipment requires a saved Pakistan exporter before recognizing its payable');
$khan['goodsEstimatePKRPerMT']=101000.;
$books['exporterDeals'][$khan['id']]=$khan;
$rows=fe_exposure_rows($books,$root,[],'TTI',$exposureDate);
near($rows[0]['amount'],-5454000,'Full rice cost is a party payable as soon as loading numbers and weights are saved');
near($rows[1]['amount'],-1733400,'The saved 50% share uses profit after rice cost');
$books['exporterDeals'][$khan['id']]['partnerSharePct']=66.;
$rows=fe_exposure_rows($books,$root,[],'TTI',$exposureDate);
near($rows[1]['amount'],-2288088,'The same rule uses the saved 66% share without a party-specific rate');
$postId='PJ-FINAL';
$books['journals'][$postId]=['date'=>$exposureDate,'entity'=>'TTI','status'=>'Posted'];
$books['exporterDeals'][$khan['id']]['settlementPosts']=[['postId'=>$postId,'date'=>$exposureDate,'working'=>['rows'=>[['loadingId'=>'LOAD-OUTSIDE-'.substr(hash('sha256',$khan['id'].'|LOT-X'),0,24),'quantityMT'=>54,'settlementPKR'=>5500000]]]]];
$rows=fe_exposure_rows($books,$root,[],'TTI',$exposureDate);
yes(count($rows)===1&&str_contains($rows[0]['label'],'profit'),'A goods-only posting replaces its estimate and leaves the contribution for separate profit settlement');
$books['exporterDeals'][$khan['id']]['arrangement']='PARTNERSHIP_MARGIN';
yes(!fe_exposure_rows($books,$root,[],'TTI',$exposureDate),'A combined final settlement replaces both estimates even when the final value differs');

$al=['id'=>'AL-PURCHASE','entity'=>'TTI','party'=>'AL HARMAIN','supplierId'=>'AL','readyRoute'=>'EX_MILL','sodaDate'=>'2026-10-01','ratePerKg'=>105.];
$alValues=['tt40exinstructions'=>[['id'=>'EXT','shipmentId'=>'LOT-X','sourceSodaId'=>'AL-PURCHASE','mill'=>'Al Harmain']], 'tt35exload'=>[['instructionId'=>'EXT','shipmentId'=>'','date'=>'2026-10-04','container'=>'KHIU100001-1','kg'=>27090,'cargoGrossKg'=>27070]]];
$alRoot=$root;$alRoot['shipments'][0]['millActuals']=[];$alRoot['shipments'][0]['bl']=[];
$alBooks=['purchaseSodas'=>[$al['id']=>$al]];
$conflicting=$alRoot;
$conflicting['shipments'][0]['millActuals']=[array_replace($cargo,['location'=>'Al Harmain','grossKg'=>27070])];
$fromReport=fe_exposure_container_weights($conflicting['shipments'][0],$alValues,$exposureDate);
yes(count($fromReport)===1&&$fromReport[0]['grossKg']===27090.&&$fromReport[0]['netKg']===27000.,'Original outside weighbridge reading wins over documentary gross while the documented net is preserved');
$owned=fe_exposure_container_weights($conflicting['shipments'][0],['tt30ship'=>[['_ttShipmentId'=>'LOT-X','containers'=>[['container'=>'KHIU100001-1','weight'=>27100,'date'=>'2026-10-04']]]]],$exposureDate);
yes(count($owned)===1&&$owned[0]['grossKg']===27100.&&$owned[0]['netKg']===27000.,'Own Mill gross estimates likewise use original loading weight');
$rows=fe_exposure_rows($alBooks,$alRoot,$alValues,'TTI',$exposureDate);
yes(count($rows)===1&&$rows[0]['party']==='AL HARMAIN','An explicitly linked purchase SODA identifies the supplier');
near($rows[0]['amount'],-2844450,'Native purchase estimate uses saved weight and rate');
$margin=dt_deal(array_replace($base,['arrangement'=>'MARGIN','direction'=>'PURCHASE','partyId'=>'KHAN','incoterm'=>'FOB','currency'=>'USD','price'=>430,'fx'=>280,'quantityMT'=>54,'contractRef'=>'AMT','goodsEstimateUnit'=>'KG','goodsEstimatePKRPerMT'=>113]),$parties)+['id'=>'MARGIN-EST'];
$marginBook=['exporterDeals'=>[$margin['id']=>$margin]];
$marginLines=fe_exposure_rows($marginBook,$root,[],'TTI',$exposureDate);
near($marginLines[0]['amount'],-113*54000,'A CNF top-up agreement can carry an independent provisional supplier cost per kilogram');
$margin['loadings']=[dt_loading([],$margin,['date'=>'2026-10-02','asOf'=>'2026-10-03','quantityMT'=>54,'shipmentId'=>'L1'],$lots)];
$marginWorking=dt_working([],$margin,$lots,'2026-10-03');
yes(!$marginWorking['rows'][0]['sourceReady'],'The indicative payable cannot post before the final supplier statement and expense review');
$alBooks['purchaseSodaLiftings']=[['entity'=>'TTI','shipmentId'=>'LOT-X','container'=>'KHIU100001-1','sourceKey'=>'P-LOAD','journalId'=>'PJ']];
$alBooks['journals']['PJ']=['entity'=>'TTI','date'=>'2026-10-04','status'=>'Posted','sourceType'=>'EX_MILL_PURCHASE_LIABILITY','meta'=>['sourceKey'=>'P-LOAD','supplierId'=>'AL','party'=>'AL HARMAIN','shipmentId'=>'LOT-X']];
yes(!fe_exposure_rows($alBooks,$alRoot,$alValues,'TTI',$exposureDate),'The already posted native liability is never added a second time');
$alBooks['events']['EV']=['journalId'=>'PJ'];
$alBooks['commodityBills']['B']=['receiptAllocations'=>[['eventId'=>'EV','sourceKey'=>'P-LOAD','provisionalAmount'=>2844450]]];
$finalBill=['entity'=>'TTI','sourceType'=>'COMMODITY_BILL_VERIFIED','meta'=>['billId'=>'B']];
yes(alv_exmill_grni_party($alBooks,$finalBill)==='AL HARMAIN','Final GRNI clearing uses the same party as the original outside lifting');
$supplierDeal=array_replace($margin,['partyId'=>'AL','party'=>'AL HARMAIN','loadings'=>[],'billingWeightBasis'=>'NET']);
$oneLot=dt_lots($conflicting,'TTI')['LOT-X'];
$nativeLoad=array_replace($alBooks['purchaseSodaLiftings'][0],['kg'=>27090,'provisionalAmount'=>3061170]);
$alBooks['purchaseSodaLiftings']=[$nativeLoad];
$alBooks['exporterDeals']=[$supplierDeal['id']=>$supplierDeal];
$netRows=fe_exposure_rows($alBooks,$conflicting,$alValues,'TTI',$exposureDate);
yes(count($netRows)===1&&$netRows[0]['reconciledPostIds']===['PJ'],'The original receipts support one reconciliation, without a second goods payable');
near($netRows[0]['amount'],10170,'Estimate adjusts only the difference between the original weighbridge accrual and the commercial invoice net');
near($netRows[0]['nativeRiceCost'],3051000,'The shipment account uses the full commercial net cost');
$nativeSource=['rows'=>[['entity'=>'TTI','currency'=>'PKR','party'=>'AL HARMAIN','account'=>'2210','amount'=>-3061170,'postIds'=>['PJ']]]];
$netCash=dt_loaded_cashflow($nativeSource,$alBooks,$conflicting,$alValues,$exposureDate);
yes(count($netCash['rows'])===1,'Cash Flow continues to use the original supplier row');
near($netCash['rows'][0]['amount'],-3051000,'Cash Flow shows net cost once');
$aliasDeal=array_replace($supplierDeal,['party'=>'TRADE NAME','partyId'=>'ALIAS']);
$aliasRows=fe_exposure_purchase($alBooks,$aliasDeal,$conflicting['shipments'][0],$oneLot,$fromReport,
    fe_exposure_native_payables($alBooks,$oneLot,'TTI',$exposureDate),$exposureDate,'Al Harmain rice mills');
yes(count($aliasRows)===1&&$aliasRows[0]['amount']===null,'A different SODA party for the same mill and receipts requires identity review instead of another estimate');
$eventId='TTI|COMMODITY_RECEIPT_ACCEPTED|P-LOAD';
$alBooks['events'][$eventId]=['journalId'=>'PJ','billId'=>'B'];
$alBooks['commodityBills']['B']=['journalId'=>'B-POST','receiptAllocations'=>[
    ['eventId'=>$eventId,'sourceKey'=>'P-LOAD','component'=>'COMMODITY','supplierPayableShare'=>3099000]]];
$alBooks['journals']['B-POST']=$finalBill+['status'=>'Posted','date'=>$exposureDate];
$netRows=fe_exposure_rows($alBooks,$conflicting,$alValues,'TTI',$exposureDate);
yes($netRows[0]['amount']===0.&&$netRows[0]['reconciledPostIds']===[]&&!$netRows[0]['nativeRiceCostIsEstimate'],'Verified supplier bill ends the estimate for that receipt');
near($netRows[0]['nativeRiceCost'],3099000,'P&L uses the verified supplier amount after posting');
$before=serialize($source['rows']);$row=array_values(array_filter($source['rows'],static fn($r)=>empty($r['excluded'])))[0];
$edited=gm_cashflow_review($source['rows'],[$row['id']=>['stamp'=>gm_cashflow_stamp($row),'amount'=>'1000','reason'=>'Management timing estimate','due'=>'2026-10-06']],false);
yes(serialize($source['rows'])===$before,'Cash Flow override leaves source figures intact');
yes(count(array_filter($edited['rows'],static fn($r)=>$r['id']===$row['id']&&$r['amount']===1000.&&array_key_exists('systemAmount',$r)))===1,'Cash Flow retains system value and reviewed override');
echo "PASS linked loading and B/L identity, company scope, partner shares, native purchase deduplication and editable cash flow\n";
