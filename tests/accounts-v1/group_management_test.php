<?php
declare(strict_types=1);
require __DIR__.'/../../api/group_management_core.php';
require_once __DIR__.'/../../api/group_cashflow_comparison.php';
function near(float $a,float $b,string $label):void {if(abs($a-$b)>.0001)throw new RuntimeException($label.': '.$a.' != '.$b);}
function reject(callable $fn,string $label):void {try{$fn();}catch(DomainException $e){return;}throw new RuntimeException('Expected rejection: '.$label);}
near(gm_property_value(['valuationBasis'=>'PREMIUM_PLUS_PAID','marketValue'=>7000000,'instalmentsPaid'=>3000000]),10000000.,'Owner premium plus actual instalments');
near(gm_property_value(['valuationBasis'=>'FULL_VALUE','marketValue'=>7000000,'instalmentsPaid'=>3000000]),7000000.,'Full valuation does not add paid amount again');
$sections=['financials'=>['rows'=>[['id'=>'FIN','label'=>'Net financials','amount'=>-1000000]]],'properties'=>['rows'=>[['id'=>'PROPERTY1','label'=>'Trading property','type'=>'PROPERTY','valuationBasis'=>'PREMIUM_PLUS_PAID','marketValue'=>7000000,'instalmentsPaid'=>3000000]]],'gold'=>['rows'=>[['id'=>'GOLD1','label'=>'Gold holder 1','type'=>'GOLD','holder'=>'Wife 1','purity'=>'22K','grams'=>100,'ratePerGram'=>10000]]]];
$z=gm_zakat($sections,[],50000.,400000.);near($z['netWealthPKR'],10000000.,'Negative financials reduce combined wealth');near($z['assessmentPKR'],250000.,'Assessment at 2.5%');near($z['balancePKR'],-100000.,'Excess payment carries forward as credit');near($z['advanceCreditPKR'],100000.,'Excess not discarded');
$dup=$sections;$dup['duplicate']=$sections['gold'];reject(fn()=>gm_zakat($dup,[],0.,0.),'Cross-section duplicate');reject(fn()=>gm_total([['id'=>'TG','label'=>'TG AED','amount'=>100,'currency'=>'AED']],[]),'Missing FX cannot silently become 1');near(gm_total([['id'=>'TG','label'=>'TG AED','amount'=>100,'currency'=>'AED']],['AED'=>76])['totalPKR'],7600.,'Explicit historical FX');
$raw=gm_raw_position(['rawOnHandMT'=>100,'undeliveredPurchaseMT'=>20,'outstandingSalesMT'=>100,'usableFinishedMT'=>10,'recoveryPct'=>60]);near($raw['rawRequiredMT'],150.,'Finished stock offsets finished requirement before recovery');near($raw['positionMT'],-30.,'SHORT raw requirement');
$corn=['commodity'=>'CORN','fx'=>280,'saleUSDPerMT'=>250,'purchaseRate'=>2600,'purchaseUnit'=>'MAUND','shipmentPKRPerMT'=>2500,'outputs'=>[['product'=>'CORN','kind'=>'finished','recoveryPct'=>100]]];$cost=gm_costing($corn);near($cost['purchasePKRPerRawMT'],65000.,'40 kg maunds convert by 25');near($cost['effectiveFX'],276.22,'1.35% proportional FX');near($cost['whtPKRPerMT'],875.,'Separate 1.25% WHT');near($cost['bankDeductionPKRPerMT'],70.,'Separate 0.1% bank deduction');near($cost['profitPKRPerMT'],1555.,'Corn direct cost');near($cost['watakPurchaseRate'],2662.2,'Corn maximum purchase maund rate');
$rice=['commodity'=>'RICE','fx'=>280,'saleUSDPerMT'=>600,'freightUSDPerMT'=>10,'purchaseRate'=>100,'purchaseUnit'=>'KG','conversionPKRPerRawMT'=>3000,'shipmentPKRPerMT'=>1800,'outputs'=>[['product'=>'5% READY','kind'=>'finished','recoveryPct'=>60],['product'=>'B2CSR','kind'=>'byproduct','recoveryPct'=>35,'ratePKRPerKg'=>50],['product'=>'B3','kind'=>'byproduct','recoveryPct'=>5,'ratePKRPerKg'=>50]]];$r=gm_costing($rice);near($r['byproductCreditPKRPerRawMT'],20000.,'B2CSR and B3 have explicit credits');near($r['costPKRPerReadyMT'],143350.0,'Currencies and raw/ready units separated');near($r['watakPurchaseRate'],113.395711,'Rice Watak reverses sale and recovery calculation');
$bad=$rice;$bad['outputs'][]=['product'=>'WASTE','kind'=>'waste','recoveryPct'=>1,'ratePKRPerKg'=>95];reject(fn()=>gm_costing($bad),'Waste has no sale credit');$bad=$corn;$bad['conversionPKRPerRawMT']=100;reject(fn()=>gm_costing($bad),'No milling charge for corn');
$p=gm_tg_profit([['postId'=>'POST1','adviceFX'=>280,'matchedMT'=>40,'tgUSDPerMT'=>400,'pakistanUSDPerMT'=>380,'bankCreditPKR'=>4000000],['postId'=>'POST2','adviceFX'=>290,'matchedMT'=>60,'tgUSDPerMT'=>400,'pakistanUSDPerMT'=>380,'bankCreditPKR'=>6000000]],9000000.);near($p['internalMarginPKR'],572000.,'Partial advice slices retain their individual FX');near($p['actualBankPKR'],10000000.,'Internal margin is not another bank receipt');near($p['profitPKR'],1572000.,'Shipment costs deducted once');
echo "PASS group management property/gold, signed Zakat carry-forward, raw requirement, Rice/Corn units, deductions, Watak and TG partial-advice calculations\n";

