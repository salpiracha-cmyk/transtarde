<?php
declare(strict_types=1);
require_once __DIR__.'/report_workload.php';
require_once dirname(__DIR__).'/document_filenames.php';

require dirname(__DIR__).'/auth_store.php';
require_once __DIR__.'/accounts_reference.php';
require_once __DIR__.'/tg_native_currency.php';
require_once __DIR__.'/accounts_read_policy.php';
require_once __DIR__.'/service_ledger_groups.php';
require_once __DIR__.'/accounts_post_delete_core.php';
require_once __DIR__.'/accounts_subaccounts_core.php';
require_once __DIR__.'/tg_remittance_core.php';
require_once __DIR__.'/fi_credit_advice_link.php';
require_once __DIR__.'/customer_receivables_core.php';
require_once __DIR__.'/journal_activity_core.php';
header('Cache-Control: no-store');

function alb_fail(string $message, int $status=422): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok'=>false,'error'=>$message]);
    exit;
}
function alb_date(string $value): string {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if(!$date||$date->format('Y-m-d')!==$value)alb_fail('Select a valid ledger date.');
    return $value;
}
function alb_cell(mixed $value): string {
    $text=(string)$value;
    // Spreadsheet applications must not interpret a party's text as a formula.
    return preg_match('/^[\s]*[=+\-@]/u',$text)?"'".$text:$text;
}
function alb_party_key(string $value): string {
    $value=trim((string)preg_replace('/\s+/u',' ',$value));
    return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
}
function alb_fellow_key(string $name):string {
    return strtolower((string)preg_replace('/[^\p{L}\p{N}]/u','',$name));
}
function alb_party_name(array $row): string {
    foreach(['supplier','broker','customer','counterparty','party','vendor','subledger','person'] as $field){
        $value=trim((string)($row[$field]??''));if($value!=='')return $value;
    }
    return '';
}
/** Buyer lines can retain a broker for the same Soda's commission. */
function alb_local_buyer(array $line,array $meta): string {
    foreach([$line,$meta] as $fields)foreach(['customer','counterparty','party'] as $field){
        $name=trim((string)($fields[$field]??''));
        if($name!=='')return $name;
    }
    return '';
}
function alb_local_source(string $sourceType): bool {
    return in_array($sourceType,['LOCAL_SALE_RECOGNIZED','LOCAL_SALE_PAYMENT_APPROVED','LOCAL_SALE_ADVANCE_APPLIED'],true);
}
/** Hide only an application that has no net effect for any buyer. */
function alb_neutral_local_application(array $journal,array $meta,array $partyNames): bool {
    $net=[];$controls=[];
    foreach((array)($journal['lines']??[]) as $line){
        $account=(string)($line['account']??'');
        if(!in_array($account,['1220','2510'],true))return false;
        $buyer=alb_local_buyer($line,$meta);
        if($buyer==='')return false;
        $key=alb_party_key($partyNames[$buyer]??$partyNames[alb_party_key($buyer)]??$buyer);
        $net[$key]=($net[$key]??0)+(int)round(100*(float)($line['debit']??0))-(int)round(100*(float)($line['credit']??0));
        $controls[$account]=true;
    }
    return count($controls)===2&&array_sum(array_map('abs',$net))===0;
}
/** Resolve register headings from the linked business source without rewriting journals. */
function alb_register_party(array $store,array $journal): string {
    $meta=(array)($journal['meta']??[]);$entity=(string)($journal['entity']??'');
    if(alb_local_source((string)($meta['originalSourceType']??$journal['sourceType']??''))){
        $buyers=[];
        foreach((array)($journal['lines']??[]) as $line){
            if(!in_array((string)($line['account']??''),['1220','2510'],true))continue;
            $name=alb_local_buyer($line,$meta);
            if($name!=='')$buyers[alb_party_key($name)]=$name;
        }
        if($buyers)return implode(' · ',array_values($buyers));
    }
    $pick=static function(array $row):string {foreach(['payee','supplier','customer','brokerName','broker','counterparty','party','vendor','person'] as $key){$name=trim((string)($row[$key]??''));if($name!=='')return $name;}return '';};
    $sources=[$meta,...(array)($journal['lines']??[])];
    foreach($sources as $fields){
        foreach(['supplierBillId'=>'supplierBills','bagBillId'=>'bagSupplierBills','purchaseId'=>'otherPurchases','generalExpenseId'=>'generalExpenses','utilityPaymentId'=>'utilityPayments'] as $key=>$collection){
            $record=$store[$collection][(string)($fields[$key]??'')]??null;
            if(is_array($record)&&(!isset($record['entity'])||$record['entity']===$entity)){ $name=$pick($record);if($name!=='')return $name; }
        }
        $candidate=$store['exportCandidates'][(string)($fields['candidateId']??$fields['sourceCandidateId']??'')]??null;
        if(is_array($candidate)&&(!isset($candidate['entity'])||$candidate['entity']===$entity)){ $name=$pick($candidate)?:$pick((array)($candidate['meta']??[]));if($name!=='')return $name; }
    }
    $name=$pick($meta);if($name!=='')return $name;
    $names=[];foreach((array)($journal['lines']??[]) as $line){$name=$pick((array)$line);if($name!=='')$names[$name]=true;}
    return implode(' · ',array_keys($names));
}
$user=tt_require_login();
if(!tt_user_can_open_module($user,'Accounts'))alb_fail('Accounts permission required.',403);
$entity=strtoupper(trim((string)($_GET['entity']??'')));
if(!in_array($entity,['TTI','BRM','TG','ALL'],true)||($entity==='ALL'&&!isset($_GET['account']))||($entity==='ALL'&&($_GET['account']??'')!=='POSTS')||($entity!=='ALL'&&!tt_user_can_access_entity($user,$entity,'View')))alb_fail('Company access denied.',403);
$account=trim((string)($_GET['account']??''));
$serviceGroup=strtoupper(trim((string)($_GET['serviceGroup']??'')));$serviceAccount=str_starts_with($account,'SERVICE|');if($serviceAccount)$serviceGroup=substr($account,8);if($serviceGroup!==''&&!isset(slg_groups()[$serviceGroup]))alb_fail('Choose a valid service ledger group.');
$category=trim((string)($_GET['category']??'other'));if(!in_array($category,['party','supplier','customer','bank','other'],true))alb_fail('Select a valid ledger category.');
if($category==='party'&&$account!=='')alb_fail('Party Ledgers uses the party name, without an account-head selection.');
$nativeCurrency=$entity==='TG'?strtoupper(trim((string)($_GET['currency']??'AED'))):'';if($nativeCurrency!==''&&!in_array($nativeCurrency,['AED','USD'],true))alb_fail('Select AED books or USD transactions.');
$party=trim((string)($_GET['party']??''));$parties=[];
$query=strtolower(trim((string)($_GET['q']??'')));
$postEntries=$account==='POSTS';
$activity=(string)($_GET['activity']??'all');if(!in_array($activity,['all','vouchers'],true)||($activity!=='all'&&!$postEntries))alb_fail('Select a supported transaction view.');
$to=alb_date((string)($_GET['to']??date('Y-m-d')));
// Default historical requests to the selected end-date year, not today's year.
$from=alb_date((string)($_GET['from']??substr($to,0,4).'-01-01'));
if($activity==='vouchers'){
    // Recent Transactions covers 60 calendar dates, including the selected end date.
    // Apply the same limit to browsers still sending the former all-dates request.
    $earliest=max((new DateTimeImmutable($to))->modify('-59 days'),new DateTimeImmutable('0001-01-01'))->format('Y-m-d');
    $from=isset($_GET['from'])?max($from,$earliest):$earliest;
}
if($from>$to)alb_fail('From date cannot be later than To date.');
$workflowRegister=!acr_reports($user);

