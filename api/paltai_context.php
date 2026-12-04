<?php
declare(strict_types=1);

require dirname(__DIR__).'/auth_store.php';
require_once dirname(__DIR__).'/inventory_reconciliation.php';
require_once __DIR__.'/operations_scope.php';
require_once __DIR__.'/mill_liabilities_store.php';
require_once __DIR__.'/mill_source_amend_store.php';
define('TT_SETTLEMENTS_FUNCTIONS_ONLY',true);
require_once __DIR__.'/supplier_settlements.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function pt_context_response(array $result,int $status=200):never {
    http_response_code($status);echo tt_inv_json($result);exit;
}

function pt_context_link_scope(array $user,array $scope):bool {
    return in_array($scope['entity'],['TTI','BRM'],true)&&$scope['millName']!==''&&tt_user_can_open_module($user,'Mill')&&tt_user_can_module_action($user,'Mill','labour','Edit')&&
        tt_user_can_module_action($user,'Mill','production','View')&&
        tt_user_business_entity($user,(string)$scope['entity'],'Edit')&&os_location($user,(string)$scope['millName']);
}

function pt_context_transfer(array $values,array $scope,string $id):array {
    $matches=array_values(array_filter(tt_inv_rows($values,'tt32stockadj'),static fn($r)=>
        (string)($r['id']??'')===$id&&($r['paltaiVersion']??null)===2&&($r['type']??'')==='Paltai Transfer'&&tt_inv_same_scope($scope,$r)));
    if(count($matches)!==1)throw new DomainException('Open the saved Paltai transfer for this company and mill.');
    return $matches[0];
}

function pt_context_posted_bill(array $bill,array $books):bool {
    $key='MILL|'.$bill['entity'].'|'.($bill['millId']??'').'|tt38labourbills|'.$bill['id'];
    $link=$books['millLiabilities'][$key]??[];
    $journal=$books['journals'][$link['journalId']??'']??[];
    $payable=$books['supplierBills'][$link['billId']??'']??[];
    return ($link['status']??'')==='Posted'&&($journal['status']??'')==='Posted'&&
        ($journal['meta']['millSourceKey']??'')===$key&&($payable['entity']??'')===$bill['entity']&&
        !in_array($payable['status']??'',['Cancelled','Deleted','Reversed'],true);
}

function pt_context_bill_options(array $values,array $books,array $transfer,array $work,array $claims):array {
    $options=[];$pending=$work['pendingKg']??0.;
    if($pending<=0)return [];
    foreach(tt_inv_rows($values,'tt38labourbills') as $bill){
        if(!pt_active_bill($bill)||!pt_is_billing_scope($bill,$transfer)||!pt_context_posted_bill($bill,$books))continue;
        foreach($bill['lines']??[] as $index=>$line){
            $unit=pt_historical_unit($line,$transfer,true);if(!$unit)continue;
            $multiplier=$unit==='bag'?(float)$transfer['outputBagSize']:1.;
            $available=round(max(0.,((float)$line['qty']-($claims[$bill['id'].':'.$index]??0.))*$multiplier),3);
            if($available<=0)continue;
            $options[]=['billId'=>(string)$bill['id'],'reference'=>(string)($bill['billNo']??$bill['ref']??''),'periodTo'=>$bill['till'],
                'lineIndex'=>$index,'lineFingerprint'=>pt_line_fingerprint($line),'label'=>$line['label'],'availableKg'=>$available,'maxKg'=>min($pending,$available)];
        }
    }
    return $options;
}

