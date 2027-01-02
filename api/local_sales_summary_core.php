<?php
declare(strict_types=1);
/** Shared local-sales ratio calculation and advisory alarm recording. */
function ls_fy_bounds(string $date,array $policy):array{$d=new DateTimeImmutable($date.' 00:00:00',new DateTimeZone('Asia/Karachi'));[$m,$day]=array_map('intval',explode('-',str_pad((string)($policy['financialYearEnd']??'06-30'),5,'0',STR_PAD_LEFT)));$year=(int)$d->format('Y');$end=DateTimeImmutable::createFromFormat('!Y-n-j',$year.'-'.$m.'-'.$day,new DateTimeZone('Asia/Karachi'));if(!$end)throw new RuntimeException('Financial year configuration is invalid.');if($d>$end)$end=$end->modify('+1 year');$start=$end->modify('-1 year')->modify('+1 day');return [$start->format('Y-m-d'),$end->format('Y-m-d')];}
function ls_revenue_sum(array $s,array $entities,string $account,string $from,string $to):float{$n=0;foreach((array)($s['journals']??[]) as $j){if(!is_array($j)||($j['status']??'')!=='Posted'||!in_array((string)($j['entity']??''),$entities,true))continue;$d=(string)($j['date']??'');if($d<$from||$d>$to)continue;foreach((array)($j['lines']??[]) as $l)if(is_array($l)&&(string)($l['account']??'')===$account)$n+=(float)($l['credit']??0)-(float)($l['debit']??0);}return round($n,2);}
function ls_summary(array $s,string $asOf,array $policy,float $pendingAdd=0):array{[$from,$to]=ls_fy_bounds($asOf,$policy);$scope=(array)($policy['scope']??[]);$localEntities=array_values((array)($scope['localSaleEntities']??['TTI','BRM']));$exportEntities=array_values((array)($scope['exportSaleEntities']??['TTI','BRM']));$localAccount=(string)($scope['localRevenueAccount']??'4200');$exportAccount=(string)($scope['exportRevenueAccount']??'4100');$localAccounts=array_values(array_unique([$localAccount,'4300']));$local=0.;foreach($localAccounts as $code)$local+=ls_revenue_sum($s,$localEntities,$code,$from,$to);$export=ls_revenue_sum($s,$exportEntities,$exportAccount,$from,$to);$ratio=$export>0?round($local/$export*100,4):($local>0?INF:0);$projectedLocal=round($local+$pendingAdd,2);$projected=$export>0?round($projectedLocal/$export*100,4):($projectedLocal>0?INF:0);$warning=(float)($policy['warningPercent']??4.8);$critical=(float)($policy['criticalPercent']??5);$criticalAmount=round($export*$critical/100,2);$byProduct=[];foreach((array)($s['journals']??[]) as $j){if(!is_array($j)||($j['status']??'')!=='Posted'||!in_array((string)($j['entity']??''),$localEntities,true))continue;$d=(string)($j['date']??'');if($d<$from||$d>$to)continue;$amt=0;foreach((array)($j['lines']??[]) as $l)if(is_array($l)&&in_array((string)($l['account']??''),$localAccounts,true))$amt+=(float)($l['credit']??0)-(float)($l['debit']??0);if(abs($amt)<.005)continue;$m=is_array($j['meta']??null)?$j['meta']:[];$p=trim((string)($m['product']??$m['byProduct']??'Unspecified'))?:'Unspecified';$byProduct[$p]=round(($byProduct[$p]??0)+$amt,2);}arsort($byProduct);$status='OK';if(!is_finite($ratio)||$ratio>=$critical)$status='CRITICAL';elseif($ratio>=$warning)$status='WARNING';return ['financialYearFrom'=>$from,'financialYearTo'=>$to,'asOf'=>$asOf,'localSales'=>$local,'exportSales'=>$export,'ratioPercent'=>is_finite($ratio)?$ratio:null,'projectedLocalSales'=>$projectedLocal,'projectedRatioPercent'=>is_finite($projected)?$projected:null,'warningPercent'=>$warning,'criticalPercent'=>$critical,'criticalAmount'=>$criticalAmount,'remainingHeadroom'=>round($criticalAmount-$local,2),'status'=>$status,'byProduct'=>$byProduct];}
function ls_is_critical(?float $p,float $c):bool{return $p===null||$p>=$c;}

/** Ratio monitoring is advisory only. A missing export denominator is a critical alarm. */
function ls_control_alarm_level(array $summary):string {
    $ratio=$summary['projectedRatioPercent']??null;
    if(ls_is_critical($ratio,(float)$summary['criticalPercent']))return 'CRITICAL';
    return $ratio>=(float)$summary['warningPercent']?'WARNING':'OK';
}
/** Preserve one alarm per posted journal, in the same durable books write. */
function ls_record_control_alarm(array &$store,array $journal,array $summary,string $note=''):string {
    $level=ls_control_alarm_level($summary);
    if($level==='OK')return $level;
    $critical=$level==='CRITICAL';
    $id='LSCTRL-'.substr(hash('sha256',(string)$journal['entity'].'|'.(string)$journal['id']),0,24);
    if(isset($store['alerts'][$id]))return $level;
    $store['alerts'][$id]=[
        'id'=>$id,'type'=>$critical?'LOCAL_SALES_CRITICAL':'LOCAL_SALES_WARNING','severity'=>$level,
        'entity'=>$journal['entity'],'date'=>$journal['date'],'reference'=>$journal['reference'],'postId'=>$journal['id'],
        'message'=>$critical?'Local Sales ratio is at or above the critical control after posting.':'Local Sales ratio is at or above the warning level after posting.',
        'ratioPercent'=>$summary['projectedRatioPercent'],'warningPercent'=>$summary['warningPercent'],'criticalPercent'=>$summary['criticalPercent'],
        'exceptionNote'=>$note,'status'=>'Open','createdAt'=>gmdate('c'),'audience'=>$critical?['Accounts','Director','Owner']:['Accounts'],
    ];
    return $level;
}
