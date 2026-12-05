<?php
declare(strict_types=1);

require_once __DIR__.'/directors_trading_core.php';
require_once __DIR__.'/shipment_estimates_core.php';

function fe_exposure_party_key(string $name):string {
    return strtolower((string)preg_replace('/[^\p{L}\p{N}]/u','',$name));
}

function fe_exposure_container_id(string $number):string {
    return strtoupper((string)preg_replace('/[^a-z0-9]/i','',$number));
}

function fe_exposure_container_weights(array $shipment,array $values,string $date):array {
    $raw=(array)($shipment['millActuals']??[]);
    if(!empty($shipment['bl']['draftSaved']))$raw=array_merge($raw,(array)($shipment['bl']['containers']??$shipment['bl']['rows']??[]));
    foreach(se_rows($values,'tt30ship') as $card){
        if((($card['_ttShipmentId']??'')?:($card['shipmentId']??''))!==$shipment['id'])continue;
        foreach((array)($card['containers']??[]) as $load)$raw[]=$load+['location'=>$card['millName']??$card['mill']??'',
            'sourceLoadingGrossKg'=>strtoupper($load['commodity']??$card['commodity']??'RICE')==='CORN'?
                ($load['cargoGrossKg']??$load['weight']??null):($load['weight']??$load['weighbridgeKg']??$load['cargoGrossKg']??null)];
    }
    $instructions=array_column(se_rows($values,'tt40exinstructions'),null,'id');
    foreach(se_rows($values,'tt35exload') as $load){
        $instruction=$instructions[$load['instructionId']??'']??[];
        $shipmentId=($load['shipmentId']??'')?:($instruction['shipmentId']??'');
        if($shipmentId!==$shipment['id']||!se_active($load))continue;
        // The native Ex-Mill report shows kg. The Exports gross can be a documentary calculation.
        $raw[]=$load+['location'=>$instruction['mill']??'','outside'=>true,'sourceSodaId'=>$instruction['sourceSodaId']??'',
            'sourceLoadingGrossKg'=>strtoupper($load['commodity']??$instruction['commodity']??'RICE')==='CORN'?
                ($load['cargoGrossKg']??$load['kg']??null):($load['kg']??$load['cargoGrossKg']??null)];
    }
    $rows=[];
    foreach($raw as $r){
        if(!is_array($r)||!empty($r['cancelled'])||!empty($r['partial'])||!empty($r['_ttPartialActual']))continue;
        $number=fe_exposure_container_id((string)($r['number']??$r['container']??$r['containerNo']??''));
        if(!preg_match('/^[A-Z]{4}[0-9]{7}$/D',$number))continue;
        $on=se_day($r['loadingDate']??$r['loadedDate']??$r['date']??'');
        if($on==='')$on=se_day($shipment['loadingPlan']['loadingDate']??$shipment['bl']['savedAt']??$shipment['bl']['date']??$shipment['commercial']['date']??'');
        if($on===''||$on>$date)continue;
        $location=trim((string)($r['location']??$r['millName']??''));
        $originalGross=(float)($r['sourceLoadingGrossKg']??0);
        $gross=$originalGross>0?$originalGross:($r['cargoGrossKg']??$r['grossKg']??$r['weighbridgeKg']??$r['weight']??$r['kg']??0);
        $net=$r['netKg']??$r['documentNetKg']??$r['millNetKg']??0;
        $outside=!empty($r['outside'])||!empty($r['outsideDealId'])||str_starts_with((string)($r['contributionId']??''),'EX|')||!empty($shipment['loadingPlan']['outsideDirect']);
        $soda=(string)($r['sourceSodaId']??'');$deal=(string)($r['outsideDealId']??'');
        $prior=$rows[$number]??null;
        if(!$prior)$rows[$number]=['number'=>$number,'date'=>$on,'location'=>$location,'grossKg'=>(float)$gross,'netKg'=>(float)$net,'outside'=>$outside,'sourceSodaId'=>$soda,'outsideDealId'=>$deal,'grossFromLoading'=>$originalGross>0];
        else {
            if($originalGross>0&&!$prior['grossFromLoading']){
                $rows[$number]['grossKg']=$originalGross;
                $rows[$number]['grossFromLoading']=true;
            }elseif($prior['grossKg']<=0&&$gross>0)$rows[$number]['grossKg']=(float)$gross;
            if($prior['netKg']<=0&&$net>0)$rows[$number]['netKg']=(float)$net;
            if($prior['location']===''&&$location!=='')$rows[$number]['location']=$location;
            if($outside)$rows[$number]['outside']=true;
            if($prior['sourceSodaId']==='')$rows[$number]['sourceSodaId']=$soda;
            if($prior['outsideDealId']==='')$rows[$number]['outsideDealId']=$deal;
        }
    }
    return array_values($rows);
}