$books=['journals'=>[
 'PAID'=>['id'=>'PAID','entity'=>'TTI','status'=>'Posted','date'=>'2026-10-01','meta'=>['bankAccountId'=>'BANK-1'],'lines'=>[['account'=>'1110','debit'=>1000,'credit'=>0],['account'=>'1210','counterparty'=>'Buyer A','debit'=>0,'credit'=>1000]]],
 'UNBILLED'=>['id'=>'UNBILLED','entity'=>'TTI','status'=>'Posted / Bill Pending','date'=>'2026-10-01','lines'=>[['account'=>'1310','debit'=>500,'credit'=>0],['account'=>'2210','debit'=>0,'credit'=>500]]],
 'FUTURE'=>['id'=>'FUTURE','entity'=>'TTI','status'=>'Posted','date'=>'2026-11-01','lines'=>[['account'=>'1110','debit'=>100,'credit'=>0]]],
 'FIXED'=>['id'=>'FIXED','entity'=>'TTI','status'=>'Posted','date'=>'2026-10-01','lines'=>[['account'=>'1510','debit'=>900,'credit'=>0]]],
 'IC'=>['id'=>'IC','entity'=>'TTI','status'=>'Posted','date'=>'2026-10-01','lines'=>[['account'=>'1240','debit'=>700,'credit'=>0]]]
]];
$before=serialize($books);$source=gm_financial_source($books,'2026-10-17');$by=[];foreach($source['rows'] as $row)$by[$row['account']]=$row;
near($by['1110']['amount'],1000.,'Report cutoff retains only dated actual cash');near($by['2210']['amount'],-500.,'Accepted unbilled liability cannot disappear');if(!str_contains($by['1210']['label'],'Buyer A'))throw new RuntimeException('Counterparty omitted');if(isset($by['1510']))throw new RuntimeException('Operating fixed assets in cashflow');if(!$by['1240']['excluded']||!$source['warnings'])throw new RuntimeException('Unreconciled intercompany elimination must be explicit');if($before!==serialize($books))throw new RuntimeException('Source report mutated original books');
echo "PASS financial source uses party and bank identities, accepted unbilled liabilities, date cutoff and explicit provisional eliminations; reads preserve books\n";
$roundBooks=['journals'=>['FX'=>['id'=>'FX','entity'=>'TG','status'=>'Posted','date'=>'2026-10-01','lines'=>[
 ['account'=>'1110','bankAccountId'=>'HBZ-USD','debit'=>10.005,'credit'=>0],
 ['account'=>'1110','bankAccountId'=>'HBZ-USD','debit'=>10.005,'credit'=>0]
]]]];
$masterBanks=[['id'=>'HBZ-USD','values'=>['Company Account','TG TRANS GRAINS','','Trans Grains','Habib Bank AG Zurich','','','USD','123456','AE-IBAN']]];
$roundBefore=serialize($roundBooks);$rounded=gm_financial_source($roundBooks,'2026-10-17',$masterBanks)['rows'][0];near($rounded['amount'],20.02,'Cash flow rounds each line exactly like the ledger');
foreach(['Habib Bank AG Zurich','USD','123456'] as $part)if(!str_contains($rounded['label'],$part))throw new RuntimeException('Readable bank identity missing: '.$part);
if(str_contains($rounded['label'],'HBZ-USD'))throw new RuntimeException('Known bank label exposes its internal ID');
$record=['kind'=>'CASHFLOW','date'=>'2026-10-17','sections'=>['header'=>['data'=>['rates'=>['AED'=>1]]],'financials'=>['rows'=>[]]]];
near(gcf_capture($record,$roundBooks)['cashPKR'],20.02,'Saved cash comparison shares ledger rounding');
if(serialize($roundBooks)!==$roundBefore)throw new RuntimeException('Report presentation changed journals');
if(!str_contains(gm_source_bank_label([],'HBZ-USD','TTI',$masterBanks),'Unresolved bank'))throw new RuntimeException('A bank from another company must not be relabelled into these books');
if(!str_contains(gm_source_bank_label(['bankName'=>'Historical bank','accountNumber'=>'987'],'OLD','TTI',[]),'987'))throw new RuntimeException('Historical bank snapshot fallback lost');
echo "PASS readable company-scoped bank labels, historical fallback, ledger-consistent rounding and immutable journals\n";

