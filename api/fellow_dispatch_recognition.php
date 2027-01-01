<?php
declare(strict_types=1);

require_once __DIR__.'/directors_trading_core.php';
require_once __DIR__.'/bank_entries_core.php';
require_once __DIR__.'/accounts_source_store.php';

/** Only a new committed truck identity, not an edit or print, triggers recognition. */
function fd_new_dispatch_ids(string $before,string $after):array {
    $old=[];foreach(json_decode($before?:'[]',true,512,JSON_THROW_ON_ERROR) as $r)foreach((array)($r['containers']??[]) as $l){
        $id=(string)($l['id']??$l['bridgeId']??$l['c']??$l['container']??'');
        $old[(string)($r['entity']??$r['accountEntity']??'').'|'.(string)($r['ref']??'').'|'.$id]=true;
    }
    $out=[];foreach(json_decode($after?:'[]',true,512,JSON_THROW_ON_ERROR) as $r){
        if(empty($r['exporterDealId'])||empty($r['ref']))continue;
        foreach((array)($r['containers']??[]) as $l){
            $id=(string)($l['id']??$l['bridgeId']??$l['c']??$l['container']??'');
            $key=(string)($r['entity']??$r['accountEntity']??'').'|'.$r['ref'].'|'.$id;
            if($id!==''&&!isset($old[$key]))$out[(string)$r['exporterDealId']][]=['parent'=>$r,'loadingId'=>$r['ref'].'|'.$id];
        }
    }
    return $out;
}

/** Operational save is already durable; finance failures must not retry physical loading. */
function fd_auto_recognize(string $before,string $after,array $user):array {
    $affected=fd_new_dispatch_ids($before,$after);
    if(!$affected||(!tt_user_can_module_action($user,'Mill','local','Create')&&!tt_user_can_module_action($user,'Mill','local','Edit')))return [];
    $h=@fopen(TT_DATA_DIR.'/accounts.json','r+b');if(!$h)throw new RuntimeException('Accounts storage unavailable.');
    try{
        if(!flock($h,LOCK_EX|LOCK_NB))throw new RuntimeException('Accounts is busy.');
        $raw=(string)stream_get_contents($h);$s=tt_accounts_source_decode($raw,['journals'=>[],'exporterDeals'=>[]]);
        $native=dt_read_native_sales();$today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d');$results=[];$changed=false;
        require_once __DIR__.'/local_sales_summary_core.php';$policy=json_decode((string)file_get_contents(__DIR__.'/../accounts/local_sales_policy_v1.json'),true,512,JSON_THROW_ON_ERROR);
        $year=ls_summary($s,$today,$policy)['financialYearFrom'];
        foreach($affected as $dealId=>$added){
            $deal=$s['exporterDeals'][$dealId]??null;
            if(!$deal||($deal['arrangement']??'')!=='EX_MILL'||($deal['direction']??'')!=='SALE'||($deal['currency']??'')!=='PKR'||($deal['status']??'')==='Deleted'||!tt_user_business_entity($user,$deal['entity']))continue;
            // This hook is justified only by a newly saved truck in the user's permitted mill.
            $addedIds=[];foreach($added as $item)if(dt_native_parent_matches($deal,$item['parent'])&&os_location($user,(string)($item['parent']['millName']??$item['parent']['mill']??'')))$addedIds[]=$item['loadingId'];
            if(!$addedIds)continue;
            try{
                $w=dt_local_working($s,$deal,$today,$native);$committed=false;
                foreach($w['ownDispatch']['loads'] as $load)if(in_array($load['id'],$addedIds,true)&&$load['date']>=$year)$committed=true;
                if(!$committed)throw new DomainException('Dispatch is outside the current financial year or unavailable.');
                // Do not retrospectively recognize unbooked prior-year deliveries.
                $postedIds=[];foreach((array)($deal['settlementPosts']??[]) as $p){$j=$s['journals'][$p['postId']]??[];if(($j['status']??'')==='Posted'&&empty($j['reversedByPostId']))foreach((array)($p['working']['rows']??[]) as $row)$postedIds[$row['loadingId']]=true;}
                foreach($w['ownDispatch']['loads'] as $load)if($load['date']<$year&&!isset($postedIds[$load['id']]))throw new DomainException('Review earlier-year dispatch separately.');
                $next=$s;$d=$deal;
                $r=dt_recognize_local_dispatch($next,$d,$native,$user,$today);
                if(empty($r['alreadyPosted'])){
                    $d['version']=(int)($d['version']??0)+1;
                    $d['history'][]=['action'=>'recognize_local_dispatch','reason'=>'Saved mill dispatch','postId'=>$r['postId'],'by'=>$user['full_name']??$user['username'],'at'=>gmdate('c')];
                    $next['exporterDeals'][$dealId]=$d;$s=$next;$changed=true;
                }
                $results[$dealId]='Posted';
            }catch(DomainException){$results[$dealId]='Accounts review required';}
        }
        if($changed){
            $s['revision']=(int)($s['revision']??0)+1;$encoded=json_encode($s,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            rewind($h);if(fwrite($h,$encoded)!==strlen($encoded)||!ftruncate($h,strlen($encoded))||!fflush($h)){rewind($h);fwrite($h,$raw);ftruncate($h,strlen($raw));fflush($h);throw new RuntimeException('Accounts storage could not be written.');}
        }
        return $results;
    }finally{flock($h,LOCK_UN);fclose($h);}
}
