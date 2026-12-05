<?php
declare(strict_types=1);
require_once __DIR__.'/group_daily_core.php';
require_once __DIR__.'/customer_receivables_core.php';
require_once __DIR__.'/directors_cost_defaults_core.php';
require_once __DIR__.'/fi_credit_advice_link.php';
require_once __DIR__.'/arp_fellow_sales_core.php';
require_once __DIR__.'/shipment_estimates_core.php';

/** Strict shared snapshot: financial/operational reads never create sources. */
function br_operations():array {
    $keys=array_values(array_unique(array_merge(TT_INV_SOURCE_KEYS,['transtrade_export_v3_operational','tt35exload','tt35exmill','tt40exinstructions','tt30bags','tt33bagreceipts','tt41bagtransfers','tt38kebills','tt38labourbills','tt38reprocessbills','tt37processingexpenses','tt35localsales','tt35exportersale'])));
    $db=tt_accounts_exports_db();
    if($db){$db->beginTransaction();try{$q=$db->prepare('SELECT storage_key,payload,version FROM tt_operation_records WHERE storage_key IN ('.implode(',',array_fill(0,count($keys),'?')).')');$q->execute($keys);$values=[];$versions=[];foreach($q->fetchAll() as $r){$values[$r['storage_key']]=$r['payload'];$versions[$r['storage_key']]=(int)$r['version'];}$db->commit();return ['values'=>$values,'versions'=>$versions,'sourceBackend'=>'mysql'];}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}}
    $path=TT_DATA_DIR.'/operations.json';if(!is_file($path))throw new RuntimeException('Operational source unavailable.');$h=fopen($path,'rb');if(!$h||!flock($h,LOCK_SH))throw new RuntimeException('Operational source unavailable.');try{$s=mr_decode_store((string)stream_get_contents($h));if(!is_array($s['values']??null))throw new RuntimeException('Invalid operational source.');return $s;}finally{flock($h,LOCK_UN);fclose($h);}
}
function br_root(array $ops):array {
    $raw=$ops['values']['transtrade_export_v3_operational']??null;if($raw===null)throw new RuntimeException('Exports source unavailable.');$root=is_string($raw)?json_decode($raw,true,512,JSON_THROW_ON_ERROR):$raw;
    if(!is_array($root)||!is_array($root['contracts']??null)||!is_array($root['shipments']??null))throw new RuntimeException('Invalid Exports source.');return $root;
}
function br_sum(array $rows,string $field):?float {$total=0.;foreach($rows as $r){if(!isset($r[$field])||!is_numeric($r[$field]))return null;$total+=(float)$r[$field];}return round($total,6);}
function br_currency_totals(array $rows,string $field='amount'):array {$out=[];foreach($rows as $r){$c=(string)$r['currency'];$out[$c]=array_key_exists($c,$out)&&$out[$c]===null?null:(!isset($r[$field])?null:round(($out[$c]??0)+(float)$r[$field],2));}return $out;}
function br_pkr_total(array $rows,array $rates,string $field='amount'):?float {$total=0.;foreach($rows as $r){$rate=$r['currency']==='PKR'?1:($rates[$r['currency']]??null);if(!$rate||!isset($r[$field]))return null;$total+=round((float)$r[$field]*$rate,2);}return round($total,2);}
function br_internal_party(string $party):bool {return preg_match('/^(?:TTI|BRM|TG|TRANSTRADE INTERNATIONAL|TRANS GRAINS(?: DMCC| FOODSTUFF TRADING(?: L\.?L\.?C\.?)?)?|BUKSH RICE(?: MILLS?)?)$/i',trim($party))===1;}
/** Expand only the original receipt IDs already accepted by the quantity engine. */
function br_purchase_receipts(array $purchases,array $books,array $ops):array {
    $slips=[];foreach(gd_rows($ops['values'],'tt30slips')as$r)$slips[strtoupper((string)($r['entity']??'')).'|'.($r['bridgeId']??$r['id']??'')]=$r;
    $out=[];foreach($purchases as$p)foreach($p['receiptIds']as$id){[$kind,$rid]=explode('|',$id,2);$r=$kind==='tt30slips'?($slips[$p['entity'].'|'.$rid]??null):($books['purchaseSodaLiftings'][$rid]??null);if(!$r)continue;
        $out[]=['entity'=>$p['entity'],'soda'=>$p['number'],'sourceId'=>$p['sourceId'],'receiptId'=>$rid,'product'=>$p['product'],'date'=>$kind==='tt30slips'?gd_date($r['unloadingDate']??$r['arrivalDate']??$r['date']??''):gd_date($r['date']??''),'reference'=>$kind==='tt30slips'?(string)($r['truck']??$r['truckNo']??$r['vehicle']??''):(string)($r['container']??''),'source'=>$kind==='tt30slips'?'Mill receipt':'Direct lifting','quantityMT'=>round((float)($kind==='tt30slips'?($r['payableWeight']??0):($r['kg']??0))/1000,6)];
    }usort($out,static fn($a,$b)=>strcmp($a['date'].'|'.$a['soda'].'|'.$a['reference'],$b['date'].'|'.$b['soda'].'|'.$b['reference']));return $out;
}
function br_arp(array $books,array $ops,array $root,string $date,array $rates):array {
    $source=gd_sources($books,$ops,$date);$sourceBooks=tt_fi_advice_project($books,$root);
    $receivables=tt_customer_receivables($sourceBooks,$root,['TTI','BRM','TG'],$date)['rows'];
    $receivables=array_values(array_filter($receivables,static fn($r)=>!br_internal_party((string)$r['label'])));
    $bankGroups=[];foreach($source['financials']['rows'] as $r){if(!empty($r['excluded'])||($r['cashflowSection']??'')!=='banks')continue;$key=json_encode([$r['entity'],$r['currency'],$r['account'],$r['bankAccountId']?:$r['id']]);if(!isset($bankGroups[$key])){$bankGroups[$key]=$r;$bankGroups[$key]['label']=$r['bankLabel']?:$r['label'];$bankGroups[$key]['amount']=0.;}$bankGroups[$key]['amount']=$bankGroups[$key]['amount']===null||$r['amount']===null?null:round($bankGroups[$key]['amount']+$r['amount'],2);}$banks=array_values($bankGroups);
    $purchases=$source['purchaseOrders'];
    foreach($purchases as &$p){if(!$p['receivedKnown'])$p['receivedMT']=null;if(!$p['quantityKnown']){$p['contractedMinMT']=null;$p['contractedMaxMT']=null;}}unset($p);
    $fellow=br_fellow_sales($books,$source,$date);$sales=$fellow['sales'];
    foreach($sales as &$sale)if(!$sale['loadedKnown'])$sale['loadedMT']=null;unset($sale);$exports=array_values(array_filter($sales,static fn($r)=>!isset($r['exporterDealId'])));$additional=array_values(array_filter($sales,static fn($r)=>isset($r['exporterDealId'])));
    $closedSales=[];foreach($sales as $sale)if(!isset($sale['exporterDealId']))$closedSales[$sale['ref']]=$sale['closed'];
    $loading=[];$lotMap=array_column($root['shipments'],null,'id');$contracts=array_column($root['contracts'],null,'ref');
    $outsideContainers=[];
    foreach(gd_rows($ops['values'],'tt35exload') as $container){
        $id=$container['instructionId']??'';
        if(is_string($id)&&se_active($container))$outsideContainers[$id][]=$container;
    }
    foreach(['tt30ship','tt40exinstructions'] as $key)foreach(gd_rows($ops['values'],$key) as $r){
        if(!se_active($r))continue;$sid=(string)($r['_ttShipmentId']??$r['shipmentId']??'');$lot=$lotMap[$sid]??[];$contract=$contracts[$lot['contractRef']??$r['contractRef']??'']??[];
        $contractRef=(string)($lot['contractRef']??$r['contractRef']??'');$saleClosed=$closedSales[$contractRef]??false;if($saleClosed||!empty($lot['completed']))continue;
        $on=se_day($r['date']??$r['createdAt']??$lot['loadingPlan']['date']??'');if($on!==''&&$on>$date)continue;
        $completed=$key==='tt30ship'?($r['status']??'')==='Completed':!empty($r['loadingComplete']);$completion=se_day($r['completedAt']??'');if($completed&&($completion===''||$completion<=$date))continue;
        $containers=$key==='tt30ship'?(array)($r['containers']??[]):(is_string($r['id']??'')?($outsideContainers[$r['id']??'']??[]):[]);
        $kg=0.;$count=0;$unknown=false;foreach($containers as $c){$day=se_day($c['date']??$c['loadingAt']??$c['gateTime']??'');if($day===''){$unknown=true;continue;}if($day>$date)continue;$weight=(float)($key==='tt30ship'?($c['weight']??0):($c['kg']??0));if($weight>0){$kg+=$weight;$count++;}}
        $loading[]=['id'=>$key.'|'.($r['id']??''),'shipmentId'=>$sid,'entity'=>$lot['seller']??$contract['seller']??$r['entity']??'','contractRef'=>$lot['contractRef']??$r['contractRef']??'','lot'=>$lot['lotId']??'','location'=>$r['millName']??$r['locationName']??$r['mill']??'','plannedContainers'=>$r['totalContainers']??null,'loadedContainers'=>$unknown?null:$count,'loadedMT'=>$unknown?null:round($kg/1000,6),'status'=>$on===''||$unknown?'Date requires review':'Loading in progress'];
    }
    $breakdown=[];foreach(['TTI','BRM','TG'] as $e){$own=static fn($items)=>array_values(array_filter($items,static fn($r)=>$r['entity']===$e));$breakdown[]=['entity'=>$e,'banks'=>br_currency_totals($own($banks)),'bankPKR'=>br_pkr_total($own($banks),$rates),'receivables'=>br_currency_totals($own($receivables)),'receivablePKR'=>br_pkr_total($own($receivables),$rates),'purchaseCount'=>count($own($purchases)),'salesCount'=>count($own($sales))];}
    return ['date'=>$date,'rates'=>$rates,'totals'=>['banks'=>br_currency_totals($banks),'bankPKR'=>br_pkr_total($banks,$rates),'receivables'=>br_currency_totals($receivables),'receivablePKR'=>br_pkr_total($receivables,$rates),'purchaseCount'=>count($purchases),'openPurchaseCount'=>count(array_filter($purchases,static fn($r)=>!$r['closed'])),'purchasedMinMT'=>br_sum($purchases,'contractedMinMT'),'purchasedMaxMT'=>br_sum($purchases,'contractedMaxMT'),'receivedMT'=>br_sum($purchases,'receivedMT'),'purchaseBalanceMinMT'=>br_sum($purchases,'undeliveredMinMT'),'purchaseBalanceMaxMT'=>br_sum($purchases,'undeliveredMaxMT'),'exportContractedMT'=>br_sum($exports,'contractedMT'),'exportLoadedMT'=>br_sum($exports,'loadedMT'),'exportPendingMT'=>br_sum($exports,'outstandingMT'),'fellowContractedMT'=>br_sum($additional,'contractedMT'),'fellowLoadedMT'=>br_sum($additional,'loadedMT'),'fellowPendingMT'=>br_sum($additional,'outstandingMT'),'salesCount'=>count($sales),'openSalesCount'=>count(array_filter($sales,static fn($r)=>!$r['closed'])),'contractedMT'=>br_sum($sales,'contractedMT'),'loadedMT'=>br_sum($sales,'loadedMT'),'pendingMT'=>br_sum($sales,'outstandingMT'),'loadingCount'=>count($loading)],'companies'=>$breakdown,'banks'=>$banks,'purchases'=>$purchases,'purchaseReceipts'=>br_purchase_receipts($purchases,$books,$ops),'sales'=>$sales,'fellowSales'=>$fellow['rows'],'loading'=>$loading,'receivables'=>$receivables,'holds'=>array_merge($source['holds'],array_map(static fn($s)=>['message'=>$s],$source['financials']['warnings'])),'basis'=>'Group overview through the selected Karachi date. Current saved contract versions; quantities are MT. Issued final buyer invoices less allocated receipts/advances. Closed delivery commitments contribute zero remaining tonnes; historical purchased/received totals retain them. Sales include fellow-exporter SODAs. A procurement/margin SODA linked to an existing export sale is shown against that sale and not added twice. Purchases include each original SODA once; dedicated/contract buying-for allocations are shown under the relevant fellow exporter. Closed documents or loading at/above contract or within 500 kg below it complete delivery; financial balances remain separate. Company detail is a breakdown of group totals, not additional balances.'];
}