$partial=['id'=>'ZAKAT|2026-03-01','kind'=>'ZAKAT','date'=>'2026-03-01','sections'=>['header'=>['data'=>['rates'=>[], 'hijriYear'=>'1447','ramadanDateConfirmed'=>true]],'financials'=>['complete'=>true,'rows'=>[['id'=>'F1','label'=>'Eligible financial wealth','amount'=>10000]]]]];
$summary=gm_assessment_summary($partial,[],'2026-10-17');
if($summary['progress']['complete']||$summary['progress']['missingSections']!==['properties','gold','shares','adjustments'])throw new RuntimeException('Partial assessment presented as complete');
near($summary['assessmentPKR'],250.,'Partial completed sections remain inspectable');
$next=['id'=>'ZAKAT|2027-02-18','kind'=>'ZAKAT','date'=>'2027-02-18','sections'=>[]];
reject(fn()=>gm_record_summary($next,['groupManagementRecords'=>[$partial]],'2027-10-01'),'Unfinished prior year must not silently seed carry-forward');
$complete=$partial;foreach(['properties','gold','shares','adjustments'] as $name)$complete['sections'][$name]=['complete'=>true,'rows'=>[]];
$summary=gm_record_summary($next,['groupManagementRecords'=>[$complete]],'2027-10-01');near($summary['openingCarryPKR'],250.,'Completed prior assessment carries exact signed obligation');
$detail=gm_post_detail($books,'PAID','2026-10-17');near($detail['lines'][0]['debit'],1000.,'Source drilldown retains original amount');
reject(fn()=>gm_post_detail($books,'FUTURE','2026-10-17'),'Future posting cannot enter historical drilldown');
reject(fn()=>gm_post_detail($books,'MISSING','2026-10-17'),'Unknown source posting');
echo "PASS partial assessment status, completed-only annual carry, and immutable cutoff-aware source drilldown\n";

