<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/report_workload.php';
require dirname(__DIR__).'/auth_store.php';
require_once __DIR__.'/business_reports_core.php';
require_once __DIR__.'/shipment_profitability_core.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');
function br_out(array $r,int $code=200):never {http_response_code($code);echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);exit;}
try {
    $user=tt_require_login();$origin=($_GET['origin']??'accounts')==='directors'?'Directors':'Accounts';
    if(!gm_permission($user,'DAILY','View',$origin))br_out(['ok'=>false,'error'=>'Group reporting permission and access to all three companies are required.'],403);
    $kind=dt_enum($_GET['report']??'arp',['arp','shipment'],'report');
    $write=$_SERVER['REQUEST_METHOD']==='POST'&&$kind==='shipment';
    if(!$write&&$_SERVER['REQUEST_METHOD']!=='GET')br_out(['ok'=>false,'error'=>'This report is read-only.'],405);
    $input=null;
    if($write){
        $raw=file_get_contents('php://input',false,null,0,1024*1024+1);
        if($raw===false||strlen($raw)>1024*1024)throw new DomainException('P&L working is too large.');
        $input=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($input))throw new DomainException('Invalid P&L working.');
        if(!tt_verify_csrf((string)($input['csrf']??'')))br_out(['ok'=>false,'error'=>'Session expired. Refresh before saving.'],419);
    }
    $date=gm_date($_GET['date']??(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d'));
    if(!$write){tt_release_read_session();tt_require_report_capacity();}
    $books=sp_read_books(TT_DATA_DIR.'/accounts.json');$ops=br_operations();$root=br_root($ops);$rates=dcd_group_rates($books,$date);
    if($kind==='arp'){
        $reviews=tt_fi_advice_read_json(TT_DATA_DIR.'/group-management.json');
        $books['partyCashflowReviews']=(array)($reviews['partyCashflowReviews']??[]);
        $result=br_arp($books,$ops,$root,$date,$rates);
    }
    else {
        require_once __DIR__.'/shipment_statement_core.php';
        $result=ss_report($books,$ops,$root,$date,gm_text($_GET['shipment']??'',200),($_GET['goods']??'1')==='1',gm_text($_GET['costing']??'',200),$rates);
        if($write&&!$result['statement'])throw new DomainException('Choose a shipment before saving.');
        if($result['statement']){
            $lot=array_column($root['shipments'],null,'id')[$result['statement']['shipment']['id']];
            $result['statement']['loadingDocuments']=br_loading_documents($lot,$ops['values'],$date);
            require_once __DIR__.'/shipment_pnl_working_core.php';
            $source=pnl_source($result['statement'],$books,$root,$ops['values']);
            $file=TT_DATA_DIR.'/shipment-pnl-working.json';
            $saved=pnl_saved($file,$source,null,$user);
            $canWrite=gm_permission($user,'DAILY',$saved?'Edit':'Create',$origin);
            if($write&&!$canWrite)br_out(['ok'=>false,'error'=>'Permission to save this shipment P&L working is required.'],403);
            if($write)$saved=pnl_saved($file,$source,$input,$user);
            $result['working']=['source'=>$source,'saved'=>$saved,'canWrite'=>$canWrite];
        }
    }
    br_out(['ok'=>true,'report'=>$kind,'date'=>$date,'generatedAt'=>gmdate('c'),'accountsRevision'=>$books['revision']??0]+$result);
}catch(UnexpectedValueException $e){br_out(['ok'=>false,'error'=>$e->getMessage()],409);}
catch(DomainException|JsonException $e){br_out(['ok'=>false,'error'=>$e->getMessage()],422);}catch(Throwable $e){error_log('Business reports: '.$e->getMessage());br_out(['ok'=>false,'error'=>'Could not load or save the shipment report. Refresh and try again.'],500);}
