<?php
declare(strict_types=1);

/** Validate the physical transfer before either stock or its labour source is written. */
function pt_prepare(array $values,array $row,?array $before,array $accepted,string $now):array{
    if($before){if($row!=$before)throw new DomainException('Saved Paltai transfers cannot be rewritten. Review the original movement.');return $before;}
    $version=$row['paltaiVersion']??0;
    if(!in_array($version,[1,2],true)||!in_array($row['entity']??'', ['TTI','BRM'],true)||trim((string)($row['millName']??''))===''||!mr_valid_date((string)($row['date']??'')))throw new InvalidArgumentException('Paltai needs its company, mill, date and current save format.');
    foreach(['weightKg','sourceDeductionKg','sourceBagSize','sourceBags','currentBrandBags','outputBagSize','sweepingKg','rawRiceKg','labourRate']as$key){if(!isset($row[$key])||!is_numeric($row[$key])||!is_finite((float)$row[$key])||(float)$row[$key]<0)throw new InvalidArgumentException('Paltai quantities and labour rate must be finite and non-negative.');}
    $kg=(float)$row['weightKg'];$sweep=(float)$row['sweepingKg'];$deduct=(float)$row['sourceDeductionKg'];
    if($kg<=0||(float)$row['sourceBagSize']<=0||(float)$row['outputBagSize']<=0||(float)$row['currentBrandBags']<=0||abs($deduct-$kg-$sweep)>.001||abs((float)$row['rawRiceKg']-$sweep)>.001||abs((float)$row['currentBrandBags']*(float)$row['outputBagSize']-$kg)>.001||abs((float)$row['sourceBags']*(float)$row['sourceBagSize']-$deduct)>.001)throw new InvalidArgumentException('Paltai source, output bags and sweeping quantities must balance.');
    $from=trim((string)($row['from']??''));$to=trim((string)($row['to']??''));$raw=trim((string)($row['rawStockName']??''));
    $ready=static fn(string $s):bool=>(bool)preg_match('/^(?:Ready Rice|B2) — |(?:Rice — | Ready Rice$)/i',$s)&&!preg_match('/Raw Rice/i',$s);
    if(!$ready($from)||!$ready($to)||!preg_match('/Raw Rice$/i',$raw))throw new InvalidArgumentException('Select the exact ready/broken source, destination and Raw Rice identity.');
    if($from===$to)throw new InvalidArgumentException('Choose a different stock destination for the repacked bags.');
    $date=(string)$row['date'];$today=(new DateTimeImmutable($now))->setTimezone(new DateTimeZone('Asia/Karachi'))->format('Y-m-d');
    if($date>$today)throw new InvalidArgumentException('Enter the actual Paltai date, today or earlier.');
    $current=$values;$current['tt32stockadj']=tt_inv_json($accepted);$available=pt_available_stock($current,$row,$date);
    if($deduct>($available[$from]??0)+.001)throw new InvalidArgumentException('Paltai exceeds the saved source stock available on that date at this company and mill.');
    if($version===2){
        $contractorId=(string)($row['labourContractorId']??'');$contractor=trim((string)($row['labourContractor']??''));
        if($contractorId===''||$contractor==='')throw new InvalidArgumentException('Select the labour contractor who carried out this Paltai.');
        if(function_exists('tt_list_masters')&&(pt_contractors(tt_list_masters(),$row['entity'])[$contractorId]??null)!==$contractor)throw new InvalidArgumentException('Select an eligible labour contractor from Business Parties.');
        if(!in_array($to,pt_destinations($current,$row,$available),true))throw new InvalidArgumentException('Select an existing stock or an instructed destination brand for this mill.');
        $bill=pt_covered_bill(tt_inv_rows($values,'tt38labourbills'),$row);
        unset($row['labourBillId']);
        if($bill)$row['labourBillId']=(string)$bill['id'];
    }
    return $row;
}

function pt_contractors(array $masters,string $entity):array {
    $result=[];
    foreach((array)($masters['business_parties']??[]) as $row){
        $v=(array)($row['values']??[]);$partyId=(string)($row['id']??'');$name=trim((string)($v[0]??''));
        if($partyId===''||$name===''||strcasecmp((string)($v[10]??'Active'),'Inactive')===0||!preg_match('/(?:^|[;,|])\s*Labour Contractor\s*(?:$|[;,|])/i',(string)($v[2]??'')))continue;
        $companies=(array)(json_decode((string)($v[12]??''),true)['accountingCompanies']??[]);
        if(!$companies||in_array($entity,$companies,true))$result[$partyId]=$name;
    }
    asort($result,SORT_NATURAL|SORT_FLAG_CASE);return $result;
}

function pt_available_stock(array $values,array $scope,string $date):array {
    $dated=[];
    $stock=tt_inv_stock($values,$scope,static function(array $event)use(&$dated,$date):void{
        $parts=$event['parts']??[$event];
        foreach($parts as $part){
            $day=$part['date']??'';$kg=(float)($part['kg']??0);
            if(($day!==''&&$day<=$date)||($day===''&&($event['kind']==='Opening stock'||$kg<0)))$dated[$event['product']]=($dated[$event['product']]??0)+$kg;
        }
    });
    foreach($stock as $name=>$kg)$stock[$name]=round(min($kg,$dated[$name]??0),3);
    return $stock;
}