function pt_context_save_billing_link(array $values,array $books,array $user,array $scope,array $body,string $now):array {
    $id=(string)($body['transferId']??'');$transfer=pt_context_transfer($values,$scope,$id);
    $links=tt_inv_rows($values,PT_BILL_LINKS);$bills=tt_inv_rows($values,'tt38labourbills');$transfers=tt_inv_rows($values,'tt32stockadj');
    $billId=(string)($body['billId']??'');$index=$body['lineIndex']??null;$fingerprint=(string)($body['lineFingerprint']??'');
    $kg=is_numeric($body['kg']??null)?(float)$body['kg']:0.;$reason=trim((string)($body['reason']??''));
    $request=(string)($body['requestId']??'');
    if(!is_int($index)||$index<0||!is_finite($kg)||$kg<=0||abs(round($kg,3)-$kg)>.0000001||strlen($reason)<3||strlen($reason)>500||!preg_match('/^[a-z0-9-]{16,80}$/D',$request)){
        throw new InvalidArgumentException('Choose the bill line and a positive weight, and record the reason for the link.');
    }
    $claim=['transferId'=>$id,'billId'=>$billId,'lineIndex'=>$index,'lineFingerprint'=>$fingerprint,'kg'=>$kg,'reason'=>$reason];
    $coverage=pt_bill_coverage($bills,$transfers,$links,$claimed);
    foreach($links as $saved){
        if(($saved['requestId']??'')!==$request)continue;
        if(array_intersect_key($saved,$claim)!=$claim)throw new DomainException('This link was already submitted with different details. Reopen the transfer.');
        return ['value'=>$values[PT_BILL_LINKS],'work'=>pt_context_work_status($coverage[$id],$books)];
    }
    $option=null;
    foreach(pt_context_bill_options($values,$books,$transfer,$coverage[$id],$claimed) as $item){
        if($item['billId']===$billId&&$item['lineIndex']===$index&&hash_equals($item['lineFingerprint'],$fingerprint)){$option=$item;break;}
    }
    if(!$option||$kg>$option['maxKg'])throw new DomainException('The posted line or its available weight changed. Reopen the transfer to review it.');
    $links[]=$claim+['requestId'=>$request,'at'=>$now,'userId'=>(int)$user['id'],'by'=>(string)($user['full_name']??$user['username']??'')];
    $updated=pt_bill_coverage($bills,$transfers,$links);
    if(abs($coverage[$id]['pendingKg']-$updated[$id]['pendingKg']-$kg)>.0005)throw new DomainException('The link overlaps existing coverage for this transfer.');
    foreach($coverage as $other=>$previous){
        if((string)$other!==$id&&($updated[$other]['pendingKg']??0)>$previous['pendingKg'])throw new DomainException('This weight is already allocated to another Paltai transfer.');
    }
    return ['value'=>tt_inv_json($links),'work'=>pt_context_work_status($updated[$id],$books)];
}

function pt_context_bill_status(?array $source,array $books):array {
    if(!$source)return ['state'=>'Pending labour bill','reference'=>''];
    $entity=(string)$source['entity'];$id=(string)$source['id'];
    $key='MILL|'.$entity.'|'.($source['millId']??'').'|tt38labourbills|'.$id;
    $link=$books['millLiabilities'][$key]??[];
    $journal=$books['journals'][$link['journalId']??'']??[];
    $bill=$books['supplierBills'][$link['billId']??'']??[];
    $paid=false;
    if(($link['status']??'')==='Posted'&&($journal['status']??'')==='Posted'&&($journal['meta']['millSourceKey']??'')===$key&&($bill['entity']??'')===$entity){
        $allocations=(array)($bill['receiptAllocations']??[]);
        $paid=$allocations?array_sum(array_map(static fn($a)=>ss_component_capacity($books,$entity,$bill,$a)['total'],$allocations))<.005:
            in_array($bill['status']??'',['Paid','Settled'],true);
    }
    return ['state'=>$paid?'Paid':'Already billed','reference'=>(string)($source['billNo']??$source['ref']??'')];
}

function pt_context_work_status(array $work,array $books):array {
    $status=array_map(static fn($bill)=>pt_context_bill_status($bill,$books),$work['bills']);
    $state=$work['coveredKg']<=0?'Pending labour bill':($work['pendingKg']>0?'Partially billed':'Paid');
    if($state==='Paid'&&array_filter($status,static fn($item)=>$item['state']!=='Paid'))$state='Already billed';
    return ['state'=>$state,'reference'=>implode(', ',array_filter(array_column($status,'reference'))),'coveredKg'=>$work['coveredKg'],'pendingKg'=>$work['pendingKg']];
}

