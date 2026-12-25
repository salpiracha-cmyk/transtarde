<?php
declare(strict_types=1);

/** Shared operational reads and partial saves use the same actor-owned projection. */
function os_any(array $u,string $module,array $icons,string $action='View'): bool {
    foreach($icons as $icon)if(tt_user_can_module_action($u,$module,$icon,$action))return true;
    return false;
}
function os_owner(array $u): bool { return in_array($u['role']??'',['Super Admin','Director'],true); }
function os_entity(array $u,string $entity): bool {
    return tt_user_business_entity($u,$entity,'View');
}
function os_location_name(string $name): string {
    $name=strtolower(trim((string)preg_replace('/\s+/',' ',$name)));
    // The original user-location picker stored the singular name for this mill.
    return $name==='tti rice mill'?'tti rice mills':$name;
}
function os_location(array $u,string $location): bool {
    if(os_owner($u))return true;
    $assigned=os_location_name((string)($u['location']??''));
    return in_array($assigned,['','all locations','all authorized locations'],true)||$assigned===os_location_name($location);
}
function os_root(array $values): array {
    $v=json_decode((string)($values['transtrade_export_v3_operational']??'{}'),true);
    return is_array($v)?$v:[];
}
function os_contract(array $root,string $ref): ?array {
    foreach((array)($root['contracts']??[]) as $row)if(is_array($row)&&(string)($row['ref']??'')===$ref)return $row;
    return null;
}
function os_scope(array $u,array $row,array $root,bool $physical=true,bool $linkedPhysical=false): bool {
    $ref=trim((string)($row['contractRef']??$row['_ttContractRef']??''));$contract=$ref!==''?os_contract($root,$ref):null;
    $entity=strtoupper(trim((string)($row['entity']??$row['seller']??$row['exporter']??$contract['seller']??'TTI')));
    if($contract&&isset($row['entity'])&&strtoupper((string)($contract['seller']??'TTI'))!==$entity){
        // TG sells the shipment, but its linked Pakistan loading source belongs
        // to the exporter selected on that lot. Prove the lot before accepting
        // this physical-company difference; financial contexts stay unchanged.
        $linked=false;$shipment=(string)($row['_ttShipmentId']??$row['shipmentId']??'');
        if($linkedPhysical&&strtoupper((string)($contract['seller']??''))==='TG'&&$shipment!=='')foreach((array)($root['shipments']??[]) as $lot){
            if((string)($lot['id']??'')!==$shipment||(string)($lot['contractRef']??'')!==$ref)continue;
            $exporter=strtoupper((string)($lot['documentParties']['exporterKey']??$lot['customs']['exporter']??'TTI'));
            if(in_array($exporter,['TTI','BRM'],true)&&$entity===$exporter)$linked=true;
        }
        if(!$linked)return false;
    }
    if(!os_entity($u,$entity))return false;
    if(!$physical)return true;
    return os_location($u,(string)($row['millName']??$row['locationName']??$row['mill']??$row['stockLocation']??$row['deliverTo']??'TTI Rice Mills'));
}
function os_key_grants(): array {
    return [
        'tt30arrivaldefaults'=>['queue','arrival'], 'tt30directoralerts'=>['queue','arrival'],
        'tt30mills'=>['stock','queue','arrival','newbags','instructions','production','export','local','petty','labour','reprocessbill','oldbags','reports'],
        'tt30queue'=>['queue','arrival','reports'], 'tt30slips'=>['arrival','queue','stock','production','labour','reprocessbill','reports','oldbags'],
        'tt37arrivalaudit'=>['arrival','queue','reports'],
        'tt30bags'=>['newbags','production','stock','export','instructions','reports'],
        'tt33bagreceipts'=>['newbags','production','stock','reports'], 'tt36bagissues'=>['production','newbags','stock','reports'],
        'tt30prodinst'=>['instructions','production','export','stock','reports'],
        'tt30prod'=>['production','stock','labour','reprocessbill','export','reports','oldbags'],
        'tt30prodaudit'=>['production','reports'], 'tt35brandmeta'=>['production','stock','export','reports'],
        'tt32stockadj'=>['stock','production','reports'], 'tt32labourfeed'=>['production','labour','reports'],
        'tt30ship'=>['export','stock','production','labour','reports'],
        'tt32exportsync'=>['export','reports'], 'tt35exmill'=>['export','reports'],
        'tt35exload'=>['export','reports'], 'tt40exinstructions'=>['export','instructions','reports'],
        'tt40instructionseen'=>['instructions','export'], 'tt39bridgequarantine'=>['export','reports'],
        'tt35exportersale'=>['local','stock','reports'], 'tt35localsales'=>['local','stock','reports'],
        'tt37usedbags'=>['oldbags','reports'], 'tt30petty'=>['petty','oldbags'], 'tt33pettyexp'=>['petty','labour'],
        'tt37processingexpenses'=>['labour','reports'], 'tt38kebills'=>['labour','reports'],
        'tt38labourbills'=>['labour','reports'], 'tt38reprocessbills'=>['reprocessbill','reports'],
        'tt38costmaster'=>['labour','reprocessbill'], 'tt38labourrates'=>['labour'],
        'tt39rentmaster'=>['labour'], 'tt39rentpayments'=>['labour'],
        'tt39salarymaster'=>['labour'], 'tt39salaryadvances'=>['labour'],
        'tt39physicalconfirmations'=>['stock','export','reports'],
    ];
}
function os_export_key_visible(array $u,string $key): bool {
    $exports=[
        'tt30bags'=>['bags','loading','production'], 'tt33bagreceipts'=>['bags'],
        'tt30prodinst'=>['production','loading'], 'tt30ship'=>['loading','active','commercial','customs','print'],
        'tt32exportsync'=>['loading','active','commercial','customs','print'],
        'tt35exmill'=>['loading'], 'tt35exload'=>['loading','active','commercial','customs','print'],
        'tt40exinstructions'=>['loading','active'], 'tt39bridgequarantine'=>['loading','history'],
    ];
    return isset($exports[$key])&&os_any($u,'Exports',$exports[$key]);
}
function os_key_visible(array $u,string $key): bool {
    if(($u['role']??'')==='Super Admin')return true;
    if(in_array($key,['tt37users','tt39accountsoutbox','tt38accountsfeed'],true))return false;
    $map=os_key_grants();if(!isset($map[$key]))return false;
    if(os_owner($u))return true;
    $setup=['tt39salarymaster'=>'salary_staff','tt39rentmaster'=>'reference_lists','tt38costmaster'=>'reference_lists','tt38labourrates'=>'reference_lists'];
    if(isset($setup[$key])&&!tt_user_can_master($u,$setup[$key],'Use')&&!tt_user_can_master($u,$setup[$key],'View')
        && !($key==='tt38labourrates'&&os_workflow_selector_allowed($u,'Mill','labourContractors')))return false;
    if(os_any($u,'Mill',$map[$key]))return true;
    return os_export_key_visible($u,$key);
}
function os_fields(array $row,string $fields): array { return array_intersect_key($row,array_fill_keys(explode(' ',$fields),true)); }
function os_visible_allocations(array $u,array $rows): array {
    $out=[];foreach($rows as $i=>$row)if(is_array($row)&&os_location($u,(string)($row['name']??'TTI Rice Mills'))){$row['_ttAllocationIndex']=$i;$out[]=$row;}return $out;
}
/** Co-loaded containers share identity; each worker receives only its own physical contributions. */
function os_actual_contributions(array $row): array {
    if(!empty($row['contributions'])&&is_array($row['contributions']))return array_values($row['contributions']);
    return [array_replace(os_fields($row,'location brand packing bags netKg millNetKg tareKg grossKg truck gatePass loadedDate'),['id'=>'legacy'])];
}
function os_actual_totals(array $row,array $parts,bool $corn): array {
    $row['contributions']=$parts;
    foreach(['bags'=>'bags','millNetKg'=>'millNetKg','tareKg'=>'tareKg'] as $field=>$source)$row[$field]=array_sum(array_map(static fn($p)=>(float)($p[$source]??($source==='millNetKg'?($p['netKg']??0):0)),$parts));
    if($corn)$row['netKg']=$row['documentNetKg']=$row['millNetKg'];
    $row['grossKg']=(float)($row['netKg']??0)+$row['tareKg'];
    foreach(['location','brand','packing','truck','gatePass','loadedDate'] as $field)$row[$field]=implode(' + ',array_unique(array_values(array_filter(array_map(static fn($p)=>(string)($p[$field]??''),$parts),static fn($v)=>$v!==''))));
    return $row;
}
function os_actual_projection(array $u,array $row,bool $allocated,bool $corn): ?array {
    $all=os_actual_contributions($row);$own=array_values(array_filter($all,static fn($p)=>is_array($p)&&os_location($u,(string)($p['location']??'TTI Rice Mills'))));
    if(!$own&&!$allocated)return null;
    if(count($all)===count($own))return $row;
    // Identity and seal are shared by the allocated physical container; other mills' facts remain hidden.
    $shown=$own?$row:os_fields($row,'number container containerNo id seal shipmentId contractRef lotRef source packSize unit');
    $shown=os_actual_totals($shown,$own,$corn);$shown['_ttPartialActual']=true;
    return $shown;
}
function os_corn(array $contract): bool { return preg_match('/\b(?:CORN|MAIZE|MAKAI)\b/i',implode(' ',array_map(static fn($f)=>(string)($contract[$f]??''),['commodity','product','variety','baseVariety'])))===1; }
function os_activity_icon(string $area): string {
    $v=strtolower(trim($area));
    if(in_array($v,['fi register','fi allocation','fi transfer'],true))return 'fi';
    foreach(['production'=>'production','loading'=>'loading','bag'=>'bags','sales contract'=>'contracts','custom'=>'customs','commercial'=>'commercial','b/l'=>'bl','bl'=>'bl','origin'=>'coo','coo'=>'coo','cover'=>'cover','dispatch'=>'cover','l/c'=>'lcdraft','lc'=>'lcdraft','tg'=>'tg','cert'=>'certs','upload'=>'print'] as $term=>$icon)if($v===$term||str_contains($v,$term))return $icon;
    return 'history';
}
function os_physical_packing(array $row): array {
    $out=os_fields($row,'type size unit brand tare containers weightPer extraBagPct looseBulk');
    if(isset($row['masterBag']))$out['masterBag']=os_fields((array)$row['masterBag'],'enabled bagsPerMaster quantity weight tare qty size');
    return $out;
}
function os_mill_sync(string $field,array $row): array {
    if($field==='newExportBags')return os_fields($row,'contractRef poNo line lineId brand size unit orderedTare totalOrdered requiredBags supplier deliverTo artworkName artworkData artworkDocument status masterBag sentAt entity');
    $out=os_fields($row,'contractRef shipmentId lotId sentAt');
    if($field==='productionInstructions'){
        $out['packings']=array_map('os_physical_packing',(array)($row['packings']??[]));
        $out['production']=os_fields((array)($row['production']??[]),'qualityNotes dryOn craftPaper inspection dpp requiredBy');
        if(isset($row['specifications']))$out['specifications']=$row['specifications'];
    }else{$out['production']=os_fields((array)($row['production']??[]),'qualityNotes dryOn craftPaper inspection dpp requiredBy');$out['plan']['allocations']=array_map(static fn($a)=>os_fields((array)$a,'type name packIndex containers weightPer dryOn craftPaper inspection dpp emptyBags _ttAllocationIndex'),(array)($row['plan']['allocations']??[]));}
    return $out;
}
/** The destination form grants use of its listed dependencies. */
function os_workflow_selector_allowed(array $user,string $module,string $selector): bool {
    $icons=match($module.'|'.$selector){
        'Exports|documentBanks'=>['contract','contracts','fi','customs','commercial','tg'],
        'Exports|locations'=>['loading','bags'],
        'Mill|locations'=>['queue','arrival','export','production','newbags'],
        'Accounts|locations'=>['purchases','expenses'],
        'Exports|bagSuppliers'=>['bags'],
        'Exports|indentors','Exports|paymentPresets','Exports|contractMasters'=>['contract','contracts'],
        'Mill|brokers'=>['queue','arrival'],
        'Mill|labourContractors'=>['labour'],
        'Mill|purchaseProducts'=>['queue','arrival'],
        default=>[],
    };
    if(!$icons||!tt_user_can_open_module($user,$module))return false;
    if($selector==='labourContractors'&&!os_any($user,$module,$icons))return false;
    return os_any($user,$module,$icons,'Create')||os_any($user,$module,$icons,'Edit');
}