near(gm_costing($corn+['freightRealizationUSDPerMT'=>10])['netSalesPKRPerMT'],71817.2,'Freight proceeds receive the same proportional deductions once');
reject(fn()=>gm_costing(array_replace($corn,['commodity'=>'UNRECOGNIZED'])),'Unknown commodity');
if(!defined('TT_DATA_DIR'))define('TT_DATA_DIR',sys_get_temp_dir().'/group-comparison-no-write');
$selection=['entity'=>'TTI','from'=>'2026-09-01','to'=>'2026-09-30','mill'=>'Selected Mill','variety'=>'IRRI-6'];
$run=['id'=>'ACTUAL1','entity'=>'TTI','millName'=>'Selected Mill','date'=>'2026-09-21','shift'=>'Day','variety'=>'IRRI-6','rawInputs'=>[['grossKg'=>1000]],'rows'=>[['product'=>'Ready Rice — Sample','systemKg'=>600],['product'=>'B2','systemKg'=>400]]];
$ops=['revision'=>4,'values'=>['tt30prod'=>json_encode([$run,array_replace($run,['id'=>'OTHER','entity'=>'BRM']),array_replace($run,['id'=>'FUTURE','date'=>'2026-10-01'])])]];
$sourceBefore=serialize([$ops,$books]);$comparison=gm_actual_comparison($selection,$ops,$books,$r,'RICE');
near($comparison['readyRecoveryPct'],60.,'Actual recovery weighted by original input');
if($comparison['sourceRunIds']!==['ACTUAL1']||$comparison['productionCostPKRPerMT']!==null||$comparison['productionCostVariancePKRPerMT']!==null)throw new RuntimeException('Unapproved or unrelated actual cost was manufactured');
$missing=gm_actual_comparison(array_replace($selection,['mill'=>'Missing Mill']),$ops,$books,$r,'RICE');if($missing['quantityAvailable']||$missing['readyRecoveryPct']!==null)throw new RuntimeException('Missing actuals turned into a recovery assumption');
reject(fn()=>gm_actual_comparison($selection,$ops,$books,$r,'CORN'),'Do not compare Corn to Rice milling');
if($sourceBefore!==serialize([$ops,$books]))throw new RuntimeException('Actual comparison mutated source books');
echo "PASS separate freight proceeds, actual Rice run identity/cutoffs, unavailable unapproved costs and immutable comparison sources\n";

function cf_record(string $date,float $total):array {return ['id'=>'CASHFLOW|'.$date,'kind'=>'CASHFLOW','date'=>$date,'sections'=>['header'=>['data'=>['rates'=>['PKR'=>1,'AED'=>76]]],'financials'=>['rows'=>[['id'=>'X','type'=>'FINANCIAL','label'=>'Reviewed position','entity'=>'TTI','amount'=>$total,'currency'=>'PKR']]]]];}
$cashBooks=['journals'=>['OPEN'=>['id'=>'OPEN','date'=>'2026-10-01','entity'=>'TTI','status'=>'Posted','narration'=>'Original cash','lines'=>[['account'=>'1110','debit'=>1000,'credit'=>0],['account'=>'3100','debit'=>0,'credit'=>1000]]]]];$first=cf_record('2026-10-01',1000);$first['cashflowSnapshot']=gcf_capture($first,$cashBooks);if(gcf_comparison($first,$cashBooks,$first['cashflowSnapshot'])['available'])throw new RuntimeException('First report invented a previous report');$cashBooks['groupManagementRecords'][$first['id']]=$first;
$cashBooks['journals']['EXP']=['id'=>'EXP','date'=>'2026-10-02','entity'=>'TTI','status'=>'Posted','narration'=>'Transport bill payment','lines'=>[['account'=>'1110','debit'=>0,'credit'=>100],['account'=>'6500','debit'=>100,'credit'=>0,'counterparty'=>'Transporter']]];$cashBooks['journals']['SUP']=['id'=>'SUP','date'=>'2026-10-02','entity'=>'TTI','status'=>'Posted','narration'=>'Supplier balance payment','lines'=>[['account'=>'1110','debit'=>0,'credit'=>300],['account'=>'2140','debit'=>300,'credit'=>0,'counterparty'=>'Supplier']]];$cashBooks['journals']['TRANSFER']=['id'=>'TRANSFER','date'=>'2026-10-02','entity'=>'TTI','status'=>'Posted','lines'=>[['account'=>'1110','debit'=>200,'credit'=>0],['account'=>'1120','debit'=>0,'credit'=>200]]];$second=cf_record('2026-10-02',900);$before=serialize($cashBooks);$current=gcf_capture($second,$cashBooks);$compare=gcf_comparison($second,$cashBooks,$current);near($compare['previousTotalPKR'],1000,'Frozen previous total');near($compare['cashMovementPKR'],-400,'Payments listed once, internal transfer nets zero');near($compare['otherChangesPKR'],300,'Existing payable clearance does not reduce net position again');near($compare['currentCashPKR'],600,'Actual cash balance');near($compare['previousTotalPKR']+$compare['cashMovementPKR']+$compare['otherChangesPKR'],$compare['currentTotalPKR'],'Comparison reconciles exactly');if(count($compare['rows'])!==2||$compare['rows'][0]['party']!=='Supplier'||serialize($cashBooks)!==$before)throw new RuntimeException('Comparison changed books or failed rowwise party output');
$cashBooks['journals']['LATE']=$cashBooks['journals']['EXP'];$cashBooks['journals']['LATE']['id']='LATE';$cashBooks['journals']['LATE']['date']='2026-10-01';$late=gcf_comparison($second,$cashBooks,gcf_capture($second,$cashBooks));near($late['cashMovementPKR'],-500,'New backdated payment captured by identity, not only date interval');$cashBooks['journals']['EXP']['lines'][0]['credit']=150;$amended=gcf_comparison($second,$cashBooks,gcf_capture($second,$cashBooks));near($amended['cashMovementPKR'],-550,'Amended cash source uses actual amount');$second['cashflowSnapshot']=gcf_capture($second,$cashBooks);$cashBooks['groupManagementRecords'][$second['id']]=$second;$cashBooks['journals']['EXP']['lines'][0]['credit']=170;$third=cf_record('2026-10-03',880);$revised=gcf_comparison($third,$cashBooks,gcf_capture($third,$cashBooks));near($revised['cashMovementPKR'],-20,'Only change since previous snapshot appears');if($revised['rows'][0]['change']!=='Earlier transaction changed / removed')throw new RuntimeException('Earlier amendment not identified');
$fxBooks=['journals'=>['TG'=>['id'=>'TG','entity'=>'TG','date'=>'2026-10-01','status'=>'Posted','lines'=>[['account'=>'1110','debit'=>10,'credit'=>0]]]]];$a=cf_record('2026-10-01',760);$a['cashflowSnapshot']=gcf_capture($a,$fxBooks);$fxBooks['groupManagementRecords'][$a['id']]=$a;$b=cf_record('2026-10-02',770);$b['sections']['header']['data']['rates']['AED']=77;$fx=gcf_comparison($b,$fxBooks,gcf_capture($b,$fxBooks));near($fx['cashMovementPKR'],0,'FX revaluation is not a new receipt');near($fx['cashRevaluationAndCorrectionsPKR'],10,'FX separately explained');
echo "PASS cash-flow comparison: frozen prior totals, rowwise payments/receipts, liability clearance, transfers, backdating, amendments, FX and immutable books\n";