$registerEntity=$postEntries?strtoupper(trim((string)($_GET['registerEntity']??''))):'';
if($registerEntity!==''&&(!in_array($registerEntity,['TTI','BRM','TG'],true)||!tt_user_can_access_entity($user,$registerEntity,'View')))alb_fail('Company access denied.',403);
tt_require_report_capacity();
$page=(int)($_GET['page']??1);
$pageSize=(int)($_GET['pageSize']??50);
$cacheKey=null;
$ledgerPayload=tt_fi_advice_payload();
$bookPath=TT_DATA_DIR.'/accounts.json';
$bookText=tt_fi_advice_read_text($bookPath);
$partyMasters=tt_list_masters();
// Pakistan party estimates may also depend on independent operational collections.
$hasExternalEstimates=!$workflowRegister&&in_array($entity,['TTI','BRM'],true)
    &&in_array($category,['party','customer','supplier'],true)&&$party!==''&&$serviceGroup==='';
if(isset($_GET['page'])&&$page>0&&$pageSize===50&&empty($_GET['postId'])
    &&($_GET['format']??'')===''&&!$hasExternalEstimates&&($account!==''||$party!=='')){
    $release=trim((string)@file_get_contents(dirname(__DIR__).'/.transtrade-release'));
    if(preg_match('/^[a-f0-9]{40}$/D',$release)){
        require_once __DIR__.'/accounts_ledger_page_cache.php';
        $filters=$_GET;unset($filters['page']);ksort($filters);
        $permissions=tt_read_store();
        $cacheKey=hash('sha256',serialize([
            $release,gmdate('Y-m-d'),$user,$permissions['settings']??[],$permissions['masters']??[],$partyMasters,
            $filters,$from,$to,hash('sha256',$bookText),hash('sha256',$ledgerPayload),
        ]));
        unset($permissions);
        $cacheDirectory=TT_DATA_DIR.'/backups/.ledger-pages';
        $cached=alb_cache_read($cacheDirectory,$cacheKey,$page);
        if($cached!==null){
            header('Server-Timing: ledger-page-cache;desc=hit');
            header('Content-Type: application/json; charset=UTF-8');
            echo $cached;
            exit;
        }
    }
}
$bankId=str_starts_with($account,'BANK|')?substr($account,5):'';
$cashId=str_starts_with($account,'CASH|')?$account:'';
$headId=str_starts_with($account,'HEAD|')?substr($account,5):'';
$headCodes=[];
$payrollId=str_starts_with($account,'PAYROLL|')?substr($account,8):'';
$salaryCostCategory=str_starts_with($account,'SALARY_COST|')?substr($account,12):'';
$directorGroup=str_starts_with($account,'DIRECTOR|')?substr($account,9):'';
$payrollIds=[];$familyStatement=isset(sac_family_catalog()[$account]);
$subaccountId=str_starts_with($account,'SUB|')?substr($account,4):'';
$master=json_decode((string)file_get_contents(dirname(__DIR__).'/accounts/accounting_master_v1.json'),true);
$catalog=[];
// Party balances use receivables, payables, deposits and advances, never the
// matching bank, inventory, income or expense legs of the same journal.
$partyAccounts=array_fill_keys(['1210','1220','1230','1240','1250','1400','2110','2120','2130','2140','2150','2160','2170','2190','2210','2220','2230','2400','2500','2510','2520','3100','3200'],true);
foreach((array)($master['peopleSubledgers']??[]) as $person)if(is_array($person)&&isset($person['code']))$partyAccounts[(string)$person['code']]=true;
$missingPartyLines=0;$unmatchedPartyRows=[];
$balanceUnavailable=false;
$partyNames=[];$partyAliases=[];$aliasSeen=[];
foreach(['business_parties','export_customers'] as $type)foreach((array)($partyMasters[$type]??[]) as $record){
    if(!is_array($record))continue;$name=trim((string)($record['values'][0]??''));
    if($name!==''){$code=trim((string)($record['values'][1]??''));$aliasKey=alb_party_key($name).'|'.alb_party_key($code);if(!isset($aliasSeen[$aliasKey])){$partyAliases[]=['name'=>$name,'code'=>$code,'label'=>$name.($code!==''?' ('.$code.')':'')];$aliasSeen[$aliasKey]=true;}$partyNames[(string)($record['id']??$name)]=$name;$partyNames[alb_party_key($name)]=$name;}
}
if($party!==''){$matches=[];foreach($partyAliases as $alias)if(alb_party_key($party)===alb_party_key($alias['name'])||alb_party_key($party)===alb_party_key($alias['label'])||($alias['code']!==''&&alb_party_key($party)===alb_party_key($alias['code'])))$matches[$alias['name']]=true;if(count($matches)>1)alb_fail('This party code matches more than one party. Select its full name.');if($matches)$party=(string)array_key_first($matches);}
foreach(array_merge((array)($master['chart']??[]),(array)($master['peopleSubledgers']??[])) as $row){
    if(is_array($row)&&isset($row['code']))$catalog[(string)$row['code']]=(string)($row['name']??$row['code']);
}
foreach(['settlement_policy_v1.json','export_realization_policy_v1.json'] as $policyFile){
    $path=dirname(__DIR__).'/accounts/'.$policyFile;
    $policy=is_file($path)?json_decode((string)file_get_contents($path),true):[];
    foreach((array)($policy['accounts']??[]) as $row)if(is_array($row)&&isset($row['code'])&&!isset($catalog[(string)$row['code']]))$catalog[(string)$row['code']]=(string)($row['name']??$row['code']);
}
foreach($catalog as $code=>$name)$catalog[$code]=sac_account_display_name((string)$code,$entity,(string)$name);
$ledgerExports=json_decode($ledgerPayload,true);
if(!is_array($ledgerExports))$ledgerExports=[];
$store=$bookText?json_decode($bookText,true):[];
if(!is_array($store))throw new RuntimeException('FI tagging source unreadable.');
unset($ledgerPayload,$bookText);
$store=tt_fi_advice_project($store,$ledgerExports);
if($workflowRegister){$store=acr_project($user,$store,true);if($postEntries)$catalog=['POSTS'=>'Post ID Register'];$partyAliases=[];$partyNames=[];}
if($entity==='TG'){ $usedCodes=[];foreach((array)($store['journals']??[]) as $j)if(($j['entity']??'')==='TG')foreach((array)($j['lines']??[]) as $l)$usedCodes[(string)($l['account']??'')]=true;foreach($catalog as $code=>$name)if((str_starts_with((string)$code,'FAM-')||str_starts_with((string)$code,'REIMB-')||(string)$code==='6910')&&!isset($usedCodes[$code]))unset($catalog[$code]); }
$directorMembers=[];foreach(['MILL_STAFF'=>'Mill salaries','OFFICE_STAFF'=>'Office salaries','HOME_STAFF'=>'Household staff salaries','DIRECTOR_REMUNERATION'=>'Directors remuneration'] as $key=>$label)if($entity!=='TG'||$key==='OFFICE_STAFF')$catalog['SALARY_COST|'.$key]='Salary expense · '.$label;
foreach((array)($store['salaryMasters']??[]) as $id=>$person){
    if(($person['entity']??'')!==$entity)continue;
    if(!in_array($person['category']??'',['DIRECTOR_REMUNERATION','HOME_MONTHLY_GIVE'],true)){
        $group=match($person['category']??''){'MILL_STAFF'=>'Mill salaries','OFFICE_STAFF'=>'Office salaries','HOME_STAFF'=>'Household staff salaries',default=>'Staff salaries'};
        $catalog['PAYROLL|'.$id]=$group.' · '.(string)$person['name'];continue;
    }
    $name=(string)$person['name'];$normal=strtoupper((string)preg_replace('/[^A-Z0-9]/i','',$name));
    $group=str_contains($normal,'TALHA')?'TALHA':(str_contains($normal,'TAYYAB')?'TAYYAB':(str_contains($normal,'SALMAN')||$normal==='MRSSRP'?'SALMAN':$normal));
    $directorMembers[$group][(string)$id]=true;
    $catalog['PAYROLL|'.$id]='Director accounts · '.ucwords(strtolower($group)).' · '.(($person['category']??'')==='DIRECTOR_REMUNERATION'?'Remuneration':'Home expense').' · '.$name;
}
foreach($directorMembers as $group=>$members)$catalog['DIRECTOR|'.$group]='Director accounts · '.ucwords(strtolower($group)).' · Combined';
if($payrollId!=='')$payrollIds=[$payrollId=>true];elseif($directorGroup!=='')$payrollIds=$directorMembers[$directorGroup]??[];
$invoiceRegister=(!$workflowRegister||acr_icon($user,['customer']))&&$category==='party'&&$serviceGroup===''
    ?tt_customer_receivables($store,$ledgerExports,[$entity],$to,true):['rows'=>[],'provisional'=>[]];
