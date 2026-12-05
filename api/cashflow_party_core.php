<?php
declare(strict_types=1);
/** Resolve identities in a report copy, using the same explicit party/source
 * evidence as Party Ledgers. Never change posted journals or infer from narration. */
function cfp_name(array $row):string {
    foreach(['supplier','broker','customer','counterparty','party','vendor','subledger','person','payee'] as $field){$v=trim((string)($row[$field]??''));if($v!=='')return $v;}return '';
}
function cfp_books(array $state,array $masters):array {
    require_once __DIR__.'/accounts_ledger_visibility.php';
    $copy=alv_amendment_books($state);$aliases=[];
    foreach(['business_parties','export_customers'] as $type)foreach((array)($masters[$type]??[]) as $r){$name=trim((string)($r['values'][0]??''));if($name==='')continue;foreach([$r['id']??'',$name,$r['values'][1]??''] as $alias)if((string)$alias!=='')$aliases[cfp_key((string)$alias)][$name]=true;}
    $copy['journals']??=[];foreach($copy['journals'] as &$j){$meta=(array)($j['meta']??[]);
        foreach($j['lines']??[] as $i=>$line){
            $code=(string)($line['account']??'');if(!in_array($code,['1210','1220','1230','1240','1250','2110','2120','2130','2140','2190','2210','2500','2510'],true))continue;
            $party=cfp_name($line);$candidate=$state['exportCandidates'][(string)($line['candidateId']??$line['sourceCandidateId']??$meta['candidateId']??'')]??[];
            $bill=$state['commodityBills'][(string)($line['billId']??$meta['billId']??'')]??[];
            if($code==='2210'&&in_array($meta['originalSourceType']??$j['sourceType']??'',['EX_MILL_PURCHASE_LIABILITY','EX_MILL_LIFTING_REVERSAL','COMMODITY_BILL_VERIFIED'],true)){
                $party=alv_exmill_grni_party($state,$j)?:$party;
            }
            if($party===''&&in_array($meta['originalSourceType']??$j['sourceType']??'',['COMMODITY_BILL_VERIFIED'],true))$party=trim((string)(in_array($code,['2110','2210'],true)?($bill['relationshipName']??$meta['relationshipName']??''):($code==='2120'?($bill['broker']??$meta['broker']??''):'')));
            if($party===''&&$code==='1210')$party=cfp_name($candidate)?:cfp_name((array)($candidate['meta']??[]));
            foreach(['supplierBillId'=>'supplierBills','bagBillId'=>'bagSupplierBills','purchaseId'=>'otherPurchases','billId'=>'commodityBills','receiptId'=>'exportReceipts'] as $field=>$collection)if($party==='')$party=cfp_name((array)($state[$collection][(string)($line[$field]??$meta[$field]??'')]??[]));
            if($party==='')$party=cfp_name($meta);
            $matches=$aliases[cfp_key($party)]??[];if(count($matches)===1)$party=(string)array_key_first($matches);
            if($party!==''){$line['counterparty']=$party;foreach(['supplier','broker','customer','party','partyName'] as $field)if(isset($line[$field]))$line[$field]=$party;$j['lines'][$i]=$line;}
        }
    }unset($j);return $copy;
}
function cfp_key(string $v):string{return strtolower(preg_replace('/[^\p{L}\p{N}]/u','',$v)??'');}
function cfp_review_stamp(array $row):string {
    $posts=(array)($row['postIds']??[]);sort($posts);
    return hash('sha256',json_encode([$row['id'],$row['currency'],$row['amount'],$posts],JSON_THROW_ON_ERROR));
}

function cfp_party_reviews(array $source,array $state,string $date):array {
    foreach($source['rows'] as &$row){
        if(empty($row['partyReviewStamp']))continue;
        $review=$state['partyCashflowReviews'][$row['id']][$row['partyReviewStamp']]??[];
        if(!$review||$review['effectiveDate']>$date)continue;
        $row['partyCashflowReview']=$review;
        if($review['treatment']==='PENDING')continue;
        $source['warnings']=array_values(array_diff($source['warnings'],[$row['partyReviewWarning']]));
        if($review['treatment']==='RECEIVABLE'){
            $row['excluded']=false;$row['cashflowSection']='customers';
            $row['reason']=$review['reason'];
        }
    }
    unset($row);
    return $source;
}
/** One net external position per company/party/currency. Estimates remain
 * separate from actual bills. Unknown identities are held for review. */
