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

try{
    $user=tt_require_login();
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')pt_context_response(['ok'=>false,'error'=>'This Paltai view is read only.'],405);
    if(!tt_user_can_open_module($user,'Mill')||(!tt_user_can_module_action($user,'Mill','production','Create')&&!tt_user_can_module_action($user,'Mill','production','Edit'))){
        pt_context_response(['ok'=>false,'error'=>'Production entry permission is required.'],403);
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
    $stock=pt_available_stock($values,$scope,$date);
    $destinations=pt_destinations($values,$scope,$stock);$sources=[];
    foreach($destinations as $name)if(($stock[$name]??0)>0)$sources[]=['name'=>$name,'kg'=>$stock[$name]];
    $bills=tt_inv_rows($values,'tt38labourbills');$books=ml_read_accounts();$history=[];
    foreach(array_reverse(tt_inv_rows($values,'tt32stockadj')) as $row){
        if(($row['paltaiVersion']??0)!==2||!tt_inv_same_scope($scope,$row))continue;
        $history[]=array_intersect_key($row,array_flip(['id','date','from','to','weightKg','labourContractor']))+pt_context_bill_status(pt_covered_bill($bills,$row),$books);
        if(count($history)>=10)break;
    }
    $contractor=$contractors[(string)($_GET['contractorId']??'')]??'';$to=(string)($_GET['to']??'');
    $outputBagSize=(float)($_GET['outputBagSize']??0);
    $coverage=$contractor!==''&&in_array($to,$destinations,true)?pt_context_bill_status(pt_covered_bill($bills,$scope+['date'=>$date,'to'=>$to,'labourContractor'=>$contractor,'outputBagSize'=>$outputBagSize]),$books):null;
    pt_context_response(['ok'=>true,'date'=>$date,'sources'=>$sources,'destinations'=>$destinations,'contractors'=>(object)$contractors,'coverage'=>$coverage,'history'=>$history]);
}catch(Throwable $e){
    error_log('Paltai context: '.$e->getMessage());pt_context_response(['ok'=>false,'error'=>'The saved Paltai stock and labour information could not be checked.'],500);
}
