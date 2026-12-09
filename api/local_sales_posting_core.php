<?php
declare(strict_types=1);

require_once __DIR__.'/local_sales_source_core.php';
require_once __DIR__.'/local_sales_summary_core.php';
require_once __DIR__.'/accounts_source_store.php';
require_once __DIR__.'/directors_trading_links.php';

function ls_posting_config(string $file): array {
    $path=dirname(__DIR__).'/accounts/'.$file;
    $config=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($config))throw new RuntimeException('Required Local Sales configuration is unavailable.');
    return $config;
}
function ls_account_names(): array {
    $chart=ls_posting_config('accounting_master_v1.json')['chart']??[];
    $names=[];
    foreach($chart as $row)if(isset($row['code']))$names[(string)$row['code']]=(string)($row['name']??$row['code']);
    return $names;
}

function ls_line(string $account,float $debit,float $credit,array $names,array $detail=[]): array {
    if(!isset($names[$account]))throw new DomainException('Approved account '.$account.' is missing from Chart of Accounts.');
    return array_merge(['account'=>$account,'accountName'=>$names[$account],'debit'=>round($debit,2),'credit'=>round($credit,2)],$detail);
}

function ls_line_soda(array $journal,array $line): string {
    $meta=(array)($journal['meta']??[]);
    return trim((string)($line['soda']??$meta['soda']??$meta['targetSoda']??$meta['advanceSoda']??''));
}

function ls_balance(array $store,string $entity,string $account,string $soda,bool $creditNormal=false): float {
    $net=0.;
    foreach((array)($store['journals']??[]) as $journal){
        if(($journal['status']??'')!=='Posted'||($journal['entity']??'')!==$entity)continue;
        foreach((array)($journal['lines']??[]) as $line){
            if((string)($line['account']??'')!==$account||ls_line_soda($journal,$line)!==$soda)continue;
            $net+=(float)($line['debit']??0)-(float)($line['credit']??0);
        }
    }
    return round(max(0,$creditNormal?-$net:$net),2);
}

function ls_journal(array $store,array $sale,array $user,string $sourceType,string $date,string $reference,string $narration,array $lines,array $meta): array {
    return [
        'id'=>tt_next_post_id((array)$store['journals'],'Accounts','Journal'),'entity'=>$sale['entity'],'date'=>$date,
        'sourceType'=>$sourceType,'reference'=>$reference,'narration'=>$narration,'lines'=>$lines,
        'totalDebit'=>round(array_sum(array_column($lines,'debit')),2),'totalCredit'=>round(array_sum(array_column($lines,'credit')),2),
        'status'=>'Posted','meta'=>$meta,'createdAt'=>gmdate('c'),
        'createdBy'=>(string)($user['full_name']??$user['username']??'Accounts'),'userId'=>(int)($user['id']??0),'reversalOf'=>null,
    ];
}

