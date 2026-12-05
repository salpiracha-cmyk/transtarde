<?php
declare(strict_types=1);

function pnl_heading_kind(string $heading):string {
    foreach([
        'FREIGHT'=>'/\bfreight\b/i','TRANSPORT'=>'/\b(?:cartage|transport)\b/i',
        'CLEARING'=>'/\bclearing\b/i','HANDLING'=>'/\b(?:handling|thc|terminal)\b/i',
        'FUMIGATION'=>'/\bfumigation\b/i','PHYTO'=>'/\b(?:phyto\w*|dpp)\b/i',
        'BAGS'=>'/\b(?:bags?|packing materials)\b/i','DOCUMENTATION'=>'/\b(?:documentation|certificate)\b/i',
        'INSURANCE'=>'/\binsurance\b/i','BANK'=>'/\b(?:bank|withholding|credit.advice)\b/i',
    ] as $kind=>$pattern)if(preg_match($pattern,$heading))return $kind;
    return 'OTHER';
}

/** An unallocated contract-level PO can be used in a single-lot shipment.
 * A shared PO requires a saved lot allocation before it enters a lot subtotal.
 */
function pnl_estimate_matches(array $estimate,array $lot,array $shipments):bool {
    $id=(string)($estimate['shipmentId']??'');
    if($id!=='')return $id===$lot['id'];
    if(($estimate['sourceKind']??'')!=='BAGS')return false;
    $reference=trim((string)($estimate['shipmentRef']??''));
    if($reference==='')return false;
    if($reference===$lot['lot'])return true;
    if($reference!==$lot['contract'])return false;
    $matches=array_filter($shipments,static fn($row)=>($row['kind']??'')==='lot'&&
        ($row['contractRef']??'')===$reference&&se_active($row));
    return count($matches)===1&&reset($matches)['id']===$lot['id'];
}

function pnl_bag_bills(array $books,array $root,array $statement):array {
    $lot=$statement['shipment'];
    $date=$statement['date'];
    $entity=$lot['costEntity'];
    $orders=(array)($books['bagPurchaseOrders']??[]);
    if(!$orders)return [];
    $rows=[];
    foreach(ee_actuals($books,$entity) as $actual){
        [$collection,$id]=explode('|',$actual['key'],2);
        if(!in_array($collection,['bagSupplierBills','nonWovenBagSupplierBills'],true)||
           $actual['date']>$date||$actual['currency']!=='PKR')continue;
        $bill=$books[$collection][$id];
        $order=$orders[$bill['poNo']??'']??null;
        if(!$order||($order['entity']??'TTI')!==$entity)continue;
        $estimate=[
            'sourceKind'=>'BAGS','shipmentId'=>$order['shipmentId']??'',
            'shipmentRef'=>($order['contractRef']??'')?:($order['shipmentRef']??'')
        ];
        if(!pnl_estimate_matches($estimate,$lot,(array)($root['shipments']??[])))continue;
        $posted=true;
        foreach($actual['journalIds'] as $postId)if(($books['journals'][$postId]['date']??'9999-12-31')>$date)$posted=false;
        if(!$posted)continue;
        $rows[]=$actual;
    }
    return $rows;
}

