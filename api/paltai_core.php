<?php
declare(strict_types=1);

const PT_BILL_LINKS='tt42paltaibilllinks';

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
    $selectedProduct=(string)($row['sourceProduct']??'');unset($row['sourceProduct']);
    if($version===2&&tt_inv_is_byproduct($from)){
        $choices=pt_broken_source_balances($current,$row,$date,$available)[$from]??[];
        $source=$selectedProduct!==''?$selectedProduct:(count($choices)===1?array_key_first($choices):'');
        if(!isset($choices[$source]))throw new DomainException('Select the exact broken-rice variety and bag marking from saved stock.');
        $available[$from]=$choices[$source];
        $row['sourceProduct']=$source;
        $variety=explode(' — ',$source,2)[0];
        $correctRaw=tt_product_display('RICE',tt_product_base($variety),'RAW',tt_product_type_from_name($variety));
        if($raw!==$correctRaw)throw new DomainException('Reopen Paltai and choose the saved rice variety before saving.');
        if(tt_inv_is_byproduct($to)){
            $destination=pt_broken_origin($current,$row,$to,$date);
            if($destination&&$destination!==$source)throw new DomainException('The source and destination must use the same broken-rice variety.');
        }elseif(!in_array($to,pt_broken_export_routes($current,$row)[$source]??[],true)){
            throw new DomainException('Choose a 100% broken export brand for the same variety, or a broken-rice bag marking.');
        }
    }
    if($deduct>($available[$from]??0)+.001)throw new InvalidArgumentException('Paltai exceeds the saved source stock available on that date at this company and mill.');
    if($version===2){
        $contractorId=(string)($row['labourContractorId']??'');$contractor=trim((string)($row['labourContractor']??''));
        if($contractorId===''||$contractor==='')throw new InvalidArgumentException('Select the labour contractor who carried out this Paltai.');
        if(function_exists('tt_list_masters')&&(pt_contractors(tt_list_masters(),$row['entity'])[$contractorId]??null)!==$contractor)throw new InvalidArgumentException('Select an eligible labour contractor from Business Parties.');
        if(!in_array($to,pt_destinations($current,$row,$available),true))throw new InvalidArgumentException('Select an existing stock or an instructed destination brand for this mill.');
        $coverage=pt_bill_coverage(tt_inv_rows($values,'tt38labourbills'),[...$accepted,$row],tt_inv_rows($values,PT_BILL_LINKS))[(string)$row['id']]??[];
        unset($row['labourBillId']);
        if(($coverage['pendingKg']??1)<.001&&count($coverage['bills'])===1)$row['labourBillId']=(string)array_key_first($coverage['bills']);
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
        $dated[$event['product']]=($dated[$event['product']]??0)+pt_event_kg_by_date($event,$date);
    });
    foreach($stock as $name=>$kg)$stock[$name]=round(min($kg,$dated[$name]??0),3);
    return $stock;
}

function pt_event_kg_by_date(array $event,string $date):float {
    $dated=0.;
    foreach($event['parts']??[$event] as $part){
        $day=$part['date']??'';$kg=(float)($part['kg']??0);
        if(($day!==''&&$day<=$date)||($day===''&&($event['kind']==='Opening stock'||$kg<0)))$dated+=$kg;
    }
    return $dated;
}

/** Availability is restricted to the named bag marking, rice variety, company and mill. */
function pt_broken_source_balances(array $values,array $scope,string $date,array $available):array {
    $dated=[];$byMarking=[];
    $physical=tt_inv_physical_company_stock($values,$scope,static function(array $event)use(&$dated,&$byMarking,$date):void{
        $product=$event['product'];$marking=$event['sourceStockName'];$kg=pt_event_kg_by_date($event,$date);
        $dated[$product]=($dated[$product]??0)+$kg;
        if(!tt_inv_is_byproduct($marking))return;
        $bucket=$byMarking[$marking][$product]??['current'=>0.,'dated'=>0.];
        $byMarking[$marking][$product]=['current'=>$bucket['current']+$event['kg'],'dated'=>$bucket['dated']+$kg];
    });
    $result=[];
    foreach($byMarking as $marking=>$products){
        $unknown=0.;
        foreach($products as $product=>$balance)if(str_starts_with($product,'UNASSIGNED VARIETY'))$unknown+=min(0.,$balance['current'],$balance['dated']);
        foreach($products as $product=>$balance){
            if(str_starts_with($product,'UNASSIGNED VARIETY'))continue;
            $kg=round(min($available[$marking]??0,min($balance['current'],$balance['dated'])+$unknown,$physical[$product]??0,$dated[$product]??0),3);
            if($kg>0)$result[$marking][$product]=$kg;
        }
    }
    return $result;
}