/** A posted settlement covers its saved quantity, even when the final price differs. */
function fe_exposure_final_weights(array $books,array $deal,string $date):array {
    $covered=[];
    foreach((array)($deal['settlementPosts']??[]) as $post){
        $j=$books['journals'][$post['postId']??'']??[];
        if(($post['date']??'')>$date||!se_posted($j,$deal['entity'],$date))continue;
        foreach((array)($post['working']['rows']??[]) as $row){
            $id=(string)($row['loadingId']??'');$kg=1000*(float)($row['quantityMT']??0);
            if($id!==''&&$kg>0)$covered[$id]=max($covered[$id]??0.,$kg);
        }
    }
    return $covered;
}

/** Match only native liabilities with the original company, shipment and container. */
function fe_exposure_native_payables(array $books,array $lot,string $entity,string $date):array {
    $out=[];
    foreach((array)($books['purchaseSodaLiftings']??[]) as $load){
        if(($load['entity']??'')!==$entity||!empty($load['reversed']))continue;
        $shipment=(string)($load['shipmentId']??'');
        if($shipment!==$lot['id']&&($shipment!==''||empty($lot['lot'])||
            ($load['contractRef']??'')!==$lot['contract']||($load['lotRef']??'')!==$lot['lot']))continue;
        $postId=(string)($load['journalId']??'');$j=$books['journals'][$postId]??[];
        if(!se_posted($j,$entity,$date)||($j['sourceType']??'')!=='EX_MILL_PURCHASE_LIABILITY'||
            empty($load['sourceKey'])||($j['meta']['sourceKey']??'')!==$load['sourceKey'])continue;
        $eventId=$entity.'|COMMODITY_RECEIPT_ACCEPTED|'.$load['sourceKey'];
        $event=$books['events'][$eventId]??[];
        $bill=$books['commodityBills'][$event['billId']??'']??[];
        $final=$books['journals'][$bill['journalId']??'']??[];
        $actual=null;
        if(($event['journalId']??'')===$postId&&se_posted($final,$entity,$date)&&($final['sourceType']??'')==='COMMODITY_BILL_VERIFIED'){
            foreach((array)($bill['receiptAllocations']??[]) as $allocation){
                if(($allocation['eventId']??'')===$eventId&&($allocation['sourceKey']??'')===$load['sourceKey']&&
                    ($allocation['component']??'COMMODITY')==='COMMODITY'&&isset($allocation['supplierPayableShare'])){
                    $actual=(float)$allocation['supplierPayableShare'];
                    break;
                }
            }
        }
        $number=fe_exposure_container_id((string)($load['container']??''));
        if($number!=='')$out[$number]=['partyId'=>$j['meta']['supplierId']??'','party'=>($j['meta']['supplier']??'')?:($j['meta']['party']??''),
            'amount'=>(float)($load['provisionalAmount']??$j['totalCredit']??0),'postId'=>$postId,'actual'=>$actual];
    }
    return $out;
}

