<?php
declare(strict_types=1);

require_once __DIR__.'/bag_inventory_core.php';
require_once __DIR__.'/shipment_estimates_core.php';

const OBR_KEYS=['tt35exload','tt40exinstructions'];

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
    $bags=bti_count($raw['bags']??null);
    $date=se_day($raw['loadingDate']??$raw['loadedDate']??$raw['date']??'')?:$day;
    $location=(string)($raw['location']??$raw['mill']??'');
    if($location===''&&count($sites)===1&&count((array)($lot['loadingPlan']['allocations']??[]))===1)$location=(string)reset($sites);
    $mill=se_key($location);
    if(!preg_match('/^[A-Z]{4}\d{7}$/D',$number)||!$bags||$date===''||$mill===''||
        preg_match('/^(?:tti(?:rice)?mills?|transtrade(?:international)?(?:ricemills?)?)$/',$mill))return null;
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
    $orders=[];$dates=[];$poSources=bti_po_sources($root);
    foreach((array)($root['shipments']??[]) as $shipment){
        if(!se_active($shipment))continue;
        foreach((array)($shipment['bagOrders']??[]) as $po)if(se_active($po)&&!empty($po['poNo'])){
            $date=se_day($po['originalIssuedAt']??$po['issuedAt']??'');
            if($date!=='')$dates[$po['poNo']]=$date;
        }
    }
    $orderValues=$values;
    $orderValues['transtrade_export_v3_operational']=$root;
    foreach(bti_bag_order_catalog($orderValues) as $order){
        if(($order['_ttBridge']??'')!=='exports'||empty($order['poNo'])||!se_active($order))continue;
        $line=bqa_mill_line_key($order);
        $site=(string)($order['mill']??$order['millName']??'');
        if($line===''||str_ends_with($line,'-MASTER')||$site==='')continue;
        $key=$order['poNo'].'|'.$line;
        $sources=array_values(array_filter($poSources[$key]??[],static fn($src)=>
            se_key($src['supplier'])===se_key((string)($order['supplier']??''))&&
            ($order['contractRef']??$src['contractRef'])===$src['contractRef']));
        if(count($sources)!==1||!isset($dates[$order['poNo']]))continue;
        $source=$sources[0];
        $kg=obr_packing_kg($source['packingSize']);
        if($kg===null||$source['brand']===''||!in_array($source['entity'],['TTI','BRM'],true)||
            ($order['entity']??$source['entity'])!==$source['entity'])continue;
        $identity=implode('|',[$source['entity'],$source['contractRef'],se_key($site),se_key($source['brand']),$kg]);
        $orders[$identity][$key]=$dates[$order['poNo']];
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
    $grouped=[];$warnings=[];
    foreach((array)($root['shipments']??[]) as $lot){
        if(($lot['kind']??'')!=='lot'||!se_active($lot)||empty($lot['id']))continue;
        $contract=$contracts[$lot['contractRef']??'']??[];
        if(!$contract)continue;
        $seller=$lot['seller']??$contract['seller']??'';
        $entity=$seller==='TG'?($lot['customs']['exporter']??$contract['customsExporter']??''):$seller;
        if(!in_array($entity,['TTI','BRM'],true))continue;
        $sites=obr_external_sites((array)($lot['loadingPlan']??[]));
        $rows=(array)($lot['millActuals']??[]);
        foreach($external[$lot['id']]??[] as $raw){
            if(($raw['instructionEntity']!==''&&$raw['instructionEntity']!==$entity)||
                ($raw['instructionContract']!==''&&$raw['instructionContract']!==$lot['contractRef']))continue;
            $rows[]=$raw;
        }
        $bl=$lot['bl']??[];$blDate=se_day($bl['savedAt']??$bl['date']??$lot['commercial']['date']??'');
        if(!empty($bl['draftSaved'])||!empty($bl['finalized']))array_push($rows,...(array)($bl['containers']??$bl['rows']??[]));
        foreach($rows as $raw)if(is_array($raw)){
            $loading=obr_loading($raw,$lot,$contract,$sites,$entity,$blDate);
            if(!$loading)continue;
            $id=$entity.'|'.$lot['id'].'|'.$loading['container'];
            $identity=implode('|',[$entity,$loading['contract'],$loading['millKey'],$loading['brand'],$loading['packingKg']]);
            $candidates=array_filter($orders[$identity]??[],static fn($issued)=>$issued<=$loading['date']);
            if(count($candidates)!==1){
                $warnings[$id]='Review bag PO for '.$loading['contract'].' · '.$loading['mill'].' · '.$loading['container'].'.';
                continue;
            }
            $key=array_key_first($candidates);
            $grouped[$id][$key.'|'.$loading['bags']]=['key'=>$key]+$loading;
        }
    }
    $receipts=[];
    foreach($grouped as $id=>$matches){
        if(count($matches)!==1){$warnings[$id]='Conflicting outside-mill bag counts or PO lines for '.strrchr($id,'|').'.';continue;}
        $receipt=reset($matches);
        unset($warnings[$id]);
        $receipts[$receipt['entity']][$receipt['key']][]=$receipt;
    }
    $byEntity=[];
    foreach($warnings as $id=>$warning)$byEntity[explode('|',$id,2)[0]][]=$warning;
    return ['receipts'=>$receipts,'warnings'=>array_values($warnings),'warningsByEntity'=>$byEntity];
}

function obr_count(array $rows,string $to):int {
    return array_sum(array_column(array_filter($rows,static fn($r)=>$r['date']<=$to),'bags'));
}