function os_workflow_location_rows(array $user,array $rows): array {
    $options=[];
    foreach($rows as $row){
        $values=(array)($row['values']??[]);
        $name=trim((string)($values[0]??''));
        if($name===''||strcasecmp((string)($values[5]??''),'Inactive')===0||!os_location($user,$name))continue;
        $options[]=['id'=>$row['id']??'','values'=>[$name,$values[1]??'',$values[2]??'']];
    }
    return $options;
}

function os_mill_runtime_id(string $masterId): int {
    // This range is above legacy timestamp-based IDs and below JavaScript's safe integer limit.
    return 281474976710656+(int)hexdec(substr(hash('sha256',$masterId),0,12));
}

/** Keep the Mill landing catalog separate from the stored operational mill list. */
function os_mill_landing_rows(array $user,array $rows): array {
    $options=[];
    foreach($rows as $row){
        $values=$row['values']??[];
        $id=(string)($row['id']??'');
        $name=trim((string)($values[0]??''));
        if($id===''||$name===''||!os_location($user,$name))continue;
        $type=tt_normalize_location_type((string)($values[2]??''));
        $selectable=in_array($type,['Own Mill','Reprocessing Mill'],true)&&strcasecmp(trim((string)($values[5]??'')),'Inactive')!==0;
        $options[]=['id'=>os_mill_runtime_id($id),
            'masterId'=>$id,'name'=>$name,'type'=>$type,'selectable'=>$selectable];
    }
    return $options;
}

