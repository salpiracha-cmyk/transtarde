<?php
declare(strict_types=1);

function sop_uses_running_ledger(array $store,string $entity,string $partyId,string $party=''): bool {
    $nameKey=static fn(string $name): string => strtolower(trim((string)preg_replace('/\s+/',' ',$name)));
    foreach ((array)($store['paymentPayees']??[]) as $payee) {
        if (($payee['entity']??'')!==$entity||($payee['kind']??'')!=='BUSINESS'||empty($payee['active'])||($payee['accountCode']??'')!=='2190') continue;
        if ($partyId!==''?($payee['id']??'')==='PARTY|'.$partyId:($party!==''&&$nameKey((string)($payee['name']??''))===$nameKey($party))) return true;
    }
    return false;
}
function sop_bill_uses_running_ledger(array $store,string $entity,array $bill): bool {
    return ($bill['category']??'')==='MILL_LABOUR'&&($bill['payableAccount']??'')==='2190'
        &&sop_uses_running_ledger($store,$entity,(string)($bill['sourceRecord']['partyId']??''),(string)($bill['vendor']??''));
}

function sop_party_name(array $line,array $meta=[]):string {
    $raw='';foreach([$line,$meta] as $row)foreach(['subledger','counterparty','party','supplier','broker','vendor','openingParty'] as $key)if(trim((string)($row[$key]??''))!==''){$raw=trim((string)$row[$key]);break 2;}
    if($raw===''||!function_exists('tt_list_masters'))return $raw;
    $key=static fn($v)=>strtolower(preg_replace('/[^\p{L}\p{N}]/u','',(string)$v)??'');$names=[];
    foreach(['business_parties','export_customers'] as $type)foreach((array)(tt_list_masters()[$type]??[]) as $r){$v=(array)($r['values']??[]);$name=trim((string)($v[0]??''));if($name!==''&&($raw===(string)($r['id']??'')||$key($raw)===$key($name)||(!empty($v[1])&&$key($raw)===$key($v[1]))))$names[$name]=true;}
    return count($names)===1?(string)array_key_first($names):$raw;
}
/**
 * Match a full existing bank/cash payment to one supplier opening credit.
 * The original debit remains the payment of record.
 */
function sop_opening_payment(array $store,string $entity,string $account,string $party,string $post,float $amount):?array {
    if($party===''||$post===''||$amount<=0||!in_array($account,['2110','2120','2130','2140','2190'],true))return null;
    require_once __DIR__.'/accounts_ledger_visibility.php';
    require_once __DIR__.'/accounts_reference.php';
    $hidden=alv_hidden($store);
    $matches=[];
    foreach((array)($store['journals']??[]) as $id=>$journal){
        $id=(string)$id;
        if(($journal['entity']??'')!==$entity||!alv_posted($journal)||isset($hidden[$id])||
           !empty($journal['reversedByPostId'])||!empty($journal['amendedByPostId'])||
           !empty($journal['reversalOf'])||($id!==$post&&tt_accounts_public_post($store,$journal)!==$post)||
           count((array)($journal['lines']??[]))!==2)continue;
        $debit=false;$credit=false;
        foreach($journal['lines'] as $line){
            $code=(string)($line['account']??'');
            $name=sop_party_name($line,(array)($journal['meta']??[]));
            $debit=$debit||($code===$account&&strcasecmp(trim($name),trim($party))===0&&
                abs((float)($line['debit']??0)-$amount)<.005&&(float)($line['credit']??0)<.005);
            $credit=$credit||(in_array($code,['1110','1120'],true)&&
                abs((float)($line['credit']??0)-$amount)<.005&&(float)($line['debit']??0)<.005);
        }
        if($credit&&$debit)$matches[$id]=$journal;
    }
    if(count($matches)!==1)return null;
    $id=array_key_first($matches);
    $payment=$matches[$id];
    foreach((array)($store['supplierSettlements']??[]) as $settlement){
        if(($settlement['journalId']??'')===$id&&!empty($settlement['allocations'])&&
           !in_array($settlement['status']??'',['Reversed','Cancelled'],true))return null;
    }
    return ['id'=>$id,'publicPostId'=>tt_accounts_public_post($store,$payment),'date'=>$payment['date']];
}

