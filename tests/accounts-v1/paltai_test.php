<?php
declare(strict_types=1);
require_once __DIR__.'/../../inventory_reconciliation.php';
function pt_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function pt_reject(callable $fn,string $message):void{try{$fn();}catch(DomainException|InvalidArgumentException){return;}throw new RuntimeException($message);}
$scope=['entity'=>'BRM','millId'=>2,'millName'=>'Fixture Reprocessing Mill','locationId'=>''];
$source='IRRI-6 White Rice — SOURCE';$target='IRRI-6 White Rice — DEST';
$opening=$scope+['id'=>'opening','openingStock'=>true,'readyRiceKg'=>1000,'stockName'=>$source,'brand'=>$source];
$values=['tt32stockadj'=>tt_inv_json([$opening]),'tt32labourfeed'=>'[]'];
$row=$scope+['id'=>'move-1','date'=>'2026-10-27','type'=>'Paltai Transfer','paltaiVersion'=>1,'from'=>$source,'to'=>$target,'weightKg'=>500,'sourceDeductionKg'=>510,'sweepingKg'=>10,'rawRiceKg'=>10,'rawStockName'=>'IRRI-6 White Raw Rice','sourceBagSize'=>100,'sourceBags'=>5.1,'currentBrandBags'=>20,'outputBagSize'=>25,'labourRate'=>8];
$user=['role'=>'Super Admin'];
$save=static function(array $base,array $rows)use($user):array{$base['tt32stockadj']=tt_inv_prepare_write($base,'tt32stockadj',tt_inv_json($rows),$user,'2026-10-27T08:00:00Z');return tt_inv_reconcile($base,'2026-10-27T08:00:00Z');};
$saved=$save($values,[$opening,$row]);$stock=tt_inv_stock($saved,$scope);
pt_check($stock[$source]===490.0&&$stock[$target]===500.0&&$stock['IRRI-6 White Raw Rice']===10.0,'Paltai must conserve scoped physical kilograms.');
pt_check(tt_inv_stock($saved,['entity'=>'TTI','millName'=>'TTI Rice Mills'])===[],'Transfer leaked to default TTI mill.');
$feed=tt_inv_rows($saved,'tt32labourfeed');pt_check(count($feed)===1&&$feed[0]['entity']==='BRM'&&$feed[0]['millId']===2&&$feed[0]['quantity']===20&&$feed[0]['rate']===8,'Atomic labour source is missing or unscoped.');
pt_check($save($saved,[$opening,$row])===$saved,'Retry duplicated stock or labour.');
foreach(['entity'=>'TTI','millName'=>'Other Mill','date'=>'2026-02-30','sweepingKg'=>-1,'labourRate'=>-1,'weightKg'=>501,'sourceDeductionKg'=>509,'from'=>'Ready Rice — Invented']as$key=>$bad)pt_reject(fn()=>$save($values,[$opening,array_replace($row,[$key=>$bad])]),'Accepted invalid '.$key);
$tooMuch=array_replace($row,['id'=>'move-2']);pt_reject(fn()=>$save($saved,[$opening,$row,$tooMuch]),'Cumulative transfer overdrew stock.');
pt_reject(fn()=>$save($saved,[$opening]),'Saved transfer was removed.');
pt_reject(fn()=>$save($saved,[$opening,array_replace($row,['labourRate'=>9])]),'Saved transfer was rewritten.');
pt_reject(fn()=>tt_inv_prepare_write($saved,'tt32labourfeed','[]',$user,'2026-10-27T08:00:00Z'),'Derived labour was removed.');
pt_check(tt_inv_prepare_write($saved,'tt32labourfeed',$saved['tt32labourfeed'],$user,'2026-10-27T08:00:00Z')===$saved['tt32labourfeed'],'Unchanged labour replay should be allowed.');
echo "PASS Paltai stock/labour atomic derivation, scope, conservation, overdraw, validation, replay and immutability\n";

