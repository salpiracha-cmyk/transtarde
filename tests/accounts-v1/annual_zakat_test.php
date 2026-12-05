<?php
declare(strict_types=1);

require __DIR__.'/../../api/annual_zakat_core.php';
function az_check(bool $condition,string $message):void {
    if(!$condition)throw new RuntimeException($message);
}
function az_reject(callable $run,string $message):void {
    try{$run();}catch(DomainException){return;}
    throw new RuntimeException($message);
}
$date='2026-02-19';
$cashRows=[
    ['account'=>'1110','entity'=>'TG','currency'=>'AED','bankAccountId'=>'BANK','amount'=>1200],
    ['account'=>'1110','entity'=>'TG','currency'=>'AED','bankAccountId'=>'BANK','amount'=>-200],
    ['cashflowSection'=>'customers','currency'=>'PKR','amount'=>30000],
    ['cashflowSection'=>'suppliers','currency'=>'PKR','amount'=>-10000],
    ['cashflowSection'=>'estimates','currency'=>'PKR','amount'=>-7000],
    ['cashflowSection'=>'estimates','label'=>'Other estimate','currency'=>'PKR','amount'=>null,'excluded'=>true],
    ['account'=>'1510','currency'=>'PKR','amount'=>900000],
    ['type'=>'ADJUSTMENT','currency'=>'PKR','amount'=>2000]
];
$rates=['AED'=>75.];
$cash=az_cash_total($cashRows,$rates);
az_check($cash['amountPKR']===90000.0,'Company Cash Flow imports net banks, receivables, suppliers and estimates with adjustments once.');
$cashRows[]=['cashflowSection'=>'estimates','label'=>'Expected expenses','currency'=>'PKR','amount'=>null];
az_check(az_cash_total($cashRows,$rates)===['amountPKR'=>null,'missing'=>['Expected expenses amount']],'An unavailable amount is visible and blocks the import.');
$base=['entity'=>'TG','purchaseDate'=>'2025-01-01','type'=>'PROPERTY','purpose'=>'RESALE','currency'=>'AED','ownerName'=>'Personal owner','costCents'=>6000000];
$assets=az_eligible_assets([
    ['id'=>'PLOT-1','name'=>'Ajman trading plot','propertyType'=>'PLOT']+$base,
    ['id'=>'HOUSE','name'=>'Residence','propertyType'=>'HOUSE']+$base,
    ['id'=>'OFFICE','name'=>'Office 12','propertyType'=>'COMMERCIAL']+$base,
    ['id'=>'MILL','name'=>'Rice Mill','propertyType'=>'COMMERCIAL']+$base,
    ['id'=>'CAR','name'=>'Resale vehicle','type'=>'VEHICLE']+$base,
    ['id'=>'FLAT','name'=>'Private flat','purpose'=>'PERSONAL_USE','propertyType'=>'APARTMENT']+$base,
    ['id'=>'LATER','name'=>'Later land','purchaseDate'=>'2026-12-01']+$base
],$date);
az_check(array_column($assets,'id')===['ASSET-PLOT-1'],'Auto-fill only eligible saved trading assets.');
az_check($assets[0]['owner']==='Personal owner' && $assets[0]['currency']==='AED'
    && $assets[0]['purchaseCost']===60000.0 && $assets[0]['amount']===null,'Saved ownership and cost are available; a market value is still required.');
$record=['date'=>$date,'id'=>'ZAKAT|'.$date,'kind'=>'ZAKAT','sections'=>[],'history'=>[]];
$source=['cash'=>$cash,'rates'=>$rates,'assets'=>$assets,'stamp'=>'fixture'];
$body=['hijriYear'=>'1447','ramadanDateConfirmed'=>true,'rows'=>[
    ['id'=>'MANUAL-GOLD','type'=>'GOLD','sign'=>'+','label'=>'Gold','owner'=>'Owner','currency'=>'PKR','grams'=>11.6638,'purity'=>'22k','rate'=>18000,'unit'=>'TOLA'],
    ['id'=>'MANUAL-LOAN','type'=>'LOAN','sign'=>'+','label'=>'Personal loan given','owner'=>'Owner','currency'=>'PKR','amount'=>8000],
    ['id'=>'MANUAL-ADJ','type'=>'OTHER','sign'=>'-','label'=>'Deduction','currency'=>'PKR','amount'=>6000],
    array_replace($assets[0],['amount'=>2000])
]];
$user=['id'=>3,'full_name'=>'Fixture'];
$saved=az_post($record,$body,$source,$user,[]);
$books=['groupManagementRecords'=>[$record['id']=>$saved],'journals'=>[]];
$summary=gm_record_summary($saved,$books,$date);
az_check($summary['netWealthPKR']===260000. && $summary['assessmentPKR']===6500.,'Cash + market value + per-tola gold + loan − deduction at 2.5%.');
az_check($summary['controlLedger']['assessmentRecorded'] && $summary['controlLedger']['annualDebitPKR']===6500.
    && count($summary['controlLedger']['rows'])===2 && !$books['journals'],'One assessment in the TTI control ledger and no company expense.');
$unpriced=$body;$unpriced['rows'][3]['amount']=null;
az_reject(fn()=>az_post($record,$unpriced,$source,$user,[]),'Blank market values cannot post.');
az_reject(fn()=>az_post($record,$body,['cash'=>['amountPKR'=>null]]+$source,$user,[]),'Missing Cash Flow cannot post.');
az_reject(fn()=>az_post($record,$body,$source,$user,[array_replace($saved,['id'=>'ZAKAT|2026-02-18'])]),'Two assessment dates cannot post the same Hijri year.');
az_reject(fn()=>az_post($saved,$body,$source,$user,[]),'Amendments require a reason.');
$amended=az_post($saved,$body+['reason'=>'Review correction'],$source,$user,[]);
az_check($amended['zakatSheet']['version']===2 && count($amended['history'])===1,'A traced amendment replaces the same assessment.');
az_check(az_sheet_source([],$saved)===$source,'Previously posted work retains its Cash Flow and asset source snapshot.');
echo "PASS Annual Zakat Cash Flow, eligible assets, market valuation, gold conversion, signed adjustments, carry ledger and amendments\n";