$partyInvoices=[];$invoiceTotals=[];$provisionalTotals=[];
foreach(array_merge($invoiceRegister['rows'],$invoiceRegister['provisional']) as $invoice){
    $name=$partyNames[$invoice['label']]??$partyNames[alb_party_key($invoice['label'])]??$invoice['label'];
    if($name==='')continue;
    $parties[$name]=true;
    if($party===''||alb_party_key($name)!==alb_party_key($party)||$invoice['date']<$from)continue;
    $invoice['label']=$name;$partyInvoices[]=$invoice;$cur=$invoice['currency'];
    if(!empty($invoice['provisional']))$provisionalTotals[$cur]=round(($provisionalTotals[$cur]??0)+$invoice['amount'],2);
    else $invoiceTotals[$cur]=round(($invoiceTotals[$cur]??0)+$invoice['amount'],2);
}
usort($partyInvoices,static fn($a,$b)=>strcmp($a['date'],$b['date'])?:strnatcasecmp($a['reference'],$b['reference']));
$headCodes=$headId!==''?sac_descendants($headId,$store,$entity):[];
$subaccountIds=$subaccountId!==''?sac_subtree($store,$entity,$subaccountId):[];
$homeLedger=isset(sac_accounts($store,$entity)[$subaccountId]['homePerson']);
$banks=[];
if($headId!==''&&isset($catalog[$headId]))$catalog[$account]='Head of Accounts · '.$catalog[$headId];
foreach(sac_accounts($store,$entity) as $subaccount)$catalog['SUB|'.$subaccount['id']]=$subaccount['name'].' · '.$subaccount['parentCode'];
foreach((array)($partyMasters['banks']??[]) as $bank){
    if(!is_array($bank))continue;
    $v=(array)($bank['values']??[]);$linked=strtoupper((string)($v[1]??''));
    $belongs=$entity==='TG'?(str_contains($linked,'TRANS GRAINS')||preg_match('/(^|\W)TG($|\W)/',$linked)):
        ($entity==='BRM'?(str_contains($linked,'BUKSH RICE')||preg_match('/(^|\W)BRM($|\W)/',$linked)):
        (str_contains($linked,'TRANSTRADE INTERNATIONAL')||preg_match('/(^|\W)TTI($|\W)/',$linked)));
    if(!$belongs||!in_array(($v[0]??''),['Company Account','Proprietor / Owner Account','Personal Account'],true))continue;
    $id=(string)($bank['id']??'');if($id==='')continue;
    $banks[$id]=['code'=>'BANK|'.$id,'name'=>implode(' · ',array_filter([$v[4]??'Bank',(trim((string)($v[8]??''))!==''?(string)$v[8]:(string)($v[9]??'')),strtoupper((string)($v[7]??'')),$v[3]??''])),'currency'=>strtoupper((string)($v[7]??''))];
}
// A custody ledger is distinct from the 1120 control account covering all cash.
if($entity!=='ALL'){
    $office='CASH|'.$entity;$catalog[$office]='Office Petty Cash';
    $catalog['1120']='All Cash · Office, Staff and Mills';
    foreach((array)($store['pettyCashHolders']??[]) as $id=>$holder)
        if(is_array($holder)&&($holder['entity']??'')===$entity&&str_starts_with((string)$id,$office.'|STAFF|'))$catalog[(string)$id]='Cash with '.(string)($holder['name']??$id);
    foreach((array)($store['journals']??[]) as $journal){
        if(!is_array($journal)||($journal['entity']??'')!==$entity||!alv_posted($journal))continue;
        foreach((array)($journal['lines']??[]) as $line){
            if(!is_array($line)||(string)($line['account']??'')!=='1120')continue;
            $id=alv_cash_id($line,$entity);if(isset($catalog[$id]))continue;
            $catalog[$id]=!empty($line['millLocationId'])?'Mill Petty Cash · '.(string)($line['millName']??$line['millLocationName']??$line['millLocationId']):(string)($line['cashAccountName']??$line['subledger']??$id);
        }
    }
}
$catalog['2130']='Transport, Freight & Clearing Payables';foreach(slg_groups() as $kind=>$name)$catalog['SERVICE|'.$kind]=$name.' Payables';
$catalog['POSTS']='Post ID Register';
foreach($banks as $bank)$catalog[$bank['code']]=$bank['name'];
$historyOnly=sac_expense_history_only($store,$entity);
$expenseActivity=($category==='party'||$homeLedger)&&$serviceGroup===''?sac_expense_activity($store,$entity,$from,$to):[];
foreach($expenseActivity as $activity){if($activity['recipient']!=='')$parties[$activity['recipient']]=true;if(($activity['expenseFor']??'SHARED')!=='SHARED')$parties[$activity['expenseForName']]=true;}
$requestedPost=trim((string)($_GET['postId']??''));
if($requestedPost!==''){
    $requestedPost=tt_accounts_resolve_post_key($store,$requestedPost,$entity);
    $posting=$store['journals'][$requestedPost]??null;$seen=[];while(is_array($posting)&&(!empty($posting['amendedByPostId'])||!empty($store['exMillPostReplacements'][$posting['id']]))&&!isset($seen[$posting['id']])){$seen[$posting['id']]=true;$next=$store['journals'][$posting['amendedByPostId']??$store['exMillPostReplacements'][$posting['id']]]??null;if(!is_array($next))break;$posting=$next;}if(is_array($posting)){$posting['publicPostId']=tt_accounts_public_post($store,$posting);$posting['amendmentNote']=tt_accounts_amendment_note($posting,$store);}
    if(!is_array($posting)||!alv_posted($posting)||($entity!=='ALL'&&($posting['entity']??'')!==$entity)||!tt_user_can_access_entity($user,(string)($posting['entity']??''),'View'))$posting=null;
    if(!$posting)alb_fail('Post ID was not found in these company books.',404);
    $posting['canEdit']=!in_array($posting['sourceType']??'',['EX_MILL_PURCHASE_LIABILITY','EX_MILL_LIFTING_REVERSAL'],true)&&function_exists('tt_post_correction_allowed')&&tt_post_correction_allowed($user,$posting)&&tt_user_can_access_entity($user,(string)$posting['entity'],'Edit');
    $commodityBill=$store['commodityBills'][(string)($posting['meta']['billId']??'')]??null;
    if(is_array($commodityBill)&&($commodityBill['entity']??$posting['entity'])===$posting['entity'])$posting['meta']['commodityDisplayParties']=[
        '2110'=>(string)($commodityBill['payee']??$commodityBill['relationshipName']??''),
        '2120'=>(string)($commodityBill['broker']??''),
        '2210'=>(string)($commodityBill['supplier']??'')];
    $posting['accountingEvent']=jac_event($posting);
    $posting['fiTagText']=tt_fi_advice_label((array)($posting['fiTag']??[]));
    $receipt=(array)($store['exportReceipts'][(string)($posting['meta']['receiptId']??'')]??[]);
    if($receipt){$posting['receiptAmendment']=['status'=>$receipt['status']??'','entity'=>$receipt['entity']??'','replacementReceiptId'=>$receipt['replacementReceiptId']??'','amendmentOf'=>$receipt['amendmentOf']??'','reversalPostIds'=>$receipt['reversalPostIds']??[]];}
    header('Content-Type: application/json; charset=UTF-8');
    $postBanks=[];
    foreach((array)($partyMasters['banks']??[]) as $bank){
        if(!is_array($bank)||!in_array(($bank['values'][0]??''),['Company Account','Proprietor / Owner Account','Personal Account'],true))continue;
        $v=(array)($bank['values']??[]);$linked=strtoupper((string)($v[1]??''));$owner=(string)$posting['entity'];
        $belongs=$owner==='TG'?(str_contains($linked,'TRANS GRAINS')||preg_match('/(^|\W)TG($|\W)/',$linked)):
            ($owner==='BRM'?(str_contains($linked,'BUKSH RICE')||preg_match('/(^|\W)BRM($|\W)/',$linked)):
            (str_contains($linked,'TRANSTRADE INTERNATIONAL')||preg_match('/(^|\W)TTI($|\W)/',$linked)));
        if($belongs)$postBanks[]=['id'=>(string)($bank['id']??''),'currency'=>strtoupper((string)($v[7]??'')),'label'=>implode(' · ',array_filter([$v[4]??'',(trim((string)($v[8]??''))!==''?(string)$v[8]:(string)($v[9]??'')),$v[7]??'',$v[3]??'']))];
    }
    if($posting['entity']==='TG')foreach($posting['lines'] as &$displayLine){$displayLine['nativeDisplay']=tgn_line($posting,$displayLine);}unset($displayLine);
    echo json_encode(['ok'=>true,'entity'=>$posting['entity'],'post'=>$posting,'bankAccounts'=>$postBanks],JSON_UNESCAPED_UNICODE);exit;
}
if($workflowRegister&&$postEntries)$catalog=['POSTS'=>'Post ID Register'];
$store=alv_amendment_books($store);
$ledgerHidden=alv_hidden($store,$postEntries?'':$to);
$journals=array_values(array_filter((array)($store['journals']??[]),static fn($j)=>is_array($j)&&($entity==='ALL'?tt_user_can_access_entity($user,(string)($j['entity']??''),'View'):($j['entity']??'')===$entity)&&($registerEntity===''||($j['entity']??'')===$registerEntity)&&alv_posted($j)&&($j['date']??'')<=$to&&(!$postEntries||($j['date']??'')>=$from)));
foreach($journals as $journal)foreach((array)($journal['lines']??[]) as $line)if(is_array($line)&&isset($line['account'])){
    $code=(string)$line['account'];if(!isset($catalog[$code]))$catalog[$code]=(string)($line['accountName']??$code);
}
if($entity!=='TG'&&$entity!=='ALL')$catalog=array_replace($catalog,sac_family_catalog());
if($account!==''&&!isset($catalog[$account]))alb_fail('Select an account from All Ledgers.');
if($workflowRegister&&$postEntries)$catalog=['POSTS'=>'Post ID Register'];
$familyHiddenCodes=[];$ledgerSubaccounts=sac_accounts($store,$entity);$arpSubaccounts=sac_subtree($store,$entity,$entity.'-EXPENSE-TYPE-ARP');
foreach($catalog as $code=>$label){$legacy=(str_starts_with((string)$code,'SUB|')&&in_array(substr((string)$code,4),$arpSubaccounts,true))||str_starts_with((string)$code,'DIRECTOR|')||((str_starts_with((string)$code,'FAM-')||str_starts_with((string)$code,'REIMB-'))&&sac_family_person((string)$code)!=='')||(str_starts_with((string)$code,'PAYROLL|')&&in_array($store['salaryMasters'][substr((string)$code,8)]['category']??'',['DIRECTOR_REMUNERATION','HOME_MONTHLY_GIVE'],true))||(str_starts_with((string)$code,'SUB|')&&isset($ledgerSubaccounts[substr((string)$code,4)]['homePerson'])&&(($ledgerSubaccounts[substr((string)$code,4)]['homePerson']??'')!=='SHARED'));if($legacy)$familyHiddenCodes[(string)$code]=true;}
ksort($catalog,SORT_NATURAL);
usort($journals,static fn($a,$b)=>strcmp((string)$a['date'],(string)$b['date'])?:strcmp((string)($a['id']??''),(string)($b['id']??'')));
$opening=0.0;$rows=[];$deleteRecordIndex=apd_record_index($store);
foreach($journals as $journal){
    if(isset($ledgerHidden[(string)($journal['id']??'')]))continue;
    if($postEntries){if(!empty($journal['meta']['deletedFromBooks']))continue;
        $event=jac_event($journal);
        if($activity==='vouchers'){
            if(!$event['recentVoucher'])continue;
            $cashPrefix='CASH|'.$journal['entity'].'|MILL|';
            $millCash=($journal['meta']['originalSourceType']??$journal['sourceType']??'')==='PETTY_CASH_MILL_TRANSFER'
                || !empty($journal['meta']['millPettyType']);
            foreach((array)($journal['lines']??[]) as $line){
                if(is_array($line)&&(string)($line['account']??'')==='1120'&&str_starts_with(alv_cash_id($line,(string)$journal['entity']),$cashPrefix)){
                    $millCash=true;
                    break;
                }
            }
            if($millCash)continue;
        }
        if(!empty($journal['amendedByPostId'])||(!empty($journal['reversalOf'])&&(!empty($store['journals'][$journal['reversalOf']]['amendedByPostId']))))continue;
        $date=(string)$journal['date'];
        $registerRow=['entity'=>(string)$journal['entity'],'bookCurrency'=>$journal['entity']==='TG'?'AED':'PKR','sourceType'=>(string)($journal['sourceType']??''),'accountingEvent'=>$event,'deleteReason'=>apd_delete_reason($store,$journal,$user,$deleteRecordIndex),'canDelete'=>apd_supported($store,$journal,$deleteRecordIndex)&&function_exists('tt_post_correction_allowed')&&tt_post_correction_allowed($user,$journal)&&tt_user_can_access_entity($user,(string)$journal['entity'],'Edit'),'date'=>$date,'voucher'=>(string)($journal['id']??''),'account'=>'POSTS','accountName'=>(string)$journal['entity'],'reference'=>(string)($journal['reference']??''),'originalNarration'=>(string)($journal['narration']??''),'narration'=>(string)$event['displayNarration'].(str_starts_with((string)($journal['meta']['notes']??''),'Mirrored settlement for Pakistan receipt ')?' · '.(string)$journal['meta']['notes']:''),'publicPostId'=>tt_accounts_public_post($store,$journal),'amendmentNote'=>tt_accounts_amendment_note($journal,$store),'party'=>alb_register_party($store,$journal).(!empty($store['exportReceipts'][(string)($journal['meta']['receiptId']??'')]['replacementReceiptId'])?' · Corrected by '.$store['exportReceipts'][(string)$journal['meta']['receiptId']]['replacementReceiptId']:''),'debit'=>round((float)($journal['totalDebit']??0),2),'credit'=>round((float)($journal['totalCredit']??0),2),'balance'=>null];
        if(($journal['entity']??'')==='TG'){
            $totals=[];
            foreach((array)$journal['lines'] as $line){if(($line['account']??'')==='7100')continue;$nativeLine=tgn_line($journal,$line);$cur=$nativeLine['currency'];$totals[$cur]??=['debit'=>0.0,'credit'=>0.0,'unavailable'=>false];$totals[$cur]['unavailable']=$totals[$cur]['unavailable']||$nativeLine['unavailable'];$totals[$cur]['debit']+=(float)$nativeLine['debit'];$totals[$cur]['credit']+=(float)$nativeLine['credit'];}
            foreach($totals as $cur=>$total)$rows[]=array_replace($registerRow,['currency'=>$cur,'bookCurrency'=>$cur,'debit'=>round($total['debit'],2),'credit'=>round($total['credit'],2),'nativeMissing'=>$total['unavailable']]);
        }else $rows[]=$registerRow;
        continue;
    }
    $meta=(array)($journal['meta']??[]);
    $original=(array)($store['journals'][$journal['reversalOf']??'']??[]);
    $sourceType=(string)($meta['originalSourceType']??$original['sourceType']??$journal['sourceType']??'');
    $localSales=alb_local_source($sourceType);
    $buyerMeta=$meta+(array)($original['meta']??[]);
    if($category==='party'&&$sourceType==='LOCAL_SALE_ADVANCE_APPLIED'&&alb_neutral_local_application($journal,$buyerMeta,$partyNames))continue;
    foreach(slg_lines($store,$journal,$partyMasters) as $line){
        if(!empty($journal['meta']['deletedFromBooks']))continue;
        if($homeLedger||$familyStatement)continue;
        if(!is_array($line))continue;
        $code=(string)($line['account']??'');
        if($serviceAccount&&$code!=='2130')continue;if($serviceGroup!==''&&(($line['serviceGroup']??'OTHER')!==$serviceGroup||!in_array($code,['2130','1250'],true)))continue;
        $lineBank=(string)($line['bankAccountId']??$journal['meta']['bankAccountId']??'');
        if($bankId!==''&&($code!=='1110'||$lineBank!==$bankId))continue;
        if($cashId!==''&&($code!=='1120'||alv_cash_id($line,$entity)!==$cashId))continue;
        if($cashId!==''){$cashDate=(string)($journal['date']??'');$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$cashDate);if(!$parsed||$parsed->format('Y-m-d')!==$cashDate)continue;}
        if($headId!==''&&!in_array($code,$headCodes,true))continue;
        if($subaccountId!==''&&!in_array(sac_line_subaccount_id($store,$journal,$line),$subaccountIds,true))continue;
        if($salaryCostCategory!==''&&(!in_array($code,['6200','6210','6220'],true)||($line['category']??$journal['meta']['category']??'')!==$salaryCostCategory))continue;
        if(($payrollId!==''||$directorGroup!=='')&&(!isset($payrollIds[(string)($line['salaryMasterId']??$journal['meta']['salaryMasterId']??'')])||!in_array($code,['1230','2140','2230'],true)))continue;
        if($account!==''&&$salaryCostCategory===''&&$payrollId===''&&$directorGroup===''&&$bankId===''&&$cashId===''&&$subaccountId===''&&$headId===''&&!$serviceAccount&&$code!==$account)continue;
        $lineParty=trim((string)($line['supplier']??$line['broker']??$line['customer']??$line['counterparty']??$line['party']??''));
        $candidateId=(string)($line['candidateId']??$line['sourceCandidateId']??$meta['candidateId']??'');
        $candidate=(array)($store['exportCandidates'][$candidateId]??[]);
        // Allocation-level identity takes precedence over the remitter on a multi-buyer receipt.
        if($candidate)$lineParty=alb_party_name($candidate)?:alb_party_name((array)($candidate['meta']??[]))?:$lineParty;
        $source=[];$bill=[];
        if($lineParty===''){$sourceId=(string)($line['bagBillId']??$line['billId']??$line['purchaseId']??$meta['bagBillId']??$meta['billId']??$meta['purchaseId']??'');$source=$store['bagSupplierBills'][$sourceId]??$store['otherPurchases'][$sourceId]??$store['commodityBills'][$sourceId]??[];$lineParty=trim((string)($source['supplier']??$source['broker']??$source['party']??''));}
        if($lineParty===''){$bill=$store['supplierBills'][(string)($line['supplierBillId']??$meta['supplierBillId']??'')]??[];$lineParty=trim((string)($bill['vendor']??$meta['supplier']??$meta['broker']??$meta['customer']??$meta['counterparty']??$meta['payee']??''));}
        if($lineParty===''&&!empty($meta['candidateId'])){$candidate=$store['exportCandidates'][(string)$meta['candidateId']]??[];$lineParty=trim((string)($candidate['meta']['customer']??$candidate['meta']['counterparty']??''));}
        // Credit-card control lines carry a card/statement reference rather than a trade-party reference.
        if($lineParty===''&&$code==='2400'){
            $statement=(array)($store['creditCardStatements'][(string)($line['statementId']??$meta['statementId']??'')]??[]);
            $card=(array)($store['creditCardMasters'][(string)($line['cardMasterId']??$meta['cardMasterId']??$statement['cardMasterId']??'')]??[]);
            if(($card['entity']??$statement['entity']??$journal['entity'])===$journal['entity'])$lineParty=trim((string)($statement['cardName']??$card['cardName']??$meta['cardName']??''));
        }
        $outsideAccrual=$code==='2210'&&in_array($journal['sourceType']??'',['EX_MILL_PURCHASE_LIABILITY','EX_MILL_LIFTING_REVERSAL'],true)&&($meta['shipmentId']??'')!=='';
        $supplierAccount=in_array($code,['2110','2120','2130','2140','2190','1250','2500'],true);
        $customerAccount=in_array($code,['1210','1220','2160','2510'],true);
        $localBuyer=$localSales&&in_array($code,['1220','2510'],true)?alb_local_buyer($line,$buyerMeta):'';
        if($localBuyer!=='')$lineParty=$localBuyer;
        if($category==='party'){
            if(!isset($partyAccounts[$code]))continue;
            $explicitParty=$localBuyer?:alb_party_name($line);
            if($code==='2210'&&($outsideAccrual||($meta['originalSourceType']??$journal['sourceType']??'')==='COMMODITY_BILL_VERIFIED')){
                $explicitParty=alv_exmill_grni_party($store,$journal)?:$explicitParty;
            }
            if($code==='2210'&&$explicitParty==='')continue;
            $commodityBill=(array)($store['commodityBills'][(string)($meta['billId']??'')]??[]);
            if($explicitParty===''&&in_array($journal['meta']['originalSourceType']??$journal['sourceType']??'',['COMMODITY_BILL_VERIFIED'],true)){
                if($code==='2110')$lineParty=trim((string)($commodityBill['relationshipName']??$meta['relationshipName']??$lineParty));
                if($code==='2120')$lineParty=trim((string)($commodityBill['broker']??$meta['broker']??$lineParty));
            }
            $lineParty=$explicitParty?:$lineParty;
            if($lineParty==='')$lineParty=alb_party_name($source??[]);
            if($lineParty==='')$lineParty=alb_party_name($bill??[]);
            if($lineParty==='')$lineParty=alb_party_name($meta);
            if($lineParty===''&&!empty($meta['candidateId'])){
                $candidate=(array)($store['exportCandidates'][(string)$meta['candidateId']]??[]);
                $lineParty=alb_party_name($candidate)?:alb_party_name((array)($candidate['meta']??[]));
            }
            if($lineParty===''&&!empty($meta['receiptId']))$lineParty=alb_party_name((array)($store['exportReceipts'][(string)$meta['receiptId']]??[]));
            if($lineParty==='')foreach((array)($master['peopleSubledgers']??[]) as $person){
                if(is_array($person)&&(string)($person['code']??'')===$code){$lineParty=trim((string)($person['name']??''));break;}
            }
            if($lineParty===''){
                $sourceType=$meta['originalSourceType']??$journal['sourceType']??'';
                if($code==='2140'&&in_array($sourceType,['ASSET_PURCHASE','ASSET_PAYMENT'],true))continue;
                // Generic capital is a company balance, not an unidentified trade party.
                if(!in_array($code,['3100','3200'],true)){$missingPartyLines++;$unmatchedPartyRows[]=['date'=>$journal['date'],'voucher'=>$journal['id'],'publicPostId'=>tt_accounts_public_post($store,$journal),'account'=>$code,'accountName'=>$catalog[$code]??$code,'narration'=>sac_journal_narration($store,$journal),'debit'=>round((float)($line['debit']??0),2),'credit'=>round((float)($line['credit']??0),2),'sourceType'=>$journal['sourceType']??''];}continue;
            }
            $codeMatches=array_values(array_unique(array_column(array_filter($partyAliases,static fn($a)=>$a['code']!==''&&alb_party_key($a['code'])===alb_party_key($lineParty)),'name')));if(count($codeMatches)===1)$lineParty=$codeMatches[0];$lineParty=$partyNames[$lineParty]??$partyNames[alb_party_key($lineParty)]??$lineParty;
            $parties[$lineParty]=true;
            if($party===''||alb_party_key($lineParty)!==alb_party_key($party))continue;
        }
        if($category==='supplier'&&!$supplierAccount)continue;
        if($category==='customer'&&!$customerAccount)continue;
        if($category==='bank'&&!in_array($code,['1110','1120'],true))continue;
        if($lineParty!==''&&in_array($category,['supplier','customer'],true))$parties[$lineParty]=true;
        if($category==='bank'){
            $bankParties=[];
            foreach((array)($journal['lines']??[]) as $otherLine){if(in_array((string)($otherLine['account']??''),['1110','1120','1310','2210','2300','7100'],true))continue;$name=alb_party_name((array)$otherLine);if($name!=='')$bankParties[$partyNames[$name]??$partyNames[alb_party_key($name)]??$name]=true;}
            foreach(['payee','supplier','customer','broker','counterparty'] as $field){$name=trim((string)($meta[$field]??''));if($name!=='')$bankParties[$partyNames[$name]??$partyNames[alb_party_key($name)]??$name]=true;}
            foreach(array_keys($bankParties) as $name)$parties[$name]=true;
            $lineParty=implode(' · ',array_keys($bankParties));
        }
        if($party!==''&&!in_array($category,['party','bank'],true)&&strcasecmp($lineParty,$party)!==0)continue;
        $date=(string)$journal['date'];
        // Match the historical AED reports for existing API consumers. The UI
        // explicitly selects a currency to request the separate native ledger.
        $usdView=$entity==='TG'&&$bankId===''&&$cashId===''&&isset($_GET['currency']);if($usdView&&$code==='7100')continue;if($usdView&&tgn_line($journal,$line)['currency']!==$nativeCurrency)continue;
        $native=$bankId!==''&&($banks[$bankId]['currency']??'')!==($entity==='TG'?'AED':'PKR');
        $debit=round((float)($native?($line['bankDebit']??0):($line['debit']??0)),2);$credit=round((float)($native?($line['bankCredit']??0):($line['credit']??0)),2);
        $nativeMissing=$native&&!isset($line['bankDebit'])&&!isset($line['bankCredit']);if($category==='bank'&&$nativeMissing)$balanceUnavailable=true;if($usdView){$nativeLine=tgn_line($journal,$line);$nativeMissing=$nativeLine['unavailable'];$debit=(float)$nativeLine['debit'];$credit=(float)$nativeLine['credit'];}
        if($category==='party'&&$nativeMissing)$balanceUnavailable=true;
        if($date<$from){if($account!==''||$party!=='')$opening+=$debit-$credit;continue;}
        $linkedNote=(string)($journal['meta']['notes']??'');$tracking=trim(implode(' · ',array_filter([(string)($journal['meta']['bankPaymentMethod']??''),!empty($journal['meta']['chequeNo'])?'Cheque '.$journal['meta']['chequeNo']:''])));
        $row=['deleteReason'=>apd_delete_reason($store,$journal,$user,$deleteRecordIndex),'canDelete'=>apd_supported($store,$journal,$deleteRecordIndex)&&function_exists('tt_post_correction_allowed')&&tt_post_correction_allowed($user,$journal)&&tt_user_can_access_entity($user,(string)$journal['entity'],'Edit'),'date'=>$date,'voucher'=>(string)($journal['id']??''),'account'=>($bankId!==''||$cashId!=='')?$account:$code,'serviceGroup'=>$line['serviceGroup']??'OTHER','accountName'=>($bankId!==''||$cashId!=='')?$catalog[$account]:sac_account_display_name($code,$entity,($code==='2130'?$catalog[$code]:(string)($line['accountName']??$catalog[$code]??$code))),'reference'=>(string)($journal['reference']??''),'narration'=>(string)($journal['narration']??'').(str_starts_with($linkedNote,'Mirrored settlement for Pakistan receipt ')?' · '.$linkedNote:''),'party'=>$lineParty!==''?$lineParty:(string)($line['subledger']??$line['bankName']??''),'debit'=>$debit,'credit'=>$credit];
        if($bankId!==''&&!empty($line['chargeType']))$row['bankChargeComponent']=(string)$line['chargeType'];
        if($usdView){$row['currency']=$nativeCurrency;$row['nativeMissing']=$nativeMissing;$row['bookCurrency']='AED';$row['bookDebit']=(float)($line['debit']??0);$row['bookCredit']=(float)($line['credit']??0);}
        if($native){$row['currency']=$banks[$bankId]['currency'];$row['bookCurrency']=$entity==='TG'?'AED':'PKR';$row['bookDebit']=round((float)($line['debit']??0),2);$row['bookCredit']=round((float)($line['credit']??0),2);$row['nativeMissing']=!isset($line['bankDebit'])&&!isset($line['bankCredit']);}
        if($outsideAccrual&&($journal['sourceType']??'')==='EX_MILL_PURCHASE_LIABILITY'&&empty($journal['reversedByPostId'])){
            $event=$store['events'][$entity.'|COMMODITY_RECEIPT_ACCEPTED|'.($meta['sourceKey']??'')]??[];
            $bill=$store['commodityBills'][$event['billId']??'']??[];
            $final=$store['journals'][$bill['journalId']??'']??[];
            $row['estimateNarration']=empty($final)||($final['date']??'')>$to||!alv_posted($final)||!empty($final['reversedByPostId']);
        }
        $rows[]=$row;
    }
}
$hasExporterEstimates=false;$unpricedExporterEstimates=0;
if(!$workflowRegister&&in_array($entity,['TTI','BRM'],true)&&in_array($category,['party','customer','supplier'],true)&&$party!==''&&$serviceGroup===''){
    $partyKey=alb_fellow_key($party);$eligible=false;
    foreach((array)($store['exporterDeals']??[]) as $deal){
        if(($deal['entity']??'')===$entity&&in_array($deal['arrangement']??'',['EX_MILL','PARTNERSHIP','PARTNERSHIP_MARGIN','MARGIN'],true)&&
            alb_fellow_key((string)($deal['party']??''))===$partyKey){$eligible=true;break;}
    }
    foreach(['purchaseSodas','purchaseSodasV2'] as $key)foreach((array)($store[$key]??[]) as $deal){
        if(($deal['entity']??'')===$entity&&($deal['readyRoute']??'')==='EX_MILL'&&alb_fellow_key((string)($deal['party']??''))===$partyKey){$eligible=true;break 2;}
    }
    foreach((array)($partyMasters['business_parties']??[]) as $master){
        if(preg_match('/\b(?:fellow exporter|exporter)\b/i',(string)($master['values'][2]??''))&&alb_fellow_key((string)($master['values'][0]??''))===$partyKey){$eligible=true;break;}
    }
    $estimates=[];
    if($eligible){
        require_once __DIR__.'/fellow_exporter_exposure.php';
        $estimates=fe_exposure_rows($store,$ledgerExports,se_read_values(),$entity,$to);
    }
    // Read eligible bag orders only for the selected supplier.
    if ($entity!=='TG'&&$category!=='customer'&&($account===''||$account==='2210')) {
        $bagSupplier=false;
        foreach((array)($store['bagPurchaseOrders']??[]) as $po){
            if(($po['entity']??'TTI')===$entity&&alb_fellow_key((string)($po['supplier']??''))===$partyKey){
                $bagSupplier=true;
                break;
            }
        }
        if($bagSupplier){
            require_once __DIR__.'/bag_estimates_core.php';
            require_once __DIR__.'/shipment_estimates_core.php';
            require_once __DIR__.'/outside_bag_receipts_core.php';
            foreach(bag_estimates_rows($store,$to,se_read_values())['rows'] as $bag){
                if($bag['entity']!==$entity||alb_fellow_key($bag['party'])!==$partyKey||
                   $bag['originalCurrency']!=='PKR'||!empty($bag['excluded']))continue;
                $estimates[]=$bag+[
                    'date'=>$bag['sourceDate'],'reference'=>$bag['sourceKey'],
                    'quantityKg'=>0,'issue'=>$bag['reason'],'quantityUnit'=>'bags'
                ];
            }
        }
    }
    foreach($estimates as $estimate){
        if(alb_fellow_key($estimate['party'])!==$partyKey)continue;
        $n=$estimate['amount'];$code=$estimate['account']??($n!==null&&$n>0?'1230':'2140');
        if($code==='2210'&&$n!==null&&abs($n)<.005)continue;
        if(($account!==''&&$account!==$code)||($category==='customer'&&$code!=='1230')||($category==='supplier'&&!in_array($code,['2140','2210'],true)))continue;
        $parties[$party]=true;$hasExporterEstimates=true;
        if($n===null)$unpricedExporterEstimates++;
        if($estimate['date']<$from){$opening+=$n??0.;continue;}
        $rows[]=['date'=>$estimate['date'],'voucher'=>$estimate['id'],'account'=>$code,'accountName'=>($catalog[$code]??$code),
            'reference'=>$estimate['reference'],'narration'=>$estimate['label'].' · '.(($estimate['quantityUnit']??'')==='bags'?number_format($estimate['quantity']).' bags':number_format($estimate['quantityKg'],3,'.',',').' kg').($estimate['issue']!==''?' · '.$estimate['issue']:''),
            'party'=>$party,'debit'=>max(0.,$n??0.),'credit'=>max(0.,-($n??0.)),'estimate'=>true,'estimatePending'=>$n===null,'canDelete'=>false];
    }
    if($hasExporterEstimates)usort($rows,static fn($a,$b)=>strcmp($a['date'],$b['date'])?:((int)!empty($a['estimate'])<=>(int)!empty($b['estimate']))?:strnatcmp($a['voucher'],$b['voucher']));
}
if($category==='party'&&$party!==''&&!array_filter(array_keys($parties),static fn($name)=>alb_party_key($name)===alb_party_key($party)))alb_fail('No posted entries or issued invoices match this party in the selected company and period.');
foreach($rows as &$trackingRow){if(!empty($trackingRow['estimate'])){$trackingRow['chequeNo']=$trackingRow['bankReference']='';continue;}$trackedJournal=$store['journals'][$trackingRow['voucher']]??[];$trackingRow['narration']=sac_journal_narration($store,array_replace($trackedJournal,['narration'=>$trackingRow['narration']]));if(!empty($trackingRow['bankChargeComponent']))$trackingRow['narration'].=' · '.$trackingRow['bankChargeComponent'];$trackingRow['publicPostId']=tt_accounts_public_post($store,$trackedJournal);$trackingRow['amendmentNote']=tt_accounts_amendment_note($trackedJournal,$store);$fiTag=$store['journals'][$trackingRow['voucher']]['fiTag']??[];if($fiTag){$trackingRow['fiTag']=$fiTag;$trackingRow['narration'].=' · '.tt_fi_advice_label($fiTag);}$meta=(array)($store['journals'][$trackingRow['voucher']]['meta']??[]);if((int)($meta['postingNumber']??0)>0&&($meta['originalSourceType']??$trackedJournal['sourceType']??'')==='COMMODITY_BILL_VERIFIED'){$trackingRow['billPostingNumber']=(int)$meta['postingNumber'];$trackingRow['billSupplier']=(string)($meta['supplier']??'');$trackingRow['billBroker']=(string)($meta['broker']??'');}$trackingRow['chequeNo']=(string)($meta['chequeNo']??'');$trackingRow['bankReference']=(string)($meta['bankReference']??'');}unset($trackingRow);
$balance=round($opening,2);
foreach($rows as &$row){if(($account!==''||$party!=='')&&!$postEntries){$balance=round($balance+$row['debit']-$row['credit'],2);$row['balance']=$balance;}}unset($row);
$closing=in_array($category,['party','bank'],true)&&$balanceUnavailable?null:$balance;
if(in_array($category,['party','bank'],true)&&$balanceUnavailable){$opening=null;foreach($rows as &$row)$row['balance']=null;unset($row);}
if($category==='bank'&&$party!=='')$rows=array_values(array_filter($rows,static function($row)use($party){foreach(explode(' · ',(string)$row['party']) as $name)if(alb_party_key($name)===alb_party_key($party))return true;return false;}));
$expenseTotal=0.0;
if($homeLedger||($category==='party'&&$party!==''&&isset($historyOnly[sac_normal($party)])))foreach($expenseActivity as $activity)if(($homeLedger&&($activity['homeLedgerId']??'')===$subaccountId)||(!$homeLedger&&(alb_party_key($activity['recipient'])===alb_party_key($party)||(($activity['expenseFor']??'SHARED')!=='SHARED'&&alb_party_key($activity['expenseForName'])===alb_party_key($party))))){
 $expenseTotal=round($expenseTotal+$activity['amount'],2);
 $rows[]=['publicPostId'=>tt_accounts_public_post($store,$store['journals'][$activity['voucher']]??[]),'amendmentNote'=>tt_accounts_amendment_note($store['journals'][$activity['voucher']]??[],$store),'date'=>$activity['date'],'voucher'=>$activity['voucher'],'account'=>$activity['account'],'accountName'=>$activity['accountName'],'reference'=>$activity['reference'],'narration'=>$activity['accountName'].' · '.$activity['purpose'].' · Paid to '.$activity['recipient'].' · For '.($activity['expenseForName']??'Shared–Common').($activity['assetName']!==''?' · '.$activity['assetName'].' '.$activity['registrationNo']:''),'party'=>$activity['recipient'],'debit'=>0,'credit'=>0,'balance'=>null,'activityOnly'=>true,'expenseAmount'=>$activity['amount'],'chequeNo'=>'','bankReference'=>''];
}
if($familyStatement){$family=sac_family_statement($store,$entity,$account,$from,$to);$rows=$family['rows'];$opening=$family['opening'];$closing=$family['closing'];$balanceUnavailable=$family['balanceUnavailable'];}
$addDisplayReferences=static function(array &$visibleRows)use($store):void{
    $ledgerReferences=[];
    foreach($visibleRows as &$row){
        $voucher=(string)$row['voucher'];
        $journal=$store['journals'][$voucher]??null;
        $row['displayReference']=is_array($journal)?($ledgerReferences[$voucher]??=tt_accounts_ledger_reference($store,$journal)):(string)($row['reference']??'');
    }
    unset($row);
};
$deferDisplayReferences=isset($_GET['page'])&&$query===''&&($_GET['format']??'')!=='csv';
if(!$deferDisplayReferences)$addDisplayReferences($rows);
if($query!=='')$rows=array_values(array_filter($rows,static fn($row)=>($row['displayReference']!==''&&str_contains(strtolower($row['displayReference']),$query))||(!preg_match('/^(?:\d{4}-)?\d+$/',$query)&&str_contains(strtolower(implode(' ',array_map('strval',$row))),$query))||tt_accounts_reference_matches($query,$row['voucher'])||tt_accounts_reference_matches($query,$row['publicPostId']??'')||tt_accounts_reference_matches($query,$row['reference'])||($row['chequeNo']!==''&&str_contains(strtolower($row['chequeNo']),$query))||($row['bankReference']!==''&&str_contains(strtolower($row['bankReference']),$query))||(preg_match('/^(?:\d{4}-)?\d+$/',$query)&&!preg_match('/^(?:[A-Z]+-)?\d{4}-\d+$/i',$row['reference'])&&str_contains(strtolower($row['reference']),$query))));
// Ordinary ledgers are chronological. The Post ID Register keeps latest first.
usort($rows,static function(array $a,array $b)use($postEntries):int{
 $parts=static function(string $id):array{return preg_match('/^[A-Z]+-(\d{4})-(\d+)$/i',$id,$m)?[(int)$m[1],(int)$m[2]]:[0,0];};
 $ak=$parts((string)$a['voucher']);$bk=$parts((string)$b['voucher']);return ($postEntries?-1:1)*(strcmp((string)$a['date'],(string)$b['date'])?:((int)!empty($a['estimate'])<=>(int)!empty($b['estimate']))?:($ak[0]<=>$bk[0])?:($ak[1]<=>$bk[1])?:strcmp((string)$a['voucher'],(string)$b['voucher']));
});
// Retire recipient-only choices for old and new posts without changing saved journals.
$parties=array_filter($parties,static fn($name)=>!isset($historyOnly[sac_normal((string)$name)]),ARRAY_FILTER_USE_KEY);
$partyAliases=array_values(array_filter($partyAliases,static fn($alias)=>!isset($historyOnly[sac_normal((string)$alias['name'])])));
if(($_GET['format']??'')==='csv'){
    usort($rows,static fn($a,$b)=>strcmp($a['date'],$b['date'])?:((int)!empty($a['estimate'])<=>(int)!empty($b['estimate']))?:strnatcmp($a['voucher'],$b['voucher']));
    header('Content-Type: text/csv; charset=UTF-8');
    tt_document_disposition(tt_document_name(['party'=>$party?:($banks[$bankId]['name']??''),'company'=>$entity,'title'=>$postEntries?'Post ID Register':'Ledger','from'=>$from,'to'=>$to,'extension'=>'csv']),true);
    $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
    if($postEntries){
        fputcsv($out,[$workflowRegister?'Post ID Register · Permitted workflows':'Post ID Register',$registerEntity?:'All authorised companies','From',$from,'To',$to]);
        fputcsv($out,['Date','Post ID','Company','Book currency','Reference','Narration','Party','Debit','Credit']);
        $subtotals=[];foreach($rows as $row){fputcsv($out,array_map('alb_cell',[preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/','$3-$2-$1',$row['date']),$row['publicPostId']??$row['voucher'],$row['entity'],$row['bookCurrency'],$row['displayReference'],$row['narration'],$row['party'],$row['debit'],$row['credit']]));$key=$row['entity'].'|'.$row['bookCurrency'];$subtotals[$key]??=['entity'=>$row['entity'],'currency'=>$row['bookCurrency'],'debit'=>0,'credit'=>0];$subtotals[$key]['debit']+=(int)round(100*$row['debit']);$subtotals[$key]['credit']+=(int)round(100*$row['credit']);}
        foreach($subtotals as $total)fputcsv($out,['Subtotal','',$total['entity'],$total['currency'],'','','',$total['debit']/100,$total['credit']/100]);
        fclose($out);exit;
    }
    fputcsv($out,['Company',$entity,$category==='party'?'Party':'Account',$category==='party'?$party:($account!==''?$account.' '.$catalog[$account]:'All Ledgers'),'From',$from,'To',$to]);
    if($workflowRegister)fputcsv($out,['Scope','Amounts and balances include permitted workflows only']);
    fputcsv($out,['Opening Balance','','','','','','','','',($account!==''||$party!=='')?($opening===null?'Unavailable':round($opening,2)):'']);
    fputcsv($out,['Date','Post ID','Bill Posting No.','Account','Account Name','Reference','Narration',$familyStatement?(str_ends_with($account,'|REMUNERATION')?'Used / paid':'Expense'):'Debit',$familyStatement?(str_ends_with($account,'|REMUNERATION')?'Entitlement / credit':'Reversal'):'Credit','Balance','Expense paid']);
    foreach($rows as $row){
        $narration=(!empty($row['estimate'])||!empty($row['estimateNarration'])?'ESTIMATE · ':'').$row['narration'];
        $names=empty($row['billPostingNumber'])?[$row['party']]:[$row['billSupplier']??'',$row['billBroker']??''];
        foreach(array_unique($names) as $name)if($name!==''&&stripos($narration,$name)===false)$narration.=($narration===''?'':' · ').$name;
        fputcsv($out,array_map('alb_cell',[preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/','$3-$2-$1',$row['date']),$row['publicPostId']??$row['voucher'],$row['billPostingNumber']??'',$row['account'],$row['accountName'],$row['displayReference'],$narration,$row['debit'],$row['credit'],$row['balance']??'',$row['expenseAmount']??'']));
    }
    if($familyStatement){fputcsv($out,['Balance meaning',$family['balanceMeaning']]);if(isset($family['unpaidHomeEntitlement']))fputcsv($out,[$family['unpaidHomeEntitlement']<0?'Household payments ahead of recorded entitlement (separate)':'Unpaid household entitlement (separate)',abs($family['unpaidHomeEntitlement'])]);}
    if($category==='party'||$familyStatement)fputcsv($out,['Closing Balance','','','','','','','','',$balanceUnavailable?'Unavailable':$closing]);
    if($partyInvoices){fputcsv($out,[]);fputcsv($out,['Export buyer receivables — transaction currency']);fputcsv($out,['Date','Invoice or lot','Contract','Quantity (MT)','Currency','Amount','Received','Outstanding','Status']);foreach($partyInvoices as $i)fputcsv($out,array_map('alb_cell',[$i['date'],$i['reference'],$i['contractRef'],$i['quantityMT']??'',$i['currency'],$i['invoiceAmount'],$i['received'],$i['amount'],$i['status']]));}
    fclose($out);exit;
}
$ledgerDetails=['ok'=>true,'entity'=>$entity,'revision'=>(int)($store['revision']??0),'accounts'=>array_map(static fn($code,$name)=>(['code'=>(string)$code,'name'=>$name]+(isset($familyHiddenCodes[(string)$code])?['hiddenFamilyLedger'=>true]:[])),array_keys($catalog),array_values($catalog)),'from'=>$from,'to'=>$to,'account'=>$account,'canonicalAccount'=>sac_family_account_alias($store,$entity,$account),'registerEntity'=>$registerEntity,'visibilityScope'=>$workflowRegister?'Permitted workflows':'All permitted company books','registerEntities'=>$postEntries?array_values(array_filter(['TTI','BRM','TG'],static fn($e)=>tt_user_can_access_entity($user,$e,'View'))):[],'currency'=>$entity==='ALL'?($registerEntity===''?'MIXED':($registerEntity==='TG'?'AED':'PKR')):($bankId!==''?($banks[$bankId]['currency']??''):($entity==='TG'?($cashId!==''?'AED':$nativeCurrency):'PKR')),'pendingRemittances'=>!$workflowRegister&&$entity==='TG'&&$bankId!==''?tgr_reserved($store,$bankId):0,'availableBalance'=>!$workflowRegister&&$entity==='TG'&&$bankId!==''?tgr_bank_balance($store,$bankId,$banks[$bankId]['currency'])['available']:null,'opening'=>$opening===null?null:round($opening,2),'closing'=>($account!==''||$party!=='')&&!$postEntries?$closing:null,'partyAliases'=>$partyAliases,'parties'=>array_keys($parties),'category'=>$category,'party'=>$party,'ledgerReviews'=>!$workflowRegister?sac_ledger_reviews($store,$entity):[],'statementWarnings'=>$family['warnings']??[],'familyStatement'=>$familyStatement,'unpaidHomeEntitlement'=>$family['unpaidHomeEntitlement']??null,'balanceMeaning'=>$family['balanceMeaning']??'','homeLedger'=>$homeLedger,'expenseTotal'=>$expenseTotal,'expenseCurrency'=>$entity==='TG'?'AED':'PKR','missingPartyLines'=>$category==='party'?$missingPartyLines:0,'unmatchedPartyRows'=>$category==='party'?$unmatchedPartyRows:[],'balanceUnavailable'=>($familyStatement||in_array($category,['party','bank'],true))&&$balanceUnavailable,'hasExporterEstimates'=>$hasExporterEstimates,'unpricedExporterEstimates'=>$unpricedExporterEstimates,'invoiceRows'=>$partyInvoices,'invoiceTotals'=>$invoiceTotals,'provisionalTotals'=>$provisionalTotals,'serviceGroup'=>$serviceGroup,'serviceGroups'=>slg_groups(),'serviceClassificationReviews'=>slg_reviews($store,$entity,$partyMasters)];



header('Content-Type: application/json; charset=UTF-8');
if(!isset($_GET['page'])){
    echo json_encode($ledgerDetails+['rows'=>$rows],JSON_UNESCAPED_UNICODE);
    exit;
}
require_once __DIR__.'/accounts_ledger_pagination.php';
$index=alb_page_index($rows);
$encodePage=static function(array $pageData)use($ledgerDetails,$deferDisplayReferences,$addDisplayReferences):string{
    $visible=$pageData['rows'];
    unset($pageData['rows']);
    if($deferDisplayReferences)$addDisplayReferences($visible);
    return (string)json_encode($pageData+$ledgerDetails+['rows'=>$visible],JSON_UNESCAPED_UNICODE);
};
$pageData=alb_index_page($index,$page,$pageSize);
$body=$encodePage($pageData);
if($cacheKey!==null&&strlen($body)<=intdiv(ALB_CACHE_BYTES,4)){
    $first=$pageData['pagination']['page'];
    $last=min($first+3,$pageData['pagination']['pages']);
    $pages=[$first=>$body];
    for($next=$first+1;$next<=$last;$next++){
        $nextBody=$encodePage(alb_index_page($index,$next,$pageSize));
        if(strlen($nextBody)>intdiv(ALB_CACHE_BYTES,4))break;
        $pages[$next]=$nextBody;
    }
    alb_cache_write($cacheDirectory,$cacheKey,$pages);
}
echo $body;