function pnl_source(array $statement,array $books,array $root,array $values):array {
    require_once __DIR__.'/fellow_exporter_exposure.php';
    require_once __DIR__.'/expense_estimates_core.php';
    $lot=$statement['shipment'];$date=$statement['date'];$rows=[];$knownKinds=[];$seen=[];
    $add=static function(array $r,string $key,string $kind,bool $expense,bool $pending)use(&$rows,&$seen,&$knownKinds):void{
        $n=($seen[$key]??0)+1;$seen[$key]=$n;
        $id='SOURCE-'.substr(hash('sha256',$key.'|'.$n),0,24);
        $sign=($r['pkr']??$r['usd']??($expense?-1:1))<0?-1:1;
        $row=['id'=>$id,'heading'=>$r['label'],'kind'=>$kind,'sign'=>$sign,
            'pkr'=>$r['pkr']===null?null:abs($r['pkr']),'usd'=>$r['usd']===null?null:abs($r['usd']),
            'status'=>$pending||$r['pkr']===null?'REVIEW':'CHECKED','source'=>$r['source']??'','basis'=>$r['basis']??''];
        $row['stamp']=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));$rows[]=$row;
        if($expense)$knownKinds[$kind]=true;
    };
    // This defaults only the editable working. The underlying report and books remain as recorded.
    $defaultGoods=null;
    if($statement['includeGoods']&&$statement['goods']===null){
        $basis=fe_exposure_rows($books,$root,$values,$lot['costEntity'],$date);
        $prefix='Rice payable · '.$lot['lot'];
        $goods=array_values(array_filter($basis,static fn($r)=>$r['label']===$prefix||
            str_starts_with($r['label'],$prefix.' · ')||($r['shipmentId']??'')===$lot['id']&&isset($r['nativeRiceCost'])));
        if($goods&&!array_filter($goods,static fn($r)=>$r['amount']===null)){
            $value=array_sum(array_map(static fn($r)=>isset($r['nativeRiceCost'])?-$r['nativeRiceCost']:$r['amount'],$goods));
            $estimated=(bool)array_filter($goods,static fn($r)=>$r['nativeRiceCostIsEstimate']??true);
            $defaultGoods=['amount'=>$value,'source'=>implode(', ',array_unique(array_column($goods,'reference'))),
                'basis'=>$estimated?'Saved supplier rice estimate':'Verified supplier bill'];
        }
    }
    foreach(array_slice($statement['rows'],0,-1) as $r){
        $goods=$r['label']==='Cost of goods';
        if($goods&&$defaultGoods)$r=array_replace($r,['pkr'=>$defaultGoods['amount'],'source'=>$defaultGoods['source'],'basis'=>$defaultGoods['basis']]);
        $expense=$goods||($r['section']??'')==='EXPENSE'||pnl_heading_kind($r['label'])==='BANK'||($r['pkr']??0)<0;
        $kind=$goods?'GOODS':pnl_heading_kind(($r['kind']??'').' '.$r['label']);
        $add($r,'report|'.$kind.'|'.$r['source'].'|'.$r['label'],$kind,$expense,
            str_contains(strtolower($r['basis']),'estimate')||str_contains(strtolower($r['basis']),'review'));
    }
    $bagRows=array_filter($statement['rows'],static fn($r)=>($r['section']??'')==='EXPENSE'&&pnl_heading_kind($r['label'])==='BAGS');
    foreach(pnl_bag_bills($books,$root,$statement) as $bill){
        $duplicate=false;
        foreach($bagRows as $row)if(array_intersect($bill['journalIds'],preg_split('/,\s*/',$row['source'])))$duplicate=true;
        if($duplicate)continue;
        $checkGoods=$statement['goods']!==null;
        $basis=$checkGoods?'Review whether this packing bill is already in goods cost.':'Posted bag bill before tax';
        $caption='Bags and packing · '.$bill['supplier'].' · '.$bill['reference'];
        $amount=$checkGoods?null:-round($bill['unitRate']*$bill['quantity'],2);
        $add(['label'=>$caption,'pkr'=>$amount,'usd'=>null,'source'=>implode(', ',$bill['journalIds']),'basis'=>$basis],
            'bag-bill|'.$bill['key'],'BAGS',true,$checkGoods);
    }
    $estimates=ee_cashflow(shipment_estimates_source(['rows'=>[],'warnings'=>[]],$books,$root,$values,$date),$books,$date);
    foreach($estimates['rows'] as $r){
        if(!in_array($r['entity'],[$lot['costEntity'],$lot['seller']],true)||!pnl_estimate_matches($r,$lot,(array)($root['shipments']??[])))continue;
        $kind=($r['expenseKind']??'')?:pnl_heading_kind($r['label']);
        $kind=pnl_heading_kind(str_replace('_',' ',$kind).' '.$r['label']);
        // A manually entered estimate needs a coverage check against an existing posted category.
        $overlap=!empty($r['excluded'])||($r['sourceKind']??'')==='MANUAL'&&isset($knownKinds[$kind]);
        $rate=$r['currency']==='PKR'?1:($statement['rates'][$r['currency']]??null);
        $amount=$r['amount'];
        $add(['label'=>$r['label'],'pkr'=>$amount===null||$overlap||!$rate?null:$amount*$rate,'usd'=>$r['currency']==='USD'?$amount:null,
            'source'=>$r['sourceKey']??$r['id'],'basis'=>$overlap?'Check coverage against the posted expense before entering an amount.':($r['reason']?:($r['rateSource']??$r['basis']))],
            'estimate|'.$r['id'],$kind,true,true);
    }
    $required=['FREIGHT'=>'Ocean freight','TRANSPORT'=>'Transport / cartage','CLEARING'=>'Clearing',
        'HANDLING'=>'Port and terminal handling','FUMIGATION'=>'Fumigation','PHYTO'=>'Phytosanitary certificate',
        'BAGS'=>'Bags and packing','DOCUMENTATION'=>'Documentation and certificates'];
    if(($lot['incoterm']??'')==='CIF')$required['INSURANCE']='Insurance';
    foreach($required as $kind=>$heading)if(!isset($knownKinds[$kind])){
        $add(['label'=>$heading,'pkr'=>null,'usd'=>null,'source'=>'','basis'=>'Linked bill or amount required.'],'missing|'.$kind,$kind,true,true);
    }
    $id=hash('sha256',implode('|',[$lot['costEntity'],$lot['id'],(int)$statement['includeGoods'],$statement['costingId']]));
    $fingerprint=hash('sha256',json_encode([$rows,$statement['holds'],$lot['quantityMT']],JSON_THROW_ON_ERROR));
    return compact('id','date','fingerprint','rows');
}

