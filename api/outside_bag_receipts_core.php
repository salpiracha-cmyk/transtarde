<?php
declare(strict_types=1);

require_once __DIR__.'/bag_inventory_core.php';
require_once __DIR__.'/shipment_estimates_core.php';

const OBR_KEYS=['tt35exload','tt40exinstructions'];

function obr_company(array $shipment,array $contract):string {
    $seller=$shipment['seller']??$contract['seller']??'';
    return $seller==='TG'?($shipment['customs']['exporter']??$contract['customsExporter']??''):$seller;
}

function obr_packing_kg(string $label):?float {
    if(!preg_match('/^\s*(\d+(?:\.\d+)?)\s*(kg|kgs|kilograms?|lb|lbs|pounds?)\b/i',$label,$m))return null;
    return bti_packing_kg($m[1].' '.$m[2]);
}

function obr_external_sites(array $plan):array {
    $sites=[];
    foreach((array)($plan['allocations']??[]) as $row){
        $name=(string)($row['name']??'');
        if($name!==''&&preg_match('/external|ex[ -]?mill/i',(string)($row['type']??'')))$sites[se_key($name)]=$name;
    }
    return $sites;
}

/** An accepted loading is dated evidence of the bags already used at the delivery mill. */
function obr_loading(array $raw,array $lot,array $contract,array $sites,string $entity,string $day):?array {
    if(!se_active($raw)||!empty($raw['partial'])||!empty($raw['_ttPartialActual'])||!empty($raw['_planned'])||
        !empty($raw['looseBulk'])||!empty($raw['_bagsSource']))return null;
    $number=strtoupper(preg_replace('/[^A-Z0-9]/i','',(string)($raw['number']??$raw['container']??$raw['containerNo']??'')));
    $bags=bti_count($raw['bags']??null)??0;
    $date=se_day($raw['loadingDate']??$raw['loadedDate']??$raw['date']??'')?:$day;
    $location=(string)($raw['location']??$raw['mill']??'');
    if($location===''&&count($sites)===1&&count((array)($lot['loadingPlan']['allocations']??[]))===1)$location=(string)reset($sites);
    $mill=se_key($location);
    if(!preg_match('/^[A-Z]{4}\d{7}$/D',$number)||(!$bags&&empty($raw['confirmedBL']))||$date===''||$mill===''||
        preg_match('/^(?:tti(?:rice)?mills?|transtrade(?:international)?ricemills?)/',$mill))return null;
    if(!isset($sites[$mill])&&empty($raw['outsideDealId'])&&empty($raw['nativeOutside'])&&
        !str_starts_with((string)($raw['contributionId']??''),'EX|'))return null;
    $packIndex=$raw['packIndex']??(count((array)($contract['packings']??[]))===1?0:null);
    $packing=$packIndex!==null?($contract['packings'][$packIndex]??[]):[];
    $brand=trim((string)($raw['brand']??''))?:trim((string)($packing['brand']??''));
    $kg=obr_packing_kg((string)($raw['packing']??''))??obr_packing_kg((string)($packing['size']??'').' '.($contract['packingUnit']??'KG'));
    if($brand===''||$kg===null)return null;
    return ['entity'=>$entity,'contract'=>$lot['contractRef'],'shipmentId'=>$lot['id'],'container'=>$number,
        'mill'=>$location,'millKey'=>$mill,'brand'=>se_key($brand),'packingKg'=>$kg,'date'=>$date,'bags'=>$bags];
}

/** Collate the original issued PO and current delivery handoff. A container is
 * assigned only when its company, sales contract, mill, brand and packing select one line. */