function pt_destinations(array $values,array $scope,array $stock):array {
    $ready=static fn(string $name):bool=>preg_match('/^(?:Ready Rice|B2) — |(?:Rice — | Ready Rice$)/i',$name)&&!preg_match('/Raw Rice/i',$name);
    $names=array_fill_keys(array_filter(array_keys($stock),$ready),true);
    foreach(tt_inv_rows($values,'tt30ship') as $shipment){
        if(!tt_inv_same_scope($scope,$shipment)||empty($shipment['brand'])||!empty($shipment['cancelled']))continue;
        $name=tt_inv_resolve_stock([],$shipment);
        if($ready($name))$names[$name]=true;
    }
    return array_keys($names);
}

function pt_is_billing_scope(array $bill,array $transfer):bool {
    return !empty($bill['entity'])&&!empty($bill['millName'])&&tt_inv_same_scope($bill,$transfer)&&
        !in_array(strtoupper((string)($bill['commodity']??'RICE')),['CORN','MAIZE','MAKAI'],true)&&
        strcasecmp(trim((string)($bill['contractor']??$bill['party']??'')),(string)($transfer['labourContractor']??''))===0;
}

/** Exact source links take precedence over older Paltai lines covering the work period. */
function pt_covered_bill(array $bills,array $transfer):?array {
    $historical=null;
    foreach($bills as $bill){
        if(empty($bill['id'])||!empty($bill['cancelled'])||in_array($bill['status']??'',['Cancelled','Deleted','Reversed'],true)||!pt_is_billing_scope($bill,$transfer))continue;
        foreach((array)($bill['lines']??[]) as $line){
            if(!empty($line['paltaiSourceId'])){
                if((string)$line['paltaiSourceId']===(string)($transfer['id']??''))return $bill;
                continue;
            }
            $date=(string)($transfer['date']??'');
            if(empty($bill['from'])||empty($bill['till'])||$date<$bill['from']||$date>$bill['till']||(float)($line['qty']??0)<=0)continue;
            $label=trim((string)($line['label']??''));
            if(!preg_match('/\bpaltai\b/i',$label))continue;
            $brand=trim((string)(array_slice(explode(' — ',(string)($transfer['to']??'')),-1)[0]??''));
            $generic=preg_match('/^paltai(?:\s+(\d+(?:\.\d+)?)\s*-?\s*kg)?(?:\s+bags?)?$/i',$label,$match);
            $sameBagSize=!isset($match[1])||abs((float)$match[1]-(float)($transfer['outputBagSize']??0))<.001;
            $sameBrand=$brand!==''&&preg_match('/(?<![\pL\pN])'.preg_quote($brand,'/').'(?![\pL\pN])/iu',$label);
            if(($generic&&$sameBagSize)||$sameBrand)$historical??=$bill;
        }
    }
    return $historical;
}

function pt_guard_new_bill(array $values,string $json):void {
    $existing=tt_inv_rows($values,'tt38labourbills');$existingById=array_column($existing,null,'id');
    $transfers=array_column(tt_inv_rows($values,'tt32stockadj'),null,'id');
    $claimed=[];$seen=[];
    foreach(tt_inv_rows(['bills'=>$json],'bills') as $bill){
        $billId=(string)($bill['id']??'');$seen[$billId]=true;
        if(isset($existingById[$billId])){pt_guard_bill_links($existingById[$billId],$bill);continue;}
        foreach((array)($bill['lines']??[]) as $line){
            $id=(string)($line['paltaiSourceId']??'');if($id==='')continue;
            $transfer=$transfers[$id]??[];
            if(isset($claimed[$id])||($transfer['paltaiVersion']??0)!==2||!pt_is_billing_scope($bill,$transfer)||($bill['till']??'')<$transfer['date']||
                abs((float)($line['qty']??0)-(float)$transfer['currentBrandBags'])>.001||($line['basis']??'')!=='Per Bag'||pt_covered_bill($existing,$transfer)){
                throw new DomainException('A Paltai work line is missing, already billed or changed. Generate the labour bill again from saved work.');
            }
            $claimed[$id]=true;
        }
    }
    foreach(array_diff_key($existingById,$seen) as $bill)if(pt_bill_work_links($bill))throw new DomainException('A labour bill linked to saved Paltai cannot be removed from this collection.');
}

function pt_bill_work_links(array $bill):array {
    $links=[];
    foreach((array)($bill['lines']??[]) as $line)if(!empty($line['paltaiSourceId']))$links[]=[(string)$line['paltaiSourceId'],(float)($line['qty']??0),(string)($line['basis']??'')];
    sort($links);return $links;
}

function pt_guard_bill_links(array $before,array $after):void {
    $links=pt_bill_work_links($before);
    if($links!==pt_bill_work_links($after)||($links&&array_intersect_key($before,array_flip(['entity','millName','contractor','from','till']))!==array_intersect_key($after,array_flip(['entity','millName','contractor','from','till'])))){
        throw new DomainException('Keep the original contractor, period and stock quantities for labour linked to a Paltai transfer.');
    }
}

