<?php
declare(strict_types=1);
define('TT_SETTLEMENTS_FUNCTIONS_ONLY',true);require_once __DIR__.'/supplier_settlements.php';
define('TT_PAYABLES_FUNCTIONS_ONLY',true);require_once __DIR__.'/payables_planning.php';
define('TT_BANK_FUNCTIONS_ONLY',true);require_once __DIR__.'/bank_accounts.php';
require_once __DIR__.'/payment_plan_core.php';require_once __DIR__.'/accounts_reference.php';
// Review hash validates the current allocation; it is not a business request field.
function pl_request_fingerprint(array $body):string{unset($body['excessReviewHash']);return hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));}
try{
 $u=tt_require_login();if(!tt_user_can_open_module($u,'Accounts'))ss_respond(['ok'=>false,'error'=>'Accounts access required.'],403);
 $method=$_SERVER['REQUEST_METHOD'];$b=$method==='POST'?json_decode((function_exists('tt_accounts_input')?tt_accounts_input():file_get_contents('php://input'))?:'',true):[];$e=ss_entity((string)($method==='POST'?($b['entity']??''):($_GET['entity']??'')));
 if($method==='GET'&&!tt_user_can_access_entity($u,$e,'View'))ss_respond(['ok'=>false,'error'=>'Company permission required.'],403);
 if($method==='GET'){if(!tt_user_can_module_action($u,'Accounts','supplier','View')&&!tt_user_can_module_action($u,'Accounts','supplier','Create')&&!tt_user_can_module_action($u,'Accounts','supplier','Edit'))ss_respond(['ok'=>false,'error'=>'Party Payment icon access required.'],403);tt_release_read_session();$read=ss_read();$editing=(string)($_GET['editSettlementId']??'');if($editing!==''){if(!tt_user_can_module_action($u,'Accounts','supplier','Edit')||!tt_user_can_access_entity($u,$e,'Edit'))ss_respond(['ok'=>false,'error'=>'Payment Edit permission required.'],403);$old=$read['supplierSettlements'][$editing]??null;if(!$old||($old['entity']??'')!==$e)throw new DomainException('Payment not found.');pl_reverse($read,$u,$e,$editing,$old['date'],'Edit projection');}$payload=pl_payload($read,$e);
  if(($_GET['planningDues']??'')==='1'){
   require_once __DIR__.'/payment_plan_pohanch.php';
   require_once __DIR__.'/commodity_bill_calculation.php';
   $payload['unbilled']=pl_unbilled_pohanch($read,$e,tt_bill_operational_values());
  }
  ss_respond($payload);}
 if($method!=='POST')ss_respond(['ok'=>false,'error'=>'Method not allowed.'],405);if(!is_array($b)||!tt_verify_csrf((string)($b['csrf']??'')))ss_respond(['ok'=>false,'error'=>'Session expired.'],419);
 $action=(string)($b['action']??'');$right=(!empty($b['settlementId'])&&str_starts_with($action,'preview_'))||in_array($action,['correct','close','reopen','correct_on_account','edit_on_account','edit_payment'],true)?'Edit':'Create';if(!tt_user_can_module_action($u,'Accounts','supplier',$right)||!tt_user_can_access_entity($u,$e,$right))ss_respond(['ok'=>false,'error'=>'Party Payment '.$right.' permission required.'],403);
 if(in_array($action,['preview_on_account','preview_payment'],true)){
  if(!empty($b['settlementId'])&&(!tt_user_can_module_action($u,'Accounts','supplier','Edit')||!tt_user_can_access_entity($u,$e,'Edit')))ss_respond(['ok'=>false,'error'=>'Payment Edit permission required.'],403);
  $copy=ss_read();if(!empty($b['originalRequestKey'])){
   $prior=$copy['paymentPlanRequests'][$e.'|'.$b['originalRequestKey']]??null;if($prior){$original=$b;$original['action']=(string)($b['originalAction']??'');$original['requestKey']=(string)$b['originalRequestKey'];unset($original['originalAction'],$original['originalRequestKey']);if(!hash_equals((string)$prior['fingerprint'],pl_request_fingerprint($original)))throw new DomainException('This request was already committed with different details. Reopen the payment.');ss_respond(['ok'=>true,'result'=>['alreadyPosted'=>true,'posted'=>$prior['response']['result']]]);}
  }pl_link_round_journals($copy,$e);$before=array_keys((array)$copy['journals']);
  if($action==='preview_on_account'){
   if(!empty($b['settlementId'])){$old=$copy['supplierSettlements'][(string)$b['settlementId']]??null;if(!$old||($old['entity']??'')!==$e||($old['type']??'')!=='On Account Payment')throw new DomainException('On-account payment not found.');pl_reverse($copy,$u,$e,$old['id'],$old['date'],'Accounting preview');}
   $set=pl_on_account($copy,$u,$e,$b);
  }else{if(!empty($b['settlementId'])){$old=$copy['supplierSettlements'][(string)$b['settlementId']]??null;if(!$old||($old['entity']??'')!==$e)throw new DomainException('Payment not found.');pl_reverse($copy,$u,$e,$old['id'],$old['date'],'Accounting preview');}$plan=$copy['paymentPlans'][(string)($b['planId']??'')]??null;if(!$plan||$plan['entity']!==$e||($plan['status']!=='Open'&&empty($b['settlementId']))||(int)($b['version']??0)!==$plan['version'])throw new DomainException('Payment plan changed. Review it again.');if(!empty($b['settlementId'])){$group=(string)($b['group']??'');if(($plan['groups'][$group]['settlementId']??'')!==$b['settlementId'])throw new DomainException('Payment does not belong to this plan.');$plan['groups'][$group]['settlementId']='';}$set=pl_post($copy,$u,$plan,$b,true);}
  $journal=$copy['journals'][$set['journalId']];$journal['id']='PREVIEW';ss_respond(['ok'=>true,'preview'=>$journal]);
 }
 $key=(string)($b['requestKey']??'');if(!preg_match('/^[a-zA-Z0-9-]{16,80}$/',$key))throw new DomainException('Payment request ID is required.');$fingerprint=pl_request_fingerprint($b);
 tt_ensure_data_dir();$h=fopen(TT_SETTLEMENT_FILE,'c+');if(!$h||!flock($h,LOCK_EX))throw new RuntimeException('Accounts storage unavailable.');
 try{rewind($h);$raw=stream_get_contents($h);$s=$raw?json_decode($raw,true):[];if(!is_array($s))throw new RuntimeException('Accounts storage unreadable.');$s=array_replace_recursive(ss_default_store(),$s);$saved=$s['paymentPlanRequests'][$e.'|'.$key]??null;if($saved){if($saved['fingerprint']!==$fingerprint)throw new DomainException('This request was already committed with different details. Reopen the plan.');ss_respond($saved['response']);}pl_link_round_journals($s,$e);
  if($action==='on_account'){$result=['settlement'=>pl_on_account($s,$u,$e,$b)];}
  elseif($action==='edit_payment'){
   $pid=(string)($b['planId']??'');$group=(string)($b['group']??'');$sid=(string)($b['settlementId']??'');$plan=$s['paymentPlans'][$pid]??null;$old=$s['supplierSettlements'][$sid]??null;
   if(!$plan||$plan['entity']!==$e||(int)($b['version']??0)!==$plan['version']||($plan['groups'][$group]['settlementId']??'')!==$sid||!$old||($old['entity']??'')!==$e)throw new DomainException('Payment plan changed. Reopen the current payment.');
   $reason=trim((string)($b['reason']??''));if($reason==='')throw new DomainException('Enter a correction reason.');pl_reverse($s,$u,$e,$sid,$old['date'],$reason);$plan['groups'][$group]['settlementId']='';$set=pl_post($s,$u,$plan,$b);
   $original=(string)$old['journalId'];$replacement=(string)$set['journalId'];$public=tt_accounts_public_post($s,$s['journals'][$original]);$s['journals'][$original]['amendedByPostId']=$replacement;$s['journals'][$replacement]['meta']['publicPostId']=$public;$s['journals'][$replacement]['meta']['amendmentOf']=$original;$s['journals'][$replacement]['meta']['amendmentReason']=$reason;
   $s['supplierSettlements'][$sid]['replacementSettlementId']=$set['id'];$plan['version']++;$s['paymentPlans'][$pid]=$plan;$result=['settlement'=>$set,'plan'=>$plan,'replacementPostId'=>$replacement];
  }
  elseif($action==='edit_on_account'){
   $sid=(string)($b['settlementId']??'');$old=$s['supplierSettlements'][$sid]??null;if(!$old||($old['entity']??'')!==$e||($old['type']??'')!=='On Account Payment')throw new DomainException('On-account payment not found.');
   $reason=trim((string)($b['reason']??''));if($reason==='')throw new DomainException('Enter a correction reason.');
   pl_reverse($s,$u,$e,$sid,$old['date'],$reason);$set=pl_on_account($s,$u,$e,$b);
   $original=(string)$old['journalId'];$replacement=(string)$set['journalId'];$public=tt_accounts_public_post($s,$s['journals'][$original]);
   $s['journals'][$original]['amendedByPostId']=$replacement;$s['journals'][$replacement]['meta']['publicPostId']=$public;$s['journals'][$replacement]['meta']['amendmentOf']=$original;$s['journals'][$replacement]['meta']['amendmentReason']=$reason;
   $s['supplierSettlements'][$sid]['replacementSettlementId']=$set['id'];$result=['settlement'=>$set,'replacementPostId'=>$replacement];
  }
  elseif($action==='correct_on_account'){$sid=(string)($b['settlementId']??'');if(($s['supplierSettlements'][$sid]['type']??'')!=='On Account Payment')throw new DomainException('On-account payment not found.');pl_reverse($s,$u,$e,$sid,ss_date((string)($b['date']??'')),trim((string)($b['reason']??'')));$result=[];}
  elseif($action==='create'){
   $mode=(string)($b['mode']??'PARTY');if(!in_array($mode,['PARTY','BROKER'],true))throw new DomainException('Choose Party Payment or Pay Broker.');foreach((array)($s['paymentPlans']??[]) as $existing)if($existing['entity']===$e&&$existing['mode']===$mode&&$existing['status']==='Open')throw new DomainException('An open payment plan already exists. Close or resume the existing plan before preparing another.');$tablePlanning=!empty($b['tablePlanning']);$expected=$tablePlanning?ss_money($b['expectedReceipts']??0,'Expected export receipts',true):0.0;$through=$tablePlanning?ss_date((string)($b['throughDate']??'')):'';$banks=(array)($b['bankIds']??[]);if(!$banks&&!$tablePlanning)throw new DomainException('Select the banks funding this plan.');$funds=pl_funds($s,$e,$banks);$keys=(array)($b['rowKeys']??[]);$alloc=pl_allocations($s,$e,$mode,$keys);$groups=[];foreach(pl_raw_rows($s,$e,$mode) as $r)if(in_array($r['rowKey'],$keys,true)){if($tablePlanning&&$r['dueDate']>$through)throw new DomainException('A selected truck is after the clearance date.');$groups[$tablePlanning?$r['broker']:$r['group']]['rowKeys'][]=$r['rowKey'];}$date=ss_date((string)($b['date']??''));$adjusted=[];
   foreach($groups as $group=>&$g){$g['settlementId']='';$g['adjustmentIds']=$tablePlanning?[]:pl_apply_advances($s,$u,$e,$mode,$g['rowKeys'],$group,$date);$adjusted=array_merge($adjusted,$g['adjustmentIds']);} unset($g);$remaining=0.0;foreach(pl_raw_rows($s,$e,$mode) as $r)if(in_array($r['rowKey'],$keys,true))$remaining+=pl_prepare($s,$e,[['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$r['outstanding']]])['netPayment'];if(!$tablePlanning&&$remaining>$funds+.005)throw new DomainException('Selected dues exceed available bank funds. Untick bills or select more banks.');foreach($groups as &$g){$live=[];foreach(pl_raw_rows($s,$e,$mode) as $r)if(in_array($r['rowKey'],$g['rowKeys'],true))$live[]=$r['rowKey'];$g['originalRowKeys']=$g['rowKeys'];$g['rowKeys']=$live;}unset($g);
   $id=ss_next_id((array)($s['paymentPlans']??[]),'PLAN');$plan=['id'=>$id,'entity'=>$e,'mode'=>$mode,'bankIds'=>$tablePlanning?array_column(pl_bank_rows($s,$e),'id'):$banks,'planningBankIds'=>$banks,'expectedReceipts'=>$expected,'throughDate'=>$through,'deferAdvances'=>$tablePlanning,'groupByPayee'=>$tablePlanning,'groups'=>$groups,'status'=>'Open','version'=>1,'createdAt'=>gmdate('c'),'createdBy'=>pl_actor($u)];$s['paymentPlans'][$id]=$plan;pl_audit($s,$u,'PAYMENT_PLAN_CONFIRM',['planId'=>$id,'bankIds'=>$banks,'rowKeys'=>$keys,'adjustments'=>$adjusted]);$result=['plan'=>$plan];
  }else{
   $id=(string)($b['planId']??'');$plan=$s['paymentPlans'][$id]??null;if(!$plan||$plan['entity']!==$e||($plan['status']!=='Open'&&$action!=='reopen'))throw new DomainException('Open payment plan not found.');if((int)($b['version']??0)!==$plan['version'])throw new DomainException('This plan was changed by another user. Reopen it before continuing.');
   if(isset($b['drafts'])){$drafts=$b['drafts'];if(!is_array($drafts)||strlen(json_encode($drafts))>100000)throw new DomainException('Payment drafts are too large.');foreach($drafts as $group=>$draft)if(!isset($plan['groups'][$group])||!is_array($draft)||count((array)($draft['sources']??[]))>20)throw new DomainException('Invalid party draft.');$plan['drafts']=$drafts;}
   if($action==='reopen'){if($plan['status']!=='Closed')throw new DomainException('This plan is already open.');$reason=trim((string)($b['reason']??''));if($reason==='')throw new DomainException('Enter a reason for reopening this payment plan.');foreach((array)($s['paymentPlans']??[]) as $other)if($other['entity']===$e&&$other['mode']===$plan['mode']&&$other['status']==='Open')throw new DomainException('Finish the currently open payment plan before reopening this one.');$plan['status']='Open';$plan['reopenedAt']=gmdate('c');$plan['reopenedBy']=pl_actor($u);pl_audit($s,$u,'PAYMENT_PLAN_REOPEN',['planId'=>$id,'reason'=>$reason]);$result=[];}
   elseif($action==='post'){$set=pl_post($s,$u,$plan,$b);$result=['settlement'=>$set];unset($plan['drafts'][(string)$b['group']]);}
   elseif($action==='change'){$group=(string)($b['group']??'');$g=$plan['groups'][$group]??null;if(!$g||!empty($g['settlementId']))throw new DomainException('Correct a posted payment before changing its bills.');$keys=(array)($b['rowKeys']??[]);if($keys)pl_allocations($s,$e,$plan['mode'],$keys,!empty($plan['groupByPayee'])?'':$group);if(!empty($plan['groupByPayee']))foreach(pl_raw_rows($s,$e,$plan['mode']) as $r)if(in_array($r['rowKey'],$keys,true)&&($r['broker']!==$group||$r['dueDate']>$plan['throughDate']))throw new DomainException('A selected truck belongs to another payee or clearance date.');if(!$keys){if(!empty($g['adjustmentIds']))throw new DomainException('Correct applied advances before removing this party.');unset($plan['groups'][$group]);}else $plan['groups'][$group]['rowKeys']=$keys;pl_audit($s,$u,'PAYMENT_PLAN_SELECTION',['planId'=>$id,'group'=>$group,'rowKeys'=>$keys]);$result=[];}
   elseif($action==='correct'){$group=(string)($b['group']??'');$g=$plan['groups'][$group]??null;if(!$g)throw new DomainException('Party not found in this plan.');$reason=trim((string)($b['reason']??''));$date=ss_date((string)($b['date']??''));if(!empty($g['settlementId']))pl_reverse($s,$u,$e,$g['settlementId'],$date,$reason);foreach((array)($g['adjustmentIds']??[]) as $sid)if(($s['supplierSettlements'][$sid]['status']??'')==='Posted')pl_reverse($s,$u,$e,$sid,$date,$reason);$plan['groups'][$group]['settlementId']='';$plan['groups'][$group]['adjustmentIds']=[];unset($plan['groups'][$group]['voucher'],$plan['drafts'][$group]);$result=[];}
   elseif($action==='close'){
    if(($b['closeUnpaid']??false)!==true){
     $dueKeys=array_fill_keys(array_column(pl_raw_rows($s,$e,$plan['mode']),'rowKey'),true);
     foreach($plan['groups'] as $group){
      if(empty($group['settlementId'])&&array_intersect_key($dueKeys,array_flip($group['rowKeys'])))throw new DomainException('Post each selected party before closing this plan.');
     }
    }
    $plan['status']='Closed';
    $plan['closedAt']=gmdate('c');
    $plan['closedBy']=pl_actor($u);
    pl_audit($s,$u,'PAYMENT_PLAN_CLOSE',['planId'=>$id,'closeUnpaid'=>($b['closeUnpaid']??false)===true]);
    $result=[];
   }
   else throw new DomainException('Unknown payment-plan action.');$plan['version']++;$s['paymentPlans'][$id]=$plan;$result['plan']=$plan;
  }
  $s['revision']=(int)($s['revision']??0)+1;$response=['ok'=>true,'result'=>$result,'revision'=>$s['revision']];$s['paymentPlanRequests'][$e.'|'.$key]=['fingerprint'=>$fingerprint,'response'=>$response];$encoded=json_encode($s,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);rewind($h);ftruncate($h,0);if(fwrite($h,$encoded)!==strlen($encoded))throw new RuntimeException('Payment storage write failed.');fflush($h);
 }finally{flock($h,LOCK_UN);fclose($h);}ss_respond($response);
}catch(DomainException $x){ss_respond(['ok'=>false,'error'=>$x->getMessage()],409);}catch(Throwable $x){error_log('Payment plan: '.$x->getMessage());ss_respond(['ok'=>false,'error'=>'Payment plan could not be committed.'],500);}
