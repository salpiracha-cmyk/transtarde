<?php
declare(strict_types=1);
require_once __DIR__.'/report_workload.php';
require_once dirname(__DIR__).'/pending_uploads.php';

require dirname(__DIR__) . '/auth_store.php';
require_once __DIR__ . '/accounts_source_store.php';
require __DIR__ . '/export_receipt_tg_mirror.php';
require __DIR__ . '/accounts_receipt_amend_core.php';
require_once __DIR__.'/fi_credit_advice_link.php';
require_once __DIR__.'/customer_receivables_core.php';
require_once __DIR__.'/forward_booking_core.php';
require_once __DIR__.'/accounts_linked_edit_core.php';
require_once __DIR__.'/accounts_posting_preview.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

const TT_EXPORT_RECEIPTS_FILE = TT_DATA_DIR . '/accounts.json';
const TT_EXPORT_OPS_FILE = TT_DATA_DIR . '/operations.json';
const TT_EXPORT_STORE_KEY = 'transtrade_export_v3_operational';
const TT_EXPORT_ACCOUNT_MASTER = __DIR__ . '/../accounts/accounting_master_v1.json';
const TT_EXPORT_REALIZATION_POLICY = __DIR__ . '/../accounts/export_realization_policy_v1.json';
const TT_EXPORT_SETTLEMENT_POLICY = __DIR__ . '/../accounts/settlement_policy_v1.json';
const TT_EXPORT_REALIZATION_MASTER_TYPE = 'export_realization_charges';