/** Document selectors carry payment instructions and company identity only. */
function os_export_document_bank_rows(array $user,array $rows): array {
    $options=[];
    foreach($rows as $row){
        $values=array_values((array)($row['values']??[]));
        $linked=strtoupper(trim((string)($values[1]??'')));
        $entity=match(true){
            preg_match('/^(?:TTI\b|TRANSTRADE INTERNATIONAL\b)/',$linked)===1=>'TTI',
            preg_match('/^(?:BRM\b|BUKSH RICE\b)/',$linked)===1=>'BRM',
            preg_match('/^(?:TG\b|TRANS GRAINS\b)/',$linked)===1=>'TG',
            default=>'',
        };
        if($entity===''||!os_entity($user,$entity)||!tt_bank_is_operational_account_type((string)($values[0]??''))
            ||!empty($row['linkedRetentionAccount'])||trim((string)($values[4]??''))===''
            ||(trim((string)($values[8]??''))===''&&trim((string)($values[9]??''))==='')
            ||!in_array(strtolower(trim((string)($values[13]??''))),['','active'],true))continue;
        $option=array_fill(0,14,'');
        foreach([0,1,2,3,4,5,6,7,8,9,10,13] as $field)$option[$field]=(string)($values[$field]??'');
        $options[]=['entity'=>$entity,'values'=>$option];
    }
    return $options;
}

function os_export_payment_preset_rows(array $masters): array {
    $rows=[];
    foreach ((array)($masters['export_payment_terms']??[]) as $row) {
        if (!is_array($row) || ($row['values'][4]??'')!=='Active') continue;
        $rows[]=['id'=>$row['id'],'values'=>$row['values']];
    }
    return $rows;
}