function obr_receipts(array $values):array {
    $root=se_rows($values,'transtrade_export_v3_operational');
    $contracts=array_column((array)($root['contracts']??[]),null,'ref');
    $shipments=(array)($root['shipments']??[]);$orders=[];$companies=[];$millHandoffs=[];$lotsPerContract=[];
    foreach($shipments as $lot){
        if(($lot['kind']??'')!=='lot'||!se_active($lot))continue;
        $ref=$lot['contractRef']??'';$entity=obr_company($lot,$contracts[$ref]??[]);
        if($ref!==''&&in_array($entity,['TTI','BRM'],true)){
            $companies[$ref][$entity]=true;
            if(!empty($lot['id']))$lotsPerContract[$entity.'|'.$ref][(string)$lot['id']]=true;
        }
    }
    foreach(se_rows($values,'tt30bags') as $order){
        if(($order['_ttBridge']??'')!=='exports'||empty($order['poNo'])||!se_active($order))continue;
        $name=(string)($order['mill']??$order['millName']??'');
        if($name==='')continue;
        $key=implode('|',[$order['poNo'],bqa_mill_line_key($order),$order['contractRef']??'',se_key((string)($order['supplier']??''))]);
        $millHandoffs[$key][se_key($name)]=$name;
    }
    foreach($shipments as $shipment){
        if(!se_active($shipment)||empty($shipment['contractRef']))continue;
        $ref=$shipment['contractRef'];$entity=obr_company($shipment,$contracts[$ref]??[]);
        if($entity===''&&count($companies[$ref]??[])===1)$entity=array_key_first($companies[$ref]);
        if(!in_array($entity,['TTI','BRM'],true))continue;
        foreach((array)($shipment['bagOrders']??[]) as $po){
            if(!se_active($po)||empty($po['poNo'])||empty($po['supplier']))continue;
            $date=se_day($po['originalIssuedAt']??$po['issuedAt']??'');
            if($date==='')continue;
            foreach(array_values((array)($po['lines']??[])) as $i=>$line){
                $brand=se_key((string)($line['brand']??''));
                $kg=obr_packing_kg((string)($line['size']??'').' '.($line['unit']??'KG'));
                if($brand===''||$kg===null)continue;
                $key=$po['poNo'].'|L'.($i+1);
                // The issued PO is authoritative. Older orders may only carry the destination in their Mill handoff.
                $site=se_key((string)($po['deliverTo']??''));
                $handoff=$millHandoffs[implode('|',[$key,$ref,se_key((string)$po['supplier'])])]??[];
                if(in_array($site,['','tobeadvisedlater'],true)&&count($handoff)===1)$site=array_key_first($handoff);
                $identity=implode('|',[$entity,$ref,$site,$brand,$kg]);
                $orders[$identity][$key]=$date;
            }
        }
    }
    $instructions=array_column(se_rows($values,'tt40exinstructions'),null,'id');$external=[];
    foreach(se_rows($values,'tt35exload') as $raw){
        $instruction=$instructions[$raw['instructionId']??'']??[];
        $sid=($raw['shipmentId']??'')?:($instruction['shipmentId']??$instruction['_ttShipmentId']??'');
        if($sid===''||($instruction['_ttBridge']??'')!=='exports'||!se_active($instruction)||
            (empty($raw['serverPosted'])&&((float)($raw['kg']??0)<=0||empty($raw['seal'])||empty($raw['truck']))))continue;
        $external[$sid][]=$raw+['location'=>$instruction['mill']??'','brand'=>$instruction['brand']??'',
            'packing'=>$instruction['packing']??'','nativeOutside'=>true,'instructionEntity'=>$instruction['entity']??'',
            'instructionContract'=>$instruction['contractRef']??''];
    }
    $grouped=[];$warnings=[];$loadings=[];$lotPlans=[];
    foreach($shipments as $lot){
        if(($lot['kind']??'')!=='lot'||!se_active($lot)||empty($lot['id']))continue;
        $contract=$contracts[$lot['contractRef']??'']??[];
        if(!$contract)continue;
        $entity=obr_company($lot,$contract);
        if(!in_array($entity,['TTI','BRM'],true))continue;
        $sites=obr_external_sites((array)($lot['loadingPlan']??[]));
        $lotPlans[$entity.'|'.$lot['id']]=[
            'expected'=>max(0,(int)($lot['containers']??0)),
            'uniqueLot'=>count($lotsPerContract[$entity.'|'.$lot['contractRef']]??[])===1,
            'uniqueSite'=>count((array)($lot['loadingPlan']['allocations']??[]))===1,
            'confirmed'=>!empty($lot['completed'])||!empty($lot['millLoadingCompleted'])
        ];
        $rows=(array)($lot['millActuals']??[]);
        foreach($external[$lot['id']]??[] as $raw){
            if(($raw['instructionEntity']!==''&&$raw['instructionEntity']!==$entity)||
                ($raw['instructionContract']!==''&&$raw['instructionContract']!==$lot['contractRef']))continue;
            $rows[]=$raw;
        }
        $bl=$lot['bl']??[];$blDate=se_day($bl['savedAt']??$bl['date']??$lot['commercial']['date']??'');
        if(!empty($bl['draftSaved'])||!empty($bl['finalized'])){
            foreach((array)($bl['containers']??$bl['rows']??[]) as $row)if(is_array($row))$rows[]=$row+['confirmedBL'=>true];
        }
        foreach($rows as $raw)if(is_array($raw)){
            $loading=obr_loading($raw,$lot,$contract,$sites,$entity,$blDate);
            if(!$loading)continue;
            $id=$entity.'|'.$lot['id'].'|'.$loading['container'];
            $loadings[$id]=$loading;
            $identity=implode('|',[$entity,$loading['contract'],$loading['millKey'],$loading['brand'],$loading['packingKg']]);
            $candidates=array_filter($orders[$identity]??[],static fn($issued)=>$issued<=$loading['date']);
            if(count($candidates)!==1){
                if(empty($lot['completed']))$warnings[$id]='Review bag PO for';
                continue;
            }
            $key=array_key_first($candidates);
            if($loading['bags']>0)unset($grouped[$id][$key.'|0']);
            elseif(array_filter($grouped[$id]??[],static fn($r)=>$r['key']===$key&&$r['bags']>0))continue;
            $grouped[$id][$key.'|'.$loading['bags']]??=['key'=>$key]+$loading;
        }
    }
    $receipts=[];$byLot=[];
    foreach($grouped as $id=>$matches){
        if(count($matches)!==1){$warnings[$id]='Review conflicting outside-mill bag counts or PO lines for';continue;}
        $receipt=reset($matches);
        unset($warnings[$id]);
        $receipts[$receipt['entity']][$receipt['key']][]=$receipt;
        $byLot[$receipt['entity'].'|'.$receipt['shipmentId']][$receipt['key']][]=$receipt;
    }
    foreach($byLot as $id=>$ordersForLot){
        $plan=$lotPlans[$id];
        if(!$plan['uniqueLot']||!$plan['uniqueSite']||count($ordersForLot)!==1)continue;
        $rows=reset($ordersForLot);
        $count=count($rows);
        if($plan['expected']>0?$count!==$plan['expected']:!$plan['confirmed'])continue;
        $key=array_key_first($ordersForLot);
        $entity=$rows[0]['entity'];
        $completedOn=max(array_column($rows,'date'));
        foreach($receipts[$entity][$key] as &$receipt){
            if($receipt['shipmentId']!==$rows[0]['shipmentId']||$receipt['date']!==$completedOn)continue;
            $receipt['confirmsOrderedQuantity']=true;
            break;
        }
        unset($receipt);
    }
    $byEntity=[];$review=[];
    foreach($warnings as $id=>$warning){
        $loading=$loadings[$id];
        $key=$loading['entity'].'|'.$loading['contract'].'|'.$loading['millKey'].'|'.$warning;
        $review[$key]??=['entity'=>$loading['entity'],'contract'=>$loading['contract'],'mill'=>$loading['mill'],'containers'=>[],'warning'=>$warning];
        $review[$key]['containers'][]=$loading['container'];
    }
    foreach($review as $row)$byEntity[$row['entity']][]=$row['warning'].' '.$row['contract'].' · '.$row['mill'].' · '.count($row['containers']).' container(s).';
    return ['receipts'=>$receipts,'warnings'=>array_merge([], ...array_values($byEntity)),'warningsByEntity'=>$byEntity];
}

function obr_count(array $rows,string $to):int {
    return array_sum(array_column(array_filter($rows,static fn($r)=>$r['date']<=$to),'bags'));
}

/** A completed single-lot, single-mill PO can be accepted in full for Accounts.
 * Remain on counted loading for partial or split delivery. No physical stock is created.
 */
function obr_entitlement(array $rows,string $to,int $ordered):int {
    foreach($rows as $row)if($row['date']<=$to&&!empty($row['confirmsOrderedQuantity']))return $ordered;
    return min($ordered,obr_count($rows,$to));
}