/** Project saved creditor openings into payment choices; reads never create liabilities. */
function sop_openings(array $s,string $entity):array {
    $rows=[];
    foreach((array)($s['journals']??[]) as $id=>$j){
        if(!empty($j['meta']['historicalBagBillId']))continue;
        $legacyOpening=($j['date']??'')==='2026-07-01'&&(bool)array_filter((array)($j['lines']??[]),static fn($l)=>is_array($l)&&($l['account']??'')==='3400');
        if(($j['entity']??'')!==$entity||($j['status']??'')!=='Posted'||!(($j['sourceType']??'')==='OPENING_BALANCE_BF'||($j['sourceType']??'')==='CARRY_FORWARD_OPENING'||!empty($j['meta']['openingBalance'])||!empty($j['openingBalance'])||$legacyOpening)||!empty($j['openingReversalId'])||!empty($j['amendedByPostId'])||!empty($j['reversalOf'])||!empty($j['reversedByPostId'])||!empty($j['meta']['deletedFromBooks']))continue;
        foreach((array)($j['lines']??[]) as $index=>$l){
            $account=(string)($l['account']??'');
            if(!in_array($account,['2110','2120','2130','2140','2190'],true))continue;
            $party=sop_party_name($l,(array)($j['meta']??[]));
            $amount=round((float)($l['credit']??0)-(float)($l['debit']??0),2);
            if($party===''||$amount<=.005)continue;
            $linked=(string)($j['meta']['openingPaymentPostId']??'');
            if($linked!==''&&sop_opening_payment($s,$entity,$account,$party,$linked,$amount))continue;
            // Carry-forward bills already expose their assigned part through the bill register.
            $native=round((float)($l['nativeCredit']??$amount)-(float)($l['nativeDebit']??0),2);$rate=$native>.005?$amount/$native:1;
            foreach((array)($s['carryForwardOpeningLinks']??[]) as $link)if(($link['journalId']??'')===$id&&(string)($link['lineIndex']??'')===(string)$index)$amount=round($amount-(float)($link['nativeAmount']??0)*$rate,2);
            if($amount<=.005)continue;
            $key='BF:'.$id.':'.$index;
            $rows[$key]=['id'=>$key,'journalId'=>(string)$id,'sourceKey'=>'OPENING|'.$index,'party'=>$party,'account'=>$account,'amount'=>$amount,'date'=>(string)$j['date'],'currency'=>$entity==='TG'?'AED':'PKR'];
        }
    }
    return $rows;
}
/** Prevent changing/deleting an opening while a linked payment still settles it. */
function sop_assert_unpaid(array $s,string $postId):void {
    $prefix='BF:'.$postId.':';
    foreach((array)($s['supplierSettlements']??[]) as $pay){
        if(!in_array($pay['status']??'',['Posted','Approved / Posted','Approved'],true))continue;
        foreach((array)($pay['allocations']??[]) as $a)if(str_starts_with((string)($a['billId']??''),$prefix))throw new DomainException('Reverse the linked supplier payment before changing this opening balance.');
    }
    foreach((array)($s['tgBankTransactions']??[]) as $pay){
        if(($pay['kind']??'')!=='Payment'||in_array($pay['status']??'',['Reversed for Amendment','Cancelled','Deleted'],true))continue;
        foreach(array_merge((array)($pay['liabilityAllocations']??[]),[['id'=>$pay['sourceLiabilityId']??'']]) as $a)if(str_starts_with((string)($a['id']??''),$prefix))throw new DomainException('Reverse the linked TG payment before changing this opening balance.');
    }
}

/** Eligible party references for a category-specific payment form. */
function sop_payment_parties(string $category,array $names,string $selectedSupplier=''):array {
    $openingParties=array_fill_keys($names,true);
    if($selectedSupplier!=='')$openingParties[$selectedSupplier]=true;
    $roles=['BAGS'=>['Bag Supplier'],'LABOUR'=>['Labour Contractor'],'TRANSPORT'=>['Transporter'],'FREIGHT'=>['Freight Forwarder','Shipping Line / Carrier'],'CLEARING'=>['Clearing Agent'],'FUMIGATION'=>['Fumigation'],'INSPECTION'=>['Inspection'],'SERVICE'=>['Service Provider'],'UTILITIES'=>['Service Provider'],'OTHER'=>['Service Provider']];
    if($category!==''&&function_exists('tt_list_masters')&&function_exists('tt_business_party_has_category'))foreach((array)(tt_list_masters()['business_parties']??[]) as $party){$v=(array)($party['values']??[]);if(strcasecmp((string)($v[10]??'Active'),'Inactive')===0)continue;foreach($roles[$category]??[] as $role)if(tt_business_party_has_category($v[2]??'',$role))$openingParties[(string)($v[0]??'')]=true;}
    return $openingParties;
}