/** Resolve a legacy bag marking from its own dated production and stock records. */
function pt_broken_origin(array $values,array $scope,string $marking,string $date):?string {
    $origins=[];
    foreach(tt_inv_rows($values,'tt30prod') as $production){
        if(!tt_inv_same_scope($scope,$production)||empty($production['date'])||$production['date']>$date)continue;
        if(tt_inv_output_kg($production,$marking)>0)$origins[tt_inv_physical_name($marking,$production)]=true;
    }
    foreach(tt_inv_rows($values,'tt32stockadj') as $row){
        if(!tt_inv_same_scope($scope,$row)||empty($row['date'])||$row['date']>$date)continue;
        if((float)($row['byProducts'][$marking]??0)>0||(($row['stockName']??'')===$marking&&(float)($row['readyRiceKg']??0)>0))$origins[tt_inv_physical_name($marking,$row)]=true;
        if(($row['type']??'')==='Paltai Transfer'&&($row['to']??'')===$marking&&!empty($row['sourceProduct']))$origins[$row['sourceProduct']]=true;
    }
    $identity=array_key_first($origins);
    return count($origins)===1&&!str_starts_with($identity,'UNASSIGNED VARIETY')?$identity:null;
}

/** B2 marked for an exact 100% broken export is the same stock as the dispatched brand. */
function pt_broken_export_routes(array $values,array $scope):array {
    $root=json_decode((string)($values['transtrade_export_v3_operational']??'{}'),true);
    $contracts=array_column((array)($root['contracts']??[]),null,'ref');$routes=[];$conflicting=[];
    foreach(tt_inv_rows($values,'tt30ship') as $shipment){
        if(!tt_inv_same_scope($scope,$shipment)||empty($shipment['brand'])||!empty($shipment['cancelled'])||in_array(strtoupper((string)($shipment['commodity']??'RICE')),['CORN','MAIZE','MAKAI'],true))continue;
        $brand=trim((string)$shipment['brand']);if($brand===''||strcasecmp($brand,'LOCAL')===0)continue;
        $contract=$contracts[$shipment['contractRef']??'']??[];
        $grade=$contract['broken']??$contract['brokenPct']??$contract['brokenSpec']??$shipment['brokenPct']??$shipment['broken']??$shipment['quality']??'';
        $variety=tt_inv_product($shipment);$destination=tt_inv_resolve_stock([],$shipment);
        if($destination!==$variety.' — '.$brand)continue;
        if(!preg_match('/^\s*100(?:\.0+)?\s*(?:%\s*)?(?:broken)?\s*$/i',(string)$grade)){$conflicting[$destination]=true;continue;}
        $routes[$variety.' — B2'][strtoupper($brand)]=$destination;
    }
    foreach($routes as &$brands)$brands=array_filter($brands,static fn($name)=>!isset($conflicting[$name]));unset($brands);
    return $routes;
}

