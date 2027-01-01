<?php
declare(strict_types=1);

/** Honor an existing owner QA-cleanup tombstone without touching original books or genuine invoices. */
function tt_cr_retired_draft(array $candidate,array $root,array $books=[]):bool {
    if(!empty($candidate['journalId'])||!empty($candidate['pendingValuation'])||!empty($candidate['meta']['carryForwardShipmentId'])||($candidate['candidateType']??'')!=='CUSTOMER_EXPORT_SALE'||($candidate['meta']['invoiceStage']??'')!=='Draft')return false;
    $ref=trim((string)($candidate['meta']['contractRef']??''));if($ref==='')return false;
    $retired=false;foreach((array)($root['deletedShipments']??[]) as $row)if(is_array($row)&&($row['contractRef']??'')===$ref&&!empty($row['qaCleanup'])&&empty($row['restoredAt']))$retired=true;if(!$retired)return false;
    foreach((array)($root['contracts']??[]) as $row)if(is_array($row)&&($row['ref']??'')===$ref)return false;
    foreach((array)($root['shipments']??[]) as $row)if(is_array($row)&&($row['contractRef']??'')===$ref)return false;
    $id=(string)($candidate['id']??'');if($id==='')return false;
    foreach((array)($books['exportReceipts']??[]) as $receipt)foreach((array)($receipt['allocations']??[]) as $allocation)if(($allocation['targetId']??'')===$id&&(float)($allocation['foreignAmount']??0)>.005)return false;
    foreach((array)($books['tgBankTransactions']??[]) as $receipt)if(($receipt['sourceCandidateId']??'')===$id&&(float)($receipt['settlementAmountNative']??0)>.005)return false;
    foreach((array)($books['tgAdvanceApplications']??[]) as $receipt)if(($receipt['candidateId']??'')===$id&&(float)($receipt['amountNative']??0)>.005)return false;
    return true;
}

function tt_cr_packing_rate(array $packing,array $contract): float {
    $saved=(float)($packing['contractRate']??0);
    if($saved>0)return $saved;
    $term=strtoupper((string)($contract['incoterm']??'FOB'));
    $rate=(float)($packing['price']??0);
    if(str_contains($term,'CFR')||str_contains($term,'CNF')||str_contains($term,'CIF'))$rate+=(float)($packing['freight']??0);
    if(str_contains($term,'CIF'))$rate+=(float)($packing['insurance']??0);
    return $rate;
}

function tt_cr_actual_packing(array $actual,array $packings): ?array {
    if(isset($actual['packIndex'])&&isset($packings[$actual['packIndex']]))return $packings[$actual['packIndex']];
    if(count($packings)===1)return reset($packings);
    $brand=strtolower(trim((string)($actual['brand']??'')));
    $size=(float)($actual['packSize']??0);
    if(!$size&&preg_match('/^\s*(\d+(?:\.\d+)?)\s+/',(string)($actual['packing']??''),$match))$size=(float)$match[1];
    $matches=array_values(array_filter($packings,static fn($p)=>$brand!==''&&strtolower(trim((string)($p['brand']??'')))===$brand&&(!$size||(float)($p['size']??0)===$size)));
    return count($matches)===1?$matches[0]:null;
}

/** Require a fully loaded lot and price only its committed physical net weight. */
function tt_cr_loaded_estimate(array $lot,array $contract): ?array {
    $actuals=(array)($lot['millActuals']??[]);
    $expected=(int)($lot['containers']??0);
    if($expected<=0||count($actuals)!==$expected)return null;
    $outside=!empty($lot['loadingPlan']['outsideDirect']);
    $corn=preg_match('/\b(?:CORN|MAIZE|MAKAI)\b/i',implode(' ',array_intersect_key($contract,array_flip(['commodity','product','variety','baseVariety']))));
    if(($outside||$corn)&&empty($lot['millLoadingCompleted']))return null;
    $packings=(array)($contract['packings']??[]);
    if(!$packings)$packings=[$contract];
    $numbers=[];$kg=0.0;$value=0.0;$loadedDate='';
    foreach($actuals as $row){
        $number=strtoupper(preg_replace('/[^A-Za-z0-9]/','',(string)($row['number']??$row['container']??$row['containerNo']??'')));
        $directDeal=$outside&&($lot['outsideLoading']['route']??'')==='EXPORTS'&&!empty($row['outsideDealId'])&&$row['outsideDealId']===($lot['outsideLoading']['dealId']??'');
        if(!preg_match('/^[A-Z]{4}\d{7}$/D',$number)||isset($numbers[$number])||empty($row['truck'])||(!$directDeal&&trim((string)($row['seal']??''))===''))return null;
        $numbers[$number]=true;
        $hasParts=!empty($row['contributions']);
        $parts=$hasParts?(array)$row['contributions']:[$row];
        foreach($parts as $part){
            $net=(float)($part['millNetKg']??(($outside||$hasParts)?($part['netKg']??0):($part['weight']??$part['kg']??0)));
            $packing=tt_cr_actual_packing($part,$packings);
            $rate=$packing?tt_cr_packing_rate($packing,$contract):0;
            $loose=$corn&&(!empty($packing['looseBulk'])||preg_match('/\b(?:loose|bulk)\b/i',(string)($packing['type']??'')));
            $date=(string)($part['loadedDate']??$part['loadingDate']??'');
            if($net<=0||$rate<=0||(!$loose&&(int)($part['bags']??0)<=0)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))return null;
            $loadedDate=max($loadedDate,$date);
            $kg+=$net;$value+=$net*$rate/1000;
        }
    }
    return ['date'=>$loadedDate,'quantityMT'=>round($kg/1000,3),'amount'=>round($value,2)];
}

