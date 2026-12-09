<?php
declare(strict_types=1);

require dirname(__DIR__) . '/auth_store.php';
require_once __DIR__.'/local_sales_scope.php';
require_once __DIR__.'/local_sales_source_core.php';
require_once __DIR__.'/local_sales_posting_core.php';
require_once __DIR__ . '/accounts_source_store.php';
require_once __DIR__.'/directors_trading_links.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

const TT_LS_ACCOUNTS_FILE = TT_DATA_DIR . '/accounts.json';
const TT_LS_POLICY_FILE = __DIR__ . '/../accounts/local_sales_policy_v1.json';

function ls_public_summary(array $summary,array $user,array $policy):array {
 if(($user['role']??'')==='Super Admin')return $summary;
 $scope=(array)($policy['scope']??[]);$entities=array_unique(array_merge((array)($scope['localSaleEntities']??['TTI','BRM']),(array)($scope['exportSaleEntities']??['TTI','BRM'])));
 foreach($entities as $entity)if(!tt_user_can_open_module($user,'Accounts')||!tt_user_can_access_entity($user,(string)$entity,'View'))return ['restricted'=>true,'warningPercent'=>$policy['warningPercent']??4.8,'criticalPercent'=>$policy['criticalPercent']??5.0];
 return $summary;
}
function ls_respond(array $data,int $status=200):never{
 $user=$GLOBALS['user']??null;$policy=$GLOBALS['policy']??[];
 if(is_array($user)){
  if(is_array($data['summary']??null))$data['summary']=ls_public_summary($data['summary'],$user,$policy);
  foreach(['localSalesControlBefore','localSalesControlProjected'] as $field)if(is_array($data['journal']['meta'][$field]??null))$data['journal']['meta'][$field]=ls_public_summary($data['journal']['meta'][$field],$user,$policy);
 }
 http_response_code($status);echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
}
function ls_json(string $path):array{$raw=is_file($path)?file_get_contents($path):false;$v=$raw?json_decode($raw,true):null;if(!is_array($v))throw new RuntimeException('Required configuration is unavailable.');return $v;}
function ls_module_write(array $u,string $m):bool{if(($u['role']??'')==='Super Admin')return true;$p=$u['permissions'][$m]??null;if($p==='all')return true;if(!is_array($p))return false;if(in_array('Create',$p,true)||in_array('Edit',$p,true)||in_array('Approve',$p,true))return true;foreach($p as $a)if(is_array($a)&&(in_array('Create',$a,true)||in_array('Edit',$a,true)||in_array('Approve',$a,true)))return true;return false;}
function ls_default_store():array{return ['revision'=>0,'journals'=>[],'events'=>[],'reminders'=>[],'alerts'=>[],'masters'=>[],'commodityBills'=>[],'exportCandidates'=>[],'localSalesCandidates'=>[],'localSalesPaymentCandidates'=>[]];}
function ls_read():array{tt_ensure_data_dir();$h=@fopen(TT_LS_ACCOUNTS_FILE,'rb');if($h===false||!flock($h,LOCK_SH))throw new RuntimeException('Accounts storage unavailable.');try{$raw=stream_get_contents($h);}finally{flock($h,LOCK_UN);fclose($h);}return tt_accounts_source_decode($raw,ls_default_store());}
function ls_valid_entity(string $v):string{$v=strtoupper(trim($v));if(!in_array($v,['TTI','BRM'],true))ls_respond(['ok'=>false,'error'=>'Selling Company must be TTI or BRM.'],422);return $v;}
function ls_date(string $v):string{if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v))ls_respond(['ok'=>false,'error'=>'Valid sale date required.'],422);return $v;}
function ls_positive(mixed $v,string $label):float{$n=round((float)$v,2);if($n<=0)ls_respond(['ok'=>false,'error'=>$label.' must be greater than zero.'],422);return $n;}
function ls_next_id(array $items,string $p):string{$n=count($items)+1;do{$id=$p.'-'.gmdate('Y').'-'.str_pad((string)$n,6,'0',STR_PAD_LEFT);$n++;}while(isset($items[$id]));return $id;}