function fe_exposure_linked_rice_bills(array $books,array $deal,array $lot,string $date):array {
    $kg=0.;$value=0.;$unknown=false;
    foreach((array)($books['supplierBills']??[]) as $bill){
        if(($bill['entity']??'')!==$deal['entity']||!se_active($bill)||
            !in_array($bill['category']??'',['RICE','COMMODITY','COMMODITY_PURCHASE','FELLOW_EXPORTER'],true))continue;
        $src=(array)($bill['sourceRecord']??[]);
        if(($src['shipmentId']??'')!==$lot['id']||count((array)($src['shipmentIds']??[]))>1)continue;
        $linked=(string)($src['exporterDealId']??$bill['exporterDealId']??'');
        if($linked!==$deal['id'])continue;
        $ids=array_unique(array_filter(array_merge((array)($bill['postingJournalIds']??[]),[$bill['journalId']??''])));
        if(!$ids)continue;
        foreach($ids as $id)if(!se_posted($books['journals'][$id]??[],$deal['entity'],$date))continue 2;
        $weight=(float)($src['quantityKg']??$src['netKg']??1000*(float)($src['quantityMT']??0));
        if($weight<=0)$unknown=true;
        else {$kg+=$weight;$value+=(float)($bill['supplierPayableTotal']??0);}
    }
    return ['kg'=>$kg,'value'=>$value,'unknown'=>$unknown];
}

function fe_exposure_line(array $deal,string $key,string $date,string $label,float $kg,?float $amount,string $issue=''):array {
    return ['id'=>'FELLOW-EST-'.substr(hash('sha256',$deal['entity'].'|'.$deal['id'].'|'.$key),0,24),'entity'=>$deal['entity'],
        'dealId'=>$deal['id'],'partyId'=>$deal['partyId']??'','party'=>$deal['party'],'reference'=>($deal['reference']??'')?:$deal['id'],
        'date'=>$date,'label'=>$label,'quantityKg'=>$kg,'amount'=>$amount===null?null:round($amount,2),'issue'=>$issue];
}

function fe_exposure_margin_display(array $working,array $exposure):array {
    if($working['loadedMT']>0)return $working;
    $receipts=array_values(array_filter($exposure,static fn($line)=>isset($line['nativeRiceQuantityKg'])));
    $loaded=array_sum(array_column($receipts,'nativeRiceQuantityKg'))/1000;
    if($loaded<=$working['loadedMT'])return $working;
    $remaining=max(0.,$working['remainingMT']-$loaded);
    $working['unloadedForecastPKR']=$working['remainingMT']>0?round($working['unloadedForecastPKR']*$remaining/$working['remainingMT'],2):0.;
    $working['remainingMT']=$remaining;
    $working['loadedMT']=$loaded;
    $working['settlementPKR']=array_sum(array_column($receipts,'nativeRiceCost'));
    return $working;
}

function fe_exposure_local(array $books,array $deal,array $values,string $date):array {
    $sales=se_rows($values,'tt35exportersale');$evidence=[];
    foreach($sales as $r)if(dt_native_parent_matches($deal,$r))foreach((array)($r['containers']??[]) as $load){
        $id=(string)($load['id']??$load['bridgeId']??$load['c']??$load['container']??'');
        $evidence[($r['ref']??'').'|'.$id]=['truck'=>$load['truck']??$load['t']??'','gatePass'=>$load['gatePassRef']??$load['gatePass']??$load['gate']??''];
    }
    $working=dt_local_working($books,$deal,$date,$sales);
    $loads=array_column($working['ownDispatch']['loads'],null,'id');$covered=fe_exposure_final_weights($books,$deal,$date);$out=[];
    foreach($working['rows'] as $row){
        $load=$loads[$row['loadingId']];$kg=$load['quantityMT']*1000;$pending=max(0.,$kg-($covered[$load['id']]??0.));
        if($pending<.0005)continue;
        $e=$evidence[$load['id']]??[];
        $label=implode(' · ',array_filter(['Loaded rice receivable',$e['truck']??'',$e['gatePass']??'',substr($load['id'],strlen($load['ref'])+1)]));
        $out[]=fe_exposure_line($deal,$load['id'],$load['date'],$label,$pending,$row['settlementPKR']*$pending/$kg);
    }
    return $out;
}

function fe_exposure_site_matches(string $party,string $site):bool {
    $name=fe_exposure_party_key($party);$location=fe_exposure_party_key(explode(',',$site,2)[0]);
    return $name!==''&&$location!==''&&($name===$location||
        preg_replace('/(?:rice)?mills?$/','',$name)===preg_replace('/(?:rice)?mills?$/','',$location));
}

