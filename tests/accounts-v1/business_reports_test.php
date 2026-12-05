<?php
declare(strict_types=1);
define('TT_DATA_DIR',sys_get_temp_dir().'/report-test-no-files');
function tt_list_masters():array{return [];}
require __DIR__.'/../../api/shipment_statement_core.php';
function check(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);}
function near($a,$b,string $m):void{if($a===null||abs($a-$b)>.02)throw new RuntimeException($m.' '.var_export($a,true).' != '.$b);}
function reject(callable $f,string $m):void{try{$f();}catch(DomainException){return;}throw new RuntimeException($m);}
function journal(string $id,float $amount,array $meta=[],string $debit='1110',string $credit='1240'):array{return ['id'=>$id,'entity'=>'TTI','status'=>'Posted','date'=>'2026-10-10','meta'=>$meta,'lines'=>[['account'=>$debit,'debit'=>$amount,'credit'=>0],['account'=>$credit,'debit'=>0,'credit'=>$amount]]];}
$contract=['ref'=>'TG/C1','seller'=>'TG','customsExporter'=>'TTI','date'=>'2026-09-01','commodity'=>'RICE','product'=>'IRRI-6','received'=>true,'qty'=>100,'currency'=>'USD','incoterm'=>'FOB','packings'=>[['price'=>400,'size'=>50,'brand'=>'A']]];
$ship=['id'=>'LOT1','kind'=>'lot','lotId'=>'L1','contractRef'=>'TG/C1','seller'=>'TG','buyer'=>'Customer','customs'=>['saved'=>true,'exporter'=>'TTI','rate'=>350,'invoiceNo'=>'PK1','invoiceValue'=>7000],'tgdocs'=>['saved'=>true,'exporter'=>'TTI','rate'=>350,'customsInvoiceNo'=>'PK1','invoiceValue'=>7000],'commercial'=>['saved'=>true,'status'=>'Final','invoiceNo'=>'CI1','date'=>'2026-10-05','lastInvoiceValue'=>8000],'millActuals'=>[['number'=>'ABCD1234567','netKg'=>20000,'packIndex'=>0]]];
$root=['contracts'=>[$contract],'shipments'=>[$ship]];$ops=['values'=>['transtrade_export_v3_operational'=>json_encode($root),'tt30prod'=>'[]']];
$s=['journals'=>[],'exportCandidates'=>[],'exportReceipts'=>[]];foreach([[280,9800],[285,19950]] as $n=>[$fx,$fee]){$id='R'.$n;$post='P'.$n;$s['journals'][$post]=journal($post,3500*$fx,['receiptId'=>$id]);$s['exportReceipts'][$id]=['id'=>$id,'entity'=>'TTI','date'=>'2026-10-10','status'=>'Accounts Approved / Posted','transactionCurrency'=>'USD','foreignAmount'=>3500,'realizationRate'=>$fx,'journalId'=>$post,'allocations'=>[['targetType'=>'UNAPPLIED_TG','targetId'=>'PACK|LOT1','contractRef'=>'TG/C1','invoiceRef'=>'PK1','foreignAmount'=>3500]],'deductions'=>[['amount'=>$fee,'mode'=>'DEDUCTED']]];}
$s['journals']['BILLPOST']=journal('BILLPOST',100000,['supplierBillId'=>'BILL'],'5520','2130');
$s['supplierBills']['BILL']=['id'=>'BILL','entity'=>'TTI','category'=>'FREIGHT','status'=>'Posted','billDate'=>'2026-10-10','vendor'=>'Shipping','supplierPayableTotal'=>100000,'postingJournalIds'=>['BILLPOST'],'sourceRecord'=>['shipmentSections'=>[['shipmentId'=>'LOT1','contractRef'=>'TG/C1','lotRef'=>'L1','amount'=>100000]]]];
$s['directorCostings']['COST']=['id'=>'COST','entity'=>'TTI','date'=>'2026-10-01','name'=>'Rice fixture','input'=>['commodity'=>'RICE','purchaseUnit'=>'KG','cashPrice'=>60,'millingPKRPerKg'=>3,'processingPKRPerKg'=>2,'outputs'=>[['product'=>'Ready','kind'=>'finished','recoveryPct'=>80],['product'=>'B2','kind'=>'byproduct','recoveryPct'=>20,'ratePKRPerKg'=>20]]]];
$before=serialize([$s,$ops,$root]);$no=ss_report($s,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement'];
check(!$no['holds'],json_encode($no['holds']));near($no['resultPKR'],2126000,'TG value + delta less proportional advice deductions and freight');near($no['receiptSlices'][0]['tgDifferenceDeductionPKR'],1400,'First advice proportional TG deduction');near($no['receiptSlices'][1]['tgDifferenceDeductionPKR'],2850,'Second advice uses its own rate/proportion');check($no['goods']===null,'Unticked does not request missing goods');
$with=ss_report($s,$ops,$root,'2026-10-27','LOT1',true,'COST',[])['statement'];near($with['goods']['rawKg'],25000,'Reverse finished quantity by recovery');near($with['goods']['millingValue'],75000,'Milling distinct');near($with['goods']['processingValue'],50000,'Processing distinct');near($with['goods']['byproductValue'],100000,'By-products credited once');near($with['resultPKR'],601000,'Full goods plus expenses');near(end($with['rows'])['perMT'],30050,'PKR per shipped tonne');
check(serialize([$s,$ops,$root])===$before,'Reports mutate no source');
$missing=ss_report($s,$ops,$root,'2026-10-27','LOT1',true,'',[])['statement'];check($missing['resultPKR']===null&&$missing['holds'],'Missing goods does not become zero cost');
$later=$s;unset($later['exportReceipts']['R1']);$partial=ss_report($later,$ops,$root,'2026-10-27','LOT1',false,'',['USD'=>290])['statement'];near($partial['unrealisedMT'],10,'Partial receipts retain unrealised portion');check($partial['notes']&&$partial['resultPKR']!==null,'Unrealised rate explicitly provisional');$partial=ss_report($later,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement'];check($partial['resultPKR']===null,'No invented missing exchange rate');
$bad=$s;$bad['journals']['P0']['reversedByPostId']='REV';check(ss_report($bad,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR']===null,'Reversed advice blocked');
$bad=$s;$bad['directorCostings']['COST']['entity']='BRM';check(ss_report($bad,$ops,$root,'2026-10-27','LOT1',true,'COST',[])['statement']['resultPKR']===null,'Foreign-company costing rejected');
$bad=$s;$bad['directorCostings']['COST']['date']='2026-11-01';check(ss_report($bad,$ops,$root,'2026-10-27','LOT1',true,'COST',[])['statement']['resultPKR']===null,'Future costing rejected');
$bad=$s;$bad['supplierBills']['BILL']['sourceRecord']['shipmentSections'][]=['shipmentId'=>'LOT2','contractRef'=>'OTHER','lotRef'=>'L2','amount'=>1];check(ss_report($bad,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR']===null,'Unallocated shared bill adjustment held');
$r=$s['directorCostings']['COST'];$r['input']['millingCostBasis']='TOTAL_INPUT';$r['input']['millingTotalPKR']=60000;$r['input']['millingInputKg']=20000;near(ss_recipe_goods($r,20)['millingRate'],3,'Period budget divided by input');$r['input']['millingInputKg']=40000;near(ss_recipe_goods($r,20)['millingRate'],1.5,'Higher throughput reduces fixed milling rate');$r['input']['millingInputKg']=0;reject(fn()=>ss_recipe_goods($r,20),'Zero throughput rejected');
check(br_currency_totals([['currency'=>'USD','amount'=>null],['currency'=>'USD','amount'=>10]])['USD']===null,'Unknown currency total stays unknown');
foreach(['TTI','BRM','TG','Trans Grains DMCC','Transtrade International','Buksh Rice Mills'] as $party)check(br_internal_party($party),'Internal group '.$party);check(!br_internal_party('TG External Customer'),'Do not exclude unrelated partial names');
echo "PASS shipment statements: two modes, contract/TG price, partial multi-rate advice, exact proportional deductions, goods reverse calculation, separate milling/processing, missing source holds and immutable reads\n";
$separate=$s;$separate['exportReceipts']['R0']['deductions'][0]['mode']='SEPARATE_DEBIT';$separate['exportReceipts']['R0']['separateChargeJournalId']='CHARGE';$separate['journals']['CHARGE']=journal('CHARGE',9800,['receiptId'=>'R0'],'6810','1110');near(ss_report($separate,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR'],2126000,'Separate bank debit included once');$separate['journals']['CHARGE']['meta']['receiptId']='OTHER';check(ss_report($separate,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR']===null,'Separate charge ownership required');
$exact=$s;$exact['exportReceipts']['R0']['allocations'][0]['realizedPkr']=980123;$exact['exportReceipts']['R0']['grossPkrEquivalent']=980123;$working=ss_report($exact,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement'];near($working['receiptSlices'][0]['grossPKR'],980123,'Original saved realized value retained');$exact['exportReceipts']['R0']['grossPkrEquivalent']=1;check(ss_report($exact,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR']===null,'Gross realization mismatch held');
$applied=$s;
$original=$applied['exportReceipts']['R0']['allocations'][0];
$applied['journals']['P0']['meta']['allocations']=[$original];
$applied['exportReceipts']['R0']['allocations']=[array_replace($original,['targetType'=>'INTERCOMPANY_RECEIVABLE','targetId'=>'CAND1','intercompanyAdvanceApplicationId'=>'APP1','applicationDate'=>'2026-10-12'])];
$applied['exportCandidates']['CAND1']=['sourceKey'=>'EXPORT|LOT1'];
$applied['intercompanyAdvanceApplications']['APP1']=['status'=>'Posted','receiptId'=>'R0','entity'=>'TTI','candidateId'=>'CAND1','transactionCurrency'=>'USD','amountNative'=>3500,'date'=>'2026-10-12','pakJournalId'=>'ADV-PK','tgJournalId'=>'ADV-TG','originalAllocation'=>$original];
foreach(['ADV-PK'=>'TTI','ADV-TG'=>'TG'] as $post=>$entity){
    $applied['journals'][$post]=array_replace(journal($post,3500,['receiptId'=>'R0']),['entity'=>$entity,'sourceType'=>'INTERCOMPANY_ADVANCE_APPLIED','date'=>'2026-10-12']);
}
$statement=ss_report($applied,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement'];
check(!$statement['holds'],'Both posted advance applications prove the original credit advice: '.json_encode($statement['holds']));
near($statement['resultPKR'],2126000,'Later advance application matches exactly one original payment');
$applied['journals']['ADV-TG']['reversedByPostId']='BAD';
check(ss_report($applied,$ops,$root,'2026-10-27','LOT1',false,'',[])['statement']['resultPKR']===null,'Reversed advance application remains on review');
$arpRoot=['contracts'=>[['ref'=>'C1','seller'=>'TTI','date'=>'2026-09-01','commodity'=>'RICE','product'=>'PK-386 Rice','qty'=>100,'currency'=>'USD','customer'=>'Importer','received'=>true,'issued'=>true]],'shipments'=>[['id'=>'L1','kind'=>'lot','lotId'=>'L1','seller'=>'TTI','contractRef'=>'C1','commercial'=>['saved'=>true,'status'=>'Final','invoiceNo'=>'CI-ARP','date'=>'2026-10-05','lastInvoiceValue'=>8000]]]];
$arpBooks=['revision'=>10,'journals'=>['BANK'=>journal('BANK',1000000,['bankAccountId'=>'HBL'],'1110','3100')],'purchaseSodas'=>['S1'=>['id'=>'S1','entity'=>'TTI','sodaNo'=>'SODA1','sodaDate'=>'2026-09-01','commodity'=>'RICE','displayName'=>'PK-386 Raw Rice','locationName'=>'Mill','qtyFromKg'=>170000,'qtyToKg'=>180000,'status'=>'Open']], 'exportCandidates'=>['CI'=>['id'=>'CI','entity'=>'TTI','candidateType'=>'CUSTOMER_EXPORT_SALE','transactionCurrency'=>'USD','transactionAmount'=>8000,'journalId'=>'SALE','meta'=>['contractRef'=>'C1','commercialInvoiceNo'=>'CI-ARP','invoiceStage'=>'Final','customer'=>'Importer']]],'exportReceipts'=>[['id'=>'ARP-R1','entity'=>'TTI','status'=>'Accounts Approved / Posted','date'=>'2026-10-10','transactionCurrency'=>'USD','allocations'=>[['targetType'=>'EXPORT_RECEIVABLE','targetId'=>'CI','foreignAmount'=>3000]]]]];
$arpOps=['values'=>['transtrade_export_v3_operational'=>json_encode($arpRoot),'tt30slips'=>json_encode([['id'=>'A1','bridgeId'=>'PHB-A1','entity'=>'TTI','millName'=>'Mill','sourceSodaId'=>'S1','soda'=>'SODA1','unloadingDate'=>'2026-10-02','payableWeight'=>150000,'baseVariety'=>'PK-386','productStage'=>'RAW','displayName'=>'PK-386 Raw Rice']]),'tt30ship'=>json_encode([['id'=>'SHIP1','_ttShipmentId'=>'L1','entity'=>'TTI','millName'=>'Mill','date'=>'2026-10-05','contractRef'=>'C1','totalContainers'=>4,'containers'=>[['id'=>'LOAD','container'=>'ABCD1234567','date'=>'2026-10-06','weight'=>20000]]]])]];
$arpBefore=serialize([$arpBooks,$arpOps,$arpRoot]);$arp=br_arp($arpBooks,$arpOps,$arpRoot,'2026-10-27',['USD'=>280,'AED'=>76]);near($arp['totals']['bankPKR'],1000000,'Group bank total');near($arp['totals']['purchasedMinMT'],170,'SODAs purchased');near($arp['totals']['receivedMT'],150,'SODAs received');near($arp['totals']['purchaseBalanceMinMT'],20,'SODAs pending');near($arp['totals']['contractedMT'],100,'Sales contracted');near($arp['totals']['loadedMT'],20,'Sales actual load');near($arp['totals']['pendingMT'],80,'Sales pending');near($arp['loading'][0]['loadedMT'],20,'Current loading quantity');near($arp['totals']['receivables']['USD'],5000,'Final invoice net allocated receipt');check(serialize([$arpBooks,$arpOps,$arpRoot])===$arpBefore,'ARP immutable');
$arpBad=$arpOps;$shipments=json_decode($arpBad['values']['tt30ship'],true);unset($shipments[0]['containers'][0]['date']);$arpBad['values']['tt30ship']=json_encode($shipments);check(br_arp($arpBooks,$arpBad,$arpRoot,'2026-10-27',['USD'=>280])['loading'][0]['loadedMT']===null,'Undated loading never shown as zero');
echo "PASS ARP: group banks, purchases received/pending, export loads/pending, current loadings, final-invoice receivables, missing dates and immutable source records\n";
if(in_array('--fixture',$argv??[],true))file_put_contents($argv[array_search('--fixture',$argv)+1],json_encode(['arp'=>['ok'=>true,'date'=>'2026-10-27','generatedAt'=>'2026-10-27T10:00:00Z']+$arp,'shipment'=>['ok'=>true,'date'=>'2026-10-27','generatedAt'=>'2026-10-27T10:00:00Z']+ss_report($s,$ops,$root,'2026-10-27','LOT1',true,'COST',[]) ,'balance'=>['ok'=>true,'date'=>'2026-10-27','generatedAt'=>'2026-10-27T10:00:00Z']+ss_report($s,$ops,$root,'2026-10-27','LOT1',false,'',[])],JSON_THROW_ON_ERROR));
near(ss_expense_share(['liabilityAllocations'=>[['id'=>'OURS','amountNative'=>300],['id'=>'OTHER','amountNative'=>700]]],ss_lots($root)['LOT1'],['OURS']),.3,'Shared TG payment charges allocated by original invoice share');

$receivedRows=br_purchase_receipts($arp['purchases'],$arpBooks,$arpOps);near(array_sum(array_column($receivedRows,'quantityMT')),150,'Original receipts drilldown reconciles with group received total');check($receivedRows[0]['soda']!==''&&$receivedRows[0]['date']!=='','Receipt identities retain SODA and dated physical source');
echo "PASS original purchase receipt drilldown reconciliation\n";

require_once __DIR__.'/../../api/shipment_pnl_working_core.php';
$pnl=pnl_source($with,$s,$root,$ops['values']);
foreach(['FUMIGATION','PHYTO','BAGS'] as $unbilled){
    $lines=array_values(array_filter($pnl['rows'],static fn($r)=>$r['kind']===$unbilled));
    check(count($lines)===1&&$lines[0]['status']==='REVIEW'&&$lines[0]['pkr']===null,'An absent expense remains editable and visibly unpriced: '.$unbilled);
}
$freight=array_values(array_filter($pnl['rows'],static fn($r)=>$r['kind']==='FREIGHT'));
check(count($freight)===1&&$freight[0]['pkr']===100000.&&$freight[0]['sign']===-1,'One posted shipment freight charge enters the working');
$input=['fingerprint'=>$pnl['fingerprint'],'version'=>0,'rows'=>$pnl['rows']];
$input['rows'][]=['id'=>'MANUAL-A12345678','heading'=>'Additional document charge','sign'=>-1,'pkr'=>'1000','usd'=>null,'status'=>'CHECKED'];
$dir=tempnam(sys_get_temp_dir(),'test-pnl-');unlink($dir);
try{
    $saved=pnl_saved($dir,$pnl,$input,['username'=>'Fixture']);
    check($saved['version']===1&&end($saved['rows'])['pkr']===1000.,'Explicitly save an editable expense working');
    check(pnl_saved($dir,$pnl,$input,['username'=>'Fixture'])===$saved,'Repeating the same save does not create a second version');
    $input['rows'][0]['heading']='Different revision';
    try{pnl_saved($dir,$pnl,$input,['username'=>'Fixture']);throw new RuntimeException('A stale edit unexpectedly saved');}catch(UnexpectedValueException){}
    check(pnl_saved($dir,$pnl,null,[])===$saved,'Stale edit preserves the saved working');
    check(serialize([$s,$ops,$root])===$before,'Saving the P&L working never alters operational or financial sources');
}finally{if(is_file($dir))unlink($dir);if(is_file($dir.'.lock'))unlink($dir.'.lock');}
echo "PASS shipment P&L working: paid freight, missing fumigation/phyto/bags, additional deductions and separate versioned saves\n";

if(in_array('--fixture',$argv??[],true)){
    $file=$argv[array_search('--fixture',$argv)+1];
    $fixture=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    $fixture['shipmentWorking']=['source'=>$pnl,'saved'=>null,'canWrite'=>true];
    file_put_contents($file,json_encode($fixture,JSON_THROW_ON_ERROR));
}

require_once __DIR__.'/../../api/shipment_estimates_core.php';
$lotWithDraft=['id'=>'LOT-A','millLoadingCompleted'=>true,'bl'=>['draftSaved'=>true,'blNo'=>''],
    'millActuals'=>[['number'=>'ABCD1234567','documentNetKg'=>28000,'grossKg'=>28061.60],
        ['number'=>'EFGH1234567','netKg'=>20000],['number'=>'IJKL1234567','loadedDate'=>'2026-12-06','netKg'=>28000]]];
$loading=[
    ['id'=>'L1','_ttShipmentId'=>'LOT-A','containers'=>[['container'=>'ABCD123456-7','weight'=>27914,'date'=>'2026-12-05','gate'=>'PASS-1']]],
    ['id'=>'L2','_ttShipmentId'=>'LOT-B','containers'=>[['container'=>'QRST123456-7','weight'=>27000,'date'=>'2026-12-05']]],
    ['id'=>'L3','_ttShipmentId'=>'LOT-A','containers'=>[['container'=>'MNOP123456-7','weight'=>27015,'date'=>'2026-12-05']]]
];
$linkage=br_loading_documents($lotWithDraft,['tt30ship'=>json_encode($loading,JSON_THROW_ON_ERROR)],'2026-12-05');
[$both,$documentsOnly,$millOnly]=$linkage['rows'];
check(count($linkage['rows'])===3&&$linkage['loadingComplete']&&$linkage['draftSaved']&&!$linkage['blFinalized'],'Exact lot and report date, separate B/L stages');
near($both['weighbridgeKg'],27914,'Original physical weight');
near($both['stockOutKg'],27914,'Milling deduction weight');
near($both['documentNetKg'],28000,'Separate document net weight');
near($both['documentGrossKg'],28061.60,'Separate document gross weight');
check($documentsOnly['weighbridgeKg']===null&&$documentsOnly['stockOutKg']===null&&$millOnly['inExports']===false,'Identify one-sided links and leave unavailable figures blank');
echo "PASS shipment weight source, date and B/L workflow reconciliation\n";

$nativePlan=['id'=>'LOT-A','containers'=>1,'millActuals'=>[$lotWithDraft['millActuals'][0]],'bl'=>['draftSaved'=>true]];
$nativeLoading=[['id'=>'LOAD1','_ttShipmentId'=>'LOT-A','totalContainers'=>1,'status'=>'Active',
    'containers'=>[['container'=>'ABCD123456-7','weight'=>27914,'date'=>'2026-12-05','loadingComplete'=>true]]]];
$nativeValues=static fn(array $rows):array=>['tt30ship'=>json_encode($rows,JSON_THROW_ON_ERROR)];
check(br_loading_documents($nativePlan,$nativeValues($nativeLoading),'2026-12-05')['loadingComplete'],'Milling completed all planned containers without an outside-loading flag.');
check(!br_loading_documents($nativePlan,$nativeValues($nativeLoading),'2026-12-04')['loadingComplete'],'Exclude loading recorded after the report date.');
$nativeLoading[0]['containers'][0]['loadingComplete']=false;
check(!br_loading_documents($nativePlan,$nativeValues($nativeLoading),'2026-12-05')['loadingComplete'],'A saved container number and weight are insufficient for an incomplete native entry.');
$nativeLoading[0]['containers'][0]['loadingComplete']=true;
$nativeLoading[]=['id'=>'LOAD2','_ttShipmentId'=>'LOT-A','totalContainers'=>1,'status'=>'Active','containers'=>[]];
check(!br_loading_documents($nativePlan,$nativeValues($nativeLoading),'2026-12-05')['loadingComplete'],'An unfinished assigned allocation keeps a co-loaded shipment open.');
echo "PASS native and outside loading completion use their own sources\n";