function pt_broken_export_name(array $routes,string $marking,string $product):?string {
    if(!preg_match('/^B2 — (.+)$/u',$marking,$match))return null;
    return $routes[$product][strtoupper(trim($match[1]))]??null;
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

function pt_active_bill(array $bill):bool {
    return !empty($bill['id'])&&empty($bill['cancelled'])&&!in_array(strtolower((string)($bill['status']??'')),['cancelled','deleted','reversed'],true);
}

/** Historical quantities are saved in kg for weight-based billing, otherwise in bags. */
function pt_historical_unit(array $line,array $transfer,bool $requireBrand=false):?string {
    if(!empty($line['paltaiSourceId'])||(float)($line['qty']??0)<=0)return null;
    $label=trim((string)($line['label']??''));
    if(!preg_match('/\bpaltai\b/i',$label))return null;
    $parts=explode(' — ',(string)($transfer['to']??''));$brand=trim((string)end($parts));
    $generic=preg_match('/^paltai(?:\s+(\d+(?:\.\d+)?)\s*-?\s*kg)?(?:\s+bags?)?$/i',$label,$match);
    $sameBagSize=!isset($match[1])||abs((float)$match[1]-(float)($transfer['outputBagSize']??0))<.001;
    $sameBrand=$brand!==''&&preg_match('/(?<![\pL\pN])'.preg_quote($brand,'/').'(?![\pL\pN])/iu',$label);
    if(!$sameBrand&&($requireBrand||!($generic&&$sameBagSize)))return null;
    $basis=trim((string)($line['basis']??''));
    if(preg_match('/^per\s+\d+(?:\.\d+)?\s*kg$/i',$basis))return 'kg';
    return preg_match('/^per\s+(?:output\s+)?bags?$/i',$basis)?'bag':null;
}

function pt_bill_includes_date(array $bill,array $transfer):bool {
    $date=(string)($transfer['date']??'');
    return !empty($bill['from'])&&!empty($bill['till'])&&$date>=$bill['from']&&$date<=$bill['till'];
}

function pt_covered_bill(array $bills,array $transfer):?array {
    $historical=null;
    foreach($bills as $bill){
        if(!pt_active_bill($bill)||!pt_is_billing_scope($bill,$transfer))continue;
        foreach((array)($bill['lines']??[]) as $line){
            if(!empty($line['paltaiSourceId'])&&(string)$line['paltaiSourceId']===(string)($transfer['id']??''))return $bill;
            if(pt_bill_includes_date($bill,$transfer)&&pt_historical_unit($line,$transfer))$historical??=$bill;
        }
    }
    return $historical;
}

/** A saved historical line has one finite capacity across all matching transfers. */
function pt_bill_coverage(array $bills,array $transfers,array $links=[],?array &$lineClaims=null):array {
    $bills=array_values(array_filter($bills,'pt_active_bill'));
    usort($bills,static fn($a,$b)=>strcmp((string)($a['till']??''),(string)($b['till']??''))?:strcmp((string)$a['id'],(string)$b['id']));
    $claims=[];$result=[];$explicit=[];$reserved=[];
    $billById=array_column($bills,null,'id');$transferById=array_column($transfers,null,'id');
    foreach($links as $link){
        $id=$link['transferId'];$billId=$link['billId'];$index=$link['lineIndex'];
        $transfer=$transferById[$id]??[];$bill=$billById[$billId]??[];$line=$bill['lines'][$index]??[];
        if(($transfer['paltaiVersion']??null)!==2||!pt_is_billing_scope($bill,$transfer)||pt_line_fingerprint($line)!==$link['lineFingerprint'])continue;
        $unit=pt_historical_unit($line,$transfer,true);if(!$unit)continue;
        $key=$billId.':'.$index;$size=$unit==='bag'?(float)$transfer['outputBagSize']:1.;
        if($size<=0)continue;
        $kg=min((float)$link['kg'],max(0.,((float)$line['qty']-($claims[$key]??0.))*$size),max(0.,(float)$transfer['weightKg']-($reserved[$id]??0.)));
        if($kg<=0)continue;
        $claims[$key]=($claims[$key]??0.)+$kg/$size;$reserved[$id]=($reserved[$id]??0.)+$kg;
        $explicit[$id][$billId]=$bill;
    }
    foreach($transfers as $transfer){
        if(($transfer['type']??'')!=='Paltai Transfer'||($transfer['paltaiVersion']??0)!==2)continue;
        $id=(string)$transfer['id'];$size=(float)$transfer['outputBagSize'];$weight=(float)$transfer['weightKg'];
        if($size<=0||$weight<=0)continue;
        $remaining=$weight-($reserved[$id]??0.);$covered=$explicit[$id]??[];
        // Linked bill lines already record which transfer they paid for, including its residual.
        foreach($bills as $bill){
            if(!pt_is_billing_scope($bill,$transfer))continue;
            foreach((array)($bill['lines']??[]) as $line){
                if((string)($line['paltaiSourceId']??'')!==$id)continue;
                $kg=min($remaining,max(0.,(float)($line['qty']??0)*$size));
                if($kg>0){$remaining-=$kg;$covered[(string)$bill['id']]=$bill;}
            }
        }
        foreach($bills as $bill){
            if($remaining<.0005)break;
            if(!pt_is_billing_scope($bill,$transfer)||!pt_bill_includes_date($bill,$transfer))continue;
            foreach((array)($bill['lines']??[]) as $i=>$line){
                $unit=pt_historical_unit($line,$transfer);
                if(!$unit||$remaining<.0005)continue;
                $key=(string)$bill['id'].':'.$i;
                $capacity=max(0.,(float)$line['qty']-($claims[$key]??0));$multiplier=$unit==='bag'?$size:1.;
                $kg=min($remaining,$capacity*$multiplier);
                if($kg<=0)continue;
                $claims[$key]=($claims[$key]??0)+$kg/$multiplier;
                $remaining-=$kg;$covered[(string)$bill['id']]=$bill;
            }
        }
        $pendingKg=round($remaining,3);
        $result[$id]=['coveredKg'=>round((float)$transfer['weightKg']-$pendingKg,3),'pendingKg'=>$pendingKg,'pendingBags'=>round($pendingKg/$size,9),'bills'=>$covered];
    }
    $lineClaims=$claims;
    return $result;
}

function pt_line_fingerprint(array $line):string {
    return hash('sha256',json_encode([$line['label']??null,$line['qty']??null,$line['basis']??null,$line['rate']??null,$line['paltaiSourceId']??null],JSON_THROW_ON_ERROR));
}

function pt_guard_reconciled_bill(array $links,array $before,?array $after):void {
    foreach($links as $link){
        if($link['billId']!==(string)$before['id'])continue;
        if(!$after||!pt_active_bill($after)||array_intersect_key($before,array_flip(['entity','millId','millName','locationId','contractor','party','commodity']))!==array_intersect_key($after,array_flip(['entity','millId','millName','locationId','contractor','party','commodity']))||
            pt_line_fingerprint($after['lines'][$link['lineIndex']]??[])!==$link['lineFingerprint']){
            throw new DomainException('This bill line is linked to saved Paltai work. Reconcile the existing link before changing that line or bill ownership.');
        }
    }
}

function pt_guard_new_bill(array $values,string $json):void {
    $existing=tt_inv_rows($values,'tt38labourbills');$existingById=array_column($existing,null,'id');
    $transfers=array_column(tt_inv_rows($values,'tt32stockadj'),null,'id');
    $links=tt_inv_rows($values,PT_BILL_LINKS);
    $coverage=pt_bill_coverage($existing,array_values($transfers),$links);$claimed=[];$seen=[];
    foreach(tt_inv_rows(['bills'=>$json],'bills') as $bill){
        $billId=(string)($bill['id']??'');$seen[$billId]=true;
        if(isset($existingById[$billId])){pt_guard_bill_links($existingById[$billId],$bill);pt_guard_reconciled_bill($links,$existingById[$billId],$bill);continue;}
        foreach((array)($bill['lines']??[]) as $line){
            $id=(string)($line['paltaiSourceId']??'');
            if($id===''){
                foreach($transfers as $transfer){
                    if(($transfer['paltaiVersion']??0)!==2||!pt_is_billing_scope($bill,$transfer)||($bill['till']??'')<$transfer['date'])continue;
                    if((pt_bill_includes_date($bill,$transfer)||($coverage[(string)$transfer['id']]['pendingKg']??0)>0)&&pt_historical_unit($line,$transfer))throw new DomainException('Generate the linked Paltai work line from saved stock transfers before billing it.');
                }
                continue;
            }
            $transfer=$transfers[$id]??[];$pending=$coverage[$id]['pendingKg']??0.;
            if(isset($claimed[$id])||($transfer['paltaiVersion']??0)!==2||!pt_is_billing_scope($bill,$transfer)||($bill['till']??'')<$transfer['date']||
                $pending<=0||abs((float)($line['qty']??0)*(float)$transfer['outputBagSize']-$pending)>.001||($line['basis']??'')!=='Per Bag'){
                throw new DomainException('A Paltai work line is missing, already billed or changed. Generate the labour bill again from saved work.');
            }
            $claimed[$id]=true;
        }
    }
    foreach(array_diff_key($existingById,$seen) as $bill){
        pt_guard_reconciled_bill($links,$bill,null);
        if(pt_bill_work_links($bill))throw new DomainException('A labour bill linked to saved Paltai cannot be removed from this collection.');
    }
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
    $transfers=tt_inv_rows($values,'tt32stockadj');$coverage=pt_bill_coverage(tt_inv_rows($values,'tt38labourbills'),$transfers,tt_inv_rows($values,PT_BILL_LINKS));$changed=false;
    foreach($transfers as$row){if(($row['type']??'')!=='Paltai Transfer'||!in_array($row['paltaiVersion']??0,[1,2],true))continue;
        $id=(string)$row['id'];$labour=tt_inv_scope($row)+['id'=>'PALTAI|'.$id,'paltaiSourceId'=>$id,'serverManaged'=>true,'date'=>$row['date'],'brand'=>$row['to'],'particular'=>'Paltai '.$row['outputBagSize'].'kg','quantity'=>$row['currentBrandBags'],'rate'=>$row['labourRate'],'status'=>'Pending'];
        if(($row['paltaiVersion']??0)===2){
            $work=$coverage[$id]??['pendingKg'=>(float)$row['weightKg'],'pendingBags'=>(float)$row['currentBrandBags'],'bills'=>[]];
            $labour+=['labourContractor'=>$row['labourContractor'],'coveredBillId'=>$work['pendingKg']<.001?(string)array_key_first($work['bills']):'','bagSize'=>$row['outputBagSize'],'pendingKg'=>$work['pendingKg'],'pendingBags'=>$work['pendingBags']];
        }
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