function os_workflow_selectors(array $user,string $module): array {
    $options=[];
    $millLanding=$module==='Mill'&&tt_user_can_open_module($user,'Mill')&&os_any($user,'Mill',os_key_grants()['tt30mills']);
    $locations=os_workflow_selector_allowed($user,$module,'locations')
        && !tt_user_can_master($user,'mills','View')&&!tt_user_can_master($user,'mills','Use');
    $banks=os_workflow_selector_allowed($user,$module,'documentBanks');
    $partyRoles=[];
    if(!tt_user_can_master($user,'business_parties','View')&&!tt_user_can_master($user,'business_parties','Use')){
        foreach(['bagSuppliers'=>'bag supplier','indentors'=>'indentor','brokers'=>'broker','labourContractors'=>'labour contractor'] as $selector=>$role)
            if(os_workflow_selector_allowed($user,$module,$selector))$partyRoles[]=$role;
    }
    $products=os_workflow_selector_allowed($user,$module,'purchaseProducts')
        && !tt_user_can_master($user,'purchase_products','View')&&!tt_user_can_master($user,'purchase_products','Use');
    $paymentPresets=os_workflow_selector_allowed($user,$module,'paymentPresets');
    $contractMasters=[];
    if(os_workflow_selector_allowed($user,$module,'contractMasters')){
        foreach(['products','product_settings','export_documents','export_terms'] as $type){
            if(!tt_user_can_master($user,$type,'View')&&!tt_user_can_master($user,$type,'Use'))$contractMasters[]=$type;
        }
    }
    if(!$millLanding&&!$locations&&!$banks&&!$partyRoles&&!$products&&!$paymentPresets&&!$contractMasters)return $options;
    $masters=tt_list_masters();
    if($millLanding){
        $options['millLanding']=os_mill_landing_rows($user,$masters['mills']??[]);
        $options['millLandingDefaultEntity']=os_entity($user,'TTI')?'TTI':(os_entity($user,'BRM')?'BRM':'');
    }
    if($paymentPresets)$options['export_payment_terms']=os_export_payment_preset_rows($masters);
    foreach($contractMasters as $type){
        $options[$type]=[];
        foreach($masters[$type]??[] as $row){
            $values=$row['values'];
            if($type==='products')$values[19]=''; // Internal profile notes are not contract specifications.
            $options[$type][]=['id'=>$row['id'],'values'=>$values];
        }
    }
    if($locations)$options['locations']=os_workflow_location_rows($user,(array)($masters['mills']??[]));
    if($banks)$options['documentBanks']=os_export_document_bank_rows($user,(array)($masters['banks']??[]));
    if($partyRoles){
        $options['business_parties']=[];
        foreach((array)($masters['business_parties']??[]) as $row){
            $values=(array)($row['values']??[]);
            $roles=array_map('strtolower',tt_business_party_categories($values[2]??''));
            if(!array_intersect($roles,$partyRoles)||stripos((string)($values[10]??''),'inactive')!==false)continue;
            $options['business_parties'][]=['id'=>$row['id']??'','values'=>[$values[0]??'',$values[1]??'',$values[2]??'']];
        }
    }
    if($products){
        $options['purchase_products']=[];
        foreach((array)($masters['purchase_products']??[]) as $row){
            $values=(array)($row['values']??[]);
            if(stripos((string)($values[8]??''),'inactive')!==false)continue;
            $choice=array_fill(0,11,'');
            foreach([0,1,2,3,8,10] as $field)$choice[$field]=$values[$field]??'';
            $options['purchase_products'][]=['id'=>$row['id']??'','values'=>$choice];
        }
    }
    return $options;
}