function cfp_rows(array $source,array $state=[],array $masters=[]):array {
    $groups=[];$out=[];$labour=[];foreach((array)($masters['business_parties']??[]) as $master)if(preg_match('/Labour Contractor/i',(string)($master['values'][2]??'')))$labour[cfp_key((string)($master['values'][0]??''))]=true;
    foreach($source['rows'] as $r){
        if(!empty($r['excluded'])){$out[]=$r;continue;}
        $code=(string)$r['account'];$party=trim((string)($r['party']??''));
        $section=$code==='1110'?'banks':($code==='1210'?'customers':($code==='1230'?'advances':(in_array($code,['1250','2110','2120','2130','2140','2190'],true)?'suppliers':($code==='2210'?'estimates':''))));
        if($section===''||($section!=='banks'&&$party==='')){$r['excluded']=true;$r['reason']=$section===''?'Outside the bank, customer, advance and supplier cash-flow scope.':'Party identity required; reconcile source before including this balance.';if($section!==''&&abs((float)($r['amount']??0))>.005)$source['warnings'][]=$r['reason'].' · '.implode(', ',(array)$r['postIds']);$out[]=$r;continue;}
        if($code==='1230'&&!empty($r['exporterDealId']))$section='customers';
        if($section==='advances'){$salary=false;foreach((array)$r['postIds'] as $post){$j=$state['journals'][$post]??[];if(str_contains((string)($j['meta']['originalSourceType']??$j['sourceType']??''),'SALARY_ADVANCE')||!empty($j['meta']['salaryMasterId']))$salary=true;foreach((array)($j['lines']??[]) as $line)if(!empty($line['salaryMasterId']))$salary=true;}
            if(!$salary||($r['amount']!==null&&$r['amount']<0)){
                $r['excluded']=true;$r['reason']='Outside scheduled staff advances; personal loans and tax/refund controls remain in company ledgers.';
                if(($r['amount']??0)>0&&!preg_match('/\b(?:sales tax|income tax|withholding|gst|tax refund)\b/i',$party)){
                    $r['partyReviewStamp']=cfp_review_stamp($r);$r['partyReviewWarning']='';
                }
                $out[]=$r;continue;
            }}
        if($section==='banks'){$r['cashflowSection']=$section;$out[]=$r;continue;}
        $key=$r['entity'].'|'.$r['currency'].'|'.$section.'|'.cfp_key($party).(!empty($r['exporterDealId'])?'|SODA|'.$r['exporterDealId']:'');
        if(!isset($groups[$key])){$groups[$key]=$r;$groups[$key]['id']='PARTY-'.substr(hash('sha256',$key),0,24);$groups[$key]['label']=$party.($section==='estimates'?' — Estimated / unbilled':'');$groups[$key]['amount']=0.;$groups[$key]['postIds']=[];$groups[$key]['cashflowSection']=$section;$groups[$key]['sourceAccounts']=[];}
        if(!empty($r['exporterDealId'])){$groups[$key]['label']=$party.' — SODA '.($r['sodaRef']??$r['exporterDealId']).' · FINAL / POSTED';$groups[$key]['narration']='Posted settlement, advances, receipts and payments against this SODA; estimates are separate.';}
        $g=&$groups[$key];$g['amount']=$r['amount']===null||$g['amount']===null?null:round($g['amount']+$r['amount'],2);$g['postIds']=array_values(array_unique(array_merge($g['postIds'],(array)$r['postIds'])));$g['sourceAccounts'][]=$code;unset($g);
    }
    foreach($groups as $r){
        if($r['cashflowSection']==='estimates')foreach($r['postIds'] as $id){
            if(($state['journals'][$id]['sourceType']??'')==='EX_MILL_PURCHASE_LIABILITY'&&!empty($state['journals'][$id]['meta']['shipmentId'])){
                $r['estimateStatus']='ESTIMATE';break;
            }
        }
        if(!empty($r['exporterDealId'])){$settled=false;$advanceOnly=true;foreach($r['postIds'] as $id){$type=(string)($state['journals'][$id]['sourceType']??'');$settled=$settled||$type==='FELLOW_EXPORTER_SETTLEMENT';$advanceOnly=$advanceOnly&&$type==='FELLOW_EXPORTER_ADVANCE';}$r['label']=$r['party'].' — SODA '.($r['sodaRef']??$r['exporterDealId']).' · '.($settled?'FINAL / POSTED':($advanceOnly?'ACTUAL ADVANCE RECEIVED':'ACTUAL / POSTED'));}if($r['cashflowSection']==='suppliers'&&$r['amount']>0&&!in_array('2190',$r['sourceAccounts'],true)&&empty($labour[cfp_key($r['party'])])){$r['excluded']=true;$r['reason']='Supplier debit balance requires advance / settlement reconciliation; no expected cash receipt has been assumed.';$source['warnings'][]=$r['party'].' · '.$r['reason'].' · '.implode(', ',$r['postIds']);}
        if($r['amount']!==null&&abs($r['amount'])<.005)continue;
        if(!empty($r['excluded'])&&str_starts_with($r['reason']??'','Supplier debit balance requires')){
            $r['partyReviewStamp']=cfp_review_stamp($r);
            $r['partyReviewWarning']=$r['party'].' · '.$r['reason'].' · '.implode(', ',$r['postIds']);
        }
        $r['originalAmount']=$r['amount'];$r['sourceAccounts']=array_values(array_unique($r['sourceAccounts']));$r['sourceFingerprint']=hash('sha256',json_encode($r,JSON_THROW_ON_ERROR));$out[]=$r;}
    $source['rows']=$out;$source['warnings']=array_values(array_unique($source['warnings']??[]));$source['cashflowBasis']='PARTY_V2';$source['basis']='Party-wise cash position: bank balances plus customer receipts and recoverable advances, less net supplier payables and separately identified estimates. Other ledger controls and inventory are excluded. Source journals are unchanged.';return $source;
}

