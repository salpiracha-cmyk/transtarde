<?php
declare(strict_types=1);
require_once __DIR__.'/group_management_core.php';
require_once __DIR__.'/delivery_completion_core.php';
require_once __DIR__.'/accounts_shipment_source.php';
require_once __DIR__.'/fellow_exporters_core.php';

/** Fellow-exporter contracts are financial commitments, never warehouse movements. */
function dt_permission(array $u,string $action='View'):bool {
    return tt_user_can_module_action($u,'Directors','exporter-trading',$action);
}
function dt_workspace_permission(array $u,string $action='View',string $origin='Directors'):bool {return $origin==='Accounts'?tt_user_can_module_action($u,'Accounts','group-reports',$action):dt_permission($u,$action);}
function dt_cost_permission(array $u,string $action='View'):bool {return tt_user_can_module_action($u,'Directors','costing',$action)||dt_permission($u,$action);}
function dt_entity(mixed $v):string {$v=strtoupper(gm_text($v,3));if(!in_array($v,['TTI','BRM'],true))throw new DomainException('Select TTI or BRM company books.');return $v;}
function dt_enum(mixed $v,array $options,string $label):string {$v=gm_text($v,100);if(!in_array($v,$options,true))throw new DomainException('Select '.$label.'.');return $v;}
function dt_positive(mixed $v,string $label):float {$v=gm_number($v,$label);if($v<=0)throw new DomainException($label.' must be positive.');return $v;}
function dt_id(array $rows,string $prefix):string {do{$id=$prefix.'-'.bin2hex(random_bytes(9));}while(isset($rows[$id]));return $id;}
function dt_profiles():array {return json_decode((string)file_get_contents(__DIR__.'/../directors/costing-profiles.json'),true,512,JSON_THROW_ON_ERROR);}
function dt_rules(array $s,string $entity,string $date):?array {
    $best=null;foreach((array)($s['directorCostingRules']??[]) as $r)if($r['entity']===$entity&&$r['effectiveFrom']<=$date&&(!$best||$r['effectiveFrom']>$best['effectiveFrom']))$best=$r;return $best;
}
/** Daily principal integration handles repayments and multiple drawdowns without compounding. */
function dt_finance(array $s,string $entity,array $i):array {
    if(empty($i['enabled']))return ['costPKR'=>0.,'days'=>0,'basis'=>'Financing off'];
    $from=gm_date($i['from']??'');$to=gm_date($i['to']??'');$days=(int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');if($days<0||$days>3660)throw new DomainException('Financing end must follow start within ten years.');
    $rate=gm_number($i['annualPct']??null,'annual financing rate')/100;if($rate>1)throw new DomainException('Review the annual financing percentage.');$basis=gm_number($i['dayBasis']??365,'bank day-count basis');if(!in_array($basis,[360.,365.,366.],true))throw new DomainException('Use the bank day-count basis 360, 365 or 366.');
    $fees=gm_number($i['feesPKR']??0,'facility charges');$id=gm_text($i['facilityId']??'',120);$balanceDays=0.;
    if($id!==''){
        $facility=$s['bankFacilities'][$id]??null;if(!$facility||$facility['entity']!==$entity||$facility['currency']!=='PKR')throw new DomainException('Select a PKR finance facility in these books.');
        $s=alv_amendment_books($s);
        $moves=[];foreach((array)($s['journals']??[]) as $j){if(($j['entity']??'')!==$entity||($j['status']??'')!=='Posted'||($j['date']??'')>=$to)continue;
            foreach((array)($j['lines']??[]) as $l)if(($l['account']??'')==='2610'&&($l['bankFacilityId']??$j['meta']['bankFacilityId']??'')===$id){$date=gm_date($j['date']);$moves[$date]=($moves[$date]??0)+(float)($l['credit']??0)-(float)($l['debit']??0);}
        }ksort($moves);$balance=0.;foreach($moves as $date=>$move){if($date<=$from)$balance+=$move;}
        for($d=new DateTimeImmutable($from);$d<new DateTimeImmutable($to);$d=$d->modify('+1 day')){$date=$d->format('Y-m-d');if($date>$from)$balance+=$moves[$date]??0;if($balance<-.005)throw new DomainException('Finance principal needs reconciliation.');$balanceDays+=max(0,$balance);}
        $share=gm_number($i['allocationPct']??null,'shipment share of facility financing');if($share>100)throw new DomainException('Facility allocation cannot exceed 100%.');$balanceDays*=$share/100;$label='Posted daily facility principal; shipment share '.$share.'%';
    }else{$balanceDays=gm_number($i['principalPKR']??null,'principal financed')*$days;$label='Entered principal estimate';}
    return ['costPKR'=>round($balanceDays*$rate/$basis+$fees,4),'days'=>$days,'basis'=>$label,'balanceDaysPKR'=>$balanceDays];
}
/** A fixed period budget is spread over actual/reviewed input kg, never output kg. */
function dt_milling_rate(array $i):float {
    $basis=dt_enum($i['millingCostBasis']??'PER_KG',['PER_KG','TOTAL_INPUT'],'milling cost basis');
    if($basis==='TOTAL_INPUT')return gm_number($i['millingTotalPKR']??null,'total milling budget')/dt_positive($i['millingInputKg']??null,'milling input kilograms');
    return gm_number($i['millingPKRPerKg']??0,'milling charge');
}
function dt_cost(array $s,string $entity,array $i):array {
    if(!is_array($i['outputs']??null)||!array_is_list($i['outputs'])||count($i['outputs'])>40)throw new DomainException('Invalid costing output rows.');$date=gm_date($i['date']??'');$fx=dt_positive($i['fx']??null,'USD/PKR rate');$rule=($i['useDatedRule']??true)?dt_rules($s,$entity,$date):null;
    $wht=gm_number($rule['whtPct']??$i['whtPct']??null,'WHT assumption')/100;$bank=gm_number($rule['bankPct']??$i['bankPct']??null,'bank deduction assumption')/100;if($wht+$bank>=1)throw new DomainException('Total deductions must be below 100%.');$netFX=$fx*(1-$wht-$bank);
    $commodity=dt_enum($i['commodity']??'RICE',['RICE','CORN'],'Rice or Maize');$factor=match(dt_enum($i['purchaseUnit']??'KG',['KG','MAUND','MT'],'purchase unit')){'KG'=>1000.,'MAUND'=>25.,'MT'=>1.};
    $raw=gm_number($i['cashPrice']??null,'cash purchase price')*$factor;$credit=isset($i['creditPrice'])&&$i['creditPrice']!==''?gm_number($i['creditPrice'],'udhaar purchase price')*$factor:null;
    $mill=dt_milling_rate($i)*1000;$processing=gm_number($i['processingPKRPerKg']??0,'separate processing charge')*1000;if($commodity==='CORN'&&$mill>0)throw new DomainException('Maize has no rice milling charge.');$sum=0.;$recovery=0.;$byvalue=0.;$names=[];
    foreach((array)($i['outputs']??[]) as $r){$name=gm_text($r['product']??'',80);if($name===''||isset($names[strtoupper($name)]))throw new DomainException('Use unique output names.');$names[strtoupper($name)]=true;$yield=gm_number($r['recoveryPct']??null,'output recovery');$sum+=$yield;$kind=dt_enum($r['kind']??'',['finished','byproduct','waste'],'output kind');
        if($kind==='finished')$recovery+=$yield/100;elseif($kind==='byproduct'&&$yield>0){if($commodity==='CORN')throw new DomainException('Direct-loading maize has no milling by-products.');$byvalue+=10*$yield*gm_number($r['ratePKRPerKg']??null,$name.' price');}elseif($kind==='waste'&&(float)($r['ratePKRPerKg']??0)!==0.)throw new DomainException('Loss has no sale value.');
    }if(abs($sum-100)>.00001||$recovery<=0)throw new DomainException('Finished output, by-products and loss must total 100%.');
    $basis=dt_enum($i['incoterm']??'FOB',['FOB','CNF','CIF'],'shipment basis');$qty=dt_positive($i['quantityMT']??null,'finished quantity');$otherPKR=gm_number($i['otherFOBPKRPerMT']??0,'other FOB in PKR');$otherUSD=gm_number($i['otherFOBUSDPerMT']??0,'other FOB in USD');
    $packing=gm_number($i['packingAdjustment']??null,'packing adjustment',true);$packingCurrency=dt_enum($i['packingCurrency']??'USD',['USD','PKR'],'packing currency');if($packingCurrency==='PKR')$otherPKR+=$packing;else$otherUSD+=$packing;
    $thc=gm_number($i['thcUSDPerMT']??0,'THC');$freight=$basis==='FOB'?0:gm_number($i['freightUSDPerContainer']??null,'freight per container')/dt_positive($i['payloadMT']??null,'container payload');$insurance=$basis==='CIF'?gm_number($i['insuranceUSDPerMT']??null,'insurance'):0;
    $otherUSD+=!empty($i['masterBagEnabled'])?gm_number($i['masterBagUSDPerMT']??null,'master bag addition per MT'):0;
    $finance=dt_finance($s,$entity,(array)($i['finance']??[]));$out=[];
    foreach(['cash'=>$raw,'udhaar'=>$credit,'financedCash'=>$raw] as $k=>$purchase){if($purchase===null){$out[$k]=null;continue;}$ghati=$commodity==='RICE'?$purchase*.0025/$recovery:0.;$material=($purchase+$mill+$processing-$byvalue)/$recovery;if($material<0)throw new DomainException('By-product credit exceeds purchase and milling cost.');$funding=$k==='financedCash'?$finance['costPKR']/$qty:0;$cost=($material+$ghati+$otherPKR+$funding)/$netFX+$otherUSD+$thc+$freight+$insurance;if($cost<0)throw new DomainException('Review the packing adjustment.');$out[$k]=['ghatiPKRPerMT'=>round($ghati,4),'materialPKRPerMT'=>round($material,4),'financingPKRPerMT'=>round($funding,4),'costUSDPerMT'=>round($cost,4),'costPKRPerMT'=>round($cost*$fx,4),'shipmentUSD'=>round($cost*$qty,2)];}
    return ['date'=>$date,'effectiveFX'=>$netFX,'finishedRecoveryPct'=>$recovery*100,'millingPKRPerInputKg'=>$mill/1000,'processingPKRPerInputKg'=>$processing/1000,'byproductCreditPKRPerInputMT'=>$byvalue,'finance'=>$finance,'costs'=>$out,'ruleId'=>$rule['id']??'Entered assumptions','basis'=>'Cost only; entered rates and dated rule snapshot. No accounting posting.'];
}
function dt_lots(array $root,string $entity):array {
    $out=[];$contracts=array_column((array)($root['contracts']??[]),null,'ref');
    foreach(tt_accounts_shipment_rows($root,$entity) as $row){$sh=null;foreach((array)($root['shipments']??[]) as $r)if(($r['id']??'')===$row['id'])$sh=$r;if(!$sh)continue;$c=$contracts[$row['contract']]??[];$mt=0.;foreach((array)($sh['millActuals']??[]) as $a)$mt+=(float)($a['netKg']??$a['documentNetKg']??$a['millNetKg']??$a['weight']??$a['kg']??0)/1000;
        $invoice=(string)($sh['commercial']['invoiceNo']??'');$packs=(array)($c['packings']??[]);$rates=[];foreach($packs as $p){$inc=strtoupper((string)($c['incoterm']??'FOB'));$rates[]=((float)($p['contractRate']??0))?:((float)($p['price']??0)+($inc==='FOB'?0:(float)($p['freight']??0))+($inc==='CIF'?(float)($p['insurance']??0):0));}$rates=array_values(array_unique($rates));
        $contractPrice=count($rates)===1?$rates[0]:null;
        if($contractPrice===null&&$mt>0){$value=0.;$priced=0.;foreach((array)($sh['millActuals']??[]) as $a){$weight=(float)($a['netKg']??$a['documentNetKg']??$a['millNetKg']??$a['weight']??$a['kg']??0)/1000;if($weight<=0)continue;$matches=[];
            if(isset($a['packIndex'])&&isset($packs[(int)$a['packIndex']]))$matches=[$packs[(int)$a['packIndex']]];
            else foreach($packs as $pack){$brand=trim((string)($a['brand']??''));$packing=trim((string)($a['packing']??''));$size=(float)preg_replace('/[^0-9.]/','',$packing);if($brand!==''&&strcasecmp($brand,trim((string)($pack['brand']??'')))!==0)continue;if($size>0&&abs($size-(float)($pack['size']??0))>.00001)continue;$matches[]=$pack;}
            if(count($matches)!==1)continue;$pack=$matches[0];$inc=strtoupper((string)($c['incoterm']??'FOB'));$rate=(float)($pack['contractRate']??0);if($rate<=0)$rate=(float)($pack['price']??0)+($inc==='FOB'?0:(float)($pack['freight']??0))+($inc==='CIF'?(float)($pack['insurance']??0):0);if($rate<=0)continue;$value+=$weight*$rate;$priced+=$weight;
        }if(abs($priced-$mt)<.000001)$contractPrice=$value/$mt;}

        $outside=null;
        if(!empty($sh['loadingPlan']['outsideDirect'])){
            $dates=array_column((array)($sh['millActuals']??[]),'loadingDate');
            $outside=['dealId'=>$sh['outsideLoading']['dealId']??'','complete'=>!empty($sh['millLoadingCompleted']),'date'=>$dates?max($dates):'',
                'version'=>$sh['outsideLoading']['version']??0,'quantityMT'=>round($mt,6)];
        }
        $out[$row['id']]=$row+['outsideLoading'=>$outside,'invoice'=>$invoice,'invoiceDate'=>$sh['commercial']['date']??'','quantityMT'=>round($mt,6),'contractPrice'=>$contractPrice,'currency'=>$c['currency']??'USD','incoterm'=>$c['incoterm']??'','commodity'=>$c['commodity']??'RICE','product'=>$c['product']??'','completed'=>!empty($sh['completed']),'invoiceSaved'=>!empty($sh['commercial']['saved'])];
    }return $out;
}
function dt_deal(array $b,array $parties,string $existingPartyId=''):array {
    $partyId=gm_text($b['partyId']??'',120);$party=null;foreach($parties as $r)if((string)$r['id']===$partyId)$party=$r;if(!$party||(!empty($party['historicalOnly'])&&$partyId!==$existingPartyId))throw new DomainException('Select an active fellow exporter from Business Parties.');
    $d=['entity'=>dt_entity($b['entity']??''),'date'=>gm_date($b['date']??''),'direction'=>dt_enum($b['direction']??'',['PURCHASE','SALE'],'purchase from or sale through exporter'),'arrangement'=>dt_enum($b['arrangement']??'',['FIXED','SETTLEMENT','EX_MILL','PARTNERSHIP','PARTNERSHIP_MARGIN','MARGIN'],'fixed price, quantity settlement, local ex-mill or shipment partnership'),'partyId'=>$partyId,'party'=>$party['name'],'currency'=>dt_enum($b['currency']??'USD',['USD','PKR'],'USD or PKR'),'price'=>dt_positive($b['price']??null,'agreed price per MT'),'quantityMT'=>dt_positive($b['quantityMT']??null,'contract quantity MT'),'incoterm'=>dt_enum($b['incoterm']??'',['FOB','CNF','CIF','EX_MILL'],'FOB, CNF, CIF or ex-mill')];
    dt_validate_arrangement($d,$b);
    foreach(['endBuyer','terms','packing','product','port','contractRef','reference','millSaleRef','brand'] as $key)$d[$key]=gm_text($b[$key]??'',1000);
    $d['fullSpecification']=gm_text($b['fullSpecification']??'',10000);
    $d['fobEstimateUSDPerMT']=gm_number($b['fobEstimateUSDPerMT']??24,'FOB estimate');$d['freightEstimateUSDPerMT']=in_array($d['incoterm'],['FOB','EX_MILL'],true)?0:gm_number($b['freightEstimateUSDPerMT']??null,'freight estimate');$d['insuranceEstimateUSDPerMT']=$d['incoterm']==='CIF'?gm_number($b['insuranceEstimateUSDPerMT']??null,'insurance estimate'):0;
    $d['bankEstimatePct']=gm_number($b['bankEstimatePct']??1.35,'estimated total WHT and bank deductions percentage');if($d['bankEstimatePct']>=100)throw new DomainException('Review estimated bank deductions.');$d['fx']=dt_positive($b['fx']??null,'dated USD/PKR exchange rate');$d['commodity']=dt_enum($b['commodity']??'RICE',['RICE','CORN'],'commodity');$d['coverageMT']=gm_number($b['coverageMT']??0,'external stock coverage');if($d['coverageMT']>$d['quantityMT']||($d['coverageMT']>0&&($d['direction']!=='PURCHASE'||$d['contractRef']==='')))throw new DomainException('External coverage requires a purchase linked to our sales contract, within agreed tonnes.');
    return $d;
}
function dt_legacy_parties(string $entity=''):array {$out=[];foreach((array)(tt_list_masters()['business_parties']??[]) as $r){$v=(array)($r['values']??[]);$scope=json_decode((string)($v[12]??''),true)['accountingCompanies']??[];if($entity!==''&&$scope&&!in_array($entity,$scope,true))continue;if(strcasecmp((string)($v[10]??'Active'),'Inactive')!==0&&trim((string)($v[0]??''))!=='')$out[]=['id'=>(string)$r['id'],'name'=>(string)$v[0],'code'=>(string)($v[1]??''),'aliases'=>$r['fellowExporterAliases']??[],'isExporter'=>(bool)preg_match('/\b(?:fellow exporter|exporter)\b/i',(string)($v[2]??''))];}return $out;}
function dt_parties(array $s=[],string $entity=''):array {return $entity!==''?fe_parties($s,$entity):dt_legacy_parties();}
/** Posted shipment bills replace estimates component by component. No cash payments are re-expensed. */
function dt_expenses(array $s,array $lot,string $date):array {
    $out=[];foreach((array)($s['supplierBills']??[]) as $id=>$bill){if(($bill['entity']??'')!==$lot['pakistanExporter']||($bill['billDate']??'')>$date||!in_array($bill['status']??'',['Outstanding','Settled','Paid','Posted','Verified / Posted','Approved / Posted'],true))continue;$src=(array)($bill['sourceRecord']??[]);$amount=null;
        foreach((array)($src['shipmentSections']??[]) as $section)if(($section['shipmentId']??'')===$lot['id'])$amount=($amount??0)+(float)$section['amount'];
        if($amount===null&&($src['shipmentId']??'')===$lot['id']&&count((array)($src['shipmentIds']??[]))<=1)$amount=(float)($bill['supplierPayableTotal']??0);
        if($amount!==null)$out[]=['id'=>(string)$id,'category'=>(string)($bill['category']??'OTHER'),'description'=>($bill['vendor']??'').' / '.($bill['billNo']??''),'amountPKR'=>$amount,'date'=>$bill['billDate'],'journalIds'=>$bill['postingJournalIds']??[]];
    }
    $sources=dt_expense_sources($s,$lot['pakistanExporter'],$date);foreach((array)($s['exporterExpenseAllocations']??[]) as $a){if(!($a['active']??true)||$a['entity']!==$lot['pakistanExporter']||$a['shipmentId']!==$lot['id']||$a['date']>$date)continue;$source=$sources[$a['sourceId']]??null;$valid=$source&&$source['unallocatedPKR']>=-.005;$out[]=['id'=>$a['id'],'category'=>$a['category'],'description'=>$a['description'],'amountPKR'=>$valid?$a['amountPKR']:0.,'date'=>$a['date'],'journalIds'=>[$a['postId']],'invalidAllocation'=>!$valid];}
    return $out;
}
function dt_advice(array $s,array $lot,string $date):array {
    $out=[];foreach((array)($s['exportReceipts']??[]) as $r){if(($r['entity']??'')!==$lot['pakistanExporter']||($r['date']??'')>$date||!in_array($r['status']??'',['Posted','Accounts Approved / Posted'],true)||!empty($r['replacementReceiptId'])||!empty($r['amendedByReceiptId'])||!empty($r['reversedByPostId']))continue;$all=0.;$matched=0.;$invoiceFraction=0.;
        foreach((array)($r['allocations']??[]) as $a){$n=(float)($a['foreignAmount']??0);$all+=$n;$candidate=$s['exportCandidates'][$a['targetId']??'']??[];$m=(array)($candidate['meta']??$a);if(($m['contractRef']??'')===$lot['contract']&&in_array($m['lotRef']??'',[$lot['id'],$lot['lot']],true)){$matched+=$n;$invoiceFraction+=(float)($candidate['transactionAmount']??0)>0?$n/(float)$candidate['transactionAmount']:0;}}
        if($matched<=0||$all<=0)continue;$ded=(float)($r['correspondentPkrAmount']??0);foreach((array)($r['deductions']??[]) as $d)$ded+=(float)($d['amount']??0);$out[]=['id'=>$r['id'],'date'=>$r['date'],'reference'=>$r['bankAdviceRef']??'','amountPKR'=>round($ded*$matched/$all,4),'invoiceAllocation'=>$matched/$all,'invoiceFraction'=>$invoiceFraction,'realizationRate'=>dt_positive($r['realizationRate']??null,'original credit advice exchange rate')];
    }return $out;
}
/** Confirmed outside loading is the original quantity source for private partnerships. */
function dt_confirmed_outside_contributions(array $deal,array $lots,string $date):array {
    if(($deal['arrangement']??'')!=='PARTNERSHIP_MARGIN'||($deal['direction']??'')!=='PURCHASE')return $deal;
    $loadings=$deal['loadings']??[];
    $byShipment=array_column($loadings,null,'shipmentId');
    foreach($lots as $lot){
        $outside=$lot['outsideLoading']??[];
        $on=$outside['date']??'';
        if(empty($outside['complete'])||($outside['dealId']??'')!==$deal['id']||($lot['contract']??'')!==$deal['contractRef']||
            $on===''||$on<$deal['date']||$on>$date||($outside['quantityMT']??0)<=0)continue;
        $shipmentId=$lot['id'];
        $prior=$byShipment[$shipmentId]??null;
        if($prior&&empty($prior['automaticOutside']))continue;
        $actual=[
            'invoiceRef'=>!empty($lot['invoiceSaved'])&&$lot['invoice']!==''?$lot['invoice']:$lot['lot'],
            'date'=>$on,'quantityMT'=>$outside['quantityMT'],'totalInvoiceMT'=>$outside['quantityMT'],
            'contractPrice'=>$lot['contractPrice']??$deal['price'],'contractCurrency'=>$lot['currency'],'sourceSnapshot'=>$lot,
        ];
        $row=array_replace($prior??[
            'id'=>'LOAD-OUTSIDE-'.substr(hash('sha256',$deal['id'].'|'.$shipmentId),0,24),
            'shipmentId'=>$shipmentId,'expensesComplete'=>false,'adjustments'=>[],'supplierGoodsCostPKR'=>null,
            'stockEffect'=>'NONE_EXTERNAL','automaticOutside'=>true,
        ],$actual);
        if($prior){
            foreach($loadings as &$saved)if(($saved['shipmentId']??'')===$shipmentId){$saved=$row;break;}
            unset($saved);
        }else $loadings[]=$row;
    }
    $deal['loadings']=$loadings;
    return $deal;
}
function dt_working(array $s,array $d,array $lots,string $date,array $nativeSales=[]):array {
    $d=dt_confirmed_outside_contributions($d,$lots,$date);
    if(($d['arrangement']??'')==='EX_MILL')return dt_local_working($s,$d,$date,$nativeSales);
    $profitTotal=0.;$privateTotal=0.;$goodsComplete=true;$private=$d['arrangement']==='PARTNERSHIP_MARGIN';
    $rows=[];$total=0.;$loaded=0.;$warnings=[];$native=$d['direction']==='SALE'?dt_native_state($d,$nativeSales,$date):null;
    $orderedLoadings=(array)($d['loadings']??[]);usort($orderedLoadings,static fn($a,$b)=>strcmp($a['date'],$b['date'])?:strcmp($a['id'],$b['id']));foreach($orderedLoadings as $load){if($load['date']>$date)continue;$qty=$load['quantityMT'];$loaded+=$qty;$lot=$lots[$load['shipmentId']]??null;$sourceReady=true;if($native){$physicalByDate=0.;foreach($native['loads'] as $n)if($n['date']<=$load['date'])$physicalByDate+=$n['quantityMT'];if($loaded>$physicalByDate+.000001){$sourceReady=false;$warnings[]=$load['invoiceRef'].': dated own Mill dispatch must cover the invoice contribution by its actual loading date.';}}if($d['direction']==='SALE'&&$d['arrangement']==='SETTLEMENT'&&isset($load['externalPriceConfirmed'])&&!$load['externalPriceConfirmed']){$sourceReady=false;$warnings[]=$load['invoiceRef'].': Directors must confirm the other exporter contract price and statement.';}if($d['direction']==='PURCHASE'){if(!$lot||$lot['quantityMT']<=0){$sourceReady=false;$warnings[]=$load['invoiceRef'].': saved commercial invoice is unavailable.';}else{$load['totalInvoiceMT']=$lot['quantityMT'];$load['contractPrice']=$lot['contractPrice'];$load['contractCurrency']=$lot['currency'];$allocated=0.;foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $other)foreach((array)($other['loadings']??[]) as $l)if(($l['shipmentId']??'')===$load['shipmentId']&&$l['date']<=$date)$allocated+=$l['quantityMT'];if($allocated>$lot['quantityMT']+.000001||($d['arrangement']==='SETTLEMENT'&&($lot['contractPrice']===null||$lot['contractPrice']<=0))){$sourceReady=false;$warnings[]=$load['invoiceRef'].': reconcile revised invoice weights or original contract packing rates.';}}}$share=$load['totalInvoiceMT']>0?$qty/$load['totalInvoiceMT']:0;$actual=$lot?dt_expenses($s,$lot,$date):($load['externalExpenses']??[]);$advice=$lot?dt_advice($s,$lot,$date):[];
        $components=[];foreach($actual as $a)$components[$a['category']]=($components[$a['category']]??0)+($d['direction']==='SALE'&&($a['scope']??'')==='OUR_SHARE'&&$share>0?$a['amountPKR']/$share:$a['amountPKR']);
        $estimate=$d['fobEstimateUSDPerMT']*$load['totalInvoiceMT']*$d['fx'];$fob=0.;foreach($components as $kind=>$amount)if(!in_array($kind,['FREIGHT','INSURANCE','BANK'],true))$fob+=$amount;
        $invalid=count(array_filter($actual,static fn($a)=>!empty($a['invalidAllocation'])))>0;if($invalid)$warnings[]=$load['invoiceRef'].': a linked expense was amended or reversed; reconcile its allocation.';$actualReviewed=!$invalid&&!empty($load['expensesComplete'])&&isset($load['reviewHash'])&&hash_equals($load['reviewHash'],dt_source_hash($s,$load,$lots,$date,$native?dt_review_context($s,$d,$nativeSales,min($date,$load['date'])):[]));$fobTotal=$actualReviewed?$fob:max($fob,$estimate);$freightTotal=$d['incoterm']==='FOB'?0:($components['FREIGHT']??($actualReviewed?0:($d['freightEstimateUSDPerMT']*$load['totalInvoiceMT']*$d['fx'])));$insurance=$d['incoterm']==='CIF'?($components['INSURANCE']??($actualReviewed?0:($d['insuranceEstimateUSDPerMT']*$load['totalInvoiceMT']*$d['fx']))):0;
        $deduction=array_sum(array_column($advice,'amountPKR'))+($components['BANK']??0);$fraction=min(1.,array_sum(array_column($advice,'invoiceFraction')));$effectiveFX=$d['fx']*(1-$fraction);foreach($advice as $a)$effectiveFX+=$a['realizationRate']*$a['invoiceFraction'];if($fraction>=1&&array_sum(array_column($advice,'invoiceFraction'))>1.000001)throw new DomainException('Credit advice allocations exceed the invoice; reconcile the source receipts.');$adjustments=0.;foreach((array)($load['adjustments']??[]) as $a)$adjustments+=$a['amountPKR'];
        if($d['arrangement']==='FIXED'){$gross=$qty*$d['price']*($d['currency']==='USD'?$d['fx']:1);$costs=$d['direction']==='SALE'?($fobTotal+$freightTotal+$insurance+$deduction)*$share:($freightTotal+$insurance)*$share;$amount=$gross-$costs-$adjustments;}
        else{$rate=$load['contractPrice'];$gross=$qty*$rate*($load['contractCurrency']==='USD'?$effectiveFX:1);$pendingDeduction=$gross*(1-$fraction)*$d['bankEstimatePct']/100;$costs=($fobTotal+$freightTotal+$insurance+$deduction)*$share+($d['direction']==='PURCHASE'?$pendingDeduction:0);$amount=$gross-$costs-$adjustments;}
        $retainedMargin=null;
        if($d['arrangement']==='MARGIN'){
            $agreed=$qty*$d['price']*($d['currency']==='USD'?$d['fx']:1);
            if(($d['goodsEstimatePKRPerMT']??0)>0){
                $agreed=$load['supplierGoodsCostPKR']??$qty*$d['goodsEstimatePKRPerMT'];
                if(!isset($load['supplierGoodsCostPKR'])||!$actualReviewed){
                    $sourceReady=false;
                    $warnings[]=$load['invoiceRef'].': confirm the supplier statement and review shipment expenses before final settlement.';
                }
                if($d['incoterm']==='FOB'&&in_array($lot['incoterm']??'',['CNF','CIF'],true))$costs+=($components['FREIGHT']??0)*$share;
            }
            $retainedMargin=round($gross-$costs-($agreed-$adjustments),2);
            $profitTotal+=$retainedMargin;$gross=$agreed;$costs=0.;$amount=$agreed-$adjustments;
        }
        if($d['arrangement']==='PARTNERSHIP'){ $goods=$load['supplierGoodsCostPKR']??null;$goodsComplete=$goodsComplete&&$goods!==null;$profit=$goods===null?null:round($amount-$goods,2);if($profit!==null)$profitTotal+=$profit;$amount=$goods??($qty*($d['goodsEstimatePKRPerMT']??0));if($goods===null&&($d['goodsEstimatePKRPerMT']??0)<=0)$warnings[]=$load['invoiceRef'].': supplier goods cost estimate is missing; cash flow is incomplete.';if($goods===null)$warnings[]=$load['invoiceRef'].': enter the supplier goods cost; profit remains unconfirmed.'; }
        if($private){
            $outside=$lot['outsideLoading']??[];
            if(empty($lot['invoiceSaved'])||($lot['invoice']??'')===''){
                $sourceReady=false;$warnings[]=$load['invoiceRef'].': supplier settlement awaits the commercial invoice.';
            }
            if(empty($outside['complete'])||($outside['dealId']??'')!==$d['id']||
                abs($qty-($outside['quantityMT']??0))>.000001||$load['date']!==($outside['date']??'')){
                $sourceReady=false;$warnings[]=$load['invoiceRef'].': reconcile confirmed outside containers before settling.';
            }
            $goods=$load['supplierGoodsCostPKR']??null;
            $partnerCosts=$load['partnerExpensesPKR']??null;
            $goodsComplete=$goodsComplete&&$goods!==null&&$partnerCosts!==null;
            $rate=$load['contractPrice']??null;
            if($load['contractCurrency']!=='USD'||$rate===null||abs($rate-$d['price']-$d['privateMarginUSDPerMT'])>.00001){
                $sourceReady=false;$warnings[]=$load['invoiceRef'].': buyer rate must equal the agreed sharing rate plus the fixed private margin.';
            }
            $retainedMargin=round($qty*$d['privateMarginUSDPerMT']*$effectiveFX,2);
            $privateTotal+=$retainedMargin;
            $gross=$qty*$d['price']*$effectiveFX;
            $profit=$goods===null||$partnerCosts===null?null:round($gross-$costs-$goods-$partnerCosts-$adjustments,2);
            if($profit!==null)$profitTotal+=$profit;
            else $warnings[]=$load['invoiceRef'].': confirm rice cost and the fellow exporter’s expenses.';
            $lossPolicy=$d['lossAllocation']??'PENDING';
            $shareOfProfit=$profit===null||!isset($d['partnerSharePct'])?null:
                ($profit<0&&$lossPolicy!=='SHARED'?0.:round($profit*$d['partnerSharePct']/100,2));
            if($profit!==null&&$profit<0&&$lossPolicy==='PENDING'){
                $sourceReady=false;$warnings[]=$load['invoiceRef'].': confirm how a loss is allocated.';
            }
            $amount=round(($goods??($qty*($d['goodsEstimatePKRPerMT']??0)))+($partnerCosts??0)+($shareOfProfit??0),2);
        }
        if($amount<0)$warnings[]='Negative settlement on '.$load['invoiceRef'].' requires review.';if($fob>$estimate+.005)$warnings[]=$load['invoiceRef'].': actual FOB expenses exceed the saved allowance.';if(!$actualReviewed&&$d['arrangement']==='SETTLEMENT')$warnings[]=$load['invoiceRef'].': expense completeness still requires review.';
        $rows[]=['retainedMarginPKR'=>$retainedMargin,'supplierGoodsCostPKR'=>$load['supplierGoodsCostPKR']??null,'totalProfitPKR'=>in_array($d['arrangement'],['PARTNERSHIP','PARTNERSHIP_MARGIN'],true)?($profit??null):null,'partnerExpensesPKR'=>$private?($partnerCosts??null):null,'partnerProfitPKR'=>$private?($shareOfProfit??null):null,'loadingId'=>$load['id'],'sourceReady'=>$sourceReady,'invoice'=>$load['invoiceRef'],'quantityMT'=>$qty,'invoiceQuantityMT'=>$load['totalInvoiceMT'],'sharePct'=>round($share*100,6),'grossPKR'=>round($gross,2),'expensesPKR'=>round($costs,2),'adjustmentsPKR'=>round($adjustments,2),'settlementPKR'=>round($amount,2),'actualFOBUSDPerMT'=>$load['totalInvoiceMT']>0?round($fob/$load['totalInvoiceMT']/$d['fx'],4):null,'actualBills'=>$actual,'creditAdvices'=>$advice,'expensesComplete'=>$actualReviewed,'creditAdviceCoveragePct'=>$fraction*100,'settlementFX'=>$effectiveFX];$total+=$amount;
    }
    $ownCost=$native?dt_sale_cost($s,$d,$native,$loaded):null;if($native)$warnings=array_merge($warnings,$native['issues'],$ownCost['issues']);
    $documentsClosed=in_array(strtolower((string)($d['status']??'')),['closed','completed','cancelled'],true);if($orderedLoadings){$allClosed=true;$past=0;foreach($orderedLoadings as$l){if(($l['date']??'')>$date)continue;$past++;if(empty($lots[$l['shipmentId']??'']['completed']))$allClosed=false;}$documentsClosed=$documentsClosed||($past>0&&$allClosed);}
    $forecastQty=dc_remaining((float)$d['quantityMT'],(float)$loaded,true,$documentsClosed);$estimateRate=$d['price']*($d['currency']==='USD'?$d['fx']:1);if($d['direction']==='SALE'||$d['arrangement']==='SETTLEMENT')$estimateRate-=($d['fobEstimateUSDPerMT']+$d['freightEstimateUSDPerMT']+$d['insuranceEstimateUSDPerMT'])*$d['fx'];
    if(in_array($d['arrangement'],['PARTNERSHIP','PARTNERSHIP_MARGIN'],true)||($d['arrangement']==='MARGIN'&&($d['goodsEstimatePKRPerMT']??0)>0))$estimateRate=$d['goodsEstimatePKRPerMT']??0;
    return ['retainedMarginPKR'=>$loaded>0?($private?round($privateTotal,2):($d['arrangement']==='MARGIN'?round($profitTotal,2):null)):null,'totalProfitPKR'=>in_array($d['arrangement'],['PARTNERSHIP','PARTNERSHIP_MARGIN'],true)&&$goodsComplete&&$loaded>0?round($profitTotal,2):null,'goodsCostComplete'=>$goodsComplete,'estimateComplete'=>$goodsComplete||($d['goodsEstimatePKRPerMT']??0)>0,'ownDispatch'=>$native,'ownStockCost'=>$ownCost,'rows'=>$rows,'loadedMT'=>$loaded,'remainingMT'=>$forecastQty,'settlementPKR'=>round($total,2),'unloadedForecastPKR'=>round($forecastQty*($estimateRate-($d['arrangement']==='SETTLEMENT'?$d['price']*($d['currency']==='USD'?$d['fx']:1)*$d['bankEstimatePct']/100:0)),2),'warnings'=>array_values(array_unique($warnings)),'direction'=>$d['direction']==='PURCHASE'?'PAYABLE':'RECEIVABLE'];
}
function dt_loading(array $s,array $d,array $b,array $lots):array {
    if(count((array)($b['adjustments']??[]))>100||count((array)($b['externalExpenses']??[]))>100)throw new DomainException('Too many invoice charge rows.');$date=gm_date($b['date']??'');if($date<$d['date'])throw new DomainException('Loading date precedes this agreement.');$qty=dt_positive($b['quantityMT']??null,'loaded tonnes');$sum=array_sum(array_column((array)($d['loadings']??[]),'quantityMT'));if($sum+$qty>$d['quantityMT']+.000001)throw new DomainException('Loaded quantity exceeds this agreement.');
    $lot=$lots[gm_text($b['shipmentId']??'',160)]??null;
    if(isset($lot['outsideLoading'])){
        $outside=$lot['outsideLoading'];
        if(!$outside['complete']||$outside['dealId']!==$d['id']||abs($qty-$outside['quantityMT'])>.000001||$date!==$outside['date']){
            throw new DomainException('Use the confirmed outside loading date, tonnes and linked fellow-exporter SODA.');
        }
        foreach($d['loadings'] as $saved)if(($saved['shipmentId']??'')===$lot['id'])throw new DomainException('This outside lot is already linked to the agreement.');
    }elseif($d['arrangement']==='PARTNERSHIP_MARGIN'){
        throw new DomainException('Link the confirmed outside loading to its saved invoice first.');
    }
    if($d['direction']==='PURCHASE'||$d['arrangement']==='PARTNERSHIP'){
        if(!$lot||($d['contractRef']!==''&&$lot['contract']!==$d['contractRef'])||!$lot['invoiceSaved']||$lot['invoice']==='')throw new DomainException('Choose the saved commercial invoice for this contract.');
        $total=$lot['quantityMT'];if($total<=0)throw new DomainException('Save actual invoice loading weights in Exports first.');$external=0.;foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $other)foreach((array)($other['loadings']??[]) as $l)if(($l['shipmentId']??'')===$lot['id'])$external+=$l['quantityMT'];if($external+$qty>$total+.000001)throw new DomainException('Fellow-exporter allocations exceed the commercial invoice quantity.');
        // Existing posted inventory cost must be reconciled before classifying external goods.
        if($d['direction']==='PURCHASE')foreach((array)($s['exportCandidates']??[]) as $c)if(($c['entity']??'')===$d['entity']&&($c['meta']['contractRef']??'')===$lot['contract']&&in_array($c['meta']['lotRef']??'',[$lot['id'],$lot['lot']],true)&&!empty($c['costJournalId']))throw new DomainException('Stock cost is already posted for this invoice. Accounts must reverse/reconcile that cost before allocating external goods.');
        $invoice=$lot['invoice'];$sid=$lot['id'];$price=$lot['contractPrice'];$currency=$lot['currency'];if(in_array($d['arrangement'],['SETTLEMENT','MARGIN','PARTNERSHIP_MARGIN'],true)&&($price===null||$price<=0))throw new DomainException('Complete the original contract packing links for all actual invoice rows before settlement.');
    }else{$total=dt_positive($b['totalInvoiceMT']??null,'fellow exporter commercial invoice total MT');$invoice=gm_text($b['invoiceRef']??'',160);$sid='EXTERNAL|'.$d['entity'].'|'.$d['partyId'].'|'.hash('sha256',strtoupper($invoice));$price=dt_positive($b['contractPrice']??$d['price'],'end-buyer contract price');$currency=dt_enum($b['contractCurrency']??$d['currency'],['USD','PKR'],'contract currency');if($invoice==='')throw new DomainException('Enter the fellow exporter invoice reference.');if($qty>$total)throw new DomainException('Loaded tonnes exceed invoice tonnes.');$used=0.;foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $other)foreach((array)($other['loadings']??[]) as $l)if(($l['shipmentId']??'')===$sid){if(abs($l['totalInvoiceMT']-$total)>.000001)throw new DomainException('Use the original total MT for this fellow-exporter invoice.');$used+=$l['quantityMT'];}if($used+$qty>$total+.000001)throw new DomainException('Contributions already recorded against this invoice exceed its total MT.');}
    if($date>$b['asOf'])throw new DomainException('Loading cannot be future dated.');$adjust=[];foreach((array)($b['adjustments']??[]) as $a){$reason=gm_text($a['reason']??'',500);if($reason==='')throw new DomainException('Each exporter-attributable adjustment needs a reason.');$adjust[]=['reason'=>$reason,'amountPKR'=>gm_number($a['amountPKR']??null,'agreed exporter adjustment',true)];}
    return ['id'=>dt_id([],'LOAD'),'date'=>$date,'shipmentId'=>$sid,'invoiceRef'=>$invoice,'quantityMT'=>$qty,'totalInvoiceMT'=>$total,'contractPrice'=>$price??$d['price'],'contractCurrency'=>$currency,'expensesComplete'=>false,'adjustments'=>$adjust,'sourceSnapshot'=>$lot,'supplierGoodsCostPKR'=>$d['arrangement']==='PARTNERSHIP'&&isset($b['supplierGoodsCostPKR'])&&$b['supplierGoodsCostPKR']!==''?gm_number($b['supplierGoodsCostPKR'],'supplier goods cost'):null,'stockEffect'=>$d['direction']==='SALE'?'NONE_LINKED_MILL':'NONE_EXTERNAL'];
}
/** Journal balance is the single remaining-balance authority after posting/payment. */
function dt_book_balance(array $s,string $id,string $date):float {$s=alv_amendment_books($s);$v=0.;foreach((array)($s['journals']??[]) as $j)if(($j['status']??'')==='Posted'&&($j['date']??'')<=$date)foreach((array)($j['lines']??[]) as $l)if(($l['exporterDealId']??'')===$id&&in_array($l['account']??'',['1230','2140'],true))$v+=(float)($l['debit']??0)-(float)($l['credit']??0);return round($v,2);}
function dt_cashflow(array $s,array $lots,string $entity,string $date,array $nativeSales=[]):array {
    $out=[];foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $d){if($d['entity']!==$entity||$d['date']>$date)continue;$w=dt_working($s,$d,$lots,$date,$nativeSales);$book=dt_book_balance($s,$d['id'],$date);$firm=0.;foreach((array)($d['settlementPosts']??[]) as $p)if($p['date']<=$date&&empty($s['journals'][$p['postId']]['reversedByPostId'])&&($s['journals'][$p['postId']]['status']??'')==='Posted')$firm+=$p['amountPKR'];$sign=$d['direction']==='PURCHASE'?-1:1;$unposted=($w['settlementPKR']-$firm+$w['unloadedForecastPKR'])*$sign;
        $out[]=['loadedMT'=>$w['loadedMT'],'remainingMT'=>$w['remainingMT'],'estimateComplete'=>$w['estimateComplete']??true,'loadedForecastOnlyPKR'=>round(($w['settlementPKR']-$firm)*$sign,2),'cashflowIncludedPKR'=>in_array($d['arrangement'],['EX_MILL','PARTNERSHIP','PARTNERSHIP_MARGIN','MARGIN'],true)?round(($w['settlementPKR']-$firm)*$sign,2):0.,'id'=>$d['id'],'party'=>$d['party'],'direction'=>$w['direction'],'bookBalancePKR'=>$book,'forecastOnlyPKR'=>round($unposted,2),'totalExpectedPKR'=>round($book+$unposted,2),'warnings'=>$w['warnings'],'basis'=>'Posted balance already belongs to group books. Only forecastOnlyPKR is additional.'];
    }return $out;
}
function dt_coverage(array $s,string $contract,string $date):float {$qty=0.;foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $d)if($d['direction']==='PURCHASE'&&$d['contractRef']===$contract&&$d['date']<=$date){$loaded=0.;foreach((array)($d['loadings']??[]) as $l)if($l['date']<=$date)$loaded+=$l['quantityMT'];$qty+=max(0,$d['coverageMT']-$loaded);}return $qty;}
/** Externally supplied goods never consume our inventory value in Export COGS. */
function dt_external_mt(array $s,array $candidate):float {$qty=0.;foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $d)if($d['direction']==='PURCHASE'&&$d['entity']===($candidate['entity']??''))foreach((array)($d['loadings']??[]) as $l)if(($l['sourceSnapshot']['contract']??'')===($candidate['meta']['contractRef']??'')&&in_array($candidate['meta']['lotRef']??'',[$l['shipmentId'],$l['sourceSnapshot']['lot']??''],true))$qty+=$l['quantityMT'];return $qty;}
function dt_source_hash(array $s,array $load,array $lots,string $date,array $nativeContext=[]):string {$lot=$lots[$load['shipmentId']]??null;return hash('sha256',json_encode([$lot,$lot?dt_expenses($s,$lot,$date):($load['externalExpenses']??[]),$lot?dt_advice($s,$lot,$date):[],$nativeContext,array_intersect_key($load,array_flip(['quantityMT','totalInvoiceMT','contractPrice','contractCurrency','adjustments','externalPriceConfirmed','supplierGoodsCostPKR','partnerExpensesPKR','partnerCostReference']))],JSON_THROW_ON_ERROR));}
function dt_post_settlement(array &$s,array &$d,array $w,array $u,string $date,string $exceptionNote='',bool $provisionalLocal=false):array {
    if($provisionalLocal&&(($d['arrangement']??'')!=='EX_MILL'||($d['direction']??'')!=='SALE'||($d['currency']??'')!=='PKR'))throw new DomainException('Dispatch recognition is only for PKR Ex-Mill sales.');
    if(in_array($d['arrangement'],['PARTNERSHIP','PARTNERSHIP_MARGIN'],true)&&empty($w['goodsCostComplete']))throw new DomainException('Enter the supplier goods cost for every shipment before posting.');
    if($d['arrangement']==='PARTNERSHIP'&&($w['totalProfitPKR']??0)>.005&&!isset($d['partnerSharePct']))throw new DomainException('Enter the Fellow exporter share and Our share before posting a profitable partnership.');
    if($d['arrangement']==='PARTNERSHIP_MARGIN'&&!isset($d['partnerSharePct']))throw new DomainException('Record the agreed profit split before posting.');
    if(!$w['rows'])throw new DomainException('Record actual invoice loading before posting settlement.');
    foreach($w['rows'] as $r){if($d['direction']==='PURCHASE'&&in_array($d['arrangement'],['SETTLEMENT','PARTNERSHIP','PARTNERSHIP_MARGIN'],true)&&$r['creditAdviceCoveragePct']<99.9999)throw new DomainException('Full invoice credit advice is still pending. The estimated settlement remains in cash flow.');}foreach($w['rows'] as $r)if(!$provisionalLocal&&!$r['expensesComplete']&&(in_array($d['arrangement'],['SETTLEMENT','PARTNERSHIP','PARTNERSHIP_MARGIN'],true)||$d['direction']==='SALE'))throw new DomainException('Review complete expenses and credit advice for every loaded invoice first.');
    foreach($w['rows'] as $r)if(empty($r['sourceReady']))throw new DomainException('Review the linked invoice, charges and required supplier figures before settlement.');if($d['direction']==='SALE')dt_assert_sale_source($s,$d,(array)($w['ownDispatch']??[]),(float)$w['loadedMT']);
    $previous=0.;foreach((array)($d['settlementPosts']??[]) as $p){$j=$s['journals'][$p['postId']]??[];if(empty($j['reversedByPostId'])&&($j['status']??'')==='Posted'){$previous+=$p['amountPKR'];}}$settlement=gm_number($w['settlementPKR'],'calculated settlement amount',true);$delta=round(gm_number($settlement-$previous,'settlement adjustment',true),2);$invoiceDeltas=dt_settlement_deltas($s,$d,$w);if($d['arrangement']==='EX_MILL'&&abs(array_sum($invoiceDeltas)-$delta)>.005)throw new DomainException('Previously posted dispatch is missing or changed. Reconcile the original dispatch before posting.');$costDeltas=[];/* Reporting costs never create accounting or stock movements. */if(abs($delta)<.005&&!$costDeltas&&!$invoiceDeltas)throw new DomainException('This settlement is already posted with the current figures.');if($w['settlementPKR']<0)throw new DomainException('A negative settlement requires an explicit reviewed amendment.');
    $bagDelta=0.;if($d['arrangement']==='EX_MILL'){$postedBags=0.;foreach((array)($d['settlementPosts']??[]) as $p){$j=$s['journals'][$p['postId']]??[];if(($j['status']??'')==='Posted'&&empty($j['reversedByPostId']))$postedBags+=(float)($p['bagDeductionDeltaPKR']??0);}$bagDelta=round($w['bagsDeductionPKR']-$postedBags,2);}
    $purchase=$d['direction']==='PURCHASE';$amount=(int)round(abs($delta)*100);$positive=$delta>0;$meta=['exporterDealId'=>$d['id'],'counterparty'=>$d['party'],'partyId'=>$d['partyId'],'contractRef'=>$d['contractRef'],'settlementCurrency'=>$d['currency'],'riceCostPending'=>($d['arrangement']==='EX_MILL'&&($w['ownStockCost']['totalPKR']??null)===null),'stockEffect'=>$d['direction']==='SALE'?'NONE_LINKED_MILL':'NONE_EXTERNAL'];
    $localSalesAlarm='OK';
    if($d['arrangement']==='EX_MILL'){require_once __DIR__.'/local_sales_summary_core.php';$policy=json_decode((string)file_get_contents(__DIR__.'/../accounts/local_sales_policy_v1.json'),true,512,JSON_THROW_ON_ERROR);$summary=ls_summary($s,$date,$policy,$delta+$bagDelta);if($delta+$bagDelta>.005)$localSalesAlarm=ls_control_alarm_level($summary);$meta+=['billingStage'=>$provisionalLocal?'PROVISIONAL_DISPATCH':'FINAL_BILL','soda'=>$d['reference']?:$d['id'],'product'=>$d['product'],'localSalesControlProjected'=>$summary,'localSalesControlAlarm'=>$localSalesAlarm,'exceptionNote'=>gm_text($exceptionNote,1000)];}
    $control=$purchase?'2140':'1230';$opposite=$purchase?'5100':($d['arrangement']==='EX_MILL'?'4200':'4100');$debitControl=$purchase?!$positive:$positive;
    $lines=[];$loadings=array_column($d['arrangement']==='EX_MILL'?dt_local_loadings($d,$w):$d['loadings'],null,'id');foreach($invoiceDeltas as $loadingId=>$value){$l=$loadings[$loadingId];$cents=(int)round(abs(gm_number($value,'invoice settlement adjustment',true))*100);$dr=$purchase?$value<0:$value>0;$m=['exporterLoadingId'=>$loadingId,'shipmentId'=>$l['shipmentId'],'lotRef'=>$l['sourceSnapshot']['lot']??$l['invoiceRef'],'invoiceRef'=>$l['invoiceRef'],'contractRef'=>$l['sourceSnapshot']['contract']??$d['contractRef'],'quantityMT'=>$l['quantityMT']]+$meta;$lines[]=ben_line($control,$dr?$cents:0,$dr?0:$cents,$m);$lines[]=ben_line($opposite,$dr?0:$cents,$dr?$cents:0,$m);}
    if(abs($bagDelta)>=.005){$cents=(int)round(abs($bagDelta)*100);$lines[]=ben_line('5300',$bagDelta>0?$cents:0,$bagDelta>0?0:$cents,$meta+['exporterBagDeduction'=>true]);$lines[]=ben_line('4200',$bagDelta>0?0:$cents,$bagDelta>0?$cents:0,$meta+['exporterBagDeduction'=>true]);}

    $j=ben_journal($s,$d['entity'],$date,$d['reference']?:$d['id'],($provisionalLocal?'Delivered rice receivable — ':'Exporter settlement — ').$d['party'],$lines,$u,$meta);$s['journals'][$j['id']]['sourceType']='FELLOW_EXPORTER_SETTLEMENT';if($localSalesAlarm!=='OK')ls_record_control_alarm($s,$s['journals'][$j['id']],$summary,gm_text($exceptionNote,1000));$d['settlementPosts'][]=['postId'=>$j['id'],'date'=>$date,'amountPKR'=>$delta,'billingStage'=>$meta['billingStage']??'FINAL_BILL','bagDeductionDeltaPKR'=>$bagDelta,'costPending'=>($d['arrangement']==='EX_MILL'&&($w['ownStockCost']['totalPKR']??null)===null),'costDeltaByAccount'=>$costDeltas,'settlementByLoadingDelta'=>$invoiceDeltas,'working'=>$w];return ['postId'=>$j['id'],'amountPKR'=>$delta,'localSalesAlarm'=>$localSalesAlarm];
}
/** Keep the original party control; recognize only the realized conversion difference. */
function dt_payment_lines(array $d,array $bank,array $b,float $amount,bool $incoming,array $extra=[]):array {
    $cents=(int)round($amount*100);$rate=ben_rate($bank,$d['entity'],$b['exchangeRate']??null);$native=$bank['currency']==='PKR'?$amount:dt_positive($b['nativeAmount']??null,'bank amount in '.$bank['currency']);$nativeCents=(int)round($native*100);if($nativeCents<=0)throw new DomainException('Bank amount must be at least one minor currency unit.');$bankCents=(int)round(gm_number($nativeCents/100*$rate,'converted bank amount')*100);
    $lines=[ben_line($d['direction']==='PURCHASE'?'2140':'1230',$incoming?0:$cents,$incoming?$cents:0,$extra),ben_bank_line($bank,$nativeCents,$rate,$incoming,$extra)];$difference=$bankCents-$cents;if($difference){$debit=$incoming?$difference<0:$difference>0;$lines[]=ben_line('7100',$debit?abs($difference):0,$debit?0:abs($difference),$extra+['realizedFX'=>true]);}return $lines;
}
function dt_payment(array &$s,array &$d,array $b,array $u,string $date):array {
    $balance=dt_book_balance($s,$d['id'],$date);$amount=dt_positive($b['amountPKR']??null,'settlement amount PKR');if($amount>abs($balance)+.005)throw new DomainException('Payment exceeds the posted outstanding balance. Post/review the settlement first.');
    $incoming=$balance>0;$id=gm_text($b['bankId']??'',120);$bank=$id==='CASH|'.$d['entity']?['id'=>$id,'currency'=>'PKR','kind'=>'CASH']:ben_bank($s,$d['entity'],$id);
    $ref=gm_text($b['reference']??'',180);if($ref==='')throw new DomainException('Enter the payment/receipt reference.');$tracking=($bank['kind']??'')==='CASH'?[]:ben_tracking($s,$d['entity'],$bank,$b+['bankPaymentMethod'=>'ONLINE_BANKING','date'=>$date,'bankReference'=>$ref]);$meta=['exporterDealId'=>$d['id'],'counterparty'=>$d['party'],'partyId'=>$d['partyId'],'stockEffect'=>$d['direction']==='SALE'?'NONE_LINKED_MILL':'NONE_EXTERNAL'];
    $lines=dt_payment_lines($d,$bank,$b,$amount,$incoming,$tracking+$meta);$j=ben_journal($s,$d['entity'],$date,$ref,($incoming?'Receipt from ':'Payment to ').$d['party'],$lines,$u,$meta+$tracking);$s['journals'][$j['id']]['sourceType']='FELLOW_EXPORTER_PAYMENT';$bankLine=$lines[1];$d['payments'][]=['postId'=>$j['id'],'date'=>$date,'amountPKR'=>$amount,'incoming'=>$incoming,'bankCurrency'=>$bank['currency'],'nativeAmount'=>$bank['currency']==='PKR'?$amount:round((float)$b['nativeAmount'],2),'exchangeRate'=>$bankLine['exchangeRate']??1];return ['postId'=>$j['id']];
}
/** Costing market inputs are dated estimates; they never replace approved inventory cost. */
function dt_market_key(string $product):string {$key=strtoupper(trim((string)preg_replace('/\s+/u',' ',$product)));return preg_match('/^B2\s*CSR$/',$key)?'B2 CSR':$key;}
function dt_market_prices(array $s,string $date):array {
    $rows=(array)($s['directorCostings']??[]);usort($rows,static fn($a,$b)=>strcmp($a['date'],$b['date'])?:strcmp($a['savedAt']??'',$b['savedAt']??''));$out=[];
    foreach($rows as $r){if($r['date']>$date)continue;$i=$r['input'];$entity=$r['entity'];$add=static function(string $product,mixed $rate)use(&$out,$r,$entity):void {if($product===''||$rate===null||$rate===''||!is_numeric($rate))return;$out[$entity.'|'.dt_market_key($product)]=['product'=>$product,'ratePKRPerKg'=>(float)$rate,'date'=>$r['date'],'costingId'=>$r['id']];};
        foreach((array)($i['outputs']??[]) as $o)if(($o['kind']??'')==='byproduct')$add((string)$o['product'],$o['ratePKRPerKg']??null);
        $kg=match($i['purchaseUnit']??'KG'){'MAUND'=>40.,'MT'=>1000.,default=>1.};$add((string)($i['marketRawProduct']??''),isset($i['cashPrice'])?(float)$i['cashPrice']/$kg:null);$add((string)($i['marketFinishedProduct']??''),$i['marketFinishedPKRPerKg']??null);
    }return $out;
}
function dt_stock_valuation(array $stocks,array $financials,array $books,string $date):array {
    $prices=dt_market_prices($books,$date);$rows=[];$missing=[];$total=0.;foreach($stocks as $stock){$qty=(float)$stock['quantityMT'];if(abs($qty)<.000001)continue;$key=$stock['entity'].'|'.dt_market_key((string)$stock['product']);$rate=$prices[$key]??null;
        if(!$rate||empty($stock['known'])||$qty<0){$missing[]=$stock['entity'].' / '.$stock['product'];$value=null;}else{$value=round($qty*1000*$rate['ratePKRPerKg'],2);$total+=$value;}$rows[]=['stockId'=>$stock['id'],'entity'=>$stock['entity'],'product'=>$stock['product'],'quantityMT'=>$qty,'ratePKRPerKg'=>$rate['ratePKRPerKg']??null,'valuePKR'=>$value,'rateDate'=>$rate['date']??'','costingId'=>$rate['costingId']??''];
    }
    $book=0.;foreach($financials as $row)if(in_array($row['entity']??'',['TTI','BRM'],true)&&in_array($row['account']??'',['1310','1320','1330'],true)&&empty($row['excluded']))$book+=(float)$row['amount'];$complete=!$missing&&count($rows)>0;
    return ['rows'=>$rows,'unpriced'=>$missing,'complete'=>$complete,'marketValuePKR'=>round($total,2),'bookInventoryPKR'=>round($book,2),'valuationAdjustmentPKR'=>$complete?round($total-$book,2):null,'basis'=>'Exact stock product names matched to dated costing market inputs. Replaces the corresponding TTI/BRM commodity inventory book value only when all positive known quantities are priced. External fellow-exporter goods are excluded.'];
}
/** Explicit shared-bill allocations cover bags/other expenses without re-posting invoices. */
function dt_expense_sources(array $s,string $entity,string $date):array {
    $out=[];$auto=[];foreach((array)($s['supplierBills']??[]) as $bill)foreach((array)($bill['postingJournalIds']??[]) as $id)$auto[$id]=true;
    foreach((array)($s['bagSupplierBills']??[]) as $id=>$b){$j=$s['journals'][$b['journalId']??'']??null;if(($b['entity']??'')!==$entity||($b['status']??'')!=='Posted'||($b['sellerInvoiceDate']??'')>$date||!$j||($j['status']??'')!=='Posted'||!empty($j['reversedByPostId']))continue;$key='BAG|'.$id;$out[$key]=['id'=>$key,'date'=>$b['sellerInvoiceDate'],'description'=>($b['supplier']??'').' / Bags '.$b['sellerInvoice'],'amountPKR'=>(float)$b['baseAmount'],'category'=>'BAGS','postId'=>$b['journalId']];$auto[$b['journalId']]=true;}
    foreach((array)($s['journals']??[]) as $id=>$j){if(isset($auto[$id])||($j['entity']??'')!==$entity||($j['status']??'')!=='Posted'||($j['date']??'')>$date||!empty($j['reversedByPostId'])||!empty($j['reversalOf']))continue;$amount=0.;foreach((array)($j['lines']??[]) as $l)if(in_array($l['account']??'',['5300','5550','5510','5520','5530','5540','5560','6700'],true))$amount+=(float)($l['debit']??0)-(float)($l['credit']??0);if($amount<=0)continue;$key='POST|'.$id;$out[$key]=['id'=>$key,'date'=>$j['date'],'description'=>$id.' / '.($j['narration']??$j['reference']??''),'amountPKR'=>$amount,'category'=>'OTHER','postId'=>$id];}
    foreach($out as $key=>&$r){$used=0.;foreach((array)($s['exporterExpenseAllocations']??[]) as $a)if(($a['active']??true)&&$a['sourceId']===$key)$used+=$a['amountPKR'];$r['unallocatedPKR']=round($r['amountPKR']-$used,2);}unset($r);return $out;
}
function dt_allocate_expense(array &$s,array $d,array $b,array $lots,string $date):array {
    $load=null;foreach($d['loadings'] as $l)if($l['id']===($b['loadingId']??''))$load=$l;if(!$load||!isset($lots[$load['shipmentId']]))throw new DomainException('Choose an original company shipment loading.');$sources=dt_expense_sources($s,$d['entity'],$date);$source=$sources[$b['sourceId']??'']??null;if(!$source)throw new DomainException('Choose a posted expense or bag invoice in these books.');$amount=dt_positive($b['amountPKR']??null,'expense share for this invoice');if($amount>$source['unallocatedPKR']+.005)throw new DomainException('Allocation exceeds the unallocated original expense.');$id=dt_id((array)($s['exporterExpenseAllocations']??[]),'ALC');$s['exporterExpenseAllocations'][$id]=['id'=>$id,'entity'=>$d['entity'],'shipmentId'=>$load['shipmentId'],'sourceId'=>$source['id'],'amountPKR'=>$amount,'category'=>dt_enum($b['category']??$source['category'],['BAGS','FOB','FREIGHT','INSURANCE','OTHER'],'charge type'),'description'=>$source['description'],'postId'=>$source['postId'],'date'=>$date,'active'=>true];return ['allocationId'=>$id];
}
/** A committed source save derives bounded per-loading alerts; it never posts money. */
function dt_refresh_budget_alerts(array &$s,string $entity,string $date,array $lots=[]):array {
    $active=[];foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $d){if($d['entity']!==$entity)continue;foreach((array)($d['loadings']??[]) as $load){if($load['date']>$date)continue;$lot=$lots[$load['shipmentId']]??$load['sourceSnapshot']??null;$invoiceMT=$lot['quantityMT']??$load['totalInvoiceMT'];$share=$invoiceMT>0?$load['quantityMT']/$invoiceMT:0;$total=0.;foreach(($lot?dt_expenses($s,$lot,$date):($load['externalExpenses']??[])) as $x)if(!in_array($x['category'],['FREIGHT','INSURANCE','BANK'],true))$total+=(($x['scope']??'')==='OUR_SHARE'&&$share>0?$x['amountPKR']/$share:$x['amountPKR']);$budget=$d['fobEstimateUSDPerMT']*$invoiceMT*$d['fx'];$id=$d['id'].'|'.$load['id'];$old=$s['directorTradingAlerts'][$id]??[];
        if($total>$budget+.005){$alert=['id'=>$id,'entity'=>$entity,'dealId'=>$d['id'],'party'=>$d['party'],'invoice'=>$load['invoiceRef'],'actualPKR'=>round($total,2),'allowancePKR'=>round($budget,2),'status'=>'Review required','firstObservedAt'=>$old['firstObservedAt']??gmdate('c')];$s['directorTradingAlerts'][$id]=$alert;$active[]=$alert;}elseif($old){$s['directorTradingAlerts'][$id]['status']='Within allowance';}
    }}return $active;
}
function dt_contract_in_entity(array $contract,array $root,array $lotRefs,string $entity):bool {
    $seller=$contract['seller']??'';
    if($seller===$entity)return true;
    if($seller!=='TG')return false;
    $ref=$contract['ref']??'';
    if(in_array($ref,$lotRefs,true))return true;
    if(!empty($contract['customsExporter']))return $contract['customsExporter']===$entity;
    $process=null;
    foreach($root['shipments']??[] as $shipment){
        if(($shipment['contractRef']??'')!==$ref||!empty($shipment['cancelled']))continue;
        if(($shipment['kind']??'')==='lot')return false;
        $process=$shipment;
    }
    return ($process['customs']['exporter']??'')===$entity;
}
function dt_contracts(array $root,array $lots,string $entity):array {
    $out=[];$refs=array_column($lots,'contract');
    foreach((array)($root['contracts']??[])as$c){
        if(!dt_contract_in_entity($c,$root,$refs,$entity))continue;
        $brands=[];$packing=[];foreach((array)($c['packings']??[])as$p){$brand=trim((string)($p['brand']??''));if($brand!=='')$brands[$brand]=true;$label=trim(implode(' ',array_filter([(string)($p['size']??''),(string)($p['unit']??'KG'),(string)($p['type']??'')] )));if($label!=='')$packing[$label]=true;}
        $spec=[];foreach((array)($c['specRows']??$c['specifications']??[])as$key=>$value){if(is_scalar($value)&&trim((string)$value)!=='')$spec[]=is_string($key)?$key.': '.$value:(string)$value;elseif(is_array($value))$spec[]=implode(' ',array_filter(array_map(static fn($v)=>is_scalar($v)?(string)$v:'',$value)));}
        $quality=implode("\n",array_filter([(string)($c['quality']??''),(string)($c['additionalQuality']??'')]));if($quality!=='')array_unshift($spec,$quality);
        $qty=(float)($c['qty']??0);if($qty<=0)$qty=(float)($c['containers']??0)*(float)($c['weightPer']??0);
        $product=(string)($c['product']??'');
        $out[]=['ref'=>$c['ref'],'product'=>$product,'quantityMT'=>$qty,'packing'=>implode(' / ',array_keys($packing)),'brand'=>implode(' / ',array_keys($brands)),'port'=>(string)(($c['destPort']??'')?:($c['podPort']??'')),'commodity'=>strtoupper((string)($c['commodity']??''))==='CORN'||preg_match('/\b(?:MAIZE|CORN|MAKAI)\b/i',$product)?'CORN':'RICE','fullSpecification'=>implode("\n",array_filter($spec))];
    }return $out;
}
function dt_validate_coverage(array $s,array $d,array $root):void {
    if($d['coverageMT']<=0)return;$qty=0.;foreach((array)($root['contracts']??[]) as $c)if(($c['ref']??'')===$d['contractRef']){$qty=(float)($c['qty']??0);if($qty<=0)$qty=(float)($c['containers']??0)*(float)($c['weightPer']??0);}
    if($qty<=0)throw new DomainException('Record the original sales contract quantity before assigning external coverage.');$total=$d['coverageMT'];foreach(array_filter((array)($s['exporterDeals']??[]),static fn($row)=>($row['status']??'')!=='Deleted') as $old)if(($old['id']??'')!==($d['id']??'')&&$old['direction']==='PURCHASE'&&$old['contractRef']===$d['contractRef'])$total+=$old['coverageMT'];if($total>$qty+.000001)throw new DomainException('External coverage agreements exceed the original sales contract quantity.');
}
/** Exports-only staff retain their existing operational company scope, not Accounts access. */
function dt_entity_permission(array $u,string $entity,string $action,bool $loadingOnly=false,string $module='Exports'):bool {
    if(!$loadingOnly)return $module==='Accounts'?tt_user_can_access_entity($u,$entity,$action):tt_user_business_entity($u,$entity,$action);
    if(!tt_user_can_module_action($u,$module,$module==='Mill'?'local':'loading',$action)||!in_array($entity,['TTI','BRM'],true))return false;
    $p=$u['permissions']['Accounts']??[];$explicit=false;if(is_array($p))foreach(['entity-tti','entity-brm','entity-tg'] as $key)if(array_key_exists($key,$p))$explicit=true;
    // An existing Accounts company matrix still restricts this user. Without one,
    // Exports already authorizes the saved operational contracts across these books.
    if($explicit||tt_user_can_open_module($u,'Accounts'))return tt_user_can_access_entity($u,$entity,$action);
    return true;
}

require_once __DIR__.'/directors_trading_links.php';

/** Dated principal aggregates only; no journal, party or payment details leave this projection. */
function dt_finance_preview(array $s,string $entity):array {
 $out=[];foreach((array)($s['bankFacilities']??[]) as $f)if(($f['entity']??'')===$entity&&($f['currency']??'')==='PKR')$out[$f['id']]=['id'=>$f['id'],'moves'=>[]];
 foreach((array)($s['journals']??[]) as $j)if(($j['entity']??'')===$entity&&($j['status']??'')==='Posted'&&mr_valid_date((string)($j['date']??'')))foreach((array)($j['lines']??[]) as $l){$id=$l['bankFacilityId']??$j['meta']['bankFacilityId']??'';if(($l['account']??'')==='2610'&&isset($out[$id]))$out[$id]['moves'][$j['date']]=($out[$id]['moves'][$j['date']]??0)+(float)($l['credit']??0)-(float)($l['debit']??0);}
 foreach($out as &$f)if(!$f['moves'])$f['moves']=(object)[];unset($f);return array_values($out);
}

require_once __DIR__.'/directors_soda_core.php';