function fe_exposure_same_party(array $deal,array $original):bool {
    if(($original['partyId']??'')!==''&&$original['partyId']===($deal['partyId']??''))return true;
    $originalName=fe_exposure_party_key((string)($original['party']??''));
    return $originalName!==''&&$originalName===fe_exposure_party_key((string)$deal['party']);
}

function fe_exposure_original_supplier(array $books,array $deal,array $lots,string $date):bool {
    foreach($lots as $lot){
        if($lot['contract']!==$deal['contractRef'])continue;
        foreach(fe_exposure_native_payables($books,$lot,$deal['entity'],$date) as $posted){
            if(fe_exposure_same_party($deal,$posted))return true;
        }
    }
    return false;
}

function fe_exposure_purchase(array $books,array $deal,array $shipment,array $lot,array $rows,array $native,string $date,string $site=''):array {
    $isPartner=in_array($deal['arrangement'],['PARTNERSHIP','PARTNERSHIP_MARGIN'],true);
    if(!$rows)return [];
    $load=null;
    foreach(dt_confirmed_outside_contributions($deal,[$lot['id']=>$lot],$date)['loadings']??[] as $entry){
        if(($entry['shipmentId']??'')===$lot['id']&&($entry['date']??'')<=$date){$load=$entry;break;}
    }
    $identified=(string)($shipment['outsideLoading']['dealId']??$shipment['loadingPlan']['outsideDealId']??'');
    if($identified!==''&&$identified!==$deal['id'])return [];
    if(!$load&&$identified==='')$rows=array_values(array_filter($rows,static fn($r)=>$r['outsideDealId']===$deal['id']||
        ($r['outsideDealId']===''&&fe_exposure_site_matches($site?:$deal['party'],$r['location']))));
    if(!$rows)return [];
    $kgField=($deal['billingWeightBasis']??'NET')==='GROSS'?'grossKg':'netKg';
    $kg=array_sum(array_column($rows,$kgField));$on=max(array_column($rows,'date'));$count=count($rows);
    $label='Rice payable · '.$lot['lot'].' · '.$count.' container'.($count===1?'':'s');
    $key=(string)($load['id']??'LOAD-OUTSIDE-'.substr(hash('sha256',$deal['id'].'|'.$lot['id']),0,24));
    $final=fe_exposure_final_weights($books,$deal,$date);
    $netKg=array_sum(array_column($rows,'netKg'));
    $finalKg=$netKg>0?min(1.,($final[$key]??0.)/$netKg)*$kg:($final[$key]??0.);
    $pending=max(0.,$kg-$finalKg);
    // The ordinary partnership's existing settlement posts only the rice cost.
    // A private-margin settlement already includes its agreed share and charges.
    $profitKg=$deal['arrangement']==='PARTNERSHIP'?$kg:$pending;
    if(isset($final[$key])&&$pending<.001&&$profitKg<.001)return [];
    $missingWeight=count(array_filter($rows,static fn($row)=>$row[$kgField]<=0));
    if($missingWeight)return [fe_exposure_line($deal,$key,$on,$label,$pending,null,'Review the '.$kgField.' weights for the saved containers.')];
    $supplierCovered=0.;$nativeValue=0.;$nativeOriginal=0.;$nativePending=0.;$reconciled=[];$differentParty=false;
    $estimate=(float)($deal['goodsEstimatePKRPerMT']??0);
    $netAgreement=$kgField==='netKg'&&$estimate>0;
    foreach($rows as $row){
        $posted=$native[$row['number']]??null;
        if(!$posted)continue;
        $supplierCovered+=$row[$kgField];
        if(!fe_exposure_same_party($deal,$posted)){$differentParty=true;continue;}
        if($posted['actual']!==null){$nativeValue+=$posted['actual'];continue;}
        $nativeValue+=$netAgreement?$row[$kgField]*$estimate/1000:$posted['amount'];
        $nativePending+=$row[$kgField];$nativeOriginal+=$posted['amount'];$reconciled[]=$posted['postId'];
    }
    $nativeKg=$supplierCovered;
    $bills=fe_exposure_linked_rice_bills($books,$deal,$lot,$date);
    $supplierCovered=max($supplierCovered,$bills['kg']);
    $goodsPending=max(0.,$pending-$supplierCovered);
    $goods=$load['supplierGoodsCostPKR']??null;
    if($goods===null&&$supplierCovered>=$kg-.001)$goods=$bills['kg']>=$kg-.001?$bills['value']:$nativeValue;
    $salePerMT=(float)($lot['contractPrice']??$deal['price']??0)*((($lot['currency']??$deal['currency'])==='USD')?(float)($deal['fx']??0):1.);
    if($deal['arrangement']==='MARGIN'&&$estimate<=0)$estimate=(float)$deal['price']*(($deal['currency']??'PKR')==='USD'?(float)$deal['fx']:1.);
    $issue='';
    if($differentParty)$issue='Match the SODA party to the supplier on the original purchase receipt.';
    elseif($bills['unknown'])$issue='Allocate the quantity covered by the linked posted rice bill.';
    elseif($goods===null&&$estimate<=0)$issue='Enter the agreed supplier rice cost.';
    elseif($goods===null&&$isPartner&&$salePerMT>0&&$estimate<$salePerMT/100&&$estimate*1000>=$salePerMT/4)$issue='Confirm whether the saved rice rate is PKR per kg or per MT.';
    $goods=$issue===''?($goods??$estimate*$kg/1000):null;
    $ratio=$profitKg/$kg;
    $out=$goodsPending<.001?[]:[fe_exposure_line($deal,$key,$on,$label,$goodsPending,$goods===null?null:-$goods*$goodsPending/$kg,$issue)];
    if($differentParty&&$goodsPending<.001)$out[]=fe_exposure_line($deal,$key,$on,$label,$kg,null,$issue);
    if($netAgreement&&$nativeKg>0&&!$differentParty&&!$bills['unknown']&&$finalKg<.001){
        $delta=$nativeOriginal-$nativePending*$estimate/1000;
        $out[]=fe_exposure_line($deal,$key.'|NATIVE',$on,'Commercial invoice net weight · '.$lot['lot'],$nativePending,$delta)+
            ['account'=>'2210','reconciledPostIds'=>$reconciled,'nativePostedAmount'=>-$nativeOriginal,'nativeRiceCost'=>$nativeValue,
             'nativeRiceQuantityKg'=>$nativeKg,'nativeRiceCostIsEstimate'=>$nativePending>0,'shipmentId'=>$lot['id']];
    }
    if(!$isPartner)return $out;
    $partnerCosts=$load['partnerExpensesPKR']??null;
    if($partnerCosts!==null&&$partnerCosts>0)$out[]=fe_exposure_line($deal,$key.'|EXPENSES',$on,'Fellow exporter expenses · '.$lot['lot'],$profitKg,-$partnerCosts*$ratio);
    $pct=$deal['partnerSharePct']??null;
    if($goods===null||$pct===null||$salePerMT<=0||($deal['arrangement']==='PARTNERSHIP_MARGIN'&&$partnerCosts===null)){
        $out[]=fe_exposure_line($deal,$key.'|PROFIT',$on,'Partner profit share · '.$lot['lot'],$profitKg,null,'Confirm rice cost, shipment expenses and the agreed profit share.');
        return $out;
    }
    $availableExpenses=dt_expenses($books,$lot,$date);
    $categories=[];foreach($availableExpenses as $expense)$categories[$expense['category']]=($categories[$expense['category']]??0.)+$expense['amountPKR'];
    $freight=in_array($deal['incoterm'],['CNF','CIF'],true)?($categories['FREIGHT']??($deal['freightEstimateUSDPerMT']??0)*($deal['fx']??0)*$kg/1000):0.;
    $insurance=$deal['incoterm']==='CIF'?($categories['INSURANCE']??($deal['insuranceEstimateUSDPerMT']??0)*($deal['fx']??0)*$kg/1000):0.;
    $advices=dt_advice($books,$lot,$date);
    $fraction=min(1.,array_sum(array_column($advices,'invoiceFraction')));
    $fx=(float)($deal['fx']??0)*(1-$fraction);
    foreach($advices as $advice)$fx+=$advice['realizationRate']*$advice['invoiceFraction'];
    $charge=array_sum(array_diff_key($categories,array_fill_keys(['FREIGHT','INSURANCE','BANK','RICE','COMMODITY'],true)));
    $charge=max($charge,($deal['fobEstimateUSDPerMT']??0)*($deal['fx']??0)*$kg/1000);
    $rate=$deal['arrangement']==='PARTNERSHIP_MARGIN'?(float)$deal['price']*$fx:
        (float)($lot['contractPrice']??$deal['price'])*(($lot['currency']??$deal['currency'])==='USD'?$fx:1.);
    $bank=($categories['BANK']??0.)+array_sum(array_column($advices,'amountPKR'))+$rate*$kg/1000*(1-$fraction)*($deal['bankEstimatePct']??0)/100;
    $pool=$rate*$kg/1000-$goods-($partnerCosts??0.)-$freight-$insurance-$bank-$charge-array_sum(array_column((array)($load['adjustments']??[]),'amountPKR'));
    $issue=$pool<0&&($deal['lossAllocation']??'PENDING')==='PENDING'?'Confirm who bears the loss.':'';
    $share=$pool<0&&($deal['lossAllocation']??'PENDING')!=='SHARED'?0.:$pool*$pct/100;
    if($issue!==''||abs($share)>.005)$out[]=fe_exposure_line($deal,$key.'|PROFIT',$on,'Partner profit / loss share · '.$lot['lot'],$profitKg,$issue===''?-$share*$ratio:null,$issue);
    return $out;
}