require_once __DIR__.'/../../api/group_daily_core.php';
$dailyRecord=['kind'=>'DAILY','date'=>'2026-10-03','sections'=>['header'=>['data'=>['rates'=>['PKR'=>1]]],'daily'=>['data'=>['source'=>['financials'=>['rows'=>[['id'=>'B','label'=>'Books','amount'=>1000,'currency'=>'PKR']],'warnings'=>[]],'stockValuation'=>['complete'=>true,'valuationAdjustmentPKR'=>200],'exporterCashflow'=>[['forecastOnlyPKR'=>50]],'asOf'=>'2026-10-03','fingerprint'=>'fixture']],'calculation'=>[],'savedAt'=>'fixture']]];
near(gcf_capture($dailyRecord,[])['totalPKR'],1250,'Daily cashflow comparison uses reviewed market stock and exporter forecast');$dailyRecord['sections']['daily']['data']['source']['stockValuation']['complete']=false;near(gcf_capture($dailyRecord,[])['totalPKR'],1050,'Incomplete market stock is not assigned an invented value');
echo "PASS Daily comparison includes reviewed market stock changes and keeps incomplete valuations explicit\n";

// A verified backdated amendment must agree with ledger/reconciliation cutoffs.
$historical=['journals'=>[
 'OLD'=>['id'=>'OLD','entity'=>'TTI','status'=>'Posted','date'=>'2026-07-10','amendedByPostId'=>'NEW','lines'=>[['account'=>'1110','bankAccountId'=>'BANK-1','debit'=>0,'credit'=>100],['account'=>'2140','exporterDealId'=>'DEAL','counterparty'=>'HKM','debit'=>100,'credit'=>0]]],
 'UNDO'=>['id'=>'UNDO','entity'=>'TTI','status'=>'Posted','date'=>'2026-10-29','reversalOf'=>'OLD','lines'=>[['account'=>'1110','bankAccountId'=>'BANK-1','debit'=>100,'credit'=>0],['account'=>'2140','exporterDealId'=>'DEAL','counterparty'=>'HKM','debit'=>0,'credit'=>100]]],
 'NEW'=>['id'=>'NEW','entity'=>'TTI','status'=>'Posted','date'=>'2026-07-10','meta'=>['amendmentOfPostId'=>'OLD'],'lines'=>[['account'=>'1110','bankAccountId'=>'BANK-1','debit'=>0,'credit'=>80],['account'=>'2140','exporterDealId'=>'DEAL','counterparty'=>'HKM','debit'=>80,'credit'=>0]]]
]];
$before=serialize($historical);$view=gm_financial_source($historical,'2026-08-01',[]);$bankRows=array_values(array_filter($view['rows'],fn($r)=>$r['account']==='1110'));
near($bankRows[0]['amount'],-80.,'Directors historical cash flow counts a corrected bank payment once');
if($before!==serialize($historical))throw new RuntimeException('Cash-flow amendment projection must preserve original journals');
echo "PASS historical Directors cash-flow amendment agrees with ledger without source writes\n";

