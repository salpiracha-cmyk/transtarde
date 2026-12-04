<?php
declare(strict_types=1);

require dirname(__DIR__).'/auth_store.php';
require_once dirname(__DIR__).'/inventory_reconciliation.php';
require_once __DIR__.'/operations_scope.php';
require_once __DIR__.'/mill_liabilities_store.php';
define('TT_SETTLEMENTS_FUNCTIONS_ONLY',true);
require_once __DIR__.'/supplier_settlements.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function pt_context_response(array $result,int $status=200):never {
    http_response_code($status);echo tt_inv_json($result);exit;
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
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')pt_context_response(['ok'=>false,'error'=>'This Paltai view is read only.'],405);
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
    $stock=pt_available_stock($values,$scope,$date);$physical=null;
    $destinations=pt_destinations($values,$scope,$stock);$sources=[];
    foreach($destinations as $name){
        $kg=$stock[$name]??0;if($kg<=0)continue;
        $source=['name'=>$name,'kg'=>$kg];
        if(tt_inv_is_byproduct($name)){
            $product=pt_broken_origin($values,$scope,$name,$date);if(!$product)continue;
            $physical??=pt_physical_available($values,$scope,$date);$source['kg']=min($kg,$physical[$product]??0);
            if($source['kg']<=0)continue;
            $variety=explode(' — ',$product,2)[0];$source['label']=$variety.' — '.$name;
            $source['rawStockName']=tt_product_display('RICE',tt_product_base($variety),'RAW',tt_product_type_from_name($variety));
        }
        $sources[]=$source;
    }
    $bills=tt_inv_rows($values,'tt38labourbills');$books=ml_read_accounts();$history=[];
    $transfers=tt_inv_rows($values,'tt32stockadj');$work=pt_bill_coverage($bills,$transfers);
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
        if($size>0&&$bags>0&&is_finite($preview['weightKg']))$coverage=pt_context_work_status(pt_bill_coverage($bills,[...$transfers,$preview])['paltai-preview'],$books);
        else{
            $candidate=pt_covered_bill($bills,$preview);
            $coverage=$candidate?['state'=>'Previous labour bill','reference'=>$candidate['billNo']??$candidate['ref']??'']:['state'=>'Pending labour bill','reference'=>''];
        }
    }
    pt_context_response(['ok'=>true,'date'=>$date,'sources'=>$sources,'destinations'=>$destinations,'contractors'=>(object)$contractors,'coverage'=>$coverage,'history'=>$history]);
}catch(Throwable $e){
    error_log('Paltai context: '.$e->getMessage());pt_context_response(['ok'=>false,'error'=>'The saved Paltai stock and labour information could not be checked.'],500);
}