/** Selector Use does not expose an unrelated payroll or banking Master record. */
function os_bootstrap_masters(array $u): array {
    $out=[];
    foreach(tt_list_masters() as $type=>$rows){
        $view=tt_user_can_master($u,$type,'View');$use=tt_user_can_master($u,$type,'Use');
        if(!$view&&!$use)continue;
        $out[$type]=[];
        foreach((array)$rows as $row){
            if(!is_array($row))continue;
            if(!$view&&in_array($type,['banks','salary_staff'],true)){
                $v=array_values((array)($row['values']??[]));$clean=array_fill(0,count($v),'');
                $fields=$type==='banks'?[0,1,3,4,7,13]:[0,1,2];
                foreach($fields as $i)if(isset($v[$i]))$clean[$i]=$v[$i];
                $row=['id'=>$row['id']??'','values'=>$clean];
            }
            if($type==='companies')$row=tt_public_company_master($u,$row);
            if(!$view&&$type==='companies'){
                $v=array_values((array)($row['values']??[]));if(array_key_exists(13,$v))$v[13]='[]';
                $row=['id'=>$row['id']??'','values'=>$v];
            }
            $out[$type][]=$row;
        }
    }
    return $out;
}
function os_root_projection(array $u,array $root): ?array {
    unset($root['deletedFi']);
    if(os_owner($u))return $root;
    $exports=os_any($u,'Exports',['home','active','contracts','contract','bags','production','loading','fi','customs','bl','commercial','coo','certs','cover','tg','lcdraft','print','history','cancelled']);
    $mill=os_any($u,'Mill',['instructions','newbags','production','export','reports']);
    if(!$exports&&!$mill)return null;
    $flat=$u['permissions']['Exports']??[];
    $full=$flat==='all'||(is_array($flat)&&in_array('View',$flat,true));
    $out=[];$contracts=[];$refs=[];
    $commercial=$full||os_any($u,'Exports',['contracts','contract','commercial','customs','print','fi','cover','tg','lcdraft']);
    foreach((array)($root['contracts']??[]) as $row){
        if(!is_array($row)||!os_scope($u,$row,$root,false))continue;
        if(!$exports&&!$full&&!os_location($u,'TTI Rice Mills')){
            $matched=false;
            foreach((array)($root['millSync']['exportLoading']??[]) as $sync)if(($sync['contractRef']??'')===($row['ref']??''))foreach((array)($sync['plan']['allocations']??[]) as $allocation)if(os_location($u,(string)($allocation['name']??'')))$matched=true;
            foreach((array)($root['millSync']['newExportBags']??[]) as $sync)if(($sync['contractRef']??'')===($row['ref']??'')&&os_location($u,(string)($sync['deliverTo']??'TTI Rice Mills')))$matched=true;
            if(!$matched)continue;
        }
        $refs[(string)($row['ref']??'')]=true;
        $clean=$commercial?$row:os_fields($row,'id ref seller customerId status cancelled commodity product variety productIdentityCode baseVariety riceType productStage brokenText brokenGrade quality packings packingUnit inspection shippingLine');
        if(!$commercial&&$exports&&os_any($u,'Exports',['loading','active','home'])){
            $clean+=os_fields($row,'qty tolerance containers received issued shipmentMode');
        }
        if(!$commercial&&isset($clean['packings']))$clean['packings']=array_map('os_physical_packing',(array)$clean['packings']);
        $contracts[]=$clean;
    }
    $loadExport=os_any($u,'Exports',['loading','active','commercial','customs','print']);
    $out['contracts']=$contracts;$shipments=[];
    $documentFields=['bagOrders'=>'bags','production'=>'production','loading'=>'loading','loadingPlan'=>'loading','loadingProgrammeNo'=>'loading','customs'=>'customs','bl'=>'bl','commercial'=>'commercial','coo'=>'coo','certs'=>'certs','covering'=>'cover','tgdocs'=>'tg','lc'=>'lcdraft','lcId'=>'lcdraft','tg'=>'tg','tgDocs'=>'tg','tgInvoice'=>'tg','tgPacking'=>'tg','tgRelationship'=>'tg'];
    foreach((array)($root['shipments']??[]) as $row){
        if(!is_array($row)||!isset($refs[(string)($row['contractRef']??'')]))continue;
        if(!$exports&&!empty($row['loadingPlan']['outsideDirect']))continue;
        if($full){$shipments[]=$row;continue;}
        $clean=os_fields($row,'id kind contractRef parentProcessId lotId status completed cancelled seller buyer containers plannedQty shipmentMode lotDate shipmentDate millLoadingCompleted millLoadingCompletedAt');
        foreach($documentFields as $field=>$icon)if($exports&&os_any($u,'Exports',[$icon,'print'])&&array_key_exists($field,$row))$clean[$field]=$row[$field];
        if($exports&&os_any($u,'Exports',['history']))foreach(['history','versions','documentActivity'] as $field)if(isset($row[$field]))$clean[$field]=$row[$field];
        if($exports&&isset($row['documentActivity'])&&!isset($clean['documentActivity']))$clean['documentActivity']=array_values(array_filter((array)$row['documentActivity'],static fn($r)=>is_array($r)&&os_any($u,'Exports',[os_activity_icon((string)($r['document']??'')),'print'])));
        if($exports&&os_any($u,'Exports',['commercial','bl','coo','cover','print'])&&isset($row['bl'])&&!isset($clean['bl'])){
            $fields=os_any($u,'Exports',['coo'])?'consignee notify additionalNotifyParties description blNo vessel voyage onBoardDate':'consignee notify';
            $clean['bl']=os_fields((array)$row['bl'],$fields);
        }
        if($exports&&os_any($u,'Exports',['print','active']))foreach(['completedAt','completedBy','completionSnapshot','documentParties','partySnapshot','companySnapshot','buyerSnapshot','notifySnapshot','next','reopenedAt','reopenReason'] as $f)if(array_key_exists($f,$row))$clean[$f]=$row[$f];
        if($exports)foreach(['uploadedDocuments','finalUploads'] as $field)if(isset($row[$field]))$clean[$field]=array_values(array_filter((array)$row[$field],static fn($doc)=>is_array($doc)&&os_any($u,'Exports',[ep_document_icon((string)($doc['finalDocument']['category']??$doc['type']??$doc['name']??'')),'print'])));
        if($mill||($exports&&os_any($u,'Exports',['loading','commercial','customs','print']))){
            $clean['millActuals']=[];$allocated=false;foreach((array)($row['loadingPlan']['allocations']??[]) as $a)if(os_location($u,(string)($a['name']??'')))$allocated=true;
            $corn=os_corn(os_contract($root,(string)($row['contractRef']??''))??[]);
            foreach((array)($row['millActuals']??[]) as $actual)if(is_array($actual)){$shown=$loadExport?$actual:os_actual_projection($u,$actual,$allocated,$corn);if($shown!==null)$clean['millActuals'][]=$shown;}
            if(isset($row['loadingPlan'])){$clean['loadingPlan']=$row['loadingPlan'];if(!$loadExport)$clean['loadingPlan']['allocations']=os_visible_allocations($u,(array)($row['loadingPlan']['allocations']??[]));}
            if(!$exports&&isset($row['customs']['exporter']))$clean['customs']=['exporter'=>$row['customs']['exporter']];
        }
        $shipments[]=$clean;
    }
    $out['shipments']=$shipments;
    foreach(['newExportBags'=>['bags',['newbags','production']],'productionInstructions'=>['production',['instructions','production']],'exportLoading'=>['loading',['export']]] as $field=>[$icon,$millIcons]){
        if(!array_key_exists($field,(array)($root['millSync']??[])))continue;
        if(!$full&&!os_any($u,'Exports',[$icon])&&!os_any($u,'Mill',$millIcons))continue;
        $rows=[];
        foreach((array)($root['millSync'][$field]??[]) as $r){if(!is_array($r)||!isset($refs[(string)($r['contractRef']??'')]))continue;
            if(!os_any($u,'Exports',[$icon])){if($field==='exportLoading'){$r['plan']['allocations']=os_visible_allocations($u,(array)($r['plan']['allocations']??[]));if(!$r['plan']['allocations'])continue;}elseif(!os_scope($u,$r,$root))continue;}
            $rows[]=($full||($field==='newExportBags'&&os_any($u,'Exports',[$icon])))?$r:os_mill_sync($field,$r);
        }
        $out['millSync'][$field]=$rows;
    }
    foreach(['customers'=>['contracts','contract','commercial','bl','coo','cover','print'],'suppliers'=>['bags'],'fi'=>['fi','customs'],'audits'=>['history'],'alerts'=>['home','active','history'],'settings'=>['contracts','contract','commercial','customs','print'],'deletedShipments'=>['active'],'cancelledContracts'=>['contracts','contract']] as $field=>$icons){
        if(($full||($exports&&os_any($u,'Exports',$icons)))&&array_key_exists($field,$root))$out[$field]=$root[$field];
    }
    if($exports&&!isset($out['audits']))$out['audits']=array_values(array_filter((array)($root['audits']??[]),static fn($r)=>is_array($r)&&os_any($u,'Exports',[os_activity_icon((string)($r['area']??''))])));
    // Historical party details follow the authorized contracts/orders, unless Master access grants the selector itself.
    if(isset($out['customers'])&&!tt_user_can_master($u,'export_customers','View')&&!tt_user_can_master($u,'export_customers','Use')){
        $ids=[];foreach($contracts as $c)if(isset($c['customerId']))$ids[(string)$c['customerId']]=true;
        $out['customers']=array_values(array_filter((array)$out['customers'],static fn($r)=>is_array($r)&&isset($ids[(string)($r['id']??'')])));
    }
    if(isset($out['suppliers'])&&!tt_user_can_master($u,'business_parties','View')&&!tt_user_can_master($u,'business_parties','Use')){
        $ids=[];foreach((array)($root['millSync']['newExportBags']??[]) as $r)if(isset($refs[(string)($r['contractRef']??'')]))foreach(['supplier','supplierId'] as $f)if(isset($r[$f]))$ids[(string)$r[$f]]=true;
        $out['suppliers']=array_values(array_filter((array)$out['suppliers'],static fn($r)=>is_array($r)&&(isset($ids[(string)($r['id']??'')])||isset($ids[(string)($r['name']??'')]))));
    }
    // Root-wide financial/history collections need a full company scope until a row carries a provable owner.
    foreach(['fi','audits','alerts','deletedShipments','cancelledContracts'] as $field)if(isset($out[$field])&&!os_owner($u))$out[$field]=array_values(array_filter((array)$out[$field],static function($r)use($u,$refs,$root,$field){
        if(!is_array($r))return false;
        if($field==='cancelledContracts'&&isset($r['seller']))return os_scope($u,$r,$root,false);
        $ref=(string)($r['contractRef']??'');
        if($ref!==''){
            if(isset($refs[$ref]))return true;
            // The contract row is gone after cancellation. Its immutable marker
            // retains the entity proof for the cancellation's audit event.
            if($field==='audits')foreach((array)($root['cancelledContracts']??[]) as $marker)if(is_array($marker)&&($marker['contractRef']??'')===$ref&&isset($marker['seller'])&&os_scope($u,$marker,$root,false))return true;
            return false;
        }
        if(isset($r['entity'])||isset($r['exporter'])||isset($r['seller']))return os_scope($u,$r,$root,false);
        return os_entity($u,'TTI')&&os_entity($u,'BRM')&&os_entity($u,'TG');
    }));
    if($mill&&!$exports)$out['alerts']=array_values(array_filter((array)($root['alerts']??[]),static fn($r)=>is_array($r)&&($r['area']??'')==='MILL ACTUALS'&&isset($refs[(string)($r['contractRef']??'')])&&(!isset($r['userId'])||(int)$r['userId']===(int)($u['id']??0))));
    if(isset($root['version']))$out['version']=$root['version'];
    return $out;
}
function os_project(array $u,array $values,array $meta=[]): array {
    $public=tt_inv_public_values($values,$meta);$out=[];$restricted=$public['restrictedKeys'];$root=os_root($values);
    foreach($public['values'] as $key=>$json){
        if($key==='transtrade_export_v3_operational'){$next=os_root_projection($u,$root);if($next!==null)$out[$key]=tt_inv_json($next);else $restricted[]=$key;continue;}
        if(!os_key_visible($u,$key)){$restricted[]=$key;continue;}
        $data=json_decode((string)$json,true);if(!is_array($data)){$restricted[]=$key;continue;}
        if($key==='tt40instructionseen'&&!os_owner($u)){$name=strtolower(trim((string)($u['full_name']??$u['username']??'')));$data=array_intersect_key($data,[$name=>true]);}
        elseif(array_is_list($data)){
            $data=array_values(array_filter($data,static fn($r)=>is_array($r)&&os_scope($u,$r,$root,!os_export_key_visible($u,$key),in_array($key,['tt30ship','tt32exportsync','tt35exmill','tt35exload','tt40exinstructions'],true))));
            if(!os_owner($u)&&os_any($u,'Mill',['oldbags'])&&in_array($key,['tt30slips','tt30prod'],true)){
                $otherIcons=array_values(array_diff(os_key_grants()[$key],['oldbags']));
                if(!os_any($u,'Mill',$otherIcons)&&!os_export_key_visible($u,$key)){
                    $fields=$key==='tt30prod'?'id entity millId millName date shift arrivalPackingVersion arrivalPackingQty':'id entity millId millName mill locationName arrivalDate unloadingDate bags slip truck broker party';
                    $data=array_map(static fn($r)=>os_fields($r,$fields),$data);
                }
            }
            if(in_array($key,['tt35localsales','tt35exportersale'],true)&&!os_any($u,'Mill',['local','reports'])&&!os_owner($u))$data=array_map(static fn($r)=>os_fields($r,'id entity mill millName locationName commodity product variety brand date bags kg qty quantity loads'),$data);
            if(in_array($key,['tt30petty','tt33pettyexp'],true)&&!os_any($u,'Mill',['petty'])&&!os_owner($u)){
                $source=$key==='tt30petty'?'tt37usedbags':'tt37processingexpenses';$prefix=$key==='tt30petty'?'UB-':'PE-';$vouchers=[];
                foreach(tt_inv_rows($values,$source) as $r)if(os_scope($u,$r,$root))$vouchers[$prefix.substr((string)($r['id']??''),-6)]=true;
                $data=array_values(array_filter($data,static fn($r)=>isset($vouchers[(string)($r['voucher']??'')])));
            }
        }elseif(!os_scope($u,$data,$root,!os_export_key_visible($u,$key))){$restricted[]=$key;continue;}
        $out[$key]=tt_inv_json($data);
    }
    return ['values'=>$out,'meta'=>array_intersect_key($public['meta'],$out),'restrictedKeys'=>array_values(array_unique($restricted))];
}