/** Write the sale and any existing advance application to the same book revision. */
function ls_post_sale(array &$store,array $c,array $user,array $before,array $summary,bool $isCritical,string $exceptionNote,bool $automatic=false): array {
    $id=(string)$c['id'];$entity=(string)$c['entity'];$date=(string)$c['saleDate'];
    $soda=(string)($c['soda']??'');$party=(string)($c['party']??'');$product=(string)($c['product']??'');
    $amount=(float)$c['amount'];$brokery=round((float)($c['sellingBrokeryAmount']??0),2);
    $ref=($c['gatePass']??'')?:($soda?:$c['sourceKey']);
    $names=ls_account_names();
    $revenue=lsc_revenue_extra($store,$c,$user);
    $detail=[
        'soda'=>$soda,'party'=>$party,'broker'=>(string)($c['broker']??''),'product'=>$product,
        'productIdentityCode'=>$c['productIdentityCode']??'','baseVariety'=>$c['baseVariety']??'',
        'riceType'=>$c['riceType']??'','productStage'=>$c['productStage']??'FINISHED',
        'displayName'=>$c['displayName']??$product,'truck'=>$c['truck']??'','gatePass'=>$c['gatePass']??'',
        'buyerType'=>$revenue['account']==='4300'?'BYPRODUCT':'LOCAL',
    ];
    $lines=[
        ls_line('1220',$amount,0,$names,$detail+['subledger'=>$party,'counterparty'=>$party]),
        ls_line($revenue['account'],0,$amount,$names,array_merge($detail,array_diff_key($revenue,['account'=>true]))),
    ];
    if($brokery>0){
        $lines[]=ls_line('5600',$brokery,0,$names,$detail+['brokeryKind'=>'Selling','brokeryRate'=>$c['sellingBrokery']??null]);
        $lines[]=ls_line('2120',0,$brokery,$names,$detail+['brokeryKind'=>'Selling']);
    }
    $meta=$detail+[
        'localSaleCandidateId'=>$id,'sourceKey'=>$c['sourceKey']??'','sourceFingerprint'=>$c['sourceFingerprint']??'',
        'loadedKg'=>$c['loadedKg']??0,'ratePerKg'=>$c['ratePerKg']??0,'quantityBasis'=>$c['quantityBasis']??'SUBMITTED_WEIGHT',
        'weighbridgeGrossKg'=>$c['weighbridgeGrossKg']??0,'emptyTareKg'=>$c['emptyTareKg']??0,
        'netLoadedKg'=>$c['netLoadedKg']??($c['loadedKg']??0),'stockLocation'=>$c['stockLocation']??'',
        'stockReference'=>$c['stockReference']??'','costStatus'=>$c['costStatus']??'Cost posting pending',
        'localSalesControlBefore'=>$before,'localSalesControlProjected'=>$summary,'criticalException'=>$isCritical,
        'exceptionNote'=>$exceptionNote,'automaticRecognition'=>$automatic,
    ];
    $journal=ls_journal($store,$c,$user,'LOCAL_SALE_RECOGNIZED',$date,$ref,'Local Sale — '.$product.' — '.$party,$lines,$meta);
    $store['journals'][$journal['id']]=$journal;

    $apply=min(ls_balance($store,$entity,'2510',$soda,true),ls_balance($store,$entity,'1220',$soda));
    $advanceJournal=null;
    if($apply>.005){
        $applicationDate=$date;
        foreach($store['journals'] as $prior){
            if(($prior['entity']??'')!==$entity||($prior['status']??'')!=='Posted')continue;
            foreach((array)($prior['lines']??[]) as $line){
                if(($line['account']??'')==='2510'&&ls_line_soda($prior,$line)===$soda)$applicationDate=max($applicationDate,(string)$prior['date']);
            }
        }
        $base=['soda'=>$soda,'party'=>$party,'advanceApplied'=>true];
        $allocationLines=[];
        foreach(lsc_advance_allocations($store,$entity,$soda,$apply) as $allocation)
            $allocationLines[]=ls_line('2510',$allocation['amount'],0,$names,array_merge($base,$allocation['extra']));
        foreach(lsc_receivable_allocations($store,$entity,$soda,$apply) as $allocation)
            $allocationLines[]=ls_line('1220',0,$allocation['amount'],$names,array_merge($base,$allocation['extra']));
        $advanceJournal=ls_journal($store,$c,$user,'LOCAL_SALE_ADVANCE_APPLIED',$applicationDate,$soda,
            'Apply Local Sale advance — '.$soda.' — '.$party,$allocationLines,
            ['soda'=>$soda,'party'=>$party,'saleCandidateId'=>$id,'advanceApplied'=>$apply]);
        $store['journals'][$advanceJournal['id']]=$advanceJournal;
    }

    $status=$isCritical?'Approved / Posted — Critical Control Exception':($automatic?'Automatically Posted':'Approved / Posted');
    $store['localSalesCandidates'][$id]=array_replace($c,[
        'status'=>$status,'journalId'=>$journal['id'],'advanceApplied'=>round($apply,2),'reviewNote'=>$exceptionNote,
        'reviewedAt'=>gmdate('c'),'reviewedBy'=>(string)($user['full_name']??$user['username']??'Accounts'),
    ]);
    if($isCritical){
        $alertId='LSCTRL-'.gmdate('YmdHis').'-'.substr(hash('sha256',$id),0,6);
        $store['alerts'][$alertId]=[
            'id'=>$alertId,'type'=>'LOCAL_SALES_CRITICAL','entity'=>$entity,'date'=>$date,'reference'=>$ref,
            'message'=>'Local Sales ratio is at or above the critical control after posting.',
            'ratioPercent'=>$summary['projectedRatioPercent'],'criticalPercent'=>$summary['criticalPercent'],
            'exceptionNote'=>$exceptionNote,'status'=>'Open','createdAt'=>gmdate('c'),'audience'=>['Accounts','Director','Owner'],
        ];
    }
    return [$journal,$advanceJournal];
}