function cfp_invoice_key(string $entity,string $contract,string $invoice,string $currency):string {
    return $entity.'|'.$contract.'|'.strtoupper(trim($invoice)).'|'.strtoupper($currency);
}

/** Keep the original recognition and settlement IDs alongside their exact invoice. */
function cfp_invoice_register(array $state,string $date,array $root):array {
    require_once __DIR__.'/customer_receivables_core.php';
    $register=tt_customer_receivables($state,$root,['TTI','BRM','TG'],$date,true,true);
    $issued=[];
    foreach($register['issued'] as $row){
        $key=cfp_invoice_key($row['entity'],$row['contractRef'],$row['reference'],$row['currency']);
        $issued[$key]=true;
    }
    $candidates=[];$journals=[];$posts=[];
    foreach((array)($state['exportCandidates']??[]) as $id=>$candidate){
        $meta=$candidate['meta']??[];
        if(($candidate['candidateType']??'')!=='CUSTOMER_EXPORT_SALE'||
           ($meta['invoiceStage']??'Final')==='Draft'||empty($meta['commercialInvoiceNo'])||
           ($meta['commercialInvoiceDate']??'')>$date)continue;
        $key=cfp_invoice_key($candidate['entity'],$meta['contractRef']??'',$meta['commercialInvoiceNo'],$candidate['transactionCurrency']??'');
        if(!isset($issued[$key]))continue;
        $candidates[$candidate['entity']][(string)($candidate['id']??$id)]=true;
        $post=(string)($candidate['journalId']??'');
        if($post!==''){
            $journals[$candidate['entity']][$post]=true;
            $posts[$key][]=$post;
        }
    }
    return ['register'=>$register,'candidates'=>$candidates,'journals'=>$journals,'posts'=>$posts];
}

function cfp_invoices(array $source,array $invoices,string $date):array {
    foreach(array_merge($invoices['register']['rows'],$invoices['register']['provisional']) as $r){
        $provisional=!empty($r['provisional']);
        $key=cfp_invoice_key($r['entity'],$r['contractRef'],$r['reference'],$r['currency']);
        $row=[
            'id'=>($provisional?'LOADED-':'INVOICE-').substr(hash('sha256',$key),0,24),
            'type'=>'FINANCIAL','entity'=>$r['entity'],'account'=>'1210','party'=>$r['label'],
            'label'=>$r['label'].' — '.$r['reference'].($provisional?' · Invoice pending':(!$r['recognized']?' · Issued / awaiting recognition':'')),
            'currency'=>$r['currency'],'amount'=>$r['amount'],'originalAmount'=>$r['amount'],
            'originalCurrency'=>$r['currency'],'cashflowSection'=>'customers',
            'source'=>$provisional?'Completed loading':'Final customer invoice register',
            'postIds'=>$invoices['posts'][$key]??[],'sourceDate'=>$r['date']?:$date,
            'excluded'=>false,'reason'=>'','basis'=>$r['status'],'invoiceRef'=>$r['reference'],
            'recognized'=>$r['recognized'],'quantity'=>$r['quantityMT']
        ];
        if($provisional)$row['estimateStatus']='ESTIMATE';
        $row['sourceFingerprint']=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
        $source['rows'][]=$row;
    }
    return $source;
}