/** Compare the physical loading source with the document figures saved by Exports. */
function br_loading_documents(array $lot, array $operationValues, string $date): array
{
    $number = static function(array $row): string {
        $raw = strtoupper((string)($row['number'] ?? $row['container'] ?? $row['containerNo'] ?? ''));
        $number = preg_replace('/[^A-Z0-9]/','',$raw);
        return preg_match('/^[A-Z]{4}[0-9]{7}$/D',$number) ? substr($number,0,10).'-'.substr($number,10) : '';
    };
    $positive = static fn($value): ?float => is_numeric($value) && (float)$value>0 ? (float)$value : null;
    $dateThrough = static function($value) use ($date): bool {
        $day = substr((string)$value,0,10);
        return !mr_valid_date($day) || $day <= $date;
    };
    $containers = [];
    foreach ((array)($lot['millActuals'] ?? []) as $actual) {
        if (!is_array($actual) || !$dateThrough($actual['loadedDate'] ?? $actual['loadingDate'] ?? '')) continue;
        $id = $number($actual);
        if ($id === '') continue;
        $scale = $positive($actual['weighbridgeKg'] ?? null) ?? $positive($actual['millNetKg'] ?? null);
        $containers[$id] = ['container'=>$id,'location'=>(string)($actual['location'] ?? ''),
            'weighbridgeKg'=>$scale,'stockOutKg'=>null,
            'documentNetKg'=>$positive($actual['documentNetKg'] ?? null) ?? $positive($actual['netKg'] ?? null),
            'documentGrossKg'=>$positive($actual['grossKg'] ?? null),'inExports'=>true];
    }
    $ownWeights = [];
    $readyNative = [];
    $allNativeAllocationsReady = true;
    foreach (gd_rows($operationValues,'tt30ship') as $load) {
        if (!se_active($load) || ($load['_ttShipmentId'] ?? $load['shipmentId'] ?? '') !== $lot['id']) continue;
        $readyAllocation = [];
        $closed = ($load['status'] ?? '') === 'Completed' && $dateThrough($load['completedAt'] ?? '');
        foreach ((array)($load['containers'] ?? []) as $loaded) {
            if (!is_array($loaded) || !$dateThrough($loaded['date'] ?? '')) continue;
            $id = $number($loaded);
            if ($id === '') continue;
            $weight = $positive($loaded['weight'] ?? null);
            $ready = $loaded['loadingComplete'] ?? ($closed || (!empty($loaded['seal'])
                && !empty($loaded['truck']) && (float)($loaded['bags'] ?? 0)>0));
            if ($weight !== null && $ready === true) {
                $readyAllocation[$id] = true;
                $readyNative[$id] = true;
            }
            if (!isset($containers[$id])) $containers[$id] = ['container'=>$id,
                'location'=>(string)($load['millName'] ?? $load['mill'] ?? ''),'weighbridgeKg'=>null,
                'stockOutKg'=>null,'documentNetKg'=>null,'documentGrossKg'=>null,'inExports'=>false];
            // Each co-loading gate pass contributes once to physical stock.
            $gate = (string)($loaded['gate'] ?? '');
            $sourceKey = $gate !== '' ? $gate : (string)($load['id'] ?? '').'|'.$id;
            $ownWeights[$id][$sourceKey] = ['stockOutKg'=>$weight,
                'weighbridgeKg'=>$positive($loaded['weighbridgeKg'] ?? null) ?? $weight];
        }
        $assigned = (int)($load['totalContainers'] ?? 0);
        if ($assigned>0 && count($readyAllocation)!==$assigned) $allNativeAllocationsReady = false;
    }
    foreach ($ownWeights as $id=>$weights) {
        $containers[$id]['stockOutKg'] = br_sum($weights,'stockOutKg');
        if ($containers[$id]['weighbridgeKg'] === null) $containers[$id]['weighbridgeKg'] = br_sum($weights,'weighbridgeKg');
    }
    $bl = (array)($lot['bl'] ?? []);
    $draft = !empty($bl['draftSaved']) && $dateThrough($bl['draftSavedAt'] ?? '');
    $final = !empty($bl['finalized']) && trim((string)($bl['blNo'] ?? '')) !== ''
        && $dateThrough($bl['finalDocument']['uploadedAt'] ?? $bl['onBoardDate'] ?? '');
    $plannedContainers = (int)($lot['containers'] ?? 0);
    $nativeComplete = $plannedContainers>0 && $allNativeAllocationsReady && count($readyNative)===$plannedContainers;
    $loaded = $nativeComplete || (!empty($lot['millLoadingCompleted']) && $dateThrough($lot['loadingCompletedAt'] ?? ''));
    return ['rows'=>array_values($containers),'loadingComplete'=>$loaded,'draftSaved'=>$draft,
        'blFinalized'=>$final,'blNumber'=>$final?(string)$bl['blNo']:''];
}