function pnl_validate_rows(array $source,array $input):array {
    if(!array_is_list($input)||count($input)>400)throw new DomainException('Choose up to 400 report lines.');
    $originals=array_column($source['rows'],null,'id');$rows=[];
    foreach($input as $line){
        if(!is_array($line))throw new DomainException('Invalid P&L line.');
        $id=gm_text($line['id']??'',80);$original=$originals[$id]??null;
        if(isset($rows[$id])||!$original&&!preg_match('/^MANUAL-[A-Za-z0-9-]{8,64}$/D',$id))throw new DomainException('Invalid or repeated P&L line.');
        $heading=gm_text($line['heading']??'',220);if($heading==='')throw new DomainException('Enter a heading for each line.');
        $sign=dt_enum((string)($line['sign']??''),['1','-1'],'amount sign');
        $status=dt_enum($line['status']??'',['REVIEW','CHECKED','OMIT'],'working status');
        $pkr=$line['pkr']??null;$usd=$line['usd']??null;
        $pkr=$pkr===null||$pkr===''?null:round(gm_number($pkr,'PKR amount'),2);
        $usd=$usd===null||$usd===''?null:round(gm_number($usd,'USD amount'),2);
        if($status==='CHECKED'&&$pkr===null)throw new DomainException('Enter the PKR amount or mark the line for review.');
        $rows[$id]=['id'=>$id,'heading'=>$heading,'sign'=>(int)$sign,'pkr'=>$pkr,'usd'=>$usd,'status'=>$status,
            'kind'=>$original['kind']??'MANUAL','source'=>$original['source']??'','basis'=>$original['basis']??'Entered in working',
            'original'=>$original];
    }
    if(array_diff_key($originals,$rows))throw new DomainException('Include every source line and mark inapplicable lines explicitly.');
    return array_values($rows);
}

/** Separate working store with an atomic replacement under its own lock. */
function pnl_saved(string $file,array $source,?array $input,array $user):?array {
    if($input===null)return is_file($file)?(pnl_read($file)[$source['id']]??null):null;
    $rows=pnl_validate_rows($source,(array)($input['rows']??[]));
    if(!hash_equals($source['fingerprint'],(string)($input['fingerprint']??'')))throw new UnexpectedValueException('Shipment figures changed. Refresh and review the updated sources.');
    $lock=fopen($file.'.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('P&L working is unavailable.');
    try{
        $records=is_file($file)?pnl_read($file):[];$old=$records[$source['id']]??null;
        if($old&&$old['fingerprint']===$source['fingerprint']&&$old['rows']===$rows)return $old;
        $version=(int)($old['version']??0);
        if((string)$version!==(string)($input['version']??''))throw new UnexpectedValueException('Another user saved this working. Refresh before saving.');
        $saved=['version'=>$version+1,'date'=>$source['date'],'fingerprint'=>$source['fingerprint'],'rows'=>$rows,
            'savedBy'=>$user['full_name']??$user['username']??'','savedAt'=>gmdate('c')];
        $records[$source['id']]=$saved;
        $temp=tempnam(dirname($file),'.pnl-');if($temp===false)throw new RuntimeException('P&L working could not be staged.');
        try{
            $data=json_encode($records,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
            if(file_put_contents($temp,$data)!==strlen($data)||!rename($temp,$file))throw new RuntimeException('P&L working could not be saved.');
        }finally{if(is_file($temp))unlink($temp);}
        return $saved;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

function pnl_read(string $file):array {
    $contents=file_get_contents($file);
    if($contents===false)throw new RuntimeException('P&L working could not be read.');
    $data=json_decode($contents,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new RuntimeException('P&L working is invalid.');
    return $data;
}