try{
 $user=tt_require_login();$policy=ls_json(TT_LS_POLICY_FILE);
 if($_SERVER['REQUEST_METHOD']==='GET'){
  if(($_GET['view']??'')==='mill-stock'){
   $entity=ls_valid_entity((string)($_GET['entity']??''));
   $mill=trim((string)($_GET['mill']??''));
   if(!tt_user_can_module_action($user,'Mill','local','View')||!tt_user_business_entity($user,$entity)
       ||$mill===''||!os_location($user,$mill))ls_respond(['ok'=>false,'error'=>'Local Sales and mill access required.'],403);
   tt_release_read_session();
   $stock=tt_inv_local_sale_stock(tt_inv_read_values(),['entity'=>$entity,'millName'=>$mill]);
   ls_respond(['ok'=>true,'stock'=>$stock]);
  }

  if(!tt_user_can_open_module($user,'Accounts')||!tt_user_can_module_action($user,'Accounts','customer','View'))ls_respond(['ok'=>false,'error'=>'Local Sales View permission required.'],403);$entity=ls_valid_entity((string)($_GET['entity']??'TTI'));if(!tt_user_can_access_entity($user,$entity,'View'))ls_respond(['ok'=>false,'error'=>'Company View permission required.'],403);$asOf=ls_date((string)($_GET['asOf']??(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d')));$s=ls_read();$sourceValues=lsc_values();$s['localSalesCandidates']=lsc_candidates($sourceValues,$s);$s['localSalesCandidates']=array_filter($s['localSalesCandidates'],static fn($c)=>lss_allowed($user,$c,$s,$sourceValues));$summary=ls_summary($s,$asOf,$policy);$pending=array_values(array_filter((array)$s['localSalesCandidates'],static fn($x)=>is_array($x)&&($x['entity']??'')===$entity&&($x['status']??'')==='Pending Accounts Approval'));usort($pending,static fn($a,$b)=>strcmp((string)($b['createdAt']??''),(string)($a['createdAt']??'')));ls_respond(['ok'=>true,'entity'=>$entity,'summary'=>$summary,'pending'=>$pending,'policy'=>$policy,'serverNow'=>gmdate('c')]);
 }
 if($_SERVER['REQUEST_METHOD']!=='POST')ls_respond(['ok'=>false,'error'=>'Method not allowed.'],405);$body=json_decode((function_exists('tt_accounts_input')?tt_accounts_input():file_get_contents('php://input'))?:'',true);if(!is_array($body)||!tt_verify_csrf((string)($body['csrf']??'')))ls_respond(['ok'=>false,'error'=>'Your session expired. Refresh and try again.'],419);$action=(string)($body['action']??'');
 if($action==='retry_dispatch'){
  $sourceId=trim((string)($body['sourceId']??''));
  if($sourceId==='')ls_respond(['ok'=>false,'error'=>'Select a saved Local Soda.'],422);
  if(!tt_user_can_module_action($user,'Mill','local','Create')&&!tt_user_can_module_action($user,'Mill','local','Edit'))
      ls_respond(['ok'=>false,'error'=>'Mill Local Sales permission is required.'],403);
  ls_respond(['ok'=>true,'localSalesPostings'=>ls_auto_recognize([$sourceId],$user)]);
 }
 if($action==='preflight'){
  if(!ls_module_write($user,'Mill')&&!ls_module_write($user,'Accounts'))ls_respond(['ok'=>false,'error'=>'Mill or Accounts permission required.'],403);$date=ls_date((string)($body['saleDate']??''));$amount=ls_positive($body['amount']??0,'Local sale amount');$summary=ls_summary(ls_read(),$date,$policy,$amount);$projected=$summary['projectedRatioPercent'];$criticalAlarm=ls_is_critical($projected,(float)$summary['criticalPercent']);$warn=$criticalAlarm||($projected!==null&&$projected>=(float)$summary['warningPercent']);$message=$criticalAlarm?'Critical Local Sales alarm. The sale can still be recorded, but Accounts must review it.':($warn?'Local Sales are at or above the warning level.':'Local Sales are within the current monitoring range.');ls_respond(['ok'=>true,'blocked'=>false,'warning'=>$warn,'critical'=>$criticalAlarm,'summary'=>$summary,'message'=>$message]);
 }
 if($action==='queue_candidate'){
	  if(!ls_module_write($user,'Mill')&&!ls_module_write($user,'Accounts'))ls_respond(['ok'=>false,'error'=>'Mill or Accounts Create/Edit permission required.'],403);$entity=ls_valid_entity((string)($body['entity']??''));$date=ls_date((string)($body['saleDate']??''));$sourceKey=trim((string)($body['sourceKey']??''));if($sourceKey===''||strlen($sourceKey)>180)ls_respond(['ok'=>false,'error'=>'Local Sale reference is required.'],422);$scopeValues=lsc_values();
  $millSource=lss_byproduct_source($scopeValues,$sourceKey,'loads',$entity);
  if(!empty($body['byProductSale'])&&!$millSource)ls_respond(['ok'=>false,'error'=>'Reopen the saved Mill by-product dispatch and issue its Gate Pass.'],422);
  if($millSource){
   $sale=$millSource['sale'];$load=$millSource['row'];
   $body=array_replace($body,array_intersect_key($sale,array_flip(['soda','party','broker','product','baseVariety','riceType','productStage','displayName'])),[
    'saleDate'=>$load['date'],'loadedKg'=>$load['kg'],'ratePerKg'=>$sale['rate'],'bags'=>$load['bags']??0,
    'weighbridgeGrossKg'=>$load['kg'],'billingWeightBasis'=>'GROSS','emptyTareKg'=>0,
    'truck'=>$load['truck'],'gatePass'=>$load['gatePassRef'],'stockLocation'=>$sale['millName'],'stockReference'=>$sale['stockSourceName'],
   ]);$date=ls_date((string)$body['saleDate']);
  }
  $product=trim((string)($body['product']??''));if($product==='')ls_respond(['ok'=>false,'error'=>'Product is required.'],422);$party=trim((string)($body['party']??''));$soda=trim((string)($body['soda']??''));$kg=round((float)($body['loadedKg']??0),3);$bags=max(0,(float)($body['bags']??0));$rate=round((float)($body['ratePerKg']??0),4);$gross=round((float)($body['weighbridgeGrossKg']??0),3);$tare=round((float)($body['emptyTareKg']??0),3);$billingBasis=strtoupper((string)($body['billingWeightBasis']??''));if($billingBasis!==''&&!in_array($billingBasis,['GROSS','NET'],true))ls_respond(['ok'=>false,'error'=>'Choose Gross or Net billing weight.'],422);$basis='SUBMITTED_WEIGHT';if($gross>0||$tare>0||$billingBasis!==''){if($gross<=0||$tare<0||$gross<=$tare)ls_respond(['ok'=>false,'error'=>'Enter Karachi cargo weighbridge weight and a smaller total empty bag weight.'],422);$kg=round($billingBasis==='GROSS'?$gross:$gross-$tare,3);$basis=$millSource?'KANTA':($billingBasis==='GROSS'?'WEIGHBRIDGE_GROSS':'WEIGHBRIDGE_NET');}$amount=$rate>0&&$kg>0?round($kg*$rate,2):ls_positive($body['amount']??0,'Local sale amount');if($amount<=0)ls_respond(['ok'=>false,'error'=>'Local sale amount must be greater than zero.'],422);$broker=trim((string)($body['broker']??''));$brokerProfile=$broker!==''&&!$millSource?tt_broker_profile($broker,$date,'selling'):null;if($broker!==''&&!$brokerProfile&&!$millSource)ls_respond(['ok'=>false,'error'=>'Select an active Selling Broker profile from Business Parties.'],422);$sellingRate=is_array($brokerProfile['rate']??null)?$brokerProfile['rate']:null;if($sellingRate&&($sellingRate['basis']??'')==='PER_BAG'&&$bags<=0)ls_respond(['ok'=>false,'error'=>'This Selling Broker uses Per bag Brokery. Enter the number of bags in Loading Details.'],422);$brokeryAmount=tt_brokery_amount($sellingRate,$kg,$bags);$record=['id'=>'','entity'=>$entity,'sourceKey'=>$sourceKey,'soda'=>$soda,'saleDate'=>$date,'party'=>$party,'broker'=>$millSource?$broker:(string)($brokerProfile['name']??''),'sellingBrokery'=>$sellingRate,'sellingBrokeryAmount'=>$brokeryAmount,'product'=>$product,'productIdentityCode'=>trim((string)($body['productIdentityCode']??'')),'baseVariety'=>trim((string)($body['baseVariety']??'')),'riceType'=>trim((string)($body['riceType']??'')),'productStage'=>strtoupper(trim((string)($body['productStage']??'FINISHED'))),'displayName'=>trim((string)($body['displayName']??$product)),'loadedKg'=>$kg,'bags'=>$bags,'ratePerKg'=>$rate,'amount'=>$amount,'quantityBasis'=>$basis,'billingWeightBasis'=>$billingBasis?:($basis==='WEIGHBRIDGE_NET'?'NET':'GROSS'),'weighbridgeGrossKg'=>$gross,'emptyTareKg'=>$tare,'netLoadedKg'=>$gross>0?round($gross-$tare,3):$kg,'truck'=>trim((string)($body['truck']??'')),'gatePass'=>trim((string)($body['gatePass']??'')),'stockLocation'=>trim((string)($body['stockLocation']??'')),'stockReference'=>trim((string)($body['stockReference']??'')),'status'=>'Pending Accounts Approval','journalId'=>null,'costStatus'=>'Stock quantity moved in Mill; Accounts cost is waiting for the approved costing rule.','createdAt'=>gmdate('c'),'createdBy'=>(string)($user['full_name']??$user['username']??'Mill Staff')];
  tt_ensure_data_dir();$h=@fopen(TT_LS_ACCOUNTS_FILE,'r+b');if($h===false||!flock($h,LOCK_EX))throw new RuntimeException('Accounts storage unavailable.');try{rewind($h);$raw=stream_get_contents($h);$s=tt_accounts_source_decode($raw,ls_default_store());$id=$entity.'|LOCAL_SALE|'.$sourceKey;$record['id']=$id;$old=$s['localSalesCandidates'][$id]??null;if((is_array($old)&&!lss_allowed($user,$old,$s,$scopeValues,'Edit'))||!lss_allowed($user,$record,$s,$scopeValues,is_array($old)?'Edit':'Create'))ls_respond(['ok'=>false,'error'=>'Company and location permission for this sale is required.'],403);if(!tt_api_upsert_allowed($user,'local_sales_control.php',$body,array_key_exists($id,(array)$s['localSalesCandidates']),$entity))ls_respond(['ok'=>false,'error'=>'The corresponding Local Sale Create or Edit permission is required.'],403);if(dt_local_sale_owner($s,$entity,$sourceKey))ls_respond(['ok'=>false,'error'=>'This Mill dispatch belongs to a Directors exporter agreement. Post its settlement there, without a second local sale.'],422);if(!is_array($old))$s['localSalesCandidates'][$id]=$record;elseif(!empty($old['journalId']))ls_respond(['ok'=>false,'error'=>'This Gate Pass sale is already approved in Accounts and cannot be changed from Mill.','existing'=>$old],409);else{$record['createdAt']=$old['createdAt']??$record['createdAt'];$record['createdBy']=$old['createdBy']??$record['createdBy'];$s['localSalesCandidates'][$id]=$record;}$s['revision']=(int)($s['revision']??0)+1;$encodedAccounts=json_encode($s,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);rewind($h);if(!ftruncate($h,0)||fwrite($h,$encodedAccounts)!==strlen($encodedAccounts)||!fflush($h))throw new RuntimeException('Accounts storage could not be written.');$candidate=$s['localSalesCandidates'][$id];}finally{flock($h,LOCK_UN);fclose($h);}ls_respond(['ok'=>true,'candidate'=>$candidate]);
 }
 if($action==='approve_candidate'||$action==='reject_candidate'){
  if(!ls_module_write($user,'Accounts'))ls_respond(['ok'=>false,'error'=>'Accounts approval permission required.'],403);$id=trim((string)($body['candidateId']??''));if($id==='')ls_respond(['ok'=>false,'error'=>'Select a Local Sale.'],422);
  tt_ensure_data_dir();$h=@fopen(TT_LS_ACCOUNTS_FILE,'r+b');if($h===false||!flock($h,LOCK_EX))throw new RuntimeException('Accounts storage unavailable.');try{rewind($h);$raw=stream_get_contents($h);$store=tt_accounts_source_decode($raw,ls_default_store());$sourceValues=lsc_values();$c=lsc_candidates($sourceValues,$store)[$id]??null;if(!empty($c['sourceDerived'])&&empty($c['journalId'])&&!hash_equals((string)$c['sourceFingerprint'],(string)($body['sourceFingerprint']??'')))ls_respond(['ok'=>false,'error'=>'The loading changed or needs review. Reopen Accounts and approve the current saved details.'],409);if(!empty($c['reviewHold']))ls_respond(['ok'=>false,'error'=>$c['reviewHold']],409);if(is_array($c))$store['localSalesCandidates'][$id]=$c;if(!is_array($c))ls_respond(['ok'=>false,'error'=>'Local Sale was not found.'],404);if(!lss_allowed($user,$c,$store,$sourceValues,'View'))ls_respond(['ok'=>false,'error'=>'Sale location access required.'],403);if(!tt_api_record_entity_allowed($user,$body,(string)($c['entity']??'')))ls_respond(['ok'=>false,'error'=>'The sale belongs to an unauthorized company.'],403);if($c&&$action==='approve_candidate'&&dt_local_sale_owner($store,(string)($c['entity']??''),(string)($c['sourceKey']??'')))ls_respond(['ok'=>false,'error'=>'This dispatch is linked to a Directors exporter agreement. Reconcile its pending local-sale candidate; use the Directors settlement.'],422);if(($c['status']??'')!=='Pending Accounts Approval')ls_respond(['ok'=>false,'error'=>'This Local Sale is no longer waiting for approval.'],409);$advanceJournal=null;
   if($action==='reject_candidate'){$store['localSalesCandidates'][$id]['status']='Returned / Rejected by Accounts';$store['localSalesCandidates'][$id]['reviewNote']=trim((string)($body['note']??''));$store['localSalesCandidates'][$id]['reviewedAt']=gmdate('c');$store['localSalesCandidates'][$id]['reviewedBy']=(string)($user['full_name']??$user['username']??'Accounts');$journal=null;$summary=null;}
   else{
    $before=ls_summary($store,(string)$c['saleDate'],$policy,0);$summary=ls_summary($store,(string)$c['saleDate'],$policy,(float)$c['amount']);$critical=(float)$summary['criticalPercent'];$isCritical=ls_is_critical($summary['projectedRatioPercent'],$critical);$exceptionNote=trim((string)($body['exceptionNote']??''));if($isCritical&&$exceptionNote==='')ls_respond(['ok'=>false,'error'=>'Please enter a reason because this sale is at or above the critical Local Sales warning. The sale itself is not blocked.','summary'=>$summary],422);
	    [$journal,$advanceJournal]=ls_post_sale($store,ls_with_brokery($c),$user,$before,$summary,$isCritical,$exceptionNote);
   }
   $store['revision']=(int)($store['revision']??0)+1;$encodedAccounts=json_encode($store,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);rewind($h);if(!ftruncate($h,0)||fwrite($h,$encodedAccounts)!==strlen($encodedAccounts)||!fflush($h))throw new RuntimeException('Accounts storage could not be written.');
  }finally{flock($h,LOCK_UN);fclose($h);}ls_respond(['ok'=>true,'candidate'=>$store['localSalesCandidates'][$id],'journal'=>$journal,'advanceJournal'=>$advanceJournal,'summary'=>$summary,'revision'=>(int)$store['revision']]);
 }
 ls_respond(['ok'=>false,'error'=>'Unknown Local Sales action.'],422);
}catch(DomainException|InvalidArgumentException $e){ls_respond(['ok'=>false,'error'=>$e->getMessage()],422);}catch(Throwable $e){ls_respond(['ok'=>false,'error'=>'The Local Sales action could not be completed.'],500);}
