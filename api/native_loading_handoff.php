<?php
declare(strict_types=1);

function nlh_request(array $body, string $key, string $module): ?string {
    if (!array_key_exists('nativeLoadingId',$body)) return null;
    $id=$body['nativeLoadingId'];
    if ($key!=='transtrade_export_v3_operational'||$module!=='Milling'||!is_string($id)||!preg_match('/^[1-9][0-9]*$/D',$id)) {
        throw new InvalidArgumentException('Select a saved Milling loading instruction.');
    }
    return $id;
}

/** Publish one selected loading from its committed physical rows. */
function nlh_project(array $user, string $id, array $values): array {
    $key='transtrade_export_v3_operational';
    $current=$values[$key]??'{}';
    $root=os_root($values);
    $sources=array_values(array_filter(json_decode($values['tt30ship']??'[]',true,512,JSON_THROW_ON_ERROR),static fn($row)=>(string)($row['id']??'')===$id));
    $source=$sources[0]??[];
    if(count($sources)!==1||($source['_ttBridge']??'')!=='exports'||!operations_icon_write($user,'Mill','export')||!os_scope($user,$source,$root,true,true)){
        throw new DomainException('Open an assigned Milling loading instruction to sync its containers.');
    }
    $shipmentId=(string)($source['_ttShipmentId']??$source['shipmentId']??'');
    $lotRef=(string)($source['_ttLotId']??$source['ref']??'');
    $contractRef=(string)($source['contractRef']??'');
    $matches=[];
    foreach($root['shipments']??[] as $index=>$lot){
        if(($lot['kind']??'')==='lot'&&($lot['contractRef']??'')===$contractRef&&($lot['lotId']??'')===$lotRef&&($shipmentId===''||($lot['id']??'')===$shipmentId))$matches[]=$index;
    }
    $contract=os_contract($root,$contractRef);
    if(!$contract||count($matches)!==1||empty($source['containers']))throw new DomainException('The original contract, lot and saved containers are required.');
    $index=$matches[0];$lot=$root['shipments'][$index];
    if(!empty($lot['completed'])||!empty($lot['cancelled'])||!empty($lot['loadingPlan']['outsideDirect']))throw new DomainException('The Exports lot is closed or uses a separate loading workflow.');
    $mill=(string)($source['millName']??$source['mill']??'TTI Rice Mills');
    $brand=(string)($source['brand']??'');
    $packingFor=static fn($allocation)=>$contract['packings'][(int)($allocation['packIndex']??0)]??[];
    $allocations=$lot['loadingPlan']['allocations']??[];
    $matching=array_filter($allocations,static fn($allocation)=>
        os_location_name((string)($allocation['name']??'TTI Rice Mills'))===os_location_name($mill)&&
        strcasecmp((string)($packingFor($allocation)['brand']??'UNNAMED BRAND'),$brand)===0&&
        (!preg_match('/external|ex-mill/i',(string)($allocation['type']??''))||preg_match('/transtrade|tti rice/i',$mill)));
    $allocationIndex=$source['_ttBridgeIndex']??null;
    $allocation=$allocationIndex!==null?($matching[$allocationIndex]??null):(count($matching)===1?reset($matching):null);
    if(!$allocation)throw new DomainException('The saved container loading must match its allocated mill and packing.');
    $packing=$packingFor($allocation);$unit=(string)($contract['packingUnit']??'KG');
    $corn=os_corn($contract);$oldActuals=$lot['millActuals']??[];$actuals=[];
    foreach($oldActuals as $row){
        $number=operations_mill_actual_key($row);
        if(isset($actuals[$number]))throw new DomainException('Duplicate container records in Exports require review.');
        $actuals[$number]=$row;
    }
    $seen=[];
    foreach($source['containers'] as $container){
        $number=(string)($container['container']??'');$identity=operations_mill_actual_key(['number'=>$number]);
        if($number===''||isset($seen[$identity]))throw new DomainException('The saved loading has a missing or repeated container number.');
        $seen[$identity]=true;
        $seal=strtoupper(trim((string)($container['seal']??'')));
        $gate=(string)($container['gate']??'');
        $partPrefix=implode('|',['TTI',$shipmentId,$number,$brand,'']);
        $partId=$partPrefix.$gate;
        $old=$actuals[$identity]??[];
        $parts=$old?os_actual_contributions($old):[];
        $owned=false;$other=false;$nextParts=[];
        $bags=(int)($container['bags']??0);$kg=(float)($container['weight']??0);
        $tare=$corn?(float)($container['packingKg']??0):$bags*(float)($packing['tare']??0)/1000+
            (!empty($packing['masterBag']['enabled'])?(float)($packing['masterBag']['qty']??0)*(float)($packing['masterBag']['tare']??0)/1000:0);
        $contribution=['id'=>$partId,'location'=>$mill,'brand'=>$brand,'packing'=>(($packing['size']??'').' '.$unit),'bags'=>$bags,'netKg'=>$kg,'millNetKg'=>$kg,'tareKg'=>$tare,
            'grossKg'=>$corn?(float)($container['cargoGrossKg']??$kg):$kg+$tare,'weightBasis'=>$container['weightBasis']??'','weighbridgeKg'=>$container['weighbridgeKg']??null,
            'silicaKg'=>(float)($container['silicaKg']??0),'kraftKg'=>(float)($container['kraftKg']??0),'truck'=>(string)($container['truck']??''),'gatePass'=>$gate,'loadedDate'=>(string)($container['date']??'')];
        foreach($parts as $part){
            $pid=(string)($part['id']??'');
            $sameLocation=os_location_name((string)($part['location']??$mill))===os_location_name($mill);
            $legacyDraft=$pid==='legacy'&&($old['source']??'')==='Milling'&&$sameLocation&&
                empty($part['bags'])&&isset($part['millNetKg'])&&(float)$part['millNetKg']===0.0;
            if($legacyDraft||($sameLocation&&($pid===$partId||($gate!==''&&$pid===$partPrefix)))){
                if(!$owned)$nextParts[]=array_replace($part,$contribution);
                $owned=true;
            }else{
                if($pid===$partId)throw new DomainException('A saved container belongs to another loading at this mill. Review the Exports lot.');
                $other=true;$nextParts[]=$part;
            }
        }
        if(!$owned)$nextParts[]=$contribution;
        $oldSeal=strtoupper(trim((string)($old['seal']??'')));
        if($seal!==''&&$oldSeal!==''&&$oldSeal!==$seal&&(!$owned||$other))throw new DomainException('A container seal conflicts with another saved loading. Review the Exports lot.');
        $plannedKg=(float)($allocation['weightPer']??0)*1000;
        $lotContainers=(int)($lot['containers']??0);
        $documentKg=$corn?$kg:($plannedKg>0?$plannedKg:($lotContainers>0?(float)($lot['plannedQty']??0)*1000/$lotContainers:$kg));
        if($other&&!$corn&&isset($old['documentNetKg']))$documentKg=$old['documentNetKg'];
        $actuals[$identity]=os_actual_totals(array_replace($old,['number'=>$old['number']??$number,'seal'=>$seal!==''?$seal:$oldSeal,'packSize'=>$old['packSize']??(float)($packing['size']??0),'unit'=>$old['unit']??$unit,
            'netKg'=>$documentKg,'documentNetKg'=>$documentKg,'shipmentId'=>$lot['id'],'contractRef'=>$contractRef,'lotRef'=>$lotRef,'source'=>$old['source']??'Milling']),$nextParts,$corn);
    }
    if((int)($lot['containers']??0)>0&&count($actuals)>(int)$lot['containers'])throw new DomainException('The saved containers exceed the lot allocation.');
    $receipt=['shipmentId'=>$id,'containers'=>count($seen)];
    $next=array_values($actuals);
    if(operations_same_value($oldActuals,$next))return [$current,$receipt];
    $root['shipments'][$index]['millActuals']=$next;
    $event='MILL-'.bin2hex(random_bytes(12));$at=gmdate('c');$actor=(string)($user['full_name']??$user['username']??'Mill User');$actorId=(int)($user['id']??0);
    $root['alerts'][]=['id'=>$event,'area'=>'MILL ACTUALS','contractRef'=>$contractRef,'shipmentId'=>$lot['id'],'kind'=>'Mill Update','message'=>'Milling loading details updated.',
        'createdAt'=>$at,'createdBy'=>$actor,'userId'=>$actorId,'seen'=>false,'source'=>'Server'];
    $root['audits'][]=['id'=>$event,'area'=>'MILL ACTUALS','action'=>'Loading details updated','detail'=>$contractRef,'shipmentId'=>$lot['id'],'at'=>$at,
        'by'=>$actor,'userId'=>$actorId,'source'=>'Server'];
    return [json_encode($root,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$receipt];
}