/** Read-only external buyer invoice register. Never read Customs or TG settlement values. */
function tt_customer_receivables(array $store, array $root, array $entities, string $asOf='', bool $includeProvisional=false, bool $includeClosed=false): array {
    $contracts=[];$customers=[];$rows=[];$candidateKeys=[];$issuedLots=[];$loadedLots=[];
    foreach((array)($root['customers']??[]) as $c)if(is_array($c))$customers[(string)($c['id']??'')]=(string)($c['name']??'');
    foreach((array)($root['contracts']??[]) as $c)if(is_array($c))$contracts[(string)($c['ref']??$c['id']??'')]=$c;
    $key=static fn(string $entity,string $contract,string $invoice,string $currency)=>$entity.'|'.$contract.'|'.strtoupper(trim($invoice)).'|'.$currency;
    foreach((array)($store['exportCandidates']??[]) as $id=>$c){
        if(!is_array($c)||tt_cr_retired_draft($c,$root,$store)||($c['candidateType']??'')!=='CUSTOMER_EXPORT_SALE'||!in_array($c['entity']??'', $entities,true))continue;
        $m=(array)($c['meta']??[]);$ref=(string)($m['contractRef']??'');$invoice=trim((string)($m['commercialInvoiceNo']??''));$cur=strtoupper((string)($c['transactionCurrency']??''));
        if($invoice===''||$cur==='')continue;
        if($includeProvisional&&($m['invoiceStage']??'Final')!=='Draft'&&($asOf===''||($m['commercialInvoiceDate']??'')<=$asOf)){
            $source=(string)($c['sourceKey']??'');$lotRef=(string)($m['lotRef']??'');
            if(str_starts_with($source,'EXPORT|'))$issuedLots[$c['entity'].'|'.$ref][$source]=true;
            elseif($lotRef!==''&&$lotRef!==$ref)$issuedLots[$c['entity'].'|'.$ref]['REF|'.$lotRef]=true;
        }
        $k=$key($c['entity'],$ref,$invoice,$cur);$candidateKeys[(string)($c['id']??$id)]=$k;
        $rows[$k]=['entity'=>$c['entity'],'contractRef'=>$ref,'reference'=>$invoice,'currency'=>$cur,'label'=>(string)($m['customer']??$c['counterparty']??''),'date'=>(string)($m['commercialInvoiceDate']??''),'invoiceAmount'=>round((float)($m['invoiceOriginalAmount']??$c['transactionAmount']??0),2),'received'=>round((float)($m['receivedBeforeCutoff']??0),2),'pendingValuation'=>!empty($c['pendingValuation']),'carryForward'=>!empty($m['carryForwardShipmentId']),'recognized'=>!empty($c['journalId']),'draft'=>($m['invoiceStage']??'Final')==='Draft','lotId'=>'','quantityMT'=>$m['actualQtyMT']??null];
    }
    foreach((array)($root['shipments']??[]) as $s){
        if(!is_array($s)||!empty($s['cancelled'])||strcasecmp((string)($s['status']??''),'Cancelled')===0)continue;
        $ref=(string)($s['contractRef']??'');$c=$contracts[$ref]??[];
        if(!empty($c['cancelled'])||strcasecmp((string)($c['status']??''),'Cancelled')===0)continue;
        $entity=strtoupper((string)($s['seller']??$c['seller']??''));$doc=(array)($s['commercial']??[]);
        if(!in_array($entity,$entities,true))continue;
        $lotId=(string)($s['id']??'');$lotRef=trim((string)($s['lotId']??''));
        $final=!empty($doc['saved'])&&in_array($doc['status']??'',['Final','Reissued'],true);
        if($includeProvisional&&($s['kind']??'')==='lot'&&$lotId!==''&&$lotRef!==''&&strtoupper((string)($c['seller']??''))===$entity&&(!empty($c['issued'])||!empty($c['received']))){
            $links=$issuedLots[$entity.'|'.$ref]??[];
            if(!$final||($asOf!==''&&($doc['date']??'')>$asOf)){
                if(empty($links['EXPORT|'.$lotId])&&empty($links['REF|'.$lotRef]))$loadedLots[$lotId]=[$s,$c,$entity,$ref,$lotRef];
            }
        }
        if(empty($doc['saved']))continue;
        $invoice=trim((string)($doc['invoiceNo']??''));$cur=strtoupper((string)($doc['currency']??$c['currency']??'USD'));
        if($invoice==='')continue;
        $k=$key($entity,$ref,$invoice,$cur);$prior=$rows[$k]??[];
        // A committed carry-forward balance remains authoritative over an older operational snapshot.
        if(!empty($prior['carryForward'])){$rows[$k]['lotId']=(string)($s['id']??'');continue;}
        // The saved buyer CI is authoritative, including reissues before recognition.
        $rows[$k]=['entity'=>$entity,'contractRef'=>$ref,'reference'=>$invoice,'currency'=>$cur,'label'=>(string)($s['buyer']??$customers[(string)($c['customerId']??'')]??$c['customer']??''),'date'=>(string)($doc['date']??''),'invoiceAmount'=>round((float)($doc['lastInvoiceValue']??$doc['invoiceGross']??$doc['netAmount']??$prior['invoiceAmount']??0),2),'received'=>(float)($prior['received']??0),'pendingValuation'=>!empty($prior['pendingValuation']),'carryForward'=>!empty($prior['carryForward']),'recognized'=>!empty($prior['recognized']),'draft'=>!$final,'lotId'=>$lotId,'quantityMT'=>$doc['actualQtyMT']??$prior['quantityMT']??null];
    }
    foreach($loadedLots as $lotId=>[$lot,$contract,$entity,$ref,$lotRef]){
        $cur=strtoupper(trim((string)($contract['currency']??'')));
        $label=trim((string)($customers[(string)($contract['customerId']??'')]??$contract['customer']??''));
        if($label===''||!preg_match('/^[A-Z]{3}$/D',$cur))continue;
        $estimate=tt_cr_loaded_estimate($lot,$contract);
        if(!$estimate||$estimate['amount']<=0||($asOf!==''&&$estimate['date']>$asOf))continue;
        $rows['PROVISIONAL|'.$entity.'|'.$lotId]=['entity'=>$entity,'contractRef'=>$ref,'reference'=>$lotRef,'currency'=>$cur,'label'=>$label,'date'=>$estimate['date'],
            'invoiceAmount'=>$estimate['amount'],'quantityMT'=>$estimate['quantityMT'],'received'=>0.0,'pendingValuation'=>false,'recognized'=>false,'draft'=>false,'lotId'=>$lotId,'provisional'=>true];
    }
    $apply=static function(string $k,float $amount) use (&$rows):void {if(isset($rows[$k])&&$amount>0)$rows[$k]['received']=round($rows[$k]['received']+$amount,2);};
    foreach((array)($store['exportReceipts']??[]) as $r){
        if(!is_array($r)||($r['status']??'')!=='Accounts Approved / Posted'||($asOf!==''&&($r['receiptDate']??$r['date']??'')>$asOf))continue;
        $entity=(string)($r['entity']??'');$cur=strtoupper((string)($r['transactionCurrency']??''));
        foreach((array)($r['allocations']??[]) as $a){
            $id=(string)($a['targetId']??'');$k=$candidateKeys[$id]??$key($entity,(string)($a['contractRef']??''),(string)($a['invoiceRef']??''),$cur);
            if(in_array($a['targetType']??'',['EXPORT_RECEIVABLE','UNAPPLIED_ADVANCE'],true)&&isset($rows[$k])&&$rows[$k]['entity']===$entity&&$rows[$k]['currency']===$cur)$apply($k,(float)($a['foreignAmount']??0));
        }
        // FI utilisation is only a committed direct-customer advance application.
        foreach((array)($r['invoiceUtilisations']??[]) as $a){
            if(($a['source']??'')!=='CUSTOMS')continue;
            foreach($rows as $k=>$row)if($row['entity']===$entity&&$row['entity']!=='TG'&&$row['lotId']!==''&&$row['lotId']===($a['lotId']??'')&&$row['currency']===($a['currency']??''))$apply($k,(float)($a['amount']??0));
        }
    }
    foreach((array)($store['tgBankTransactions']??[]) as $r){
        if(!is_array($r)||($asOf!==''&&($r['transactionDate']??$r['date']??'')>$asOf)||($r['kind']??'')!=='Receipt'||($r['receiptType']??'')!=='EXPORT_RECEIVABLE'||($r['status']??'')==='Reversed for Amendment')continue;
        $k=$candidateKeys[(string)($r['sourceCandidateId']??'')]??$key('TG',(string)($r['contractRef']??''),(string)($r['invoiceRef']??''),strtoupper((string)($r['currency']??'')));
        if(isset($rows[$k])&&$rows[$k]['entity']==='TG'&&$rows[$k]['currency']===strtoupper((string)($r['currency']??'')))$apply($k,(float)($r['settlementAmountNative']??0));
    }
    foreach((array)($store['tgAdvanceApplications']??[]) as $a){
        if(!is_array($a)||($asOf!==''&&($a['applicationDate']??$a['date']??'')>$asOf)||in_array($a['status']??'',['Deleted','Reversed','Reversed for Amendment'],true))continue;
        $k=$candidateKeys[(string)($a['candidateId']??'')]??'';if(isset($rows[$k])&&$rows[$k]['entity']==='TG')$apply($k,(float)($a['amountNative']??0));
    }
    $open=[];$drafts=[];$provisional=[];$issued=[];
    foreach($rows as $row){
        if($asOf!==''&&$row['date']>$asOf)continue;
        $row['amount']=max(0,round($row['invoiceAmount']-$row['received'],2));
        if(!empty($row['provisional'])){$row['status']='Provisional — invoice pending';$provisional[]=$row;continue;}
        $row['status']=$row['draft']?'Draft estimate':($row['pendingValuation']?'Carry-forward balance in invoice currency':($row['recognized']?'Recognized':(in_array($row['entity'],['TTI','BRM'],true)?'Issued — awaiting Credit Advice':'Issued — awaiting Accounts recognition')));
        if($row['draft']){$drafts[]=$row;continue;}
        if($includeClosed)$issued[]=$row;
        if($row['amount']>.005)$open[]=$row;
    }
    usort($open,static fn($a,$b)=>strcmp($a['entity'],$b['entity'])?:strcmp($a['reference'],$b['reference']));
    return ['rows'=>$open,'drafts'=>$drafts,'entities'=>$entities,'provisional'=>$provisional]+($includeClosed?['issued'=>$issued]:[]);
}