$opening['date']='2026-10-01';
$shipment=$scope+['id'=>'LOT-OLD','brand'=>'DEST','stockSourceName'=>$target,'date'=>'2026-10-26','status'=>'Completed','containers'=>[['date'=>'2026-10-26','weight'=>500]]];
$values['tt32stockadj']=tt_inv_json([$opening]);$values['tt30ship']=tt_inv_json([$shipment]);
$covered=$scope+['id'=>'LB-HIST','billNo'=>'LB-HIST','from'=>'2026-10-03','till'=>'2026-10-24','contractor'=>'Fixture Contractor','commodity'=>'Rice','lines'=>[['label'=>'Paltai Broken DEST','qty'=>20,'basis'=>'Per Bag']]];
$values['tt38labourbills']=tt_inv_json([$covered]);
$dated=array_replace($row,['id'=>'old-paltai','date'=>'2026-10-23','paltaiVersion'=>2,'labourContractorId'=>'LAB-1','labourContractor'=>'Fixture Contractor']);
$before=tt_inv_stock($values,$scope);
pt_check($before[$target]===-500.0&&in_array($target,pt_destinations($values,$scope,[]),true),'Instruction must offer the destination even without positive stock or live dispatch');
$older=$save($values,[$opening,$dated]);$olderStock=tt_inv_stock($older,$scope);
pt_check($olderStock[$target]===0.0&&$olderStock[$source]===490.0,'Paltai posted on actual date offsets the earlier dispatch once');
$identifiedShipment=array_replace($shipment,['stockSourceName'=>'','baseVariety'=>'IRRI-6','riceType'=>'White']);
$plainReady=tt_inv_product($identifiedShipment,'READY');
$older['tt30prod']=tt_inv_json([$scope+['id'=>'plain-ready','date'=>'2026-10-15','rows'=>[['product'=>$plainReady,'bags'=>20,'bagWeight'=>50]]]]);
$older['tt30ship']=tt_inv_json([$identifiedShipment]);
$repackedStock=tt_inv_stock($older,$scope);
pt_check($repackedStock[$target]===0.0&&$repackedStock[$plainReady]===1000.0,'Release the repacked destination and keep unrelated ready stock intact');
unset($older['tt30prod']);$older['tt30ship']=$values['tt30ship'];
$posted=tt_inv_rows($older,'tt32stockadj')[1];
pt_check($posted['date']==='2026-10-23'&&$posted['labourBillId']==='LB-HIST'&&pt_covered_bill([$covered],$posted)['id']==='LB-HIST','Historical Paltai links to its contractor and saved bill period');
pt_check(tt_inv_rows($older,'tt32labourfeed')[0]['coveredBillId']==='LB-HIST','A historically billed transfer is not a second labour charge');
$generic=array_replace($covered,['lines'=>[['label'=>'Paltai 50 kg','qty'=>20,'basis'=>'Per Bag']]]);
pt_check(pt_covered_bill([$generic],$dated)===null&&pt_covered_bill([$generic],array_replace($dated,['outputBagSize'=>50]))['id']==='LB-HIST','A size-specific bill only covers work for that bag size');
pt_check($save($older,[$opening,$posted])===$older,'Historical retry changes neither stock nor labour');
pt_reject(fn()=>$save($values,[$opening,array_replace($dated,['date'=>'2026-09-30'])]),'Future receipts must not satisfy a historical transfer');
pt_reject(fn()=>$save($values,[$opening,array_replace($dated,['date'=>'2026-10-28'])]),'A future Paltai date should be rejected');
pt_reject(fn()=>$save($values,[$opening,array_replace($dated,['to'=>'IRRI-6 White Rice — UNKNOWN'])]),'An uninstructed destination must not create an inventory name');
$earlier=array_replace($dated,['id'=>'unbilled-gap','date'=>'2026-10-02','labourRate'=>9]);
$unbilled=$save($values,[$opening,$earlier]);
pt_check(empty(tt_inv_rows($unbilled,'tt32stockadj')[1]['labourBillId']),'A gap before the last billed period goes into the next labour bill');
$line=['paltaiSourceId'=>'unbilled-gap','label'=>'Paltai','qty'=>20,'basis'=>'Per Bag','rate'=>9];
$next=$scope+['id'=>'NEXT','contractor'=>'Fixture Contractor','commodity'=>'Rice','from'=>'2026-10-25','till'=>'2026-10-27','lines'=>[$line]];
pt_guard_new_bill($unbilled,tt_inv_json([$covered,$next]));
$unbilled['tt38labourbills']=tt_inv_json([$covered,$next]);
pt_check(pt_covered_bill([$covered,$next],$earlier)['id']==='NEXT','Backdated work remains explicitly linked after it appears in the next bill');
pt_reject(fn()=>pt_guard_new_bill($unbilled,tt_inv_json([$covered,$next,array_replace($next,['id'=>'DUPLICATE'])])),'The same Paltai work cannot be included in two bills');
pt_reject(fn()=>pt_guard_bill_links($next,array_replace($next,['lines'=>[array_replace($line,['qty'=>30])]])),'A labour correction cannot alter the underlying repacked quantity');
echo "PASS retrospective branded stock, scoped bill linkage, one-time billing and late unbilled entries\n";