function os_identity(mixed $row): string {
    if(is_array($row)&&isset($row['poNo'])&&(isset($row['line'])||isset($row['lineId'])))return 'po|'.($row['contractRef']??'').'|'.$row['poNo'].'|'.($row['line']??$row['lineId']);
    if(is_array($row)&&isset($row['contractRef'],$row['plan']))return 'loading|'.$row['contractRef'].'|'.($row['shipmentId']??$row['lotId']??'');
    if(is_array($row)&&isset($row['contractRef'],$row['packings'],$row['production']))return 'production|'.$row['contractRef'];
    if(is_array($row))foreach(['id','key','ref','lotRecordId','productionId','sourceRecordId','poNo','number'] as $field)if(isset($row[$field])&&(string)$row[$field]!=='')return $field.'|'.(string)$row[$field];
    if(is_array($row)&&isset($row['type'],$row['name'],$row['packIndex']))return 'allocation|'.$row['type'].'|'.$row['name'].'|'.$row['packIndex'];
    return 'value|'.hash('sha256',tt_inv_json($row));
}
/** Rebuild only omitted protected facts; visible omissions retain existing deletion semantics. */
function os_rebuild(mixed $old,mixed $visible,mixed &$incoming,string $path=''): mixed {
    if(operations_same_value($incoming,$visible))return $old;
    if(!is_array($old)||!is_array($visible)||!is_array($incoming))return $incoming;
    if(array_is_list($old)&&array_is_list($visible)&&array_is_list($incoming)){
        if($path==='audits')return ep_merge_audits($old,$incoming);
        if(operations_same_value($old,$visible))return $incoming;
        if(count($old)===count($visible)&&count($old)===count($incoming)&&!array_filter($old,static fn($r)=>!str_starts_with(os_identity($r),'value|'))){
            $out=[];foreach($incoming as $i=>&$row)$out[]=os_rebuild($old[$i],$visible[$i],$row,$path);unset($row);return $out;
        }
        $before=$seen=$submitted=$identities=[];
        foreach($old as $row){$id=os_identity($row);if(isset($before[$id]))throw new DomainException('Shared record identities need review in '.($path?:'the shared list').'.');$before[$id]=$row;}
        foreach($visible as $row)$seen[os_identity($row)]=$row;
        foreach($incoming as $index=>$row){
            $id=os_identity($row);if(isset($identities[$id]))throw new DomainException('Shared record identities must be unique in '.($path?:'the shared list').'.');$identities[$id]=true;
            if(isset($before[$id])&&!isset($seen[$id])){
                // An older tab can echo unchanged records after its access narrows.
                // Keep the server original, discard the echo from the write intent,
                // and never return it in the actor-scoped acknowledgement.
                if(!operations_same_value($before[$id],$row))throw new DomainException('A cached record is outside your current access and cannot be changed. Reopen this module and retry your entry. No changes were saved.');
                unset($incoming[$index]);continue;
            }
            $submitted[$id]=$row;
        }
        $incoming=array_values($incoming);
        if(count($old)===count($visible)&&operations_same_value($old,$visible))return $incoming;
        $out=[];$accepted=[];foreach($old as $row){$id=os_identity($row);if(!isset($seen[$id]))$out[]=$row;elseif(isset($submitted[$id])){$out[]=os_rebuild($row,$seen[$id],$submitted[$id],$path);$accepted[$id]=$submitted[$id];unset($submitted[$id]);}}
        foreach($submitted as $id=>$row){$out[]=$row;$accepted[$id]=$row;}
        foreach($incoming as &$row)$row=$accepted[os_identity($row)];unset($row);return $out;
    }
    if($old!==[]&&array_is_list($old)!==array_is_list($incoming)&&$incoming!==[])throw new DomainException('Shared record shape cannot change.');
    $out=$incoming;
    foreach($old as $key=>$value){
        if(!array_key_exists($key,$visible)){if(array_key_exists($key,$incoming)&&!ep_empty($incoming[$key])&&!operations_same_value($value,$incoming[$key]))throw new DomainException('A cached field is outside your current access and cannot be changed. Reopen this module and retry your entry. No changes were saved.');unset($incoming[$key]);$out[$key]=$value;}
        elseif(array_key_exists($key,$incoming))$out[$key]=os_rebuild($value,$visible[$key],$incoming[$key],$path===''?(string)$key:$path.'.'.$key);
    }
    return $out;
}
function os_prepare_write(array $u,string $key,string $incomingJson,array $values): string {
    $public=tt_inv_public_values($values)['values'];$visible=os_project($u,$values)['values'];
    if(!array_key_exists($key,$visible)&&isset($values[$key]))throw new DomainException('This workflow is outside your shared record access.');
    if($key!=='transtrade_export_v3_operational'&&!os_key_visible($u,$key))throw new DomainException('This workflow is outside your shared record access.');
    $incoming=json_decode($incomingJson,true,512,JSON_THROW_ON_ERROR);if(!is_array($incoming))throw new InvalidArgumentException('Shared records must be JSON objects or lists.');
    // Physical confirmation baselines are server-computed; legacy clients may still send a stale display snapshot.
    if($key===TT_INV_CONFIRMATIONS)$incoming=json_decode(tt_inv_public_values([$key=>$incomingJson])['values'][$key],true,512,JSON_THROW_ON_ERROR);
    $old=json_decode((string)($public[$key]??($key==='transtrade_export_v3_operational'?'{}':'[]')),true);
    $shown=json_decode((string)($visible[$key]??'[]'),true);
    $partial=[];
    if($key==='transtrade_export_v3_operational'){
        if (array_key_exists('deletedFi', $incoming)) throw new DomainException('FI deletion history cannot be changed.');
        // Exclude the private archive from reconstruction. The authoritative merge retains it.
        unset($old['deletedFi']);
        foreach((array)($shown['shipments']??[]) as $lot)foreach((array)($lot['millActuals']??[]) as $actual)if(!empty($actual['_ttPartialActual']))$partial[(string)($lot['id']??'')][os_identity($actual)]=true;
        foreach($old['shipments']??[] as $i=>$lot)foreach($lot['millActuals']??[] as $j=>$actual)if(isset($partial[(string)($lot['id']??'')][os_identity($actual)]))$old['shipments'][$i]['millActuals'][$j]['contributions']=os_actual_contributions($actual);
    }
    try{$rebuilt=os_rebuild($old,$shown,$incoming);}catch(DomainException $error){
        $label=['transtrade_export_v3_operational'=>'Shipment documents','tt40exinstructions'=>'Linked loading instructions','tt30ship'=>'Linked Mill loading','tt30bags'=>'Linked bag orders','tt30prodinst'=>'Linked production instructions'][$key]??'Shared workflow';
        throw new DomainException($label.': '.$error->getMessage(),0,$error);
    }
    foreach($rebuilt['shipments']??[] as $i=>$lot)foreach($lot['millActuals']??[] as $j=>$actual)if(isset($partial[(string)($lot['id']??'')][os_identity($actual)]))$rebuilt['shipments'][$i]['millActuals'][$j]=os_actual_totals($actual,(array)($actual['contributions']??[]),os_corn(os_contract($rebuilt,(string)($lot['contractRef']??''))??[]));
    $next=$values;$next[$key]=tt_inv_json($rebuilt);
    $projected=os_project($u,$next)['values'][$key]??null;
    if($projected===null)throw new DomainException('The submitted shared records are outside your company or location.');
    // Every nonempty submitted fact must survive its authorization projection.
    $check=static function($input,$allowed)use(&$check):bool{
        if(operations_same_value($input,$allowed))return true;
        if(!is_array($input))return operations_same_value($input,$allowed);
        if(!is_array($allowed))return ep_empty($input);
        if(array_is_list($input)){
            $index=[];foreach($allowed as $row)$index[os_identity($row)]=$row;
            foreach($input as $row){$id=os_identity($row);if(!array_key_exists($id,$index)||!$check($row,$index[$id]))return false;}return true;
        }
        foreach($input as $field=>$value)if(!array_key_exists($field,$allowed)?!ep_empty($value):!$check($value,$allowed[$field]))return false;
        return true;
    };
    if(!$check($incoming,json_decode($projected,true)))throw new DomainException('The submitted shared records include unauthorized facts.');
    if($key==='transtrade_export_v3_operational'){
        $strip=static function($v)use(&$strip){if(!is_array($v))return $v;unset($v['_ttAllocationIndex'],$v['_ttPartialActual']);return array_map($strip,$v);};
        return tt_inv_json($strip($rebuilt));
    }
    return $next[$key];
}
