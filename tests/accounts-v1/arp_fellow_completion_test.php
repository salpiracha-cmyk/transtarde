<?php
declare(strict_types=1);
define('TT_DATA_DIR',sys_get_temp_dir().'/arp-completion-no-source');
function tt_list_masters():array{return [];}
require __DIR__.'/../../api/business_reports_core.php';
function verify(bool $v,string $message):void{if(!$v)throw new RuntimeException($message);}
function close_to(float $a,float $b,string $m):void{verify(abs($a-$b)<.000001,$m.' '.$a.' != '.$b);}
foreach([[80.4,80.705,true],[270.,270.85,true],[80.4,80.4,true],[80.4,79.9,true],[80.4,79.899,false],[80.4,0.,false]]as[$q,$loaded,$closed])verify(dc_complete($q,$loaded)===$closed,'Inclusive 500 kg completion boundary');
verify(dc_complete(270,0,false,true),'Closed documents override an unfulfilled quantity without fabricating a receipt');verify(!dc_complete(270,270,false),'Unknown original loading must not imply quantity completion');
$contract=['ref'=>'EXPORT-A','seller'=>'TTI','date'=>'2026-09-01','product'=>'Rice','commodity'=>'RICE','qty'=>270,'status'=>'Open'];
$base=['entity'=>'TTI','date'=>'2026-09-01','partyId'=>'F1','direction'=>'SALE','arrangement'=>'EX_MILL','currency'=>'PKR','price'=>100000,'quantityMT'=>100,'incoterm'=>'EX_MILL','fx'=>1,'fobEstimateUSDPerMT'=>0,'bankEstimatePct'=>0,'recoveryPct'=>80];
$f=dt_deal($base,[['id'=>'F1','name'=>'Fellow One']])+['id'=>'F1-SODA','version'=>1,'loadings'=>[],'payments'=>[],'settlementPosts'=>[],'history'=>[]];
$margin=dt_deal(array_replace($base,['partyId'=>'F2','direction'=>'PURCHASE','arrangement'=>'MARGIN','currency'=>'USD','price'=>500,'quantityMT'=>270,'incoterm'=>'FOB','fx'=>280,'contractRef'=>'EXPORT-A']),[['id'=>'F2','name'=>'Fellow Two']])+['id'=>'F2-SODA','version'=>1,'loadings'=>[],'payments'=>[],'settlementPosts'=>[],'history'=>[]];
$p=['id'=>'P1','entity'=>'TTI','sodaNo'=>'26001','sodaDate'=>'2026-09-01','commodity'=>'RICE','productStage'=>'READY','displayName'=>'Ready rice','qtyFromKg'=>100000,'qtyToKg'=>100000,'buyingForAllocations'=>[['targetId'=>'EXPORTER|F1-SODA','quantityKg'=>40000],['targetId'=>'EXPORT|EXPORT-A','quantityKg'=>60000]]];
$books=['journals'=>[],'exporterDeals'=>['F1-SODA'=>$f,'F2-SODA'=>$margin],'purchaseSodas'=>['P1'=>$p]];
$root=['contracts'=>[$contract,['ref'=>'ASAS-COMPLETE','seller'=>'TTI','date'=>'2026-09-01','product'=>'Rice','commodity'=>'RICE','qty'=>80.4,'status'=>'Open']],'shipments'=>[]];$ops=['values'=>['transtrade_export_v3_operational'=>json_encode($root),'tt30slips'=>json_encode([['id'=>'R1','entity'=>'TTI','sourceSodaId'=>'P1','unloadingDate'=>'2026-09-10','payableWeight'=>30000]]),'tt35exportersale'=>json_encode([['ref'=>'F1-MILL','entity'=>'TTI','exporterDealId'=>'F1-SODA','containers'=>[['id'=>'C1','date'=>'2026-09-10','net'=>20000]]]])]];
$ops['values']['tt30ship']=json_encode([['id'=>'ASAS-LOAD','entity'=>'TTI','contractRef'=>'ASAS-COMPLETE','date'=>'2026-09-12','status'=>'Loading','containers'=>[['id'=>'ASAS-CONTAINER','container'=>'ASAS1234567','date'=>'2026-09-12','weight'=>80705]]]]);
$before=serialize([$books,$ops,$root]);$source=gd_sources($books,$ops,'2026-10-29',false);$view=br_fellow_sales($books,$source,'2026-10-29');
close_to(array_sum(array_column($view['sales'],'contractedMT')),450.4,'Export plus additional fellow sale counted once; linked margin not duplicated');verify(count($view['rows'])===2,'Every fellow-exporter arrangement remains visible');
$one=$view['rows'][0];$two=$view['rows'][1];verify($one['countedSeparately']&&!$two['countedSeparately'],'Linked end-buyer contract does not create a second sale');close_to($one['remainingMT'],80,'Fellow loaded quantity reduces sale once');close_to($one['rawRequiredMT'],100,'Pending final rice divided by saved 80% recovery');close_to($one['allocatedPurchaseMT'],40,'Dedicated purchase allocation');close_to($one['receivedPurchaseMT'],30,'Original receipts consumed by allocation order');close_to($two['allocatedPurchaseMT'],60,'Linked contract purchase shown under margin agreement');close_to($two['receivedPurchaseMT'],0,'Same 30 MT receipt cannot cover both allocations');
$report=br_arp($books,$ops,$root,'2026-10-29',['USD'=>280,'AED'=>76]);close_to($report['totals']['contractedMT'],450.4,'Actual ARP sales total');close_to($report['totals']['exportContractedMT'],350.4,'Export subtotal retained');close_to($report['totals']['fellowContractedMT'],100,'Additional fellow subtotal');close_to($report['totals']['pendingMT'],350,'Combined remaining sales');verify(count($report['fellowSales'])===2,'ARP includes fellow sale and linked margin detail');
foreach([99500,100000,100850]as$kg){$loadedOps=$ops;$loads=json_decode($loadedOps['values']['tt35exportersale'],true);$loads[0]['containers'][0]['net']=$kg;$loadedOps['values']['tt35exportersale']=json_encode($loads);$g=gd_sources($books,$loadedOps,'2026-10-29',false);$sale=array_values(array_filter($g['salesContracts'],static fn($r)=>isset($r['exporterDealId'])))[0];verify($sale['closed']&&$sale['loadedKnown']&&$sale['outstandingMT']===0.,'Fellow exact/over/500 kg short deliveries complete with actual weights intact');close_to($sale['loadedMT'],$kg/1000,'Preserve actual delivered weight');}
$legacy=$books;$legacy['exporterDeals']['F2-SODA']['contractRef']='';$legacy['exporterDeals']['F2-SODA']['loadings']=[['date'=>'2026-09-12','quantityMT'=>10,'sourceSnapshot'=>['contract'=>'EXPORT-A']]];$legacyView=br_fellow_sales($legacy,$source,'2026-10-29');close_to(array_sum(array_column($legacyView['sales'],'contractedMT')),450.4,'Legacy saved invoice links also prevent duplicate export sales');
$open=$ops;
$open['values']['tt40exinstructions']=[['id'=>'OUT-1','entity'=>'TTI','date'=>'2026-10-20','totalContainers'=>3]];
$open['values']['tt35exload']=[
    ['id'=>'OUT-C1','instructionId'=>'OUT-1','date'=>'2026-10-21','kg'=>25000],
    ['id'=>'OUT-FUTURE','instructionId'=>'OUT-1','date'=>'2026-11-01','kg'=>25000],
    ['id'=>'OUT-CANCELLED','instructionId'=>'OUT-1','date'=>'2026-10-21','status'=>'Cancelled','kg'=>25000],
    ['id'=>'OUT-OTHER','instructionId'=>'OUT-2','date'=>'2026-10-21','kg'=>25000],
];
$openRows=array_column(br_arp($books,$open,$root,'2026-10-29',[])['loading'],null,'id');
verify(($openRows['tt40exinstructions|OUT-1']['loadedContainers']??null)===1,'ARP loads its date helpers and counts only active containers in the selected instruction and date');
close_to($openRows['tt40exinstructions|OUT-1']['loadedMT'],25.,'ARP keeps physical loading weight intact');
verify(serialize([$books,$ops,$root])===$before,'Morning report cannot alter stock, journals, source quantities or party balances');
echo "PASS ARP 500 kg inclusive completion, closed documents, fellow sales and margin deduplication, allocated purchases/receipt attribution, raw recovery and immutable financial sources\n";

if(($argv[1]??'')==='--fixture')file_put_contents($argv[2],json_encode(['ok'=>true,'generatedAt'=>'2026-10-29T14:00:00+05:00']+$report,JSON_THROW_ON_ERROR));
