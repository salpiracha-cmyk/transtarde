<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/auth_store.php';
require dirname(__DIR__,2).'/api/operations_policy.php';
$source=file_get_contents(dirname(__DIR__,2).'/api/operations.mysql.php');
$start=strpos($source,'function operations_list_by_identity(');$end=strpos($source,'function operations_file_fallback(');
eval(substr($source,$start,$end-$start));
function check_hs(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function merge_hs(array $old,array $next): array {return json_decode(operations_merge_export(json_encode($old),json_encode($next),'Exports'),true);}
$old=['contracts'=>[['id'=>'C','ref'=>'TG/MGT/02','seller'=>'TG','hsCode'=>'1006.3090'],['id'=>'OTHER','ref'=>'OTHER','hsCode'=>'KEEP']], 'shipments'=>[['id'=>'L','kind'=>'lot','contractRef'=>'TG/MGT/02','customs'=>['hsCode'=>'MANUAL','rate'=>350,'saved'=>true]],['id'=>'OTHER','contractRef'=>'OTHER','customs'=>['hsCode'=>'KEEP']]],'audits'=>[]];
$next=$old;$next['contracts'][0]['hsCode']='1006.4000';
$saved=merge_hs($old,$next);
check_hs($saved['shipments'][0]['customs']===['hsCode'=>'1006.4000','rate'=>350,'saved'=>true,'hsCodeContractSource'=>'1006.4000'],'Contract change derives only HS autofill in the same save');
check_hs($saved['shipments'][1]===$old['shipments'][1],'Other contracts stay untouched');
$manual=$saved;$manual['shipments'][0]['customs']['hsCode']='MANUAL';
$manual=merge_hs($saved,$manual);check_hs($manual['shipments'][0]['customs']['hsCode']==='MANUAL','Customs remains manually editable');
check_hs(merge_hs($manual,$manual)['shipments'][0]['customs']===$manual['shipments'][0]['customs'],'Unchanged contract preserves saved override');
$renamed=$manual;$renamed['contracts'][0]['ref']='TG/MGT/02A';$renamed['contracts'][0]['hsCode']='1006.3090';$renamed['shipments'][0]['contractRef']='TG/MGT/02A';
$renamed=merge_hs($manual,$renamed);check_hs($renamed['shipments'][0]['customs']['hsCode']==='1006.3090','Next amendment follows identity even with renamed reference');
$legacy=$old;unset($legacy['contracts'][0]['hsCode']);$bankEdit=$legacy;$bankEdit['shipments'][0]['customs']['bank']='Fixture Bank';
check_hs(merge_hs($legacy,$bankEdit)['shipments'][0]['customs']===$bankEdit['shipments'][0]['customs'],'Unrelated Customs edits without a contract HS code remain exact');
echo "PASS server contract HS autofill, manual Customs edits, reload preservation, source identity and unrelated fields\n";