$assetBooks=['journals'=>[
    'PAY'=>['id'=>'PAY','entity'=>'TG','date'=>'2026-07-02','status'=>'Posted','sourceType'=>'ASSET_PAYMENT',
        'lines'=>[['account'=>'2140','debit'=>3890,'credit'=>0],['account'=>'1110','debit'=>0,'credit'=>3890]]],
    'UNKNOWN'=>['id'=>'UNKNOWN','entity'=>'TG','date'=>'2026-07-02','status'=>'Posted','sourceType'=>'JOURNAL',
        'lines'=>[['account'=>'2140','debit'=>125,'credit'=>0],['account'=>'1110','debit'=>0,'credit'=>125]]],
]];
$assetFlow=gm_cashflow_source($assetBooks,'2026-10-01',[],[],[]);
$bank=array_values(array_filter($assetFlow['rows'],static fn($row)=>$row['account']==='1110'&&!$row['excluded']));
near(array_sum(array_column($bank,'amount')),-4015,'Asset instalment still reduces actual bank cash');
if(str_contains(implode(' ', $assetFlow['warnings']),'PAY')||!str_contains(implode(' ', $assetFlow['warnings']),'UNKNOWN'))
    throw new RuntimeException('Asset payments must not trigger a supplier identity warning, while unresolved trade amounts still do');

$tradeBooks=['journals'=>['A'=>['id'=>'A','entity'=>'TTI','status'=>'Posted','date'=>'2026-07-02','lines'=>[
    ['account'=>'2140','counterparty'=>'Example Party','debit'=>20000,'credit'=>0],
    ['account'=>'1110','debit'=>0,'credit'=>20000],
]]]];
$tradeFlow=gm_cashflow_source($tradeBooks,'2026-10-01',[],[],[]);
$reviewRow=array_values(array_filter($tradeFlow['rows'],static fn($r)=>isset($r['partyReviewStamp'])))[0];
$id=$reviewRow['id'];$stamp=$reviewRow['partyReviewStamp'];
$tradeBooks['partyCashflowReviews'][$id][$stamp]=['effectiveDate'=>'2026-10-01','treatment'=>'RECEIVABLE','reason'=>'Owner confirmed charge is recoverable'];
$reviewed=gm_cashflow_source($tradeBooks,'2026-10-02',[],[],[]);
$resolved=array_column($reviewed['rows'],null,'id')[$id];
near($resolved['amount'],20000.,'Recoverable amount comes from the actual debit balance');
if($resolved['excluded']||$resolved['cashflowSection']!=='customers'||$reviewed['warnings'])
    throw new RuntimeException('Approved cash flow treatment must replace the party balance warning');
$tradeBooks['partyCashflowReviews'][$id][$stamp]['treatment']='SETTLED';
$settled=gm_cashflow_source($tradeBooks,'2026-10-02',[],[],[]);
if(!array_column($settled['rows'],null,'id')[$id]['excluded']||$settled['warnings'])
    throw new RuntimeException('A confirmed settled prior balance does not forecast a receipt');
$tradeBooks['journals']['A']['lines'][0]['debit']=22000;
$changed=gm_cashflow_source($tradeBooks,'2026-10-02',[],[],[]);
if(empty($changed['warnings'])||isset(array_column($changed['rows'],null,'id')[$id]['partyCashflowReview']))
    throw new RuntimeException('A changed source needs a fresh review');