function fe_exposure_outside_review(array $books,array $lot,array $rows,array $parties,string $entity):array {
    $out=[];$groups=[];$purchaseSodas=array_column(array_merge(array_values((array)($books['purchaseSodas']??[])),array_values((array)($books['purchaseSodasV2']??[]))),null,'id');
    foreach($rows as $row)$groups[$row['location'].'|'.$row['sourceSodaId']][]=$row;
    foreach($groups as $loaded){
        $first=$loaded[0];$site=$first['location'];$soda=$purchaseSodas[$first['sourceSodaId']]??null;
        $on=max(array_column($loaded,'date'));$kg=array_sum(array_column($loaded,'grossKg'));
        if($soda&&($soda['entity']??'')===$entity&&($soda['readyRoute']??'')==='EX_MILL'&&se_active($soda)&&se_day($soda['sodaDate']??'')<=$on&&trim((string)($soda['party']??''))!==''){
            $id=(string)($soda['id']??$first['sourceSodaId']);
            $deal=['id'=>'EX-MILL|'.$id,'entity'=>$entity,'party'=>$soda['party'],'partyId'=>$soda['supplierId']??'','reference'=>$soda['sodaNo']??$id];
            $rate=(float)($soda['ratePerKg']??$soda['rate']??0);
            foreach($loaded as $row){
                $weight=$row['grossKg'];$amount=$rate>0&&$weight>0?-$weight*$rate:null;
                $out[]=fe_exposure_line($deal,$lot['id'].'|'.$row['number'],$row['date'],'Rice payable · '.$lot['lot'].' · '.$row['number'],$weight,$amount,
                    $amount===null?'Confirm the saved weighbridge weight and supplier rate.':'');
            }
            continue;
        }
        $matches=array_values(array_filter($parties,static fn($p)=>!empty($p['isExporter'])&&fe_exposure_site_matches($p['name'],$site)));
        if(count($matches)!==1&&!$first['outside'])continue;
        $p=count($matches)===1?$matches[0]:['id'=>'','name'=>''];
        $id='OUTSIDE|'.$lot['id'].'|'.($p['id']?:fe_exposure_party_key($site));
        $out[]=fe_exposure_line(['id'=>$id,'entity'=>$entity,'partyId'=>$p['id'],'party'=>$p['name'],'reference'=>$lot['lot']],$id,$on,
            'Outside cargo · '.$lot['lot'].($site!==''?' · '.$site:''),$kg,null,'Link the original purchase SODA or posted rice bill and confirm the supplier.');
    }
    return $out;
}