/** Recognise only the broker terms used by the existing ordinary-sale workflow. */
function ls_with_brokery(array $sale): array {
    if(empty($sale['autoRecognitionRequested'])||!empty($sale['byProductSale']))return $sale;
    $broker=trim((string)($sale['broker']??''));
    if($broker==='')return $sale;
    $profile=tt_broker_profile($broker,(string)$sale['saleDate'],'selling');
    if(!$profile)throw new DomainException('Select an active Selling Broker profile before recognising this sale.');
    $rate=is_array($profile['rate']??null)?$profile['rate']:null;
    if(($rate['basis']??'')==='PER_BAG'&&(float)$sale['bags']<=0)
        throw new DomainException('Enter the number of bags for this Selling Broker.');
    $sale['broker']=(string)$profile['name'];
    $sale['sellingBrokery']=$rate;
    $sale['sellingBrokeryAmount']=tt_brokery_amount($rate,(float)$sale['loadedKg'],(float)$sale['bags']);
    return $sale;
}

function ls_auto_review_reason(array $store,array $sale,string $today,string $financialYearFrom): string {
    $date=(string)$sale['saleDate'];
    if($date>$today||$date<$financialYearFrom)return 'Check the loading date before posting outside the current financial year.';
    if(dt_local_sale_owner($store,$sale['entity'],$sale['sourceKey']))return 'Use the Directors settlement for this dispatch.';
    $buyer=static fn($name)=>strtolower(trim((string)preg_replace('/\s+/u',' ',(string)$name)));
    foreach((array)$store['journals'] as $journal){
        if(($journal['entity']??'')!==$sale['entity']||($journal['status']??'')!=='Posted')continue;
        foreach((array)($journal['lines']??[]) as $line){
            if(!in_array((string)($line['account']??''),['1220','2510'],true)||ls_line_soda($journal,$line)!==$sale['soda'])continue;
            $party=$buyer($line['customer']??$line['counterparty']??$line['party']??$line['subledger']??$journal['meta']['party']??'');
            if($party===''||$party!==$buyer($sale['party']))return 'Verify the existing buyer balances for this Soda.';
        }
    }
    return '';
}

/** Recheck the committed load while the same book lock as Accounts approval is held. */
function ls_auto_recognize(array $sourceIds,array $user): array {
    if(!$sourceIds||(!tt_user_can_module_action($user,'Mill','local','Create')&&!tt_user_can_module_action($user,'Mill','local','Edit')))return [];
    $handle=@fopen(TT_DATA_DIR.'/accounts.json','r+b');
    if(!$handle)throw new RuntimeException('Accounts storage unavailable.');
    try{
        if(!flock($handle,LOCK_EX|LOCK_NB))throw new RuntimeException('Accounts is busy.');
        $raw=stream_get_contents($handle);
        $store=tt_accounts_source_decode((string)$raw,['journals'=>[],'localSalesCandidates'=>[],'alerts'=>[]]);
        $values=lsc_values();
        $rows=lsc_candidates($values,$store);
        $policy=ls_posting_config('local_sales_policy_v1.json');
        $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d');
        $results=[];$changed=false;
        foreach($rows as $sale){
            if(empty($sale['autoRecognitionRequested'])||!in_array((string)$sale['sourceId'],$sourceIds,true)
                ||(!lss_allowed($user,$sale,$store,$values,'Create')&&!lss_allowed($user,$sale,$store,$values,'Edit')))continue;
            $key=(string)$sale['sourceLoadId'];
            if(!empty($sale['journalId'])){
                $existing=$store['journals'][$sale['journalId']]??[];
                $results[$key]=($existing['status']??'')==='Posted'&&empty($existing['reversedByPostId'])?'Posted':'Accounts review required';
                continue;
            }
            if(($sale['status']??'')!=='Pending Accounts Approval'||!empty($sale['reviewHold'])){
                $results[$key]='Accounts review required';continue;
            }
            $before=ls_summary($store,$today,$policy);
            $projected=ls_summary($store,$today,$policy,(float)$sale['amount']);
            if(ls_is_critical($projected['projectedRatioPercent'],(float)$projected['criticalPercent'])
                ||ls_auto_review_reason($store,$sale,$today,(string)$before['financialYearFrom'])!==''){
                $results[$key]='Accounts review required';continue;
            }
            try{
                $sale=ls_with_brokery($sale);
                $updated=$store;
                ls_post_sale($updated,$sale,$user,$before,$projected,false,'',true);
                $store=$updated;$changed=true;$results[$key]='Posted';
            }catch(DomainException $error){
                $results[$key]='Accounts review required';
            }
        }
        if($changed){
            $store['revision']=(int)($store['revision']??0)+1;
            $encoded=json_encode($store,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            rewind($handle);
            if(fwrite($handle,$encoded)!==strlen($encoded)||!ftruncate($handle,strlen($encoded))||!fflush($handle)){
                rewind($handle);fwrite($handle,(string)$raw);ftruncate($handle,strlen((string)$raw));fflush($handle);
                throw new RuntimeException('Accounts storage could not be written.');
            }
        }
        return $results;
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}