$produce=$scope+['id'=>'broken-production','date'=>'2026-10-16','baseVariety'=>'IRRI-6','riceType'=>'White','rows'=>[
    ['product'=>'B2 — LOCAL','bags'=>17,'bagWeight'=>50],['product'=>'B2 — DEST','bags'=>6,'bagWeight'=>50]
]];
$repack=array_replace($dated,['id'=>'saved-broken','from'=>'B2 — LOCAL','to'=>'B2 — DEST','sourceDeductionKg'=>500,'sourceBags'=>5,'sweepingKg'=>0,'rawRiceKg'=>0]);
$qualityShipment=array_replace($identifiedShipment,['containers'=>[['date'=>'2026-10-26','weight'=>790]]]);
$batch=['tt30prod'=>tt_inv_json([$produce]),'tt32stockadj'=>tt_inv_json([$repack]),'tt30ship'=>tt_inv_json([$qualityShipment]),
    'transtrade_export_v3_operational'=>tt_inv_json(['contracts'=>[['ref'=>'CONTRACT-B2','broken'=>'100% Broken']]])];
$qualityShipment['contractRef']='CONTRACT-B2';$batch['tt30ship']=tt_inv_json([$qualityShipment]);
$stock=tt_inv_physical_company_stock($batch,$scope);
pt_check($stock['IRRI-6 White Rice — B2']===350.0&&$stock[$target]===10.0&&!isset($stock['UNASSIGNED VARIETY — B2']),'Saved B2 moves and already branded production must offset the same dispatch without a second stock movement');
pt_check(tt_inv_rows($batch,'tt32stockadj')===[$repack],'Legacy stock reconciliation does not rewrite the saved transfer');
$trial=$batch;$trial['tt32stockadj']='[]';$canonical=array_replace($repack,['to'=>$target]);$new=$save($trial,[$canonical]);
pt_check(tt_inv_rows($new,'tt32stockadj')[0]['sourceProduct']==='IRRI-6 White Rice — B2','New B2 transfers persist the confirmed source variety');
pt_check(tt_inv_physical_company_stock($new,$scope)===$stock,'New and legacy transfers reconcile to the same physical totals');
$otherRice=array_replace($produce,['id'=>'other-broken','baseVariety'=>'PK-386','rows'=>[['product'=>'B2 — LOCAL','bags'=>20,'bagWeight'=>50]]]);
pt_reject(fn()=>$save(array_replace($trial,['tt30prod'=>tt_inv_json([$produce,$otherRice])]),[$canonical]),'An ambiguous legacy marking must not draw the wrong variety');
$normal=$batch;$normal['transtrade_export_v3_operational']=tt_inv_json(['contracts'=>[['ref'=>'CONTRACT-B2','broken'=>'5% Broken']]]);
pt_check(tt_inv_physical_company_stock($normal,$scope)[$target]===-790.0,'100% broken bag stock cannot satisfy a different quality');

$partial=array_replace($covered,['lines'=>[['label'=>'Paltai Broken DEST','qty'=>325,'basis'=>'Per 50 kg']]]);
$other=array_replace($repack,['id'=>'next-broken']);
$coverage=pt_bill_coverage([$partial],[$repack,$other]);
pt_check($coverage['saved-broken']['coveredKg']===325.0&&$coverage['saved-broken']['pendingKg']===175.0&&$coverage['saved-broken']['pendingBags']===7.0,'Only the unbilled weight becomes equivalent output bags');
pt_check($coverage['next-broken']['pendingKg']===500.0,'A historical quantity cannot cover a second matching transfer');
$partialValues=array_replace($batch,['tt38labourbills'=>tt_inv_json([$partial])]);
$residual=array_replace($next,['lines'=>[['label'=>'Paltai DEST','paltaiSourceId'=>'saved-broken','qty'=>7,'basis'=>'Per Bag','rate'=>9]]]);
pt_reject(fn()=>pt_guard_new_bill($partialValues,tt_inv_json([$partial,array_replace($residual,['lines'=>[array_replace($residual['lines'][0],['qty'=>20])]])])),'A new bill must reject the already billed part');
pt_guard_new_bill($partialValues,tt_inv_json([$partial,$residual]));
$billed=pt_bill_coverage([$partial,$residual],[$repack,$other]);
pt_check($billed['saved-broken']['pendingKg']===0.0&&$billed['next-broken']['pendingKg']===500.0,'Posting the residual still reserves the historical share and closes this transfer only');
$later=array_replace($repack,['date'=>'2026-10-26']);
pt_check(pt_bill_coverage([$partial],[$later])['saved-broken']['pendingKg']===500.0,'A bill ending before the transfer cannot cover it');
echo "PASS exact B2 source and 100% broken destination, legacy read correction, partial-bill capacity and residual once\n";