/** Derived labour is committed in the same transaction as the transfer, once per identity. */
function pt_effects(array $values):array{
    $feed=tt_inv_rows($values,'tt32labourfeed');$bySource=[];foreach($feed as$i=>$row)if(!empty($row['paltaiSourceId']))$bySource[(string)$row['paltaiSourceId']]=$i;
    $changed=false;
    foreach(tt_inv_rows($values,'tt32stockadj')as$row){if(($row['type']??'')!=='Paltai Transfer'||!in_array($row['paltaiVersion']??0,[1,2],true))continue;
        $id=(string)$row['id'];$labour=tt_inv_scope($row)+['id'=>'PALTAI|'.$id,'paltaiSourceId'=>$id,'serverManaged'=>true,'date'=>$row['date'],'brand'=>$row['to'],'particular'=>'Paltai '.$row['outputBagSize'].'kg','quantity'=>$row['currentBrandBags'],'rate'=>$row['labourRate'],'status'=>'Pending'];
        if(($row['paltaiVersion']??0)===2)$labour+=['labourContractor'=>$row['labourContractor'],'coveredBillId'=>$row['labourBillId']??'','bagSize'=>$row['outputBagSize']];
        if(isset($bySource[$id])){if($feed[$bySource[$id]]!=$labour){$feed[$bySource[$id]]=$labour;$changed=true;}}else{$feed[]=$labour;$changed=true;}
    }
    if($changed)$values['tt32labourfeed']=tt_inv_json($feed);return $values;
}

function pt_guard_labour(array $values,string $json):string{
    $rows=json_decode($json,true);if(!is_array($rows)||!array_is_list($rows))throw new InvalidArgumentException('Labour sources must be an array.');
    $saved=[];foreach(tt_inv_rows($values,'tt32labourfeed')as$r)if(!empty($r['paltaiSourceId']))$saved[(string)$r['id']]=$r;
    $seen=[];foreach($rows as$r){$id=(string)($r['id']??'');if(isset($saved[$id])){if(isset($seen[$id])||$r!=$saved[$id])throw new DomainException('Paltai labour is maintained by the saved stock transfer.');$seen[$id]=true;}elseif(!empty($r['paltaiSourceId']))throw new DomainException('Paltai labour must originate from a saved stock transfer.');}
    if(array_diff_key($saved,$seen))throw new DomainException('Paltai labour cannot be removed.');return $json;
}

/** Internal return of existing sweeping; no purchase, finished output or labour is created. */
function pt_return_prepare(array $values,array $row,?array $before,array $accepted,string $now):array {
    if($before){if($row!=$before)throw new DomainException('This return is already saved. Review the original stock movement.');return $before;}
    $date=(string)($row['date']??'');$today=(new DateTimeImmutable($now))->setTimezone(new DateTimeZone('Asia/Karachi'))->format('Y-m-d');
    if(($row['returnVersion']??0)!==1||!in_array($row['entity']??'',['TTI','BRM'],true)||trim((string)($row['millName']??''))==='')throw new InvalidArgumentException('Reopen the mill and company before saving this return.');
    if(!mr_valid_date($date)||$date>$today)throw new InvalidArgumentException('Choose today or the actual past return date.');
    $from=(string)($row['from']??'');$to=(string)($row['to']??'');$kg=$row['weightKg']??null;
    if(!is_numeric($kg)||!is_finite((float)$kg)||(float)$kg<=0||abs((float)$kg-round((float)$kg,3))>.0000001)throw new InvalidArgumentException('Enter a positive return weight in kg, using up to three decimal places.');$kg=(float)$kg;
    if(!preg_match('/^Sweeping$/i',$from)||!preg_match('/^.+ Raw Rice$/i',$to)||strlen($to)>300)throw new InvalidArgumentException('Choose Sweeping as the source and a raw rice variety as the destination.');
    if(($row['rawStockName']??'')!==$to||!is_numeric($row['rawRiceKg']??null)||abs((float)$row['rawRiceKg']-$kg)>.0000001||($row['byProducts']??[])!=[$from=>-$kg])throw new InvalidArgumentException('Sweeping removed and raw rice added must be the same weight.');
    foreach(['readyRiceKg','arrivalKg','openingStock','paltaiVersion','sweepingKg'] as $key)if(!empty($row[$key]))throw new InvalidArgumentException('A return cannot add finished rice, purchases or another stock movement.');
    $current=$values;$current['tt32stockadj']=tt_inv_json($accepted);$atDate=0.;
    $stock=tt_inv_stock($current,$row,static function($event)use(&$atDate,$date,$from){if($event['product']===$from&&($event['date']===''||$event['date']<=$date))$atDate+=(float)$event['kg'];});
    $available=max(0,min((float)($stock[$from]??0),$atDate));
    if($kg>$available+.001)throw new InvalidArgumentException('Only '.number_format($available,3).' kg of Sweeping is available for this mill, company and return date. Check the weight or record the missing stock first.');
    return $row;
}