try{
    $user=tt_require_login();
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){
        $raw=tt_accounts_input();if(strlen($raw)>8192)pt_context_response(['ok'=>false,'error'=>'Link request too large.'],413);
        $body=json_decode($raw,true);if(!is_array($body)||!tt_verify_csrf((string)($body['csrf']??'')))pt_context_response(['ok'=>false,'error'=>'Refresh the session before linking the bill.'],419);
        $scope=['entity'=>(string)($body['entity']??''),'millName'=>trim((string)($body['millName']??''))];
        if(!pt_context_link_scope($user,$scope))pt_context_response(['ok'=>false,'error'=>'Labour Edit permission at this mill is required.'],403);
        $saved=msa_write(PT_BILL_LINKS,$user,static fn($values,$books,$now)=>pt_context_save_billing_link($values,$books,$user,$scope,$body,$now));
        pt_context_response(['ok'=>true,'coverage'=>$saved['work']]);
    }
    if($method!=='GET')pt_context_response(['ok'=>false,'error'=>'Method not allowed.'],405);
    if(($_GET['view']??'')==='bill-links'){
        $scope=['entity'=>(string)($_GET['entity']??''),'millName'=>trim((string)($_GET['millName']??''))];
        if(!pt_context_link_scope($user,$scope))pt_context_response(['ok'=>false,'error'=>'Labour Edit permission at this mill is required.'],403);
        tt_release_read_session();$values=tt_inv_read_values();$books=ml_read_accounts();
        $id=(string)($_GET['transferId']??'');$transfer=pt_context_transfer($values,$scope,$id);
        $work=pt_bill_coverage(tt_inv_rows($values,'tt38labourbills'),tt_inv_rows($values,'tt32stockadj'),tt_inv_rows($values,PT_BILL_LINKS),$claims)[$id];
        pt_context_response(['ok'=>true,'options'=>pt_context_bill_options($values,$books,$transfer,$work,$claims)]);
    }
    $labourView=($_GET['view']??'')==='labour';$section=$labourView?'labour':'production';
    if(!tt_user_can_open_module($user,'Mill')||(!tt_user_can_module_action($user,'Mill',$section,'Create')&&!tt_user_can_module_action($user,'Mill',$section,'Edit'))){
        pt_context_response(['ok'=>false,'error'=>($labourView?'Labour bill':'Production').' entry permission is required.'],403);
    }
    $scope=['entity'=>(string)($_GET['entity']??''),'millName'=>trim((string)($_GET['millName']??''))];
    if(!in_array($scope['entity'],['TTI','BRM'],true)||$scope['millName']===''||!os_entity($user,$scope['entity'])||!os_location($user,$scope['millName'])){
        pt_context_response(['ok'=>false,'error'=>'Choose a mill in your assigned company and location.'],403);
    }
    $date=(string)($_GET['date']??'');$today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d');
    if(!mr_valid_date($date)||$date>$today)pt_context_response(['ok'=>false,'error'=>'Enter the actual Paltai date, today or earlier.'],422);
    $masters=tt_list_masters();$known=false;
    foreach((array)($masters['mills']??[]) as $row){
        $v=(array)($row['values']??[]);
        if(tt_inv_norm((string)($v[0]??''))===tt_inv_location($scope)&&strcasecmp((string)($v[5]??'Active'),'Inactive')!==0)$known=true;
    }
    if(!$known)pt_context_response(['ok'=>false,'error'=>'Select the saved mill in this company.'],403);
    tt_release_read_session();
    $values=tt_inv_read_values();$contractors=pt_contractors($masters,$scope['entity']);
    if($labourView){
        $contractor=trim((string)($_GET['contractor']??''));$work=[];
        if(!in_array(strtolower($contractor),array_map('strtolower',$contractors),true))pt_context_response(['ok'=>false,'error'=>'Select a saved labour contractor.'],422);
        foreach(tt_inv_rows(pt_effects($values),'tt32labourfeed') as $item){
            if(!isset($item['pendingKg'])||$item['pendingKg']<=0||!tt_inv_same_scope($scope,$item)||$item['date']>$date||strcasecmp($item['labourContractor'],$contractor)!==0)continue;
            $work[]=array_intersect_key($item,array_flip(['id','paltaiSourceId','date','brand','particular','rate','bagSize','pendingKg','pendingBags']));
        }
        pt_context_response(['ok'=>true,'work'=>$work]);
    }
    $stock=pt_available_stock($values,$scope,$date);$broken=pt_broken_source_balances($values,$scope,$date,$stock);
    $destinations=pt_destinations($values,$scope,$stock);$sources=[];
    foreach($destinations as $name){
        $kg=$stock[$name]??0;if($kg<=0)continue;
        if(!tt_inv_is_byproduct($name)){$sources[]=['name'=>$name,'kg'=>$kg];continue;}
        foreach($broken[$name]??[] as $product=>$sourceKg){
            $variety=explode(' — ',$product,2)[0];
            $sources[]=['name'=>$name,'key'=>tt_inv_json([$name,$product]),'label'=>$variety.' — '.$name,'kg'=>$sourceKg,'sourceProduct'=>$product,
                'rawStockName'=>tt_product_display('RICE',tt_product_base($variety),'RAW',tt_product_type_from_name($variety))];
        }
    }
    $bills=tt_inv_rows($values,'tt38labourbills');$books=ml_read_accounts();$history=[];
    $transfers=tt_inv_rows($values,'tt32stockadj');$links=tt_inv_rows($values,PT_BILL_LINKS);$work=pt_bill_coverage($bills,$transfers,$links);
    foreach(array_reverse($transfers) as $row){
        if(($row['paltaiVersion']??0)!==2||!tt_inv_same_scope($scope,$row))continue;
        $entry=$work[(string)$row['id']];
        $history[]=array_intersect_key($row,array_flip(['id','date','from','to','weightKg','labourContractor']))+pt_context_work_status($entry,$books);
        if(count($history)>=10)break;
    }
    $contractor=$contractors[(string)($_GET['contractorId']??'')]??'';$to=(string)($_GET['to']??'');
    $size=(float)($_GET['outputBagSize']??0);$bags=(float)($_GET['outputBags']??0);$coverage=null;
    if($contractor!==''&&in_array($to,$destinations,true)){
        $preview=$scope+['id'=>'paltai-preview','type'=>'Paltai Transfer','paltaiVersion'=>2,'date'=>$date,'to'=>$to,'labourContractor'=>$contractor,'outputBagSize'=>$size,'weightKg'=>$size*$bags];
        if($size>0&&$bags>0&&is_finite($preview['weightKg']))$coverage=pt_context_work_status(pt_bill_coverage($bills,[...$transfers,$preview],$links)['paltai-preview'],$books);
        else{
            $candidate=pt_covered_bill($bills,$preview);
            $coverage=$candidate?['state'=>'Previous labour bill','reference'=>$candidate['billNo']??$candidate['ref']??'']:['state'=>'Pending labour bill','reference'=>''];
        }
    }
    pt_context_response(['ok'=>true,'date'=>$date,'sources'=>$sources,'destinations'=>$destinations,'contractors'=>(object)$contractors,'coverage'=>$coverage,'history'=>$history,'canLinkBill'=>pt_context_link_scope($user,$scope)]);
}catch(DomainException|InvalidArgumentException $e){
    pt_context_response(['ok'=>false,'error'=>$e->getMessage()],422);
}catch(Throwable $e){
    error_log('Paltai context: '.$e->getMessage());pt_context_response(['ok'=>false,'error'=>'The saved Paltai stock and labour information could not be checked.'],500);
}
