<?php
declare(strict_types=1);
require_once __DIR__.'/arrival_withdrawal_core.php';
require_once __DIR__.'/shipment_estimates_core.php';

/** Issued warehouse receipts are planning evidence until Accounts posts the seller bill. */
function pl_unbilled_pohanch(array $state,string $entity,array $values):array {
    $byId=[];$byNumber=[];
    foreach(['purchaseSodas','purchaseSodasV2'] as $collection){
        foreach(($state[$collection]??[]) as $id=>$soda){
            if(($soda['entity']??'')!==$entity)continue;
            $byId[$soda['id']??$id]=$soda;
            $byNumber[$soda['sodaNo']??'']??=$soda;
        }
    }
    $covered=[];$coveredSlips=[];
    foreach(($state['commodityBills']??[]) as $bill){
        if(($bill['entity']??'')!==$entity||!se_active($bill)||($bill['status']??'')==='Draft')continue;
        foreach(($bill['sourceKeys']??[]) as $key)$covered[$key]=true;
        foreach(($bill['receiptAllocations']??[]) as $line){
            $covered[$line['sourceKey']??'']=true;
            foreach(($bill['sodas']??[]) as $number)$coveredSlips[$number.'|'.($line['pohanch']??'').'|'.($line['truck']??'')]=true;
        }
    }
    foreach(($state['events']??[]) as $event){
        $bill=$state['commodityBills'][$event['billId']??'']??null;
        if(($event['entity']??'')!==$entity||!$bill||($bill['entity']??'')!==$entity||!se_active($bill)||($bill['status']??'')==='Draft')continue;
        $meta=$state['journals'][$event['journalId']??'']['meta']??[];
        $covered[$event['sourceKey']??'']=true;
        $covered[$meta['pohanchSourceKey']??'']=true;
        $coveredSlips[($meta['soda']??'').'|'.($meta['pohanch']??'').'|'.($meta['truck']??'')]=true;
    }
    $rows=[];$seen=[];
    foreach(se_rows($values,'tt30slips') as $slip){
        if(($slip['entity']??'TTI')!==$entity||empty($slip['slip'])||!se_active($slip)||!empty($slip['deleted'])||tt_is_withdrawn_arrival($slip))continue;
        $number=(string)($slip['soda']??'');
        $printed=$slip['slip'];$truck=$slip['truck']??'';
        $legacy=$number.'|'.$printed.'|'.$truck;
        $key='POHANCH|'.($slip['millId']??'MILL').'|'.($slip['bridgeId']??'');
        if(isset($seen[$legacy])||isset($coveredSlips[$legacy])||isset($covered['POHANCH|'.$printed])||(!empty($slip['bridgeId'])&&isset($covered[$key])))continue;
        $seen[$legacy]=true;
        $soda=!empty($slip['sourceSodaId'])?($byId[$slip['sourceSodaId']]??[]):($byNumber[$number]??[]);
        $term=strtoupper($soda['paymentTermType']??'');
        $days=$term==='CASH'?2:($term==='CREDIT'&&($soda['creditDays']??0)>0?(int)$soda['creditDays']:null);
        $on=se_day(($slip['unloadingDate']??'')?:($slip['arrivalDate']??''));
        $kg=(float)($slip['payableWeight']??0);$rate=(float)($soda['ratePerKg']??$soda['rate']??0);
        $rows[]=['soda'=>$number,'pohanch'=>$printed,'truck'=>$truck,'receiptDate'=>$on,
            'partyLabel'=>implode(' / ',array_unique(array_filter([$soda['party']??$slip['party']??'',$soda['broker']??$slip['broker']??'']))),
            'dueDate'=>$days!==null&&$on!==''?(new DateTimeImmutable($on))->modify("+$days days")->format('Y-m-d'):'',
            'weightKg'=>$kg,'ratePerKg'=>$rate,'estimate'=>$kg>0&&$rate>0?round($kg*$rate,2):null];
    }
    return $rows;
}