/** Payment wording is not an accounting amount. Only structured advance terms qualify.
 * Old custom wording had no editable advance field; do not resurrect its hidden default.
 */
function tt_cr_contract_advance_pct(array $contract): float {
    $code=strtoupper(trim((string)($contract['paymentCode']??'')));
    $pct=max(0.0,min(100.0,(float)($contract['advancePct']??0)));
    $override=!empty($contract['balanceAdditionalEnabled'])?trim((string)(($contract['paymentSectionOverride']??'')?:($contract['paymentWordingOverride']??''))):($code==='CUSTOM'?trim((string)($contract['customPayment']??'')):'');
    // A legacy full-document-payment override is evidence of no advance, not a receipt.
    if($override!==''&&!preg_match('/\badvance\b/i',$override)&&preg_match('/\b100\s*%/',$override)&&preg_match('/\b(?:CAD|C\s*\.\s*A\s*\.\s*D|cash\s+against\s+documents|scan(?:ned)?\s+cop(?:y|ies))\b/i',$override))return 0.0;
    if($code==='ADV100')return 100.0;
    if(in_array($code,['ADV_SCAN','ADV_CAD'],true))return $pct;
    if($code==='CUSTOM'&&!empty($contract['advancePctExplicit']))return $pct;
    return 0.0;
}

/** One issued-invoice projection for the receipt selector and advance ceiling.
 * Keep closed invoices in the issued total so settlement cannot resurrect an advance.
 * The caller owns journal recognition and carrying-value calculations.
 */
function tt_cr_receipt_invoice_projection(array $books,array $root,string $entity,string $asOf=''):array {
    $issued=tt_customer_receivables($books,$root,[$entity],$asOf,false,true)['issued'];
    $totals=[];$pending=[];
    foreach($issued as $row){
        $key=$row['contractRef'].'|'.$row['currency'];
        $totals[$key]=round(($totals[$key]??0)+max(0,(float)$row['invoiceAmount']),2);
        if(empty($row['recognized'])&&empty($row['pendingValuation'])&&$row['amount']>.005)$pending[]=$row;
    }
    return ['issuedTotals'=>$totals,'pending'=>$pending];
}

function tt_cr_remaining_advance(float $contractValue,float $pct,float $received,float $issuedValue):float {
    $remainingContract=max(0,round($contractValue-$issuedValue,2));
    return max(0,round(min($contractValue*$pct/100-$received,$remainingContract*$pct/100),2));
}