function fe_exposure_rows(array $books,array $root,array $values,string $entity,string $date):array {
    foreach(['tt30ship','tt40exinstructions','tt35exload','tt35exportersale'] as $key)$values[$key]=se_rows($values,$key);
    $deals=array_values(array_filter((array)($books['exporterDeals']??[]),static fn($d)=>($d['entity']??'')===$entity&&($d['date']??'')<=$date&&
        !in_array(strtoupper((string)($d['status']??'')),['DELETED','CANCELLED'],true)));
    $lots=dt_lots($root,$entity);$out=[];
    $parties=defined('TT_DATA_DIR')&&function_exists('tt_list_masters')?dt_parties($books,$entity):[];
    $mills=[];
    if(array_filter(array_column($deals,'outsideMillId'))&&function_exists('tt_list_masters')){
        require_once __DIR__.'/outside_export_loading_core.php';
        $mills=oel_mill_choices(tt_list_masters());
    }
    $shipments=array_column((array)($root['shipments']??[]),null,'id');
    foreach($deals as $d)if(($d['arrangement']??'')==='EX_MILL')array_push($out,...fe_exposure_local($books,$d,$values,$date));
    foreach($deals as $d)if($d['direction']==='SALE'&&$d['arrangement']==='PARTNERSHIP'){
        $loads=array_column((array)($d['loadings']??[]),null,'id');$final=fe_exposure_final_weights($books,$d,$date);
        foreach(dt_working($books,$d,$lots,$date,se_rows($values,'tt35exportersale'))['rows'] as $r){
            $kg=1000*$r['quantityMT'];$pending=max(0.,$kg-($final[$r['loadingId']]??0.));if($pending<.001)continue;
            $out[]=fe_exposure_line($d,$r['loadingId'],$loads[$r['loadingId']]['date'],'Loaded rice receivable · '.$r['invoice'],$pending,
                $r['sourceReady']?$r['settlementPKR']*$pending/$kg:null,$r['sourceReady']?'':'Reconcile the saved dispatch and invoice quantity.');
        }
    }
    foreach($lots as $id=>$lot){
        if(($lot['pakistanExporter']??'')!==$entity||!isset($shipments[$id]))continue;
        $shipment=$shipments[$id];$rows=fe_exposure_container_weights($shipment,$values,$date);
        if(!$rows)continue;
        $native=fe_exposure_native_payables($books,$lot,$entity,$date);
        $idMatch=(string)($shipment['outsideLoading']['dealId']??$shipment['loadingPlan']['outsideDealId']??'');
        $purchases=array_values(array_filter($deals,static function($d)use($lot,$idMatch,$rows,$mills){
            if($d['direction']!=='PURCHASE'||$d['contractRef']!==$lot['contract']||!in_array($d['arrangement'],['MARGIN','PARTNERSHIP','PARTNERSHIP_MARGIN'],true))return false;
            if($idMatch!=='')return $idMatch===$d['id'];
            $site=$mills[$d['outsideMillId']??'']??$d['party'];
            foreach($rows as $r)if($r['outsideDealId']===$d['id']||($r['outsideDealId']===''&&fe_exposure_site_matches($site,$r['location'])))return true;
            foreach((array)($d['loadings']??[]) as $r)if(($r['shipmentId']??'')===$lot['id'])return true;
            return false;
        }));
        if(count($purchases)===1){$d=$purchases[0];array_push($out,...fe_exposure_purchase($books,$d,$shipment,$lot,$rows,$native,$date,$mills[$d['outsideMillId']??'']??''));continue;}
        $uncovered=array_values(array_filter($rows,static fn($row)=>!isset($native[$row['number']])));
        array_push($out,...fe_exposure_outside_review($books,$lot,$uncovered,$parties,$entity));
    }
    return $out;
}