function er_respond(array $data,int $status=200): never {http_response_code($status);echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;}
function er_json(string $path): array {$raw=is_file($path)?file_get_contents($path):false;$v=$raw?json_decode($raw,true):null;if(!is_array($v))throw new RuntimeException('Required Accounts configuration is unavailable.');return $v;}
function er_can_write(array $user): bool {
    if(($user['role']??'')==='Super Admin')return true;$p=$user['permissions']['Accounts']??null;if($p==='all')return true;if(!is_array($p))return false;
    if(in_array('Create',$p,true)||in_array('Edit',$p,true)||in_array('Approve',$p,true))return true;
    foreach($p as $a)if(is_array($a)&&(in_array('Create',$a,true)||in_array('Edit',$a,true)||in_array('Approve',$a,true)))return true;return false;
}
function er_default_store(): array {return ['revision'=>0,'journals'=>[],'exportCandidates'=>[],'exportReceipts'=>[],'bankAccountSettings'=>[]];}
function er_read_accounts(): array {
    tt_ensure_data_dir();$h=@fopen(TT_EXPORT_RECEIPTS_FILE,'rb');if($h===false||!flock($h,LOCK_SH))throw new RuntimeException('Accounts storage unavailable.');
    try{$raw=stream_get_contents($h);}finally{flock($h,LOCK_UN);fclose($h);}return tt_accounts_source_decode($raw,er_default_store());
}
function er_ops_env(string $name): string {$constant='TT_'.$name;if(defined($constant))return(string)constant($constant);$value=getenv($constant);return$value===false?'':(string)$value;}
function er_ops_db_configured(): bool {return er_ops_env('DB_HOST')!==''&&er_ops_env('DB_NAME')!==''&&er_ops_env('DB_USER')!=='';}
function er_ops_db(): PDO {return new PDO('mysql:host='.er_ops_env('DB_HOST').';dbname='.er_ops_env('DB_NAME').';charset=utf8mb4',er_ops_env('DB_USER'),er_ops_env('DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);}
function er_decode_export_root(mixed $payload): array {$root=is_string($payload)&&$payload!==''?json_decode($payload,true):null;return is_array($root)?$root:[];}
function er_entity(string $v): string {$v=strtoupper(trim($v));if(!in_array($v,['TTI','BRM'],true))er_respond(['ok'=>false,'error'=>'Pakistan export receipts are available for TTI or BRM books.'],422);return $v;}
function er_date(string $v): string {if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$v))er_respond(['ok'=>false,'error'=>'Valid bank credit date is required.'],422);return $v;}
function er_money(mixed $v,string $label,bool $zero=false): float {$n=round((float)$v,2);if($n<0||(!$zero&&$n<=0))er_respond(['ok'=>false,'error'=>$label.' must be '.($zero?'zero or greater':'greater than zero').'.'],422);return $n;}
function er_currency(string $v): string {$v=strtoupper(trim($v));if(!preg_match('/^[A-Z]{3}$/',$v))er_respond(['ok'=>false,'error'=>'Valid receipt currency required.'],422);return $v;}
function er_next_id(array $items,string $prefix): string {$n=count($items)+1;do{$id=$prefix.'-'.gmdate('Y').'-'.str_pad((string)$n,6,'0',STR_PAD_LEFT);$n++;}while(isset($items[$id]));return $id;}
function er_catalog(): array {
    $out=[];$m=er_json(TT_EXPORT_ACCOUNT_MASTER);foreach((array)($m['chart']??[]) as $a)if(is_array($a)&&isset($a['code']))$out[(string)$a['code']]=$a;
    $p=er_json(TT_EXPORT_REALIZATION_POLICY);foreach((array)($p['accounts']??[]) as $a)if(is_array($a)&&isset($a['code']))$out[(string)$a['code']]=$a;
    $s=er_json(TT_EXPORT_SETTLEMENT_POLICY);foreach((array)($s['accounts']??[]) as $a)if(is_array($a)&&isset($a['code']))$out[(string)$a['code']]=$a;return $out;
}
function er_line(string $account,float $dr,float $cr,array $catalog,array $extra=[]): array {if(!isset($catalog[$account]))er_respond(['ok'=>false,'error'=>'Accounting mapping '.$account.' is not configured.'],422);return array_merge(['account'=>$account,'accountName'=>(string)($catalog[$account]['name']??$account),'debit'=>round($dr,2),'credit'=>round($cr,2)],$extra);}
function er_post_journal(array &$store,array $user,string $entity,string $date,string $sourceType,string $reference,string $narration,array $lines,array $meta): array {
    $dr=round(array_sum(array_column($lines,'debit')),2);$cr=round(array_sum(array_column($lines,'credit')),2);if($dr<=0||($entity==='TG'&&(int)round($dr*100)!==(int)round($cr*100))||($entity!=='TG'&&abs($dr-$cr)>.01))throw new RuntimeException('Export receipt journal did not balance.');
    $id=tt_next_post_id((array)$store['journals'],'Accounts','Journal');$store['journals'][$id]=['id'=>$id,'entity'=>$entity,'date'=>$date,'sourceType'=>$sourceType,'reference'=>$reference,'narration'=>$narration,'lines'=>$lines,'totalDebit'=>$dr,'totalCredit'=>$cr,'status'=>'Posted','meta'=>$meta,'createdAt'=>gmdate('c'),'createdBy'=>(string)($user['full_name']??$user['username']??'Accounts'),'userId'=>(int)($user['id']??0),'reversalOf'=>null];return $store['journals'][$id];
}
function er_operations_root(): array {
    if(er_ops_db_configured()){$db=er_ops_db();$q=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key=? LIMIT 1');$q->execute([TT_EXPORT_STORE_KEY]);return er_decode_export_root($q->fetchColumn());}
    if(!is_file(TT_EXPORT_OPS_FILE))return [];$h=fopen(TT_EXPORT_OPS_FILE,'r');if($h===false||!flock($h,LOCK_SH))throw new RuntimeException('Export operational storage unavailable.');try{$raw=stream_get_contents($h);}finally{flock($h,LOCK_UN);fclose($h);}$s=$raw?json_decode($raw,true):null;if(!is_array($s))return [];return er_decode_export_root($s['values'][TT_EXPORT_STORE_KEY]??'');
}
function er_contract_value(array $c): float {if(isset($c['contractValue'])&&(float)$c['contractValue']>0)return round((float)$c['contractValue'],2);$n=0.0;foreach((array)($c['packings']??[]) as $p)if(is_array($p))$n+=(float)($p['containers']??0)*(float)($p['weightPer']??0)*(float)($p['price']??0);if($n<=0)$n=(float)($c['qty']??0)*(float)($c['price']??0);return round($n,2);}
function er_sources(array $accounts,string $entity,bool $includeSavedCarry=false,string $advanceAsOf=''): array {
    $root=er_operations_root();$contracts=[];$invoices=[];$tgPackInvoices=[];$indentorPayables=[];$contractMap=[];
    $customers=[];foreach((array)($root['customers']??[]) as $customer)if(is_array($customer)&&trim((string)($customer['id']??''))!=='')$customers[(string)$customer['id']]=trim((string)($customer['name']??''));
    foreach((array)($root['contracts']??[]) as $c){if(!is_array($c)||!empty($c['cancelled'])||strcasecmp((string)($c['status']??''),'Cancelled')===0)continue;$seller=strtoupper((string)($c['seller']??'TTI'));$ref=trim((string)($c['ref']??$c['id']??''));$exporters=[$seller];if($seller==='TG')$exporters=['TTI','BRM'];if(!in_array($entity,$exporters,true))continue;$pkExporter=$entity;if($ref==='')continue;$cur=strtoupper(trim((string)($c['currency']??'USD')))?:'USD';$val=er_contract_value($c);$pct=tt_cr_contract_advance_pct($c);$buyer=trim((string)($customers[(string)($c['customerId']??'')]??$c['customer']??''));$contractRow=['id'=>(string)($c['id']??$ref),'ref'=>$ref,'seller'=>$seller,'pakistanExporter'=>$pkExporter,'customer'=>$buyer,'currency'=>$cur,'contractValue'=>$val,'paymentCode'=>(string)($c['paymentCode']??''),'paymentText'=>(string)($c['paymentText']??''),'advancePct'=>$pct,'expectedAdvance'=>round($val*$pct/100,2),'status'=>(string)($c['status']??''),'saleThrough'=>(string)($c['saleThrough']??'Direct'),'indentor'=>(string)($c['indentor']??''),'indentorCommissionPerMT'=>round((float)($c['indentorCommissionPerMT']??0),4)];$contracts[]=$contractRow;$contractMap[$ref]=$contractRow;}
    $receiptRows=array_filter((array)($accounts['exportReceipts']??[]),static fn($row)=>is_array($row)&&($row['status']??'')!=='Reversed for Amendment');
    // Build receipt lookups once; preserve each caller's original rounding rule.
    $receivedRounded=$receivedRaw=[];
    foreach($receiptRows as $receipt)if(($receipt['entity']??'')===$entity)foreach((array)($receipt['allocations']??[]) as $allocation){
        if(!is_array($allocation))continue;$target=(string)($allocation['targetId']??'');$amount=(float)($allocation['foreignAmount']??0);
        $receivedRounded[$target]=($receivedRounded[$target]??0)+round($amount,2);
        $receivedRaw[$target]=($receivedRaw[$target]??0)+$amount;
    }
    $advanceReceived=[];
    foreach($receiptRows as $receipt){
        if(!is_array($receipt)||($receipt['entity']??'')!==$entity)continue;
        foreach((array)($receipt['allocations']??[]) as $allocation){
            if(!is_array($allocation)||($allocation['targetType']??'')!=='UNAPPLIED_ADVANCE')continue;
            $advanceRef=trim((string)($allocation['contractRef']??''));if($advanceRef==='')continue;
            $advanceReceived[$advanceRef]=round((float)($advanceReceived[$advanceRef]??0)+(float)($allocation['foreignAmount']??0),2);
        }
    }
    $invoiceProjection=tt_cr_receipt_invoice_projection($accounts,$root,$entity,$advanceAsOf);
    foreach($contracts as &$contract){
        $received=round((float)($advanceReceived[$contract['ref']]??0),2);
        $issuedValue=(float)($invoiceProjection['issuedTotals'][$contract['ref'].'|'.$contract['currency']]??0);
        $contract['receivedAdvance']=$received;
        $contract['outstandingAdvance']=tt_cr_remaining_advance((float)$contract['contractValue'],(float)$contract['advancePct'],$received,$issuedValue);
        $contractMap[$contract['ref']]=$contract;
    }unset($contract);
    foreach((array)($accounts['exportCandidates']??[]) as $cid=>$c){if(!is_array($c)||($c['entity']??'')!==$entity||tt_cr_retired_draft($c,$root,$accounts))continue;$meta=is_array($c['meta']??null)?$c['meta']:[];$type=(string)($c['candidateType']??'');if(!in_array($type,['CUSTOMER_EXPORT_SALE','TG_PAKISTAN_INTERCOMPANY'],true))continue;$foreign=round((float)($c['transactionAmount']??0),2);$received=(float)($receivedRounded[(string)$cid]??0);$invoices[]=['id'=>(string)$cid,'reference'=>(string)(($type==='CUSTOMER_EXPORT_SALE'?($meta['commercialInvoiceNo']??''):'')?:($c['reference']??$cid)),'candidateType'=>$type,'mirrorCandidateId'=>(string)($c['mirrorCandidateId']??''),'contractRef'=>(string)($meta['contractRef']??''),'customer'=>(string)($meta['customer']??($c['counterparty']??'')),'currency'=>(string)($c['transactionCurrency']??$meta['transactionCurrency']??'USD'),'foreignAmount'=>$foreign,'receivedForeign'=>round($received,2),'outstandingForeign'=>max(0,round($foreign-$received,2)),'recognized'=>(!empty($c['journalId'])||!empty($c['pendingValuation'])),'recognitionStatus'=>(string)($c['status']??''),'functionalAmount'=>round((float)($c['functionalAmount']??0),2),'fiRefs'=>(array)($meta['fiRefs']??[]),'gdRefs'=>(array)($meta['gdRefs']??[]),'blNo'=>(string)($meta['blNo']??''),'indentor'=>(string)($meta['indentor']??''),'indentorCommissionPerMT'=>round((float)($meta['indentorCommissionPerMT']??0),4),'indentorPayableStatus'=>(string)($meta['indentorPayableStatus']??''),'indentorPayableJournalId'=>(string)($meta['indentorPayableJournalId']??'')];}
    foreach((array)($root['shipments']??[]) as $s){
        if(!is_array($s)||!empty($s['cancelled']))continue;
        $commercial=(array)($s['commercial']??[]);if(empty($commercial['saved']))continue;
        $ref=(string)($s['id']??$s['lotRef']??$s['contractRef']??'');$contractRef=(string)($s['contractRef']??'');$contract=$contractMap[$contractRef]??null;
        // The buyer CI belongs to its selling company, not the Pakistan TG-pack exporter.
        if(!$contract||strtoupper((string)($s['seller']??$contract['seller']??''))!==$entity)continue;
        $invoiceNo=trim((string)($commercial['invoiceNo']??''));$candidate=null;
        foreach($invoices as $iv)if(($iv['candidateType']??'')==='CUSTOMER_EXPORT_SALE'&&$iv['contractRef']===$contractRef&&$invoiceNo!==''&&$iv['reference']===$invoiceNo){$candidate=$iv;break;}
        if($candidate)continue;
        $amount=round((float)($commercial['lastInvoiceValue']??$commercial['invoiceGross']??$commercial['netAmount']??0),2);
        $invoices[]=['id'=>'OPS|'.$ref,'reference'=>$invoiceNo?:$ref,'candidateType'=>'UNRECOGNIZED_OPERATIONAL_INVOICE','contractRef'=>$contractRef,'customer'=>(string)($s['buyer']??$contract['customer']),'currency'=>$contract['currency'],'foreignAmount'=>$amount,'receivedForeign'=>0,'outstandingForeign'=>$amount,'recognized'=>false,'recognitionStatus'=>($commercial['status']??'Draft')==='Final'?'Invoice exists in Exports — receivable not yet recognized':'Draft estimate — not posted','functionalAmount'=>0,'fiRefs'=>[],'gdRefs'=>[],'blNo'=>(string)($s['bl']['blNo']??'')];
    }
    foreach((array)($root['shipments']??[]) as $s){
        if(!is_array($s)||($s['kind']??'')!=='lot'||!empty($s['cancelled'])||empty($s['tgdocs']['saved'])||empty($s['customs']['saved']))continue;
        $ref=trim((string)($s['contractRef']??''));$contract=$contractMap[$ref]??null;if(!is_array($contract)||($contract['seller']??'')!=='TG')continue;
        $exporter=strtoupper(trim((string)($s['tgdocs']['exporter']??$s['customs']['exporter']??'')));if($exporter!==$entity)continue;
        $invoiceRef=trim((string)($s['tgdocs']['customsInvoiceNo']??$s['customs']['invoiceNo']??''));$cur=strtoupper(trim((string)($s['tgdocs']['currency']??$s['customs']['currency']??'')));$value=round((float)($s['tgdocs']['invoiceValue']??$s['customs']['invoiceValue']??0),2);if($invoiceRef===''||$value<=0||$cur==='')continue;
        $candidate=null;foreach($invoices as $iv)if(($iv['candidateType']??'')==='TG_PAKISTAN_INTERCOMPANY'&&($iv['contractRef']??'')===$ref&&((string)($iv['reference']??'')===(string)($s['lotId']??'')||(string)($iv['id']??'')==='EXP|'.(string)($s['id']??''))){$candidate=$iv;break;}
        if($candidate&&(string)$candidate['currency']!==$cur)continue;
        $prior=0.0;if(!$candidate)foreach($receiptRows as $receipt)if(is_array($receipt)&&($receipt['entity']??'')===$entity)foreach((array)($receipt['allocations']??[]) as $a)if(is_array($a)&&($a['targetType']??'')==='UNAPPLIED_TG'&&((string)($a['targetId']??'')==='PACK|'.(string)($s['id']??'')||((string)($a['targetId']??'')===''&&($a['invoiceRef']??'')===$invoiceRef&&($a['contractRef']??'')===$ref)))$prior+=(float)($a['foreignAmount']??0);
        $available=$candidate&&$candidate['recognized']?min((float)$candidate['outstandingForeign'],max(0,round($value-(float)($candidate['receivedForeign']??0),2))):max(0,round($value-$prior,2));if($available<=0)continue;
        $tgPackInvoices[]=['id'=>(string)($s['id']??$ref),'invoiceRef'=>$invoiceRef,'contractRef'=>$ref,'currency'=>$cur,'value'=>$value,'outstandingForeign'=>$available,'candidateId'=>$candidate&&$candidate['recognized']?(string)$candidate['id']:'','mirrorCandidateId'=>$candidate&&$candidate['recognized']?(string)($candidate['mirrorCandidateId']??''):'','recognized'=>!!($candidate&&$candidate['recognized'])];
    }
    foreach((array)($root['shipments']??[]) as $shipment){
        if(!is_array($shipment)||($shipment['kind']??'')!=='lot'||!empty($shipment['cancelled']))continue;$contractRef=trim((string)($shipment['contractRef']??''));$contract=$contractMap[$contractRef]??null;if(!is_array($contract)||($contract['saleThrough']??'')!=='Indentor'||trim((string)($contract['indentor']??''))===''||(float)($contract['indentorCommissionPerMT']??0)<=0)continue;
        $rows=is_array($shipment['millActuals']??null)?$shipment['millActuals']:[];$loaded=[];foreach($rows as $row)if(is_array($row)&&trim((string)($row['number']??''))!==''&&(float)($row['netKg']??0)>0)$loaded[]=$row;if(!$loaded)continue;$qtyMt=round(array_sum(array_map(static fn($row)=>(float)($row['netKg']??0),$loaded))/1000,3);if($qtyMt<=0)continue;
        $candidate=null;foreach((array)($accounts['exportCandidates']??[]) as $cid=>$entry){if(!is_array($entry)||($entry['entity']??'')!==$entity)continue;$meta=is_array($entry['meta']??null)?$entry['meta']:[];if((string)($meta['contractRef']??'')===$contractRef&&((string)($meta['lotRef']??'')===(string)($shipment['lotId']??'')||(string)($entry['reference']??'')===(string)($shipment['lotId']??''))){$candidate=['id'=>(string)$cid,'meta'=>$meta];break;}}
        $firmJournal=(string)($candidate['meta']['indentorPayableJournalId']??'');$indentorPayables[]=['contractRef'=>$contractRef,'lotRef'=>(string)($shipment['lotId']??$shipment['id']??''),'indentor'=>(string)$contract['indentor'],'currency'=>(string)$contract['currency'],'loadedQtyMT'=>$qtyMt,'commissionPerMT'=>(float)$contract['indentorCommissionPerMT'],'nativeAmount'=>round($qtyMt*(float)$contract['indentorCommissionPerMT'],2),'status'=>$firmJournal!==''?'Firm — awaiting contract closure':'Estimated — loaded, awaiting full invoice payment','journalId'=>$firmJournal];
    }
    // Opening TG packs are Accounts sources, without reconstructing operational lots.
    foreach((array)($accounts['carryForwardShipments']??[]) as $carry){
        if(($carry['status']??'')!=='Ready for Accounts'||empty($carry['tgPack'])||($carry['entity']??'')!==$entity)continue;
        $candidateId=$carry['pakistanCandidateId']??$carry['id'].'|PAKISTAN';$candidate=$accounts['exportCandidates'][$candidateId]??null;if(!$candidate||(empty($candidate['journalId'])&&empty($candidate['pendingValuation'])))continue;
        $already=false;foreach($tgPackInvoices as $pack)if(($pack['candidateId']??'')===$candidateId)$already=true;if($already)continue;$balance=$carry['pakistanBalance'];$received=(float)($receivedRaw[$candidateId]??0);
        $open=max(0,round((float)$balance['outstanding']-$received,2));if($open>.005)$tgPackInvoices[]=['id'=>$carry['id'],'invoiceRef'=>$balance['invoiceNo'],'contractRef'=>$carry['contractRef'],'currency'=>$balance['currency'],'value'=>$balance['outstanding'],'outstandingForeign'=>$open,'candidateId'=>$candidateId,'mirrorCandidateId'=>$carry['tgPayableCandidateId']??$carry['id'].'|TG','recognized'=>true];
    }
    // An issued buyer CI is visible even before its PKR revenue journal exists.
    // A verified issued direct invoice may be allocated before PKR valuation.
    $pendingCustomerInvoices=[];
    foreach($invoiceProjection['pending'] as $row){
        $matches=array_values(array_filter($invoices,static fn($iv)=>($iv['candidateType']??'')==='CUSTOMER_EXPORT_SALE'&&!$iv['recognized']&&$iv['contractRef']===$row['contractRef']&&strcasecmp($iv['reference'],$row['reference'])===0&&strtoupper($iv['currency'])===$row['currency']));
        $candidateId='';
        if(count($matches)===1){
            $candidate=$accounts['exportCandidates'][$matches[0]['id']]??[];
            $meta=(array)($candidate['meta']??[]);
            if(($meta['invoiceStage']??'Final')!=='Draft'&&abs((float)($meta['invoiceOriginalAmount']??$candidate['transactionAmount']??0)-(float)$row['invoiceAmount'])<.005)$candidateId=$matches[0]['id'];
        }
        $candidate=$accounts['exportCandidates'][$candidateId]??[];
        $deferred=$candidateId!==''&&in_array($entity,['TTI','BRM'],true)
            &&($candidate['sourceKey']??'')==='EXPORT|'.($row['lotId']??'')
            &&trim((string)($row['lotId']??''))!==''
            &&empty($row['carryForward'])&&empty($candidate['meta']['carryForwardShipmentId'])
            &&abs((float)($candidate['transactionAmount']??0)-(float)$row['invoiceAmount'])<.005
            &&abs((float)$row['received'])<.005
            &&strcasecmp(trim((string)($candidate['meta']['customer']??'')),trim((string)$row['label']))===0;
        $pendingCustomerInvoices[]=$row+['candidateId'=>$candidateId,'deferredValuation'=>$deferred];
    }
    // Retired shipment B/F drafts remain stored, but cannot become new receipt sources.
    usort($contracts,static fn($a,$b)=>strcmp((string)$b['ref'],(string)$a['ref']));usort($invoices,static fn($a,$b)=>strcmp((string)$b['reference'],(string)$a['reference']));usort($tgPackInvoices,static fn($a,$b)=>strcmp((string)$b['invoiceRef'],(string)$a['invoiceRef']));usort($indentorPayables,static fn($a,$b)=>strcmp((string)$b['contractRef'],(string)$a['contractRef']));return ['contracts'=>$contracts,'invoices'=>$invoices,'pendingCustomerInvoices'=>$pendingCustomerInvoices,'tgPackInvoices'=>$tgPackInvoices,'indentorPayables'=>$indentorPayables];
}
function er_entity_from_linked(string $linked): string {$u=strtoupper($linked);if(str_contains($u,'BRM')||str_contains($u,'BUKSH RICE'))return 'BRM';if(str_contains($u,'TTI')||str_contains($u,'TRANSTRADE INTERNATIONAL'))return 'TTI';if(str_contains($u,'TG')||str_contains($u,'TRANS GRAINS'))return 'TG';return '';}
function er_bank_master(string $id,string $entity): array {$masters=tt_list_masters();foreach((array)($masters['banks']??[]) as $row){if(!is_array($row)||(string)($row['id']??'')!==$id)continue;$v=array_values((array)($row['values']??[]));while(count($v)<14)$v[]='';if(er_entity_from_linked((string)$v[1])!==$entity)er_respond(['ok'=>false,'error'=>'Selected bank does not belong to these company books.'],422);return ['id'=>$id,'accountType'=>(string)$v[0],'entity'=>$entity,'accountTitle'=>(string)$v[3],'bankName'=>(string)$v[4],'currency'=>strtoupper(trim((string)$v[7])),'accountNumber'=>(string)$v[8],'iban'=>(string)$v[9],'masterStatus'=>(string)$v[13],'linkedRetentionAccount'=>!empty($row['linkedRetentionAccount'])];}er_respond(['ok'=>false,'error'=>'Selected bank account was not found.'],404);}
function er_receipt_bank(array $store,string $id,string $entity,string $requiredCurrency,bool $requireRetention=true): array {$b=er_bank_master($id,$entity);if(!in_array(($b['accountType']??''),['Company Account','Proprietor / Owner Account','Personal Account'],true))er_respond(['ok'=>false,'error'=>'A company bank account is required.'],422);if(($b['currency']??'')!==$requiredCurrency)er_respond(['ok'=>false,'error'=>'Selected bank must be a '.$requiredCurrency.' account for this receipt component.'],422);if(strcasecmp((string)($b['masterStatus']??'Active'),'Active')!==0)er_respond(['ok'=>false,'error'=>'Selected bank is inactive in Company Master.'],422);$complete=!empty($b['linkedRetentionAccount'])||trim((string)$b['accountNumber'])!==''||trim((string)$b['iban'])!=='';if(!$complete)er_respond(['ok'=>false,'error'=>'Complete the account number or IBAN in Company Master before receiving money.'],422);if($requireRetention&&$requiredCurrency!=='PKR'&&!tt_bank_is_retention($id,$store))er_respond(['ok'=>false,'error'=>'Foreign retention can only be credited to a bank marked Foreign Retention Account in Accounts.'],422);return $b;}
function er_master_rows(): array {$m=tt_list_masters();$out=[];foreach((array)($m[TT_EXPORT_REALIZATION_MASTER_TYPE]??[]) as $row){if(!is_array($row))continue;$v=array_values((array)($row['values']??[]));while(count($v)<15)$v[]='';$out[(string)$v[1]]=['id'=>(string)($row['id']??''),'name'=>(string)$v[0],'code'=>(string)$v[1],'category'=>(string)$v[2],'regime'=>(string)$v[3],'base'=>(string)$v[4],'rate'=>(string)$v[5],'effectiveFrom'=>(string)$v[6],'effectiveTo'=>(string)$v[7],'treatment'=>(string)$v[8],'account'=>(string)$v[9],'certificate'=>(string)$v[10],'entities'=>(string)$v[11],'status'=>(string)$v[12],'notes'=>(string)$v[13],'nature'=>(string)$v[14]];}return $out;}
function er_rule_active(array $r,string $date,string $entity): bool {$status=strtolower((string)($r['status']??''));if(str_contains($status,'inactive'))return false;$from=(string)($r['effectiveFrom']??'');$to=(string)($r['effectiveTo']??'');if($from!==''&&$date<$from)return false;if($to!==''&&$date>$to)return false;$entities=strtoupper((string)($r['entities']??''));if($entities!==''&&!str_contains($entities,$entity))return false;return true;}
function er_tax_family(string $code): string {$c=strtoupper(trim($code));if(str_starts_with($c,'EXP-AWT-NTR'))return 'EXP-AWT-NTR';if(str_starts_with($c,'EXP-WHT-FIXED'))return 'EXP-WHT-FIXED';if(str_starts_with($c,'EXP-WHT-FTR'))return 'EXP-WHT-FTR';return '';}
function er_prior_allocated(array $store,string $candidateId): float {$n=0.0;foreach((array)($store['exportReceipts']??[]) as $r)if(is_array($r)&&($r['status']??'')!=='Reversed for Amendment')foreach((array)($r['allocations']??[]) as $a)if(is_array($a)&&(string)($a['targetId']??'')===$candidateId)$n+=(float)($a['foreignAmount']??0);return round($n,2);}
function er_pending_tg(array $store,string $entity): array {
    $linked=[];foreach((array)($store['exportReceipts']??[]) as $r)if(is_array($r)&&($r['entity']??'')===$entity&&($r['status']??'')!=='Reversed for Amendment'&&($r['tgPaymentId']??'')!=='')$linked[(string)$r['tgPaymentId']]=round(($linked[(string)$r['tgPaymentId']]??0)+(float)$r['foreignAmount']+(float)($r['correspondentForeignAmount']??0),2);
    $out=[];foreach((array)($store['tgBankTransactions']??[]) as $tx){
        if(!is_array($tx)||($tx['status']??'')==='Reversed for Amendment'||($tx['kind']??'')!=='Payment'||($tx['paymentType']??'')!=='LIABILITY'||str_starts_with((string)($tx['notes']??''),'Mirrored settlement for Pakistan receipt '))continue;
        $id=(string)($tx['id']??'');if($id==='')continue;$remaining=round((float)($tx['amountNative']??0)-(float)($linked[$id]??0),2);if($remaining<=.005)continue;
        $tg=$store['exportCandidates'][(string)($tx['sourceLiabilityId']??'')]??null;
        if(!is_array($tg)||($tg['entity']??'')!=='TG'||($tg['candidateType']??'')!=='TG_INTERCOMPANY_PAYABLE'||($tg['counterparty']??'')!==$entity)continue;
        $pkId=(string)($tg['linkedCandidateId']??'');$pk=$store['exportCandidates'][$pkId]??null;
        if(!is_array($pk)||($pk['entity']??'')!==$entity||($pk['candidateType']??'')!=='TG_PAKISTAN_INTERCOMPANY')continue;
        $out[]=['id'=>$id,'candidateId'=>$pkId,'amount'=>$remaining,'originalAmount'=>(float)($tx['amountNative']??0),'currency'=>(string)($tx['currency']??''),'date'=>(string)($tx['date']??''),'invoiceRef'=>(string)($tx['invoiceRef']??$tg['reference']??''),'gdRef'=>(string)($tx['gdRef']??''),'fiRef'=>(string)($tx['fiRef']??''),'bankReference'=>(string)($tx['bankReference']??''),'sourceBank'=>(string)($tx['bank']??''),'sourceBankId'=>(string)($tx['bankAccountId']??'')];
    }
    return $out;
}
/** The first actual Credit Advice establishes a direct issued invoice's PKR carrying basis.
 * This is a sale journal, not a second customer invoice or a bank receipt.
 * It is independent of subsequent advice amendments, like other recognized sales.
 * No rate is invented and no historic invoice is retroactively valued before receipt.
 */
function er_value_issued_invoices(array &$store,array $user,string $entity,string $currency,string $date,float $rate,string $bankRef,array $raw,array $catalog): array {
    $pending=null;$valued=[];
    foreach($raw as $allocation){
        if(!is_array($allocation)||($allocation['targetType']??'')!=='EXPORT_RECEIVABLE')continue;
        $id=trim((string)($allocation['targetId']??''));$candidate=$store['exportCandidates'][$id]??null;
        if(!is_array($candidate)||!empty($candidate['journalId']))continue;
        if($pending===null){
            $pending=[];
            foreach(er_sources($store,$entity,false,$date)['pendingCustomerInvoices'] as $row)
                if(!empty($row['deferredValuation']))$pending[(string)$row['candidateId']]=$row;
        }
        $row=$pending[$id]??null;
        if(!$row||($candidate['entity']??'')!==$entity||$row['currency']!==$currency||
            ($row['contractRef']??'')!==trim((string)($allocation['contractRef']??''))||
            strcasecmp((string)$row['reference'],trim((string)($allocation['invoiceRef']??'')))!==0||
            strcasecmp(trim((string)$row['label']),trim((string)($allocation['customer']??'')))!==0)
            er_respond(['ok'=>false,'error'=>'Selected invoice is not a matching final issued receivable. Refresh Credit Advice; if its source or prior advance differs, reconcile it before posting.'],422);
        $total=round((float)$row['invoiceAmount'],2);$functional=round($total*$rate,2);
        if(!is_finite($functional)||$functional<=0)er_respond(['ok'=>false,'error'=>'Actual Credit Advice rate is required to value this issued invoice.'],422);
        $meta=(array)($candidate['meta']??[]);
        $native=['sourceCandidateId'=>$id,'transactionCurrency'=>$currency,'transactionAmount'=>$total,'nativeCurrency'=>$currency,'nativeAmount'=>$total,'currentCarryingRate'=>$rate,'currentCarryingAsOf'=>$date,'counterparty'=>$row['label']];
        // The authoritative final invoice is already net of all additions/deductions.
        // Keep explicitly mapped adjustments in their ledgers, netting them against sales,
        // not adding/subtracting them again from the customer receivable. Unmapped wording stays in net sales.
        $journalMeta=array_merge($meta,['candidateId'=>$id,'transactionCurrency'=>$currency,'transactionAmount'=>$total,'functionalCurrency'=>'PKR','functionalRate'=>$rate,'functionalAmount'=>$functional,'counterparty'=>$row['label'],'customer'=>$row['label'],'controlConfirmed'=>true,'controlConfirmationNote'=>'Final commercial invoice issued by Exports; valued at first Credit Advice','valuationBasis'=>'FIRST_CREDIT_ADVICE','valuationAdviceRef'=>$bankRef,'netInvoiceValue'=>true]);
        $lines=[er_line('1210',$functional,0,$catalog,$native)];$sales=$functional;
        foreach((array)($meta['adjustments']??[]) as $adj){
            $account=trim((string)($adj['accountCode']??''));
            if($account===''||!isset($catalog[$account])||in_array($account,['1210','4100'],true))continue;
            $pkr=round((float)($adj['amount']??0)*$rate,2);
            if($pkr<=0||!in_array($adj['direction']??'',['Add','Deduct'],true))continue;
            $add=$adj['direction']==='Add';$sales=round($sales+($add?-$pkr:$pkr),2);
            $lines[]=er_line($account,$add?0:$pkr,$add?$pkr:0,$catalog,['sourceCandidateId'=>$id,'exportAdjustmentId'=>(string)($adj['id']??''),'exportAdjustmentTitle'=>(string)($adj['title']??'')]);
        }
        if($sales<0)er_respond(['ok'=>false,'error'=>'Final invoice adjustments exceed its net value. Reconcile the adjustment source before posting.'],422);
        if($sales>0)$lines[]=er_line('4100',0,$sales,$catalog,['sourceCandidateId'=>$id]);
        $journal=er_post_journal($store,$user,$entity,$date,'EXPORT_SALE_RECOGNIZED',(string)$candidate['reference'],'Export sale — first Credit Advice valuation · '.$row['reference'],$lines,$journalMeta);
        $store['exportCandidates'][$id]=array_merge($candidate,['journalId'=>$journal['id'],'status'=>'Recognized / Posted','controlConfirmed'=>true,'recognitionDate'=>$date,'functionalCurrency'=>'PKR','functionalRate'=>$rate,'functionalAmount'=>$functional,'currentCarryingRate'=>$rate,'currentCarryingAsOf'=>$date,'recognizedAt'=>gmdate('c'),'recognizedBy'=>(string)($user['full_name']??$user['username']??'Accounts'),'valuationBasis'=>'FIRST_CREDIT_ADVICE','valuationAdviceRef'=>$bankRef]);
        $valued[]=$journal['id'];
    }
    return $valued;
}
function er_prepare_allocations(array $store,string $entity,string $currency,float $foreign,float $grossPkr,array $raw,string $advanceAsOf=''): array {
    if(!$raw)er_respond(['ok'=>false,'error'=>'Allocate the foreign receipt to an invoice/intercompany receivable or an advance source.'],422);$out=[];$sum=0.0;$realizedAssigned=0.0;$requestAllocated=[];$requestAdvances=[];$requestTgPack=[];$candidates=(array)($store['exportCandidates']??[]);$sourceData=er_sources($store,$entity,false,$advanceAsOf);$contracts=[];foreach((array)($sourceData['contracts']??[]) as $contract)if(is_array($contract)&&isset($contract['ref']))$contracts[(string)$contract['ref']]=$contract;
    foreach($raw as $a){if(!is_array($a))continue;$fa=er_money($a['foreignAmount']??0,'Allocation amount');$sum+=$fa;$targetType=strtoupper(trim((string)($a['targetType']??'')));$targetId=trim((string)($a['targetId']??''));$contractRef=trim((string)($a['contractRef']??''));$invoiceRef=trim((string)($a['invoiceRef']??''));$customer=trim((string)($a['customer']??''));$realized=round($grossPkr*($fa/$foreign),2);$realizedAssigned+=$realized;
        if(in_array($targetType,['EXPORT_RECEIVABLE','INTERCOMPANY_RECEIVABLE'],true)){
            $c=$candidates[$targetId]??null;if(!is_array($c)||($c['entity']??'')!==$entity||empty($c['journalId']))er_respond(['ok'=>false,'error'=>'A selected invoice is awaiting Accounts recognition. Review its invoice and conversion rate before posting the receipt.'],422);$ccur=strtoupper((string)($c['transactionCurrency']??''));if($ccur!==$currency)er_respond(['ok'=>false,'error'=>'Receipt currency does not match one of the selected receivables.'],422);$total=(float)($c['transactionAmount']??0);$prior=er_prior_allocated($store,$targetId);$requestAllocated[$targetId]=round((float)($requestAllocated[$targetId]??0)+$fa,2);if($requestAllocated[$targetId]>$total-$prior+.01)er_respond(['ok'=>false,'error'=>'Combined receipt allocations exceed the outstanding foreign amount on '.$targetId.'.'],422);$carrying=round((float)($c['functionalAmount']??0)*($fa/max(.000001,$total)),2);if(($c['valuationBasis']??'')==='FIRST_CREDIT_ADVICE'){$functional=(float)$c['functionalAmount'];$after=$prior+$requestAllocated[$targetId];$before=$after-$fa;$carrying=round(round($functional*min(1,$after/$total),2)-round($functional*min(1,$before/$total),2),2);}$meta=is_array($c['meta']??null)?$c['meta']:[];$expectedType=(string)($c['candidateType']??'')==='TG_PAKISTAN_INTERCOMPANY'?'INTERCOMPANY_RECEIVABLE':'EXPORT_RECEIVABLE';if($targetType!==$expectedType)er_respond(['ok'=>false,'error'=>'Selected receivable type does not match the accounting source.'],422);if($targetType==='INTERCOMPANY_RECEIVABLE'){$pack=null;foreach((array)($sourceData['tgPackInvoices']??[]) as $row)if(($row['candidateId']??'')===$targetId&&($row['invoiceRef']??'')===$invoiceRef&&($row['contractRef']??'')===(string)($meta['contractRef']??'')&&($row['currency']??'')===$currency){$pack=$row;break;}if(!$pack)er_respond(['ok'=>false,'error'=>'Choose an invoice from the saved TG Pack for this receipt.'],422);}$out[]=['targetType'=>$targetType,'targetId'=>$targetId,'foreignAmount'=>$fa,'realizedPkr'=>$realized,'carryingPkr'=>$carrying,'contractRef'=>(string)($meta['contractRef']??$contractRef),'invoiceRef'=>$targetType==='INTERCOMPANY_RECEIVABLE'?$invoiceRef:(string)(($meta['commercialInvoiceNo']??'')?:($c['reference']??$invoiceRef)),'customer'=>(string)($meta['customer']??$customer),'fiRefs'=>(array)($meta['fiRefs']??[])];
        }elseif($targetType==='UNAPPLIED_TG'){
            if($customer!=='TG')er_respond(['ok'=>false,'error'=>'Unapplied TG receipts must identify Trans Grains.'],422);
            if($contractRef===''){if($invoiceRef!==''||$targetId!=='')er_respond(['ok'=>false,'error'=>'Choose a saved TG Pack invoice or Advance.'],422);}
            else{
                $pack=null;foreach((array)($sourceData['tgPackInvoices']??[]) as $row)if(($row['contractRef']??'')===$contractRef&&($row['invoiceRef']??'')===$invoiceRef&&($row['currency']??'')===$currency&&$targetId==='PACK|'.(string)($row['id']??'')&&empty($row['candidateId'])){$pack=$row;break;}
                if(!$pack||$invoiceRef==='')er_respond(['ok'=>false,'error'=>'Select an available saved TG Pack invoice or Advance.'],422);
                $key=$targetId;$requestTgPack[$key]=round((float)($requestTgPack[$key]??0)+$fa,2);if($requestTgPack[$key]>(float)$pack['outstandingForeign']+.01)er_respond(['ok'=>false,'error'=>'TG Pack invoice payment exceeds the available invoice value.'],422);
            }
            $out[]=['targetType'=>$targetType,'targetId'=>$targetId,'foreignAmount'=>$fa,'realizedPkr'=>$realized,'carryingPkr'=>$realized,'contractRef'=>$contractRef,'invoiceRef'=>$invoiceRef,'customer'=>'TG'];
        }elseif($targetType==='UNAPPLIED_ADVANCE'){
            $contract=$contracts[$contractRef]??null;if(!is_array($contract)||strtoupper((string)($contract['seller']??''))!==$entity)er_respond(['ok'=>false,'error'=>'Select a valid direct export contract for this customer advance.'],422);
            if(strtoupper((string)($contract['currency']??''))!==$currency)er_respond(['ok'=>false,'error'=>'Advance currency does not match the selected contract.'],422);
            if($customer!==''&&strcasecmp(trim((string)($contract['customer']??'')),$customer)!==0)er_respond(['ok'=>false,'error'=>'Advance customer does not match the selected contract.'],422);
            $requestAdvances[$contractRef]=round((float)($requestAdvances[$contractRef]??0)+$fa,2);$outstanding=round((float)($contract['outstandingAdvance']??0),2);if($requestAdvances[$contractRef]>$outstanding+.01)er_respond(['ok'=>false,'error'=>'Combined receipt allocations exceed the outstanding advance on '.$contractRef.'.'],422);
            $out[]=['targetType'=>$targetType,'targetId'=>'ADV|'.$contractRef,'foreignAmount'=>$fa,'realizedPkr'=>$realized,'carryingPkr'=>$realized,'contractRef'=>$contractRef,'invoiceRef'=>'','customer'=>(string)($contract['customer']??$customer)];
        }
        else er_respond(['ok'=>false,'error'=>'Select a valid receipt allocation type.'],422);
    }
    if(abs($sum-$foreign)>.01)er_respond(['ok'=>false,'error'=>'Invoice / advance allocations must equal the full foreign receipt amount.'],422);if($out){$delta=round($grossPkr-$realizedAssigned,2);$out[count($out)-1]['realizedPkr']=round($out[count($out)-1]['realizedPkr']+$delta,2);if(in_array($out[count($out)-1]['targetType'],['UNAPPLIED_ADVANCE','UNAPPLIED_TG'],true))$out[count($out)-1]['carryingPkr']=$out[count($out)-1]['realizedPkr'];}return $out;
}
// Recalculate explicitly automatic advice percentages from the full sender payment.
// Historical/manual amounts remain authoritative, including manual commission used by FED.
function er_calculate_advice_deductions(array $raw,float $paymentPkr): array {
    $masters=er_master_rows();$indices=[];$working=[];$done=[];
    foreach($raw as $i=>$row)if(is_array($row))$indices[strtoupper(trim((string)($row['masterCode']??'')))]=$i;
    $calculate=function($i)use(&$calculate,&$raw,$masters,$indices,&$working,&$done,$paymentPkr): float {
        $row=$raw[$i];$code=strtoupper(trim((string)($row['masterCode']??'')));$percentage=$row['percentage']??'';
        if(empty($row['autoCalculate'])||$percentage==='')return (float)($row['amount']??0);
        if(!is_numeric($percentage)||(float)$percentage<0||(float)$percentage>100)er_respond(['ok'=>false,'error'=>'Charge percentage must be between 0 and 100.'],422);
        if(isset($done[$i]))return (float)$raw[$i]['amount'];
        if(isset($working[$i]))er_respond(['ok'=>false,'error'=>'Charge calculation bases cannot form a cycle.'],422);
        $working[$i]=true;$base=(string)($masters[$code]['base']??'');
        if($base==='PKR_PAYMENT')$value=$paymentPkr;
        elseif(str_starts_with($base,'CHARGE:')){$parent=$indices[substr($base,7)]??null;$value=$parent===null?0:$calculate($parent);}
        else {unset($working[$i]);return (float)($row['amount']??0);}
        $raw[$i]['amount']=round($value*(float)$percentage/100,2);$raw[$i]['calculationBasePkr']=$value;unset($working[$i]);$done[$i]=true;
        return (float)$raw[$i]['amount'];
    };
    foreach($raw as $i=>$row)if(is_array($row))$calculate($i);
    return $raw;
}
function er_prepare_deductions(string $entity,string $date,array $raw,array $catalog): array {$masters=er_master_rows();$out=[];$seen=[];$deducted=0.0;$separate=0.0;$taxDeducted=[];$taxSeparate=[];foreach($raw as $d){if(!is_array($d))continue;$code=strtoupper(trim((string)($d['masterCode']??'')));$amount=er_money($d['amount']??0,'Deduction amount');$m=$masters[$code]??null;if(!is_array($m))er_respond(['ok'=>false,'error'=>'Selected export tax/charge master row was not found: '.$code],422);if(isset($seen[$code]))er_respond(['ok'=>false,'error'=>'Enter each credit advice charge only once.'],422);$seen[$code]=true;if(!er_rule_active($m,$date,$entity)&&!str_contains(strtolower((string)$m['status']),'historical'))er_respond(['ok'=>false,'error'=>$m['name'].' is not active for this receipt date/entity.'],422);$account=(string)($m['account']??'');if($account==='7200')er_respond(['ok'=>false,'error'=>'7200 is Donations, not an export tax or bank charge. Review the master mapping; final/fixed income tax uses 7300.'],422);if(!isset($catalog[$account]))er_respond(['ok'=>false,'error'=>'GL mapping '.$account.' for '.$m['name'].' is not configured in Accounts policy.'],422);$mode=strtoupper(trim((string)($d['mode']??'DEDUCTED')));if(!in_array($mode,['DEDUCTED','SEPARATE_DEBIT'],true))$mode='DEDUCTED';$percentage=trim((string)($d['percentage']??''));if($percentage!==''&&(!is_numeric($percentage)||(float)$percentage<0||(float)$percentage>100))er_respond(['ok'=>false,'error'=>'Charge percentage must be between 0 and 100.'],422);$row=['masterId'=>$m['id'],'masterCode'=>$code,'name'=>$m['name'],'category'=>$m['category'],'regime'=>$m['regime'],'amount'=>$amount,'percentage'=>$percentage,'calculationBase'=>$m['base'],'calculationBasePkr'=>$d['calculationBasePkr']??null,'account'=>$account,'mode'=>$mode,'taxSection'=>trim((string)($d['taxSection']??'')),'certificateRequired'=>str_starts_with(strtoupper((string)$m['certificate']),'YES')];$out[]=$row;if($mode==='DEDUCTED')$deducted+=$amount;else $separate+=$amount;if(er_tax_family($code)!==''){if($mode==='DEDUCTED')$taxDeducted[]=$row;else $taxSeparate[]=$row;}}
    return ['rows'=>$out,'deducted'=>round($deducted,2),'separate'=>round($separate,2),'taxDeducted'=>$taxDeducted,'taxSeparate'=>$taxSeparate];}
function er_tax_meta(array $rows,array $bank): array {return array_map(static fn($d)=>['taxCode'=>$d['masterCode'],'taxSection'=>$d['taxSection'],'amount'=>$d['amount'],'bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'regime'=>$d['regime']],$rows);}
function er_save_charge_percentages(array $deductions,array $user): void {
    if(!tt_user_can_master($user,TT_EXPORT_REALIZATION_MASTER_TYPE,'Edit'))return; // receipt-specific rates do not authorize future defaults
    $rates=[];foreach($deductions as $row)if(($row['percentage']??'')!=='')$rates[(string)$row['masterCode']]=(string)$row['percentage'];
    if(!$rates)return;
    tt_mutate_store(static function (&$store) use ($rates): void {
        if(!isset($store['masters'][TT_EXPORT_REALIZATION_MASTER_TYPE])||!is_array($store['masters'][TT_EXPORT_REALIZATION_MASTER_TYPE]))return;
        foreach($store['masters'][TT_EXPORT_REALIZATION_MASTER_TYPE] as &$master){$code=(string)($master['values'][1]??'');if(!isset($rates[$code]))continue;if((string)($master['values'][5]??'')===$rates[$code])continue;$master['values'][5]=$rates[$code];}unset($master);
    });
    tt_audit((int)($user['id']??0),(string)($user['username']??'Accounts'),'Saved credit advice charge percentages for future receipts');
}
function er_export_receipt_rows(array $receipt): array {
    if(($receipt['status']??'')==='Reversed for Amendment')return [];
    $rows=[];
    foreach((array)($receipt['allocations']??[]) as $i=>$allocation){
        if(!is_array($allocation)||($allocation['targetType']??'')==='UNAPPLIED_TG')continue;$contractRef=trim((string)($allocation['contractRef']??''));if($contractRef==='')continue;
        $rows[]=['id'=>(string)$receipt['id'].'-'.($i+1),'receiptNo'=>(string)$receipt['id'],'_accountsReceiptId'=>(string)$receipt['id'],'receiptType'=>($allocation['targetType']??'')==='INTERCOMPANY_RECEIVABLE'?'TG_PACK_PAYMENT':(($allocation['targetType']??'')==='UNAPPLIED_ADVANCE'?'CUSTOMER_ADVANCE':'CUSTOMER_PAYMENT'),'targetId'=>(string)($allocation['targetId']??''),'contractRef'=>$contractRef,'invoiceRef'=>(string)($allocation['invoiceRef']??''),'date'=>(string)$receipt['date'],'amount'=>(float)($allocation['foreignAmount']??0),'currency'=>(string)$receipt['transactionCurrency'],'status'=>'Posted','source'=>'Accounts Bank Receipt','bankAdviceRef'=>(string)$receipt['bankAdviceRef'],'realizationRate'=>(float)($receipt['realizationRate']??0),'partialReceipt'=>!empty($receipt['partialReceipt']),'paymentPartRef'=>(string)($receipt['paymentPartRef']??'')];
    }
    return $rows;
}
function er_merge_export_receipt(array $root,array $receipt): array {
    $existing=[];$current=[];foreach((array)($root['accountsReceipts']??[]) as $row){if(!is_array($row)||(string)($row['_accountsReceiptId']??'')!==(string)$receipt['id'])$existing[]=$row;else $current[]=$row;}
    $desired=er_export_receipt_rows($receipt);
    // Identical persisted projections do not need a new operation revision.
    // Compare serialized values because JSON round trips may turn 1.0 into 1.
    if(json_encode($current,JSON_THROW_ON_ERROR)===json_encode($desired,JSON_THROW_ON_ERROR))return $root;
    $root['accountsReceipts']=array_values(array_merge($existing,$desired));return $root;
}
function er_reconcile_export_receipts(array $store, array $root): void {
    $existing=[];foreach((array)($root['accountsReceipts']??[]) as $row)if(is_array($row)){$key=(string)($row['_accountsReceiptId']??'');$existing[$key]=($existing[$key]??true)&&!empty($row['receiptType'])&&($row['date']??'')===($store['exportReceipts'][$key]['date']??null);}
    foreach((array)($store['exportReceipts']??[]) as $receipt){
        if(!is_array($receipt))continue;
        if(($receipt['status']??'')==='Reversed for Amendment'){if(isset($existing[(string)($receipt['id']??'')]))er_write_export_receipts_to_ops($receipt);continue;}
        if(!empty($existing[(string)($receipt['id']??'')])||!er_export_receipt_rows($receipt))continue;
        er_write_export_receipts_to_ops($receipt);
    }
}
function er_write_export_receipts_to_ops(array $receipt): void {
    if(er_ops_db_configured()){
        $db=er_ops_db();$db->beginTransaction();
        try{
            $select=$db->prepare('SELECT payload,version FROM tt_operation_records WHERE storage_key=? FOR UPDATE');$select->execute([TT_EXPORT_STORE_KEY]);$record=$select->fetch();
            if(!is_array($record))throw new RuntimeException('Current Export V3 operational record was not found.');
            $before=er_decode_export_root($record['payload']??'');$root=er_merge_export_receipt($before,$receipt);if($root===$before){$db->commit();return;}$payload=json_encode($root,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$version=(int)($record['version']??0)+1;$now=gmdate('Y-m-d H:i:s.u');
            $update=$db->prepare('UPDATE tt_operation_records SET payload=?,version=?,updated_at=?,updated_by=?,updated_by_user=?,updated_by_module=? WHERE storage_key=?');$update->execute([$payload,$version,$now,'Accounts Receipt Engine',null,'Accounts',TT_EXPORT_STORE_KEY]);
            $history=$db->prepare('INSERT INTO tt_operation_history (storage_key,version,payload_sha256,updated_at,updated_by,updated_by_user,updated_by_module) VALUES (?,?,?,?,?,?,?)');$history->execute([TT_EXPORT_STORE_KEY,$version,hash('sha256',$payload),$now,'Accounts Receipt Engine',null,'Accounts']);$db->commit();return;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    tt_ensure_data_dir();$h=fopen(TT_EXPORT_OPS_FILE,'c+');if($h===false||!flock($h,LOCK_EX))throw new RuntimeException('Export operational storage unavailable.');
    try{
        rewind($h);$raw=stream_get_contents($h);$ops=$raw?json_decode($raw,true):null;if(!is_array($ops))$ops=['revision'=>0,'values'=>[],'meta'=>[]];$root=er_decode_export_root($ops['values'][TT_EXPORT_STORE_KEY]??'');if(!$root)throw new RuntimeException('Current Export V3 operational record was not found.');
        $before=$root;$root=er_merge_export_receipt($root,$receipt);if($root===$before)return;$ops['values'][TT_EXPORT_STORE_KEY]=json_encode($root,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$ops['revision']=(int)($ops['revision']??0)+1;$keyVersion=(int)($ops['meta'][TT_EXPORT_STORE_KEY]['version']??0)+1;$ops['meta'][TT_EXPORT_STORE_KEY]=['version'=>$keyVersion,'updatedAt'=>gmdate('c'),'updatedBy'=>'Accounts Receipt Engine','userId'=>0,'module'=>'Accounts'];
        $encodedOperations=json_encode($ops,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);rewind($h);if(!ftruncate($h,0))throw new RuntimeException('Export operational storage could not be updated.');if(fwrite($h,$encodedOperations)!==strlen($encodedOperations))throw new RuntimeException('Export operational storage could not be updated.');fflush($h);
    }finally{flock($h,LOCK_UN);fclose($h);}
}

try{
    $user=tt_require_login();if(!tt_user_can_open_module($user,'Accounts'))er_respond(['ok'=>false,'error'=>'Accounts permission required.'],403);
    if($_SERVER['REQUEST_METHOD']==='GET'){if(!tt_user_can_module_action($user,'Accounts','customer','View')&&!tt_user_can_module_action($user,'Accounts','cashbank','View'))er_respond(['ok'=>false,'error'=>'Customer or Cash / Bank View permission required.'],403);$entity=er_entity((string)($_GET['entity']??'TTI'));if(function_exists('tt_user_can_access_entity')&&!tt_user_can_access_entity($user,$entity,'View'))er_respond(['ok'=>false,'error'=>'Company View permission required.'],403);tt_require_report_capacity();$store=er_read_accounts();$root=er_operations_root();$store=tt_fi_advice_project($store,$root);try{er_reconcile_export_receipts($store,$root);}catch(Throwable $syncError){error_log('Export receipt background projection retry: '.$syncError->getMessage());}$includeSavedCarry=false;if(!empty($store['carryForwardShipments'])){require_once __DIR__.'/carry_forward_core.php';$includeSavedCarry=cf_management($user,$entity)&&cf_management($user,'TG');}$sources=er_sources($store,$entity,$includeSavedCarry);$masters=array_values(er_master_rows());
        $references = tt_confirmed_receipt_invoice_references();
        $confirmedDisplayLinks = $references ? tt_confirmed_receipt_invoice_display($store, $root, $references, $entity) : [];
        $receipts = [];
        foreach ((array)$store['exportReceipts'] as $r) {
            if (!is_array($r) || ($r['entity'] ?? '') !== $entity) continue;
            $r['confirmedInvoiceDisplayLinks'] = $confirmedDisplayLinks[$r['id'] ?? ''] ?? [];
            $receipts[] = $r + ['amendmentAllocations'=>ale_receipt_allocations($store,$r)];
        }
        usort($receipts,static fn($a,$b)=>strcmp((string)($b['date']??''),(string)($a['date']??''))?:strcmp((string)($b['id']??''),(string)($a['id']??'')));er_respond(['ok'=>true,'entity'=>$entity,'revision'=>(int)($store['revision']??0),'sources'=>$sources,'deductionMaster'=>$masters,'receipts'=>$receipts,'forwardBookings'=>fwb_rows($store,$entity,fwb_today()),'pendingTg'=>er_pending_tg($store,$entity),'serverNow'=>gmdate('c')]);}
    if($_SERVER['REQUEST_METHOD']!=='POST')er_respond(['ok'=>false,'error'=>'Method not allowed.'],405);if(!er_can_write($user))er_respond(['ok'=>false,'error'=>'Accounts Create / Edit / Approve permission required.'],403);
    $body=json_decode((function_exists('tt_accounts_input')?tt_accounts_input():file_get_contents('php://input'))?:'{}',true);if(!is_array($body)||!tt_verify_csrf((string)($body['csrf']??'')))er_respond(['ok'=>false,'error'=>'Your session expired. Refresh and try again.'],419);
    if(($body['action']??'')==='correct_date'){
        require_once __DIR__.'/accounts_linked_date_core.php';require_once __DIR__.'/accounts_posting_preview.php';
        $entity=er_entity((string)($body['entity']??''));
        tt_ensure_data_dir();$h=fopen(TT_EXPORT_RECEIPTS_FILE,'r+b');if(!$h||!flock($h,LOCK_EX))throw new RuntimeException('Accounts storage unavailable.');
        try{
            $raw=stream_get_contents($h);$store=tt_accounts_source_decode($raw,er_default_store());$postId=(string)($body['postId']??'');$original=$store['journals'][$postId]??null;
            if(!is_array($original)||($original['entity']??'')!==$entity||!tt_user_can_access_entity($user,$entity,'Edit')||!tt_post_correction_allowed($user,$original))er_respond(['ok'=>false,'error'=>'Edit permission for this company and original credit-advice workflow is required.'],403);
            $before=array_keys((array)$store['journals']);$result=ald_correct($store,$user,$postId,$body);tt_posting_preview_exit($body,$store,$before);
            $store['revision']=(int)($store['revision']??0)+1;$encoded=json_encode($store,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);rewind($h);
            if(!ftruncate($h,0)||fwrite($h,$encoded)!==strlen($encoded)||!fflush($h))throw new RuntimeException('Accounts date could not be saved.');
            $receipt=$store['exportReceipts'][$result['receiptId']];
        }finally{flock($h,LOCK_UN);fclose($h);}
        $sourceSynced=true;try{er_write_export_receipts_to_ops($receipt);}catch(Throwable $e){$sourceSynced=false;error_log('Credit advice date projection pending: '.$e->getMessage());}
        er_respond(['ok'=>true,'result'=>$result,'sourceSynced'=>$sourceSynced]);
    }
    if((string)($body['action']??'')!=='post_receipt')er_respond(['ok'=>false,'error'=>'Unknown export receipt action.'],422);
    $entity=er_entity((string)($body['entity']??''));if(function_exists('tt_user_can_access_entity')&&!tt_user_can_access_entity($user,$entity,'Create')&&!tt_user_can_access_entity($user,$entity,'Edit')&&!tt_user_can_access_entity($user,$entity,'Approve'))er_respond(['ok'=>false,'error'=>'Company posting permission required.'],403);$date=er_date((string)($body['date']??''));$currency=er_currency((string)($body['transactionCurrency']??''));$foreign=er_money($body['foreignAmount']??0,'Foreign receipt amount');$forwardId=trim((string)($body['forwardBookingId']??''));$rate=$forwardId!==''?fwb_number($body['realizationRate']??null,'forward rate',6):er_money($body['realizationRate']??0,'Bank realization rate');$gross=er_money($body['grossPkrEquivalent']??($foreign*$rate),'Gross PKR equivalent');$bankCredit=er_money($body['pkrBankCredit']??0,'Actual PKR bank credit',true);$bankId=trim((string)($body['bankAccountId']??''));$bankRef=trim((string)($body['bankAdviceRef']??''));if($bankRef==='')er_respond(['ok'=>false,'error'=>'Bank advice / transaction reference is required to prevent duplicate posting.'],422);$retentionForeign=er_money($body['retentionForeignAmount']??0,'Retention foreign amount',true);if($retentionForeign>$foreign+.0001)er_respond(['ok'=>false,'error'=>'Retention amount cannot exceed the foreign receipt.'],422);$retentionPkr=round($retentionForeign*$rate,2);$retentionBankId=trim((string)($body['retentionBankAccountId']??''));$shortfallClassification=strtoupper(trim((string)($body['shortfallClassification']??'')));$shortfallNote=trim((string)($body['shortfallNote']??''));if($shortfallClassification!==''&&!in_array($shortfallClassification,['PARTIAL','CORRESPONDENT','OTHER'],true))er_respond(['ok'=>false,'error'=>'Select a valid shortfall treatment.'],422);if($shortfallClassification==='OTHER'&&$shortfallNote==='')er_respond(['ok'=>false,'error'=>'Explain the other shortfall reason.'],422);$catalog=er_catalog();$partialReceipt=filter_var($body['partialReceipt']??false,FILTER_VALIDATE_BOOLEAN);$paymentPartRef=trim((string)($body['paymentPartRef']??''));if($partialReceipt&&($paymentPartRef===''||strlen($paymentPartRef)>40))er_respond(['ok'=>false,'error'=>'Enter a payment part reference (for example 1 or 2).'],422);
    tt_ensure_data_dir();$h=@fopen(TT_EXPORT_RECEIPTS_FILE,'r+b');if($h===false||!flock($h,LOCK_EX))throw new RuntimeException('Accounts storage unavailable.');
    try{
        rewind($h);$raw=stream_get_contents($h);$store=tt_accounts_source_decode($raw,er_default_store());tt_pending_claim($user,$entity,'receipt',trim((string)($body['bankAdviceFileRef']??'')),$store);
        $amendmentOf=trim((string)($body['amendmentOf']??''));$amendmentReason=trim((string)($body['amendmentReason']??''));$reversedReceipt=null;$linkedContext=null;$applicationContexts=[];$beforeIds=array_keys((array)$store['journals']);
        $requestKey=(string)($body['requestKey']??'');$requestHash=hash('sha256',json_encode(array_diff_key($body,['preview'=>true])));$requestIdentity=$entity.'|'.($user['id']??0).'|'.$requestKey;
        if($amendmentOf!==''&&$requestKey!==''){
            $prior=$store['receiptAmendmentRequests'][$requestIdentity]??null;
            if($prior){if($prior['hash']!==$requestHash)throw new DomainException('This correction request was already used with different details.');er_respond($prior['response']);}
            if(!preg_match('/^[a-zA-Z0-9-]{16,80}$/',$requestKey)||(int)($body['expectedRevision']??-1)!==(int)($store['revision']??0))throw new DomainException('Accounts changed. Reopen the full entry form before saving.');
        }
        if($amendmentOf!==''){
            if(!tt_user_can_access_entity($user,$entity,'Edit'))er_respond(['ok'=>false,'error'=>'Accounts Edit access to this company is required.'],403);
            if($amendmentReason===''||mb_strlen($amendmentReason)>300)er_respond(['ok'=>false,'error'=>'Enter a brief amendment reason.'],422);
            $previous=$store['exportReceipts'][$amendmentOf]??null;
            if(!is_array($previous)||($previous['entity']??'')!==$entity||($previous['status']??'')!=='Accounts Approved / Posted'||!empty($previous['replacementReceiptId']))er_respond(['ok'=>false,'error'=>'The original advice is not available for amendment.'],409);
            tgr_date($date);$sourceJournal=$store['journals'][$previous['journalId']]??[];ale_require_edit($user,$sourceJournal);
            if(!empty($previous['tgRemittanceId'])){
                if($requestKey==='')throw new DomainException('Reopen the full entry form to obtain its correction request ID.');
                $applicationContexts=ale_begin_applications($store,$amendmentOf,$user,$amendmentReason);
                foreach($applicationContexts as $context)foreach(['pakJournalId','tgJournalId'] as $key)$store['journals'][$context['record'][$key]]['amendedByPostId']='pending-full-correction';
                $linkedContext=ale_begin_remit($store,$previous['tgRemittanceId'],$user,$amendmentReason);
                $store['exportReceipts'][$amendmentOf]['tgMirrorPostIds']=[];
            }
            try{$reversedReceipt=er_reverse_receipt_store($store,$amendmentOf,$entity,(string)$previous['date'],$amendmentReason,$user);}catch(DomainException $error){er_respond(['ok'=>false,'error'=>$error->getMessage()],409);}
        }
        foreach((array)$store['exportReceipts'] as $r)if(is_array($r)&&($r['entity']??'')===$entity&&($r['status']??'')!=='Reversed for Amendment'&&(string)($r['bankAccountId']??'')===$bankId&&strcasecmp((string)($r['bankAdviceRef']??''),$bankRef)===0){if(!$partialReceipt||empty($r['partialReceipt'])||strcasecmp((string)($r['paymentPartRef']??''),$paymentPartRef)===0||strcasecmp((string)($r['remitter']??''),(string)($body['remitter']??''))!==0||($r['transactionCurrency']??'')!==$currency)er_respond(['ok'=>false,'error'=>'This advice/payment part is already posted, or its existing receipt is not a matching split payment.'],409);}
        $tgPaymentId=trim((string)($body['tgPaymentId']??''));$tgPayment=null;
        if($tgPaymentId==='')foreach((array)($body['allocations']??[]) as $requestedAllocation){
            if(!is_array($requestedAllocation)||($requestedAllocation['targetType']??'')!=='INTERCOMPANY_RECEIVABLE')continue;
            foreach(er_pending_tg($store,$entity) as $waiting)if(($waiting['candidateId']??'')===($requestedAllocation['targetId']??''))er_respond(['ok'=>false,'error'=>'A TG payment for this invoice is already waiting. Open its pending receipt notice to complete the linked entry.'],409);
        }
        if($tgPaymentId!==''){
            foreach(er_pending_tg($store,$entity) as $pending)if($pending['id']===$tgPaymentId){$tgPayment=$pending;break;}
            if(!$tgPayment)er_respond(['ok'=>false,'error'=>'The TG payment is not pending for this company or has already been received.'],409);
            if($tgPayment['currency']!==$currency||(!$partialReceipt&&abs((float)$tgPayment['amount']-$foreign)>.01)||($partialReceipt&&$foreign+(float)($body['correspondentForeignAmount']??0)>(float)$tgPayment['amount']+.005))er_respond(['ok'=>false,'error'=>'Receipt currency and amount must match the linked TG outgoing payment.'],422);
            $requested=(array)($body['allocations']??[]);if(count($requested)!==1||(string)($requested[0]['targetId']??'')!==$tgPayment['candidateId']||(string)($requested[0]['targetType']??'')!=='INTERCOMPANY_RECEIVABLE')er_respond(['ok'=>false,'error'=>'Select the exact linked intercompany invoice for this TG payment.'],422);
        }
        $bankMaster=er_bank_master($bankId,$entity);$bankCurrency=(string)$bankMaster['currency'];
        if($bankCurrency!=='PKR'&&$bankCurrency!==$currency)er_respond(['ok'=>false,'error'=>'The receiving bank must be PKR or match the payment currency.'],422);
        $bank=er_receipt_bank($store,$bankId,$entity,$bankCurrency,false);$nativeCredit=0.0;
        if($bankCurrency!== 'PKR'){
            $nativeCredit=er_money($body['nativeBankCredit']??0,'Foreign bank credit');
            if(abs($nativeCredit-$foreign)>.01||$bankCredit>0||$retentionForeign>0||(array)($body['deductions']??[]))er_respond(['ok'=>false,'error'=>'For direct foreign bank credit, enter the same-currency amount; handle any bank deductions separately.'],422);
            if(abs($gross-round($foreign*$rate,2))>2.0)er_respond(['ok'=>false,'error'=>'PKR equivalent must equal the foreign receipt multiplied by the recorded rate.'],422);
        }
        $forwardMeta=[];
        if($forwardId!==''){
            try{$forwardMeta=fwb_prepare_receipt($store,$entity,$date,$currency,$bankCurrency,$foreign,$retentionForeign,$rate,$forwardId);}catch(DomainException $error){er_respond(['ok'=>false,'error'=>$error->getMessage()],422);}
            if(abs($gross-round($foreign*$rate,2))>.011)er_respond(['ok'=>false,'error'=>'The advice PKR equivalent must use its selected forward rate.'],422);
        }
        $retentionBank=null;if($retentionForeign>0){if($retentionBankId==='')er_respond(['ok'=>false,'error'=>'Select the approved foreign-currency retention bank account.'],422);$retentionBank=er_receipt_bank($store,$retentionBankId,$entity,$currency);}
        foreach((array)($body['allocations']??[]) as $a)if(!empty($store['exportCandidates'][(string)($a['targetId']??'')]['pendingValuation'])){require_once __DIR__.'/carry_forward_core.php';cf_value_pending_candidate($store,$user,(string)$a['targetId'],$entity,$currency,$gross/$foreign);}
        $allocationForeign=$foreign;$allocationGross=$gross;$correspondentForeign=0.0;
        if(array_key_exists('tgPaymentTotal',$body)){
            if(strtoupper(trim((string)($body['remitter']??'')))!=='TG'||$tgPaymentId!==''||!is_numeric($body['tgPaymentTotal']))er_respond(['ok'=>false,'error'=>'The sender total is available only for a TG invoice / advance remittance.'],422);
            $allocationForeign=er_money($body['tgPaymentTotal'],'TG sender total');
            if($allocationForeign<$foreign-.005)er_respond(['ok'=>false,'error'=>'Foreign amount received cannot exceed the selected TG invoice and advance total.'],422);
            if(abs($gross-round($foreign*$rate,2))>.011)er_respond(['ok'=>false,'error'=>'PKR equivalent must match the actual foreign receipt at the entered bank rate.'],422);
            foreach((array)($body['allocations']??[]) as $part)if(!in_array($part['targetType']??'',['INTERCOMPANY_RECEIVABLE','UNAPPLIED_TG'],true))er_respond(['ok'=>false,'error'=>'Choose TG invoices or a TG advance for this remittance.'],422);
            $correspondentForeign=max(0,round($allocationForeign-$foreign,2));$allocationGross=round($allocationForeign*$rate,2);
        }
        if($partialReceipt){
            $correspondentForeign=er_money($body['correspondentForeignAmount']??0,'Correspondent bank charges',true);
            $allocationForeign=round($foreign+$correspondentForeign,2);$allocationGross=round($allocationForeign*$rate,2);
            if(array_key_exists('tgPaymentTotal',$body)&&abs((float)$body['tgPaymentTotal']-$allocationForeign)>.005)er_respond(['ok'=>false,'error'=>'Selected TG payment amounts must equal received amount plus explicit correspondent charges.'],422);
            if(abs($gross-round($foreign*$rate,2))>.011)er_respond(['ok'=>false,'error'=>'PKR equivalent must match this payment part at its recorded rate.'],422);
        }
        $valuationJournals=er_value_issued_invoices($store,$user,$entity,$currency,$date,$allocationGross/$allocationForeign,$bankRef,(array)($body['allocations']??[]),$catalog);
        $alloc=er_prepare_allocations($store,$entity,$currency,$allocationForeign,$allocationGross,(array)($body['allocations']??[]),$date);$ded=er_prepare_deductions($entity,$date,er_calculate_advice_deductions((array)($body['deductions']??[]),$allocationGross),$catalog);
        $expected=round($allocationGross-round($correspondentForeign*$rate,2)-$retentionPkr-$ded['deducted'],2);$roundingDelta=$bankCurrency==='PKR'?round($expected-$bankCredit,2):0.0;
        if(abs($roundingDelta)>=1)er_respond(['ok'=>false,'error'=>'Bank advice does not balance: PKR credit + retention + deductions must equal gross PKR realization. Difference: Rs '.number_format($bankCredit-$expected,2).'. Enter the missing charge or correct the bank figures.'],422);
        $id=er_next_id((array)$store['exportReceipts'],'ER');$lines=[];if($bankCredit>0)$lines[]=er_line('1110',$bankCredit,0,$catalog,['bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'bankAccountTitle'=>$bank['accountTitle'],'currency'=>'PKR']);if($nativeCredit>0)$lines[]=er_line('1110',$gross,0,$catalog,['bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'bankAccountTitle'=>$bank['accountTitle'],'currency'=>$currency,'bankDebit'=>$nativeCredit,'bankCredit'=>0]);if($retentionPkr>0&&$retentionBank)$lines[]=er_line('1110',$retentionPkr,0,$catalog,['bankAccountId'=>$retentionBank['id'],'bankName'=>$retentionBank['bankName'],'bankAccountTitle'=>$retentionBank['accountTitle'],'currency'=>$currency,'bankDebit'=>$retentionForeign,'bankCredit'=>0]);foreach($ded['rows'] as $d)if($d['mode']==='DEDUCTED')$lines[]=er_line($d['account'],$d['amount'],0,$catalog,['exportDeductionCode'=>$d['masterCode'],'taxSection'=>$d['taxSection']]);
        if($correspondentForeign>.005)$lines[]=er_line('6810',round($correspondentForeign*$rate,2),0,$catalog,['expensePurpose'=>'Correspondent Bank Charges','masterCode'=>'EXP-BANK-SHORTFALL','foreignAmount'=>$correspondentForeign,'currency'=>$currency,'rate'=>$rate,'senderTotal'=>$allocationForeign]);
        $realizedReceivable=0.0;$carryingReceivable=0.0;foreach($alloc as $a){if($a['targetType']==='EXPORT_RECEIVABLE'){$lines[]=er_line('1210',0,$a['carryingPkr'],$catalog,['candidateId'=>$a['targetId']]);$realizedReceivable+=$a['realizedPkr'];$carryingReceivable+=$a['carryingPkr'];}elseif($a['targetType']==='INTERCOMPANY_RECEIVABLE'){$lines[]=er_line('1240',0,$a['carryingPkr'],$catalog,['candidateId'=>$a['targetId']]);$realizedReceivable+=$a['realizedPkr'];$carryingReceivable+=$a['carryingPkr'];}elseif($a['targetType']==='UNAPPLIED_TG'){$lines[]=er_line('2510',0,$a['realizedPkr'],$catalog,['invoiceRef'=>$a['invoiceRef'],'customer'=>'TG','receiptAllocation'=>'Unapplied TG']);}else{$lines[]=er_line('2510',0,$a['realizedPkr'],$catalog,['contractRef'=>$a['contractRef'],'invoiceRef'=>$a['invoiceRef'],'customer'=>$a['customer']]);}}
        $fx=round($realizedReceivable-$carryingReceivable,2);if($fx>0)$lines[]=er_line('7100',0,$fx,$catalog,['fxDirection'=>'Gain']);elseif($fx<0)$lines[]=er_line('7100',abs($fx),0,$catalog,['fxDirection'=>'Loss']);
        if($roundingDelta>0)$lines[]=er_line('7195',$roundingDelta,0,$catalog,['reason'=>'Pakistan receipt rounding adjustment','receiptId'=>$id]);
        elseif($roundingDelta<0)$lines[]=er_line('7195',0,abs($roundingDelta),$catalog,['reason'=>'Pakistan receipt rounding adjustment','receiptId'=>$id]);
        $meta=['partialReceipt'=>$partialReceipt,'paymentPartRef'=>$paymentPartRef,'tgPaymentTotal'=>array_key_exists('tgPaymentTotal',$body)?$allocationForeign:null,'correspondentForeignAmount'=>$correspondentForeign,'correspondentPkrAmount'=>round($correspondentForeign*$rate,2),'receiptId'=>$id,'invoiceValuationJournalIds'=>$valuationJournals,'transactionCurrency'=>$currency,'transactionAmount'=>$foreign,'realizationRate'=>$rate,'grossPkrEquivalent'=>$gross,'bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'pkrBankCredit'=>$bankCredit,'nativeBankCredit'=>$nativeCredit,'tgPaymentId'=>$tgPaymentId,'retentionBankAccountId'=>$retentionBank['id']??'','retentionForeignAmount'=>$retentionForeign,'retentionPkrEquivalent'=>$retentionPkr,'invoiceRefs'=>array_values(array_filter(array_map(static fn($a)=>(string)($a['invoiceRef']??''),$alloc))),'allocations'=>$alloc,'deductions'=>array_values(array_filter($ded['rows'],static fn($d)=>$d['mode']==='DEDUCTED')),'exportTaxDeductions'=>er_tax_meta($ded['taxDeducted'],$bank),'bankAdviceFileRef'=>trim((string)($body['bankAdviceFileRef']??'')),'remitter'=>trim((string)($body['remitter']??'')),'shortfallClassification'=>$shortfallClassification,'shortfallNote'=>$shortfallNote,'amendmentOf'=>$amendmentOf,'amendmentReason'=>$amendmentReason];
        $meta=array_merge($meta,$forwardMeta);$journal=er_post_journal($store,$user,$entity,$date,'EXPORT_FOREIGN_RECEIPT',$bankRef,'Foreign export / intercompany realization — '.$bankRef,$lines,$meta);
        $indentorPayableJournals=[];foreach($alloc as $allocation){if(($allocation['targetType']??'')!=='EXPORT_RECEIVABLE')continue;$candidateId=(string)($allocation['targetId']??'');$candidate=$store['exportCandidates'][$candidateId]??null;if(!is_array($candidate))continue;$candidateMeta=is_array($candidate['meta']??null)?$candidate['meta']:[];$indentor=trim((string)($candidateMeta['indentor']??''));$commissionRate=round((float)($candidateMeta['indentorCommissionPerMT']??0),4);$qtyMt=round((float)($candidateMeta['actualQtyMT']??0),3);if($indentor===''||$commissionRate<=0||$qtyMt<=0||!empty($candidateMeta['indentorPayableJournalId']))continue;$fullyPaid=er_prior_allocated($store,$candidateId)+(float)($allocation['foreignAmount']??0)>=(float)($candidate['transactionAmount']??0)-.01;if(!$fullyPaid)continue;$nativeAmount=round($qtyMt*$commissionRate,2);$pkrAmount=round($nativeAmount*$rate,2);if($pkrAmount<=0)continue;$indentorMeta=['sourceCandidateId'=>$candidateId,'indentor'=>$indentor,'contractRef'=>(string)($candidateMeta['contractRef']??''),'invoiceRef'=>(string)($candidate['reference']??''),'nativeCurrency'=>(string)($candidate['transactionCurrency']??$currency),'nativeAmount'=>$nativeAmount,'commissionPerMT'=>$commissionRate,'loadedQtyMT'=>$qtyMt,'creditAdviceRate'=>$rate,'receiptId'=>$id,'settlementStatus'=>'Awaiting contract closure','allowedSettlementRoutes'=>['Contract currency through TG or retention account','PKR at recorded credit-advice rate']];$payable=er_post_journal($store,$user,$entity,$date,'EXPORT_INDENTOR_COMMISSION_ACCRUAL',(string)($candidateMeta['contractRef']??$candidate['reference']??$candidateId),'Indentor commission firm after full invoice payment — '.$indentor,[er_line('5610',$pkrAmount,0,$catalog,$indentorMeta),er_line('2170',0,$pkrAmount,$catalog,$indentorMeta)],$indentorMeta);$candidateMeta['indentorPayableStatus']='Firm — awaiting contract closure';$candidateMeta['indentorPayableJournalId']=$payable['id'];$candidateMeta['indentorFirmNativeAmount']=$nativeAmount;$candidateMeta['indentorFirmPkrAmount']=$pkrAmount;$candidateMeta['indentorCreditAdviceRate']=$rate;$candidateMeta['indentorFirmReceiptId']=$id;$store['exportCandidates'][$candidateId]['meta']=$candidateMeta;$indentorPayableJournals[]=$payable;}
        $separateJournal=null;if($ded['separate']>0){$sl=[];foreach($ded['rows'] as $d)if($d['mode']==='SEPARATE_DEBIT')$sl[]=er_line($d['account'],$d['amount'],0,$catalog,['exportDeductionCode'=>$d['masterCode'],'taxSection'=>$d['taxSection']]);$sl[]=er_line('1110',0,$ded['separate'],$catalog,['bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'bankAccountTitle'=>$bank['accountTitle'],'currency'=>'PKR']);$sm=['receiptId'=>$id,'linkedReceiptJournalId'=>$journal['id'],'bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'deductions'=>array_values(array_filter($ded['rows'],static fn($d)=>$d['mode']==='SEPARATE_DEBIT')),'exportTaxDeductions'=>er_tax_meta($ded['taxSeparate'],$bank),'bankAdviceFileRef'=>trim((string)($body['bankAdviceFileRef']??''))];$separateJournal=er_post_journal($store,$user,$entity,$date,'EXPORT_REALIZATION_BANK_DEBITS',$bankRef.'-CHG','Export realization charges / tax debited separately — '.$bankRef,$sl,$sm);}
        $invoiceNames=array_values(array_unique(array_filter(array_column($alloc,'invoiceRef'))));if($invoiceNames)$store['journals'][$journal['id']]['narration']=strtoupper($store['journals'][$journal['id']]['narration'].' · INVOICES '.implode(', ',$invoiceNames));
        $tgMirror=er_mirror_tg_receipt($store,$user,$body,$alloc,$catalog,$id,$journal['id'],$entity,$date,$currency,$bankRef);
        $receipt=['partialReceipt'=>$partialReceipt,'paymentPartRef'=>$paymentPartRef,'tgPaymentTotal'=>array_key_exists('tgPaymentTotal',$body)?$allocationForeign:null,'correspondentForeignAmount'=>$correspondentForeign,'correspondentPkrAmount'=>round($correspondentForeign*$rate,2),'id'=>$id,'entity'=>$entity,'date'=>$date,'bankAdviceRef'=>$bankRef,'bankAdviceFileRef'=>trim((string)($body['bankAdviceFileRef']??'')),'bankAdvicePaperRef'=>trim((string)($body['bankAdvicePaperRef']??'')),'remitter'=>trim((string)($body['remitter']??'')),'transactionCurrency'=>$currency,'foreignAmount'=>$foreign,'realizationRate'=>$rate,'grossPkrEquivalent'=>$gross,'bankAccountId'=>$bank['id'],'bankName'=>$bank['bankName'],'pkrBankCredit'=>$bankCredit,'nativeBankCredit'=>$nativeCredit,'tgPaymentId'=>$tgPaymentId,'tgBankAccountId'=>trim((string)($body['tgBankAccountId']??'')),'tgMirrorPostIds'=>array_column(array_column($tgMirror,'journal'),'id'),'tgRemittanceDraftId'=>$tgMirror[0]['draft']['id']??'','retentionBankAccountId'=>$retentionBank['id']??'','retentionForeignAmount'=>$retentionForeign,'retentionPkrEquivalent'=>$retentionPkr,'allocations'=>$alloc,'invoiceValuationJournalIds'=>$valuationJournals,'deductions'=>$ded['rows'],'shortfallClassification'=>$shortfallClassification,'shortfallNote'=>$shortfallNote,'journalId'=>$journal['id'],'indentorPayableJournalIds'=>array_values(array_map(static fn($j)=>(string)$j['id'],$indentorPayableJournals)),'separateChargeJournalId'=>$separateJournal['id']??null,'status'=>'Accounts Approved / Posted','amendmentOf'=>$amendmentOf,'createdAt'=>gmdate('c'),'createdBy'=>(string)($user['full_name']??$user['username']??'Accounts')];$receipt=array_merge($receipt,$forwardMeta);$store['exportReceipts'][$id]=$receipt;if($amendmentOf!=='')$store['exportReceipts'][$amendmentOf]['replacementReceiptId']=$id;if($amendmentOf!==''){
            ale_link($store,$previous['journalId'],$journal['id'],$reversedReceipt['reversalPostIds'][$previous['journalId']],$amendmentReason);
            if(!empty($previous['separateChargeJournalId'])&&$separateJournal)ale_link($store,$previous['separateChargeJournalId'],$separateJournal['id'],$reversedReceipt['reversalPostIds'][$previous['separateChargeJournalId']],$amendmentReason);
            if(!empty($previous['separateChargeJournalId'])&&!$separateJournal)ale_retire_side($store,$previous['separateChargeJournalId'],$journal['id'],$reversedReceipt['reversalPostIds'][$previous['separateChargeJournalId']]);
            foreach((array)($previous['indentorPayableJournalIds']??[]) as $oldSide){$candidateId=$store['journals'][$oldSide]['meta']['sourceCandidateId']??'';$replacement=null;foreach($indentorPayableJournals as $side)if(($side['meta']['sourceCandidateId']??'')===$candidateId)$replacement=$side['id'];if($replacement)ale_link($store,$oldSide,$replacement,$reversedReceipt['reversalPostIds'][$oldSide],$amendmentReason);else ale_retire_side($store,$oldSide,$journal['id'],$reversedReceipt['reversalPostIds'][$oldSide]);}
            if($linkedContext){$tgCorrected=ale_finish_remit($store,$linkedContext,$user,$catalog,['bankAccountId'=>$body['tgBankAccountId']??$linkedContext['record']['bankAccountId']],[$amendmentOf=>$id]);ale_finish_applications($store,$applicationContexts,$id,$user,$catalog,$amendmentReason);}
            $receipt=$store['exportReceipts'][$id];$journal=$store['journals'][$journal['id']];
        }
        tt_posting_preview_exit($body,$store,$beforeIds);
        $store['revision']=(int)($store['revision']??0)+1;
        if($amendmentOf!==''&&$requestKey!=='')$store['receiptAmendmentRequests'][$requestIdentity]=['hash'=>$requestHash,'response'=>['ok'=>true,'receipt'=>$receipt,'journal'=>$journal,'indentorPayableJournals'=>$indentorPayableJournals,'separateChargeJournal'=>$separateJournal,'tgMirror'=>$tgMirror,'ratesSaved'=>true,'revision'=>$store['revision']]];
        $encodedAccounts=json_encode($store,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);rewind($h);if(!ftruncate($h,0)||fwrite($h,$encodedAccounts)!==strlen($encodedAccounts)||!fflush($h))throw new RuntimeException('Accounts storage could not be written.');
    }finally{flock($h,LOCK_UN);fclose($h);}
    try{if($reversedReceipt!==null)er_write_export_receipts_to_ops($reversedReceipt);er_write_export_receipts_to_ops($receipt);}catch(Throwable $projectionError){error_log('Credit advice '.$receipt['id'].' posted; export projection will be retried: '.$projectionError->getMessage());}$ratesSaved=true;try{er_save_charge_percentages($ded['rows'],$user);}catch(Throwable $rateError){$ratesSaved=false;error_log('Credit advice '.$receipt['id'].' posted, but charge defaults could not be saved: '.$rateError->getMessage());}
    er_respond(['ok'=>true,'receipt'=>$receipt,'journal'=>$journal,'indentorPayableJournals'=>$indentorPayableJournals,'separateChargeJournal'=>$separateJournal,'tgMirror'=>$tgMirror,'ratesSaved'=>$ratesSaved,'revision'=>$store['revision']]);
}catch(DomainException $e){er_respond(['ok'=>false,'error'=>$e->getMessage()],422);}
catch(Throwable $e){error_log('Export receipt posting failed: '.get_class($e).': '.$e->getMessage());er_respond(['ok'=>false,'error'=>'The export receipt could not be posted.'],500);}
