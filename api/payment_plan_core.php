<?php
declare(strict_types=1);

require_once __DIR__.'/payment_plan_fellow_core.php';

function pl_key(array $r):string{return (string)$r['billId'].'|'.(string)$r['sourceKey'];}
function pl_group(array $bill):string{foreach(['broker','relationshipName','vendor','supplier','party'] as $key){$name=trim((string)($bill[$key]??''));if($name!=='')return $name;}return '';}
/** Display both business identities; creditor identity stays on each original allocation. */
function pl_identity(array $s,array $bill):array{
 $broker=trim((string)($bill['broker']??''));$supplier=trim((string)($bill['supplier']??''));
 if($supplier===''&&($bill['relationshipType']??'')==='SUPPLIER')$supplier=trim((string)($bill['relationshipName']??''));
 if($supplier==='')foreach((array)($bill['receiptAllocations']??[]) as $a)if(($a['component']??'')==='COMMODITY'&&!empty($a['payee'])&&strcasecmp((string)$a['payee'],$broker)!==0){$supplier=trim((string)$a['payee']);break;}
 return ['supplierName'=>$supplier,'brokerName'=>$broker,'partyLabel'=>implode(' / ',array_unique(array_filter([$supplier,$broker])))];
}
function pl_enrich(array $s,array $rows):array{
 foreach($rows as &$r){$bill=$s['commodityBills'][$r['billId']]??$s['brokerageBills'][$r['billId']]??[];$r=array_merge($r,pl_identity($s,$bill));$r['payee']=$r['broker']??'';}unset($r);return $rows;
}
function pl_live_journal(array $s,string $id):bool{
 $j=$s['journals'][$id]??null;if(!is_array($j)||($j['status']??'')!=='Posted'||!empty($j['reversalOf']))return false;
 foreach((array)($s['journals']??[]) as $r)if(is_array($r)&&($r['reversalOf']??'')===$id)return false;return true;
}
/** Adapt standalone brokerage without changing its original liability or bill identity. */
function pl_broker_bill(array $s,string $entity,string $id):?array{
 $b=$s['brokerageBills'][$id]??null;if(!is_array($b)||($b['entity']??'')!==$entity||in_array($b['status']??'Posted',['Cancelled','Deleted','Reversed'],true))return null;
 $net=round((float)($b['acceptedBrokerage']??$b['grossBrokerage']??0)-(float)($b['whtAmount']??0),2);$legacy=0.0;
 foreach((array)($s['brokeragePayments']??[]) as $p)if(is_array($p)&&empty($p['settlementId'])&&($p['entity']??'')===$entity&&($p['brokerageSourceId']??'')==='SEPARATE|'.$id&&in_array($p['status']??'Posted',['Posted','Approved / Posted','Approved'],true))$legacy+=(float)($p['amount']??0);
 return ['id'=>$id,'entity'=>$entity,'broker'=>$b['broker']??'','billNo'=>$b['billNo']??$id,'billDate'=>$b['billDate']??'','journalId'=>$b['journalId']??'','category'=>'BROKERAGE','payableAccount'=>'2120','supplierPayableTotal'=>$net,'receiptAllocations'=>[['sourceKey'=>'BROKERAGE|'.$id,'payee'=>$b['broker']??'','supplierPayableShare'=>max(0,round($net-$legacy,2)),'dueDate'=>$b['dueDate']??$b['billDate']??'','truck'=>$b['truck']??'','pohanch'=>$b['pohanch']??'']]];
}
function pl_raw_rows(array $s,string $e,string $mode):array{
 $rows=[];
 if($mode==='PARTY'){
  foreach(pp_rows($s,$e) as $r){if(!isset($s['commodityBills'][$r['billId']]))continue;$b=$s['commodityBills'][$r['billId']];if(in_array($b['status']??'Posted',['Cancelled','Deleted','Reversed','Draft'],true))continue;$r['group']=isset($b['settlementMode'])?trim((string)$r['broker']):(pl_group($b)?:trim((string)$r['broker']));$r['postId']=$b['journalId']??(array_slice((array)($b['postingJournalIds']??[]),-1)[0]??$b['postingNumber']??$r['billId']);$r['component']='';foreach((array)($b['receiptAllocations']??[]) as $a)if(($a['sourceKey']??'')===$r['sourceKey']){$r['component']=$a['component']??'';break;}$r['rowKey']=pl_key($r);$rows[]=$r;}
 }else foreach((array)($s['brokerageBills']??[]) as $id=>$b){$b=pl_broker_bill($s,$e,(string)$id);if(!$b)continue;$a=$b['receiptAllocations'][0];$cap=ss_component_capacity($s,$e,$b,$a);if($cap['total']<=.005)continue;$rows[]=['entity'=>$e,'billId'=>$b['id'],'billNo'=>$b['billNo'],'sourceKey'=>$a['sourceKey'],'rowKey'=>$b['id'].'|'.$a['sourceKey'],'group'=>$b['broker'],'broker'=>$b['broker'],'component'=>'BROKERAGE','postId'=>$b['journalId']?:$b['id'],'dueDate'=>$a['dueDate'],'receiptDate'=>$b['billDate'],'truck'=>$a['truck'],'outstanding'=>$cap['total'],'held'=>false];}
 $rows=pl_enrich($s,$rows);usort($rows,static fn($a,$b)=>strcmp((string)$a['dueDate'],(string)$b['dueDate'])?:strcmp((string)($a['receiptDate']??''),(string)($b['receiptDate']??''))?:strcmp(pl_key($a),pl_key($b)));return $rows;
}
function pl_prepare(array $s,string $e,array $raw,float $discount=0.0):array{
 $parts=[];$total=0.0;$net=0.0;$wht=0.0;$debits=[];$rows=[];$used=[];
 foreach($raw as $r){$k=pl_key($r);if(isset($used[$k]))throw new DomainException('A truck allocation was repeated.');$used[$k]=true;$p=ss_prepare_allocations($s,$e,[$r]);$total+=$p['total'];$net+=$p['netPayment'];$wht+=$p['withholding'];foreach($p['debits'] as $a=>$v)$debits[$a]=round(($debits[$a]??0)+$v,2);$rows=array_merge($rows,$p['rows']);}
 if(!$rows)throw new DomainException('Select an outstanding bill.');if(!is_finite($discount)||$discount<0||$discount>=$total)throw new DomainException('Discount must be below the selected settlement amount.');$left=round($discount,2);for($i=count($rows)-1;$i>=0;$i--){$part=min($left,$rows[$i]['amount']);$oldWht=$rows[$i]['brokerageWht'];$newWht=round($oldWht*(1-$part/$rows[$i]['amount']),2);$rows[$i]['brokerageWht']=$newWht;$rows[$i]['discountAmount']=$part;$rows[$i]['paidAmount']=round($rows[$i]['amount']-$part-$newWht,2);$wht=round($wht-$oldWht+$newWht,2);$left=round($left-$part,2);}$net=round($total-$wht-$discount,2);return ['rows'=>pl_enrich($s,$rows),'total'=>round($total,2),'netPayment'=>round($net,2),'withholding'=>round($wht,2),'debits'=>$debits];
}
/** Allocate the entered cash oldest first; a concession requires an explicit tick. */
function pl_payment_difference(array $s,string $e,array $raw,float $cash,bool $applyDiscount,bool $allowAutoDiscount=true):array{
 $full=pl_prepare($s,$e,$raw);$cash=round($cash,2);
 if($cash>$full['netPayment']+.005)throw new DomainException('Payment exceeds selected bills after withholding. Record an advance separately.');
 if(abs($cash-$full['netPayment'])<=.005)return ['prepared'=>$full,'discount'=>0.0];
 $automatic=$allowAutoDiscount&&$cash>0&&round($full['netPayment']-$cash,2)>0&&round($full['netPayment']-$cash,2)<100;
 if($applyDiscount||$automatic){
  $lo=0;$hi=(int)round($full['total']*100)-1;$wanted=(int)round($cash*100);$found=null;
  while($lo<=$hi){$mid=intdiv($lo+$hi,2);$p=pl_prepare($s,$e,$raw,$mid/100);$net=(int)round($p['netPayment']*100);if($net===$wanted){$found=['prepared'=>$p,'discount'=>$mid/100];$hi=$mid-1;}elseif($net>$wanted)$lo=$mid+1;else $hi=$mid-1;}
  if($found===null&&$applyDiscount)throw new DomainException('Payment and discount do not balance after withholding. Review the entered payment.');if($found!==null&&($applyDiscount||$found['discount']<100))return $found;
 }
 $left=(int)round($cash*100);$partial=[];
 foreach($raw as $r){if($left<=0)break;$whole=pl_prepare($s,$e,[$r]);$net=(int)round($whole['netPayment']*100);if($net<=$left){$partial[]=$r;$left-=$net;continue;}
  $lo=1;$hi=(int)round($r['amount']*100);$best=null;
  while($lo<=$hi){$mid=intdiv($lo+$hi,2);$part=$r;$part['amount']=$mid/100;$p=pl_prepare($s,$e,[$part]);$value=(int)round($p['netPayment']*100);if($value<=$left){$best=[$part,$value];$lo=$mid+1;}else $hi=$mid-1;}
  if(!$best||$best[1]!==$left)throw new DomainException('Partial payment cannot balance after withholding. Review the entered payment.');$partial[]=$best[0];$left=0;
 }
 if($left!==0||!$partial)throw new DomainException('Enter a positive payment for the selected bills.');return ['prepared'=>pl_prepare($s,$e,$partial),'discount'=>0.0];
}
/** JV payable debits have already moved the ledger. Link them once, oldest first, without another journal. */
function pl_link_round_journals(array &$s,string $e):void{
 foreach((array)($s['supplierSettlements']??[]) as $id=>$set)if(($set['type']??'')==='Round JV Allocation'&&($set['entity']??'')===$e&&!pl_live_journal($s,(string)$set['journalId']))$s['supplierSettlements'][$id]['status']='Reversed';
 $journals=(array)($s['journals']??[]);uasort($journals,static fn($a,$b)=>strcmp((string)($a['date']??''),(string)($b['date']??'')));
 foreach($journals as $jid=>$j){if(($j['entity']??'')!==$e||!in_array($j['meta']['originalSourceType']??$j['sourceType']??'',['JV','SUPPLIER_PAYMENT'],true)||!empty($j['meta']['settlementId'])||!pl_live_journal($s,(string)$jid))continue;
  foreach((array)($j['lines']??[]) as $i=>$line){$account=(string)($line['account']??'');$amount=round((float)($line['debit']??0)-(float)($line['credit']??0),2);$party=trim((string)($line['counterparty']??$line['subledger']??$line['party']??$j['meta']['broker']??$j['meta']['supplier']??''));if(!in_array($account,['2110','2120'],true)||$amount<=.005||$party==='')continue;
   $id='ROUND|'.$jid.'|'.$i;$prior=$s['supplierSettlements'][$id]??[];$applied=($prior['status']??'')==='Posted'?round((float)($prior['amount']??0),2):0.0;$left=round($amount-$applied,2);if($left<=.005)continue;$alloc=[];
   $modes=$account==='2110'?['PARTY']:['PARTY','BROKER'];foreach($modes as $mode)foreach(pl_raw_rows($s,$e,$mode) as $r){if($left<=.005)break;$matches=strcasecmp($party,(string)$r['broker'])===0;if(!$matches||!empty($r['held'])||($account==='2110'&&$r['component']==='BROKERAGE')||($account==='2120'&&$r['component']!=='BROKERAGE'))continue;$part=min($left,(float)$r['outstanding']);$p=pl_prepare($s,$e,[['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$part]]);$alloc=array_merge($alloc,$p['rows']);$left=round($left-$part,2);}
   if($alloc){$creditParties=[];foreach((array)($j['lines']??[]) as $credit)if((float)($credit['credit']??0)>0)$creditParties[]=trim((string)($credit['counterparty']??$credit['subledger']??$credit['party']??$credit['accountName']??$credit['account']??''));$s['supplierSettlements'][$id]=['id'=>$id,'entity'=>$e,'date'=>$j['date'],'type'=>'Round JV Allocation','broker'=>$party,'amount'=>round($applied+array_sum(array_column($alloc,'amount')),2),'netPayment'=>round($applied+array_sum(array_column($alloc,'amount')),2),'journalId'=>$jid,'status'=>'Posted','payer'=>implode(' / ',array_unique($creditParties)),'allocations'=>array_merge((array)($prior['allocations']??[]),$alloc),'createdAt'=>$j['createdAt']??gmdate('c')];}
  }
 }
}
function pl_bank_rows(array $s,string $e):array{
 $rows=array_values(array_filter(ba_payload($s,$e)['accounts'],static fn($b)=>!empty($b['settings']['active'])&&$b['currency']==='PKR'));$pending=[];
 foreach((array)($s['supplierSettlements']??[]) as $p)if(($p['entity']??'')===$e&&($p['chequeStatus']??'')==='Issued'&&($p['status']??'')==='Posted')$pending[$p['bankAccountId']]=round(($pending[$p['bankAccountId']]??0)+(float)$p['netPayment'],2);
 foreach($rows as &$b){$b['pendingCheques']=$pending[$b['id']]??0.0;$b['availableBalance']=round((float)$b['availableBalance']-$b['pendingCheques'],2);}unset($b);$cash=ba_payload($s,$e)['cash'];if(!empty($cash['settings']['active'])&&(!isset($cash['settings']['allowPayments'])||$cash['settings']['allowPayments']))$rows[]=$cash+['bankName'=>'Petty Cash','accountNumber'=>'','iban'=>'','isCash'=>true,'availableBalance'=>max(0,(float)$cash['bookBalance']),'pendingCheques'=>0];return $rows;
}
function pl_funds(array $s,string $e,array $ids):float{
 $all=[];foreach(pl_bank_rows($s,$e) as $b)$all[$b['id']]=$b;$sum=0.0;if(count($ids)!==count(array_unique($ids))||count($ids)>20)throw new DomainException('Select each bank only once.');
 foreach($ids as $id){if(!is_string($id)||!isset($all[$id]))throw new DomainException('A selected bank is inactive, foreign currency or belongs to another company.');$sum+=max(0,(float)$all[$id]['availableBalance']);}return round($sum,2);
}
function pl_allocations(array $s,string $e,string $mode,array $keys,string $group='',?float $amount=null):array{
 $keys=array_values(array_unique(array_map('strval',$keys)));if(!$keys||count($keys)>1000)throw new DomainException('Select one or more truck bills.');$map=[];foreach(pl_raw_rows($s,$e,$mode) as $r)$map[$r['rowKey']]=$r;$out=[];$left=$amount;
 foreach($keys as $key){$r=$map[$key]??null;if(!$r||!empty($r['held'])||($group!==''&&$r['group']!==$group))throw new DomainException('A selected payable changed, is held or belongs to another party. Reopen the plan.');if($left!==null&&$left<=.005)break;$use=$left===null?(float)$r['outstanding']:min($left,(float)$r['outstanding']);if($use>.005)$out[]=['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>round($use,2)];if($left!==null)$left=round($left-$use,2);}
 if($left!==null&&$left>.005)throw new DomainException('Payment exceeds the selected outstanding bills.');return $out;
}
function pl_debit_lines(array $p,array $catalog):array{
 $lines=[];foreach($p['rows'] as $a){$extra=['counterparty'=>$a['broker'],'subledger'=>$a['broker'],'billId'=>$a['billId'],'sourceKey'=>$a['sourceKey']];if($a['commodityAmount']>0)$lines[]=ss_line('2110',$a['commodityAmount'],0,$catalog,$extra);if($a['brokerageAmount']>0)$lines[]=ss_line('2120',$a['brokerageAmount'],0,$catalog,$extra);if(($a['logisticsAmount']??0)>0)$lines[]=ss_line((string)$a['payableAccount'],$a['logisticsAmount'],0,$catalog,$extra);}return $lines;
}
function pl_native_register(array &$s,array $set):void{
 foreach($set['allocations'] as $a){$category=$a['category']??'';if(!in_array($category,['BAGS','OTHER'],true))continue;$collection=$category==='BAGS'?'bagSupplierPayments':'otherSupplierPayments';$id=ss_next_id((array)($s[$collection]??[]),$category==='BAGS'?'BAGPAY':'OSPAY');$s[$collection][$id]=['id'=>$id,'entity'=>$set['entity'],$category==='BAGS'?'billId':'purchaseId'=>$a['billId'],'supplier'=>$set['broker'],'date'=>$set['date'],'amount'=>$a['amount'],'reference'=>$set['id'],'journalId'=>$set['journalId'],'settlementId'=>$set['id'],'method'=>$set['type'],'status'=>'Posted'];}
}
function pl_actor(array $u):string{return (string)($u['full_name']??$u['username']??'Accounts');}
function pl_audit(array &$s,array $u,string $action,array $details):void{$s['workflowAudit'][]=['at'=>gmdate('c'),'action'=>$action,'by'=>pl_actor($u),'userId'=>$u['id']??0,'details'=>$details];}
function pl_apply_advances(array &$s,array $u,string $e,string $mode,array $keys,string $group,string $date,bool $byPayee=false,bool $projection=false):array{
 $applied=[];$adv=(array)($s['supplierAdvances']??[]);uasort($adv,static fn($a,$b)=>strcmp((string)($a['date']??''),(string)($b['date']??'')));
 foreach($adv as $aid=>$a){if(($a['entity']??'')!==$e||in_array($a['status']??'',['Cancelled','Reversed'],true))continue;$available=round((float)($a['amount']??0)-(float)($a['allocatedAmount']??0),2);if($available<=.005)continue;$eligible=[];
  foreach(pl_raw_rows($s,$e,$mode) as $r)if(in_array($r['rowKey'],$keys,true)&&($byPayee?$r['broker']:$r['group'])===$group&&!$r['held']&&(strcasecmp((string)$a['supplier'],(string)$r['broker'])===0||(($a['allocationScope']??'')==='COMMODITY_GROUP'&&$mode==='PARTY'&&strcasecmp((string)$a['supplier'],(string)($byPayee?$r['broker']:$r['group']))===0))&&(empty($a['soda'])||($r['soda']??'')===$a['soda']))$eligible[]=$r;
  $alloc=[];$left=$available;foreach($eligible as $r){if($left<=.005)break;$use=min($left,(float)$r['outstanding']);$alloc[]=['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$use];$left=round($left-$use,2);}if(!$alloc)continue;$p=pl_prepare($s,$e,$alloc);$names=ss_catalog();$lines=pl_debit_lines($p,$names);$lines[]=ss_line('1250',0,$p['total'],$names,['counterparty'=>$a['supplier']]);$id=ss_next_id((array)($s['supplierSettlements']??[]),'SAAP');$j=$projection?['id'=>'PREVIEW-ADVANCE|'.$id]:ss_post_journal($s,$u,$e,$date,'SUPPLIER_ADVANCE_APPLIED',$id,'Round advance through '.($a['payer']??$a['bankName']??$a['payerRelationship']??'').' allocated to '.$group,$lines,['settlementId'=>$id,'advanceId'=>$aid,'allocations'=>$p['rows']]);
  $s['supplierSettlements'][$id]=['id'=>$id,'entity'=>$e,'date'=>$date,'type'=>'Supplier Advance Applied','broker'=>$group,'amount'=>$p['total'],'netPayment'=>0.0,'advanceId'=>$aid,'payer'=>$a['payer']??$a['bankName']??$a['payerRelationship']??'','journalId'=>$j['id'],'status'=>'Posted','allocations'=>$p['rows'],'createdAt'=>gmdate('c')];$s['supplierAdvances'][$aid]['allocatedAmount']=round((float)($a['allocatedAmount']??0)+$p['total'],2);$s['supplierAdvances'][$aid]['availableAmount']=round($available-$p['total'],2);$s['supplierAdvances'][$aid]['status']=$available-$p['total']>.005?'Partly Applied':'Fully Applied';$applied[]=$id;pl_native_register($s,$s['supplierSettlements'][$id]);
 }return $applied;
}
function pl_reverse(array &$s,array $u,string $e,string $sid,string $date,string $reason):void{
 $set=$s['supplierSettlements'][$sid]??null;if(!$set||($set['entity']??'')!==$e||($set['status']??'')!=='Posted'||($set['type']??'')==='Round JV Allocation')throw new DomainException('This payment cannot be corrected here. Correct a round JV from its original voucher.');
 if($reason==='')throw new DomainException('A correction reason is required.');$j=$s['journals'][$set['journalId']]??null;if(!$j||!pl_live_journal($s,(string)$set['journalId']))throw new DomainException('Payment was already reversed or changed.');if($date<(string)$j['date'])throw new DomainException('Correction cannot predate the payment.');
 $unallocated=(string)($set['unallocatedAdvanceId']??'');if($unallocated!==''&&(float)($s['supplierAdvances'][$unallocated]['allocatedAmount']??0)>.005)throw new DomainException('Correct the later advance allocations before reversing this on-account payment.');if($unallocated!=='')$s['supplierAdvances'][$unallocated]['status']='Cancelled';$ids=[$set['journalId']];if(!empty($set['clearanceJournalId']))$ids[]=$set['clearanceJournalId'];foreach($ids as $jid){$old=$s['journals'][$jid];$reversed=ss_cheque_reversal_lines($old);foreach($reversed as &$line)foreach([['bankDebit','bankCredit'],['nativeDebit','nativeCredit']] as [$dr,$cr])if(array_key_exists($dr,$line)||array_key_exists($cr,$line)){$value=$line[$dr]??0;$line[$dr]=$line[$cr]??0;$line[$cr]=$value;}unset($line);$rev=ss_post_journal($s,$u,$e,$date,'SUPPLIER_PAYMENT_REVERSAL',$jid,'Payment correction — '.$reason,$reversed,['reversalOf'=>$jid,'settlementId'=>$sid,'reason'=>$reason]);$s['journals'][$jid]['meta']['reversedByPostId']=$rev['id'];}
 $s['supplierSettlements'][$sid]['status']='Reversed';$s['supplierSettlements'][$sid]['correctionReason']=$reason;
 if(!empty($set['advanceId'])){$aid=$set['advanceId'];$s['supplierAdvances'][$aid]['allocatedAmount']=max(0,round((float)$s['supplierAdvances'][$aid]['allocatedAmount']-(float)$set['amount'],2));$s['supplierAdvances'][$aid]['availableAmount']=round((float)$s['supplierAdvances'][$aid]['amount']-(float)$s['supplierAdvances'][$aid]['allocatedAmount'],2);$s['supplierAdvances'][$aid]['status']='Available / Unallocated';}
 foreach(['bagSupplierPayments','otherSupplierPayments'] as $collection)foreach((array)($s[$collection]??[]) as $id=>$p)if(($p['settlementId']??'')===$sid){$s[$collection][$id]['status']='Cancelled';$s[$collection][$id]['correctionReason']=$reason;}
 foreach((array)($s['brokeragePayments']??[]) as $id=>$p)if(($p['settlementId']??'')===$sid)$s['brokeragePayments'][$id]['status']='Reversed';pl_audit($s,$u,'PAYMENT_PLAN_CORRECTION',['settlement'=>$set,'reason'=>$reason]);
}
/** Explicit treatment of payment above the selected net dues. Settle the
 * selected bills first, then use the oldest eligible billed dues of the same payee.
 */
function pl_next_due_excess(array &$s,array $u,array &$plan,string $group,string $date,array $keys,array $full,float $surplus):array{
 $entity=$plan['entity'];$mode=$plan['mode'];$byPayee=!empty($plan['groupByPayee']);
 $selectedPayees=array_fill_keys(array_column($full['rows'],'broker'),true);
 if(count($selectedPayees)!==1||isset($selectedPayees['']))throw new DomainException('Select bills for a single actual payee before automatically allocating an excess payment.');
 $candidates=[];$capacity=0.;
 foreach(pl_raw_rows($s,$entity,$mode) as $r){
  if(in_array($r['rowKey'],$keys,true)||$r['held']||($byPayee?$r['broker']:$r['group'])!==$group||!isset($selectedPayees[$r['broker']]))continue;
  $bill=$s['commodityBills'][$r['billId']]??$s['brokerageBills'][$r['billId']]??[];
  if(($bill['billDate']??'')>$date||($r['receiptDate']??'')>$date)continue;
  $raw=['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>(float)$r['outstanding']];
  $net=pl_prepare($s,$entity,[$raw])['netPayment'];if($net<=.005)continue;
  $candidates[]=$raw;$capacity=round($capacity+$net,2);
  if($capacity>=$surplus-.005)break;
  if(count($candidates)>=1000)break;
 }
 if($capacity<$surplus-.005)throw new DomainException('The next eligible billed trucks for this payee have insufficient net dues. Reduce the payment or explicitly carry the excess on account.');
 return pl_payment_difference($s,$entity,$candidates,$surplus,false,false)['prepared'];
}
function pl_post(array &$s,array $u,array &$plan,array $b,bool $preview=false):array{
 $fellowAtDate=null;$fellowCurrent=null;$fellowUsed=[];$fellowByDeal=[];$fellowReceipts=false;
 $onAccount=!empty($plan['onAccount']);if(!empty($plan['deferAdvances'])&&empty($plan['groups'][(string)($b['group']??'')]['settlementId'])){ $advanceKeys=[];$advanceGroup=(string)($b['group']??'');foreach(pl_raw_rows($s,$plan['entity'],$plan['mode']) as $candidate)if(!$candidate['held']&&$candidate['broker']===$advanceGroup&&$candidate['dueDate']<=($plan['throughDate']??'9999-12-31'))$advanceKeys[]=$candidate['rowKey'];$ids=pl_apply_advances($s,$u,$plan['entity'],$plan['mode'],$advanceKeys,$advanceGroup,ss_date((string)($b['date']??'')),!empty($plan['groupByPayee']));$plan['groups'][$advanceGroup]['adjustmentIds']=array_merge($plan['groups'][$advanceGroup]['adjustmentIds']??[],$ids);}$discount=array_key_exists('applyPaymentDifferenceAsDiscount',$b)?0.0:ss_money($b['discountAmount']??0,'Supplier discount',true);$discountReason=trim((string)($b['discountReason']??''));if($discount>0&&($onAccount||strlen($discountReason)<3))throw new DomainException('Select specific bills for a discount and enter the agreed reason.');$e=$plan['entity'];$group=trim((string)($b['group']??''));$saved=$plan['groups'][$group]??null;if(!$saved||!empty($saved['settlementId']))throw new DomainException('Select an unpaid party in this plan.');$date=ss_date((string)($b['date']??''));
 $keys=(array)($b['rowKeys']??$saved['rowKeys']);$allowed=[];foreach(pl_raw_rows($s,$e,$plan['mode']) as $r)if(((!empty($plan['groupByPayee'])?$r['broker']:$r['group'])===$group||($onAccount&&$r['broker']===$group))&&!$r['held']&&(empty($plan['throughDate'])||$r['dueDate']<=$plan['throughDate']))$allowed[]=$r['rowKey'];foreach($keys as $k)if(!in_array($k,$allowed,true))throw new DomainException('A selected truck changed. Review the current dues.');
 $ordered=[];foreach(pl_raw_rows($s,$e,$plan['mode']) as $r)if(in_array($r['rowKey'],$keys,true))$ordered[]=$r['rowKey'];$keys=$ordered;if(!$keys&&!$onAccount)throw new DomainException('Select a truck bill to pay.');$sources=(array)($b['sources']??[]);
 if($onAccount){$left=0.0;foreach($sources as $source)$left+=ss_money($source['amount']??0);$raw=[];foreach(pl_raw_rows($s,$e,'PARTY') as $r){if(!in_array($r['rowKey'],$keys,true)||$left<=.005)continue;$whole=pl_prepare($s,$e,[['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$r['outstanding']]]);$ratio=$whole['netPayment']/$whole['total'];if($ratio<=0)throw new DomainException('Review withholding on this bill before making an on-account payment.');$use=min((float)$r['outstanding'],round($left/$ratio,2));$part=['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$use];$prepared=pl_prepare($s,$e,[$part]);$raw[]=$part;$left=round($left-$prepared['netPayment'],2);}$p=$raw?pl_prepare($s,$e,$raw):['rows'=>[],'total'=>0.0,'netPayment'=>0.0,'withholding'=>0.0,'debits'=>[]];}
 else{$raw=pl_allocations($s,$e,$plan['mode'],$keys,!empty($plan['groupByPayee'])?'':$group);$p=pl_prepare($s,$e,$raw,$discount);}if(!$sources||count($sources)>20)throw new DomainException('Add at least one payment source.');$lines=[];$total=0.0;$sourceRows=[];$cheques=[];$banks=pl_bank_rows($s,$e);$byId=array_column($banks,null,'id');$reserved=[];$catalog=ss_catalog();
 foreach($sources as $source){$amount=ss_money($source['amount']??0);$type=(string)($source['type']??'BANK');$extra=[];$payerAlloc=[];$credit='';$reference=trim((string)($source['reference']??''));$label='';
  if($type==='BANK'&&($source['bankAccountId']??'')==='CASH|'.$e){$bid='CASH|'.$e;if(!in_array($bid,$plan['bankIds'],true)||!isset($byId[$bid]))throw new DomainException('Select enabled company petty cash.');$reserved[$bid]=round(($reserved[$bid]??0)+$amount,2);if($reserved[$bid]>(float)$byId[$bid]['availableBalance']+.005)throw new DomainException('Petty cash funds are insufficient.');$credit='1120';$extra=['cashAccountId'=>$bid,'paymentAccountId'=>$bid];$method='DIRECT';$label='Petty Cash';}
  elseif($type==='BANK'){$bid=(string)($source['bankAccountId']??'');if(!in_array($bid,$plan['bankIds'],true)||!isset($byId[$bid]))throw new DomainException('Choose a selected, active bank from this company.');$bank=$byId[$bid];$method=(string)($source['method']??'CHEQUE');if(!in_array($method,['CHEQUE','ONLINE_BANKING'],true))throw new DomainException('Choose Cheque or Online Banking.');if($method==='CHEQUE'&&$reference==='')throw new DomainException('Enter the cheque number.');if($method==='CHEQUE'){$ck=$bid.'|'.strtoupper($reference);if(isset($cheques[$ck]))throw new DomainException('Combine amounts for the same cheque into one payment source.');$cheques[$ck]=true;}$reserved[$bid]=round(($reserved[$bid]??0)+$amount,2);if($reserved[$bid]>(float)$bank['availableBalance']+.005)throw new DomainException('Selected bank funds changed or are insufficient. Review the plan.');if($method==='CHEQUE')foreach((array)$s['journals'] as $j)if(($j['entity']??'')===$e)foreach((array)($j['lines']??[]) as $l)if(($l['bankAccountId']??'')===$bid&&strcasecmp((string)($l['chequeNo']??$j['meta']['chequeNo']??''),$reference)===0&&$reference!==''&&pl_live_journal($s,(string)($j['id']??'')))throw new DomainException('This cheque number has already been used on this bank.');$credit='1110';$extra=['bankAccountId'=>$bid,'bankName'=>$bank['bankName'],'bankAccountTitle'=>$bank['accountTitle'],'currency'=>'PKR','bankCredit'=>$amount,'bankDebit'=>0.0,'bankPaymentMethod'=>$method,'chequeNo'=>$method==='CHEQUE'?$reference:'','chequeDate'=>$method==='CHEQUE'?ss_date((string)($source['chequeDate']??$date)):'','bankPaymentDate'=>$method==='ONLINE_BANKING'?ss_date((string)($source['bankPaymentDate']??$date)):'','bankReference'=>$reference];$label=$bank['bankName'].' · '.substr(preg_replace('/\W/','',$bank['accountNumber']?:$bank['iban']),-6);}
  elseif($type==='THIRD_PARTY'&&($source['relationship']??'')==='FELLOW_EXPORTER_RECEIVABLE'){
   if($onAccount)throw new DomainException('Select outstanding supplier or broker bills for a fellow exporter payment.');
   $method=(string)($source['method']??'');
   if(!in_array($method,['CHEQUE','ONLINE_BANKING','DIRECT'],true)||$reference===''||strlen($reference)>180)throw new DomainException('Enter the third-party payment method and reference.');
   $key=(string)($source['fellowReceivableId']??'');
   $fellowAtDate??=pl_fellow_receivables($s,$e,$date);
   $fellowCurrent??=pl_fellow_receivables($s,$e);
   $receivable=$fellowAtDate[$key]??null;
   if(!$receivable||!isset($fellowCurrent[$key]))throw new DomainException('Select a posted fellow exporter dispatch or SODA with an available balance.');
   $available=min($receivable['available'],$fellowCurrent[$key]['available']);
   $fellowUsed[$key]=round(($fellowUsed[$key]??0)+$amount,2);
   if($fellowUsed[$key]>$available+.005)throw new DomainException('Fellow exporter payment exceeds the available posted balance of PKR '.number_format($available,2).'.');
   $dealId=$receivable['dealId'];
   $fellowByDeal[$dealId]=round(($fellowByDeal[$dealId]??0)+$amount,2);
   if($fellowByDeal[$dealId]>min($receivable['agreementBalance'],$fellowCurrent[$key]['agreementBalance'])+.005)throw new DomainException('Payments exceed the available fellow exporter agreement balance.');
   $credit='1230';$fellowReceipts=true;
   $label=implode(' · ',array_filter([$receivable['payer'],$receivable['brand'],$receivable['agreement'],$receivable['invoice']!==$receivable['agreement']?$receivable['invoice']:'']));
   $source=array_intersect_key($source,array_flip(['type','relationship','fellowReceivableId','method','reference','chequeDate','bankPaymentDate']));
   $source+=['payer'=>$receivable['payer'],'payerAccount'=>$credit,'brand'=>$receivable['brand'],'agreement'=>$receivable['agreement'],'invoice'=>$receivable['invoice']];
   $instrumentDate=$date;
   $dateField=['CHEQUE'=>'chequeDate','ONLINE_BANKING'=>'bankPaymentDate'][$method]??null;
   if($dateField!==null)$instrumentDate=ss_date((string)(($source[$dateField]??'')?:$date));
   unset($source['chequeDate'],$source['bankPaymentDate']);
   if($dateField!==null)$source[$dateField]=$instrumentDate;
   $extra=['counterparty'=>$receivable['payer'],'subledger'=>$receivable['payer'],'partyId'=>$receivable['partyId'],
           'exporterDealId'=>$receivable['dealId'],'fellowReceivableInvoice'=>$receivable['invoice'],
           'invoiceRef'=>$receivable['invoice'],'agreementReference'=>$receivable['agreement'],'brand'=>$receivable['brand'],
           'payerRelationship'=>'FELLOW_EXPORTER_RECEIVABLE','thirdPartyReference'=>$reference,'thirdPartyMethod'=>$method,'thirdPartyDate'=>$instrumentDate];
  }
  elseif($type==='THIRD_PARTY'){$method=(string)($source['method']??'DIRECT');if(!in_array($method,['DIRECT','CHEQUE','ONLINE_BANKING'],true)||($method==='CHEQUE'&&$reference===''))throw new DomainException('Select direct payment, online banking, or enter the third-party cheque reference.');$payer=trim((string)($source['payer']??''));$rel=(string)($source['relationship']??'');if($payer===''||!in_array($rel,['CUSTOMER_RECEIVABLE','CUSTOMER_ADVANCE','OTHER_THIRD_PARTY','FAMILY_STAFF'],true))throw new DomainException('Enter the third-party payer and relationship.');$credit=ss_advance_credit_account($rel,$payer);
   if(($source['payerAccount']??'')==='AUTO'){$matches=array_values(array_filter(pl_payer_accounts($s,$e,$date),static fn($r)=>pl_payer_key($r['name'])===pl_payer_key($payer)));$net=array_sum(array_column($matches,'balance'));$pk='PAYER|'.pl_payer_key($payer);$reserved[$pk]=round(($reserved[$pk]??0)+$amount,2);if($rel!=='CUSTOMER_RECEIVABLE'||!$matches||$reserved[$pk]>$net+.005)throw new DomainException('The payment exceeds this payer total receivable on the payment date. Available PKR '.number_format(max(0,$net),2).'.');$left=$amount;foreach($matches as $r){$ak=$r['id'];$available=max(0,$r['balance']-($reserved[$ak]??0));$use=min($available,$left);if($use>.005){$payerAlloc[]=['account'=>$r['account'],'amount'=>$use];$reserved[$ak]=round(($reserved[$ak]??0)+$use,2);$left=round($left-$use,2);}if($left<=.005)break;}if($left>.005)throw new DomainException('Payer receivable was already used by another source in this payment.');$payer=$matches[0]['name'];$credit=$matches[0]['account'];}
   elseif(!empty($source['payerAccount'])){$account=(string)$source['payerAccount'];$match=null;foreach(pl_payer_accounts($s,$e,$date) as $r)if($r['account']===$account&&pl_payer_key($r['name'])===pl_payer_key($payer)){$match=$r;break;}if(!$match||$rel!=='CUSTOMER_RECEIVABLE')throw new DomainException('Choose a receivable account belonging to this payer and company.');$pk=$match['id'];$reserved[$pk]=round(($reserved[$pk]??0)+$amount,2);if($reserved[$pk]>$match['balance']+.005)throw new DomainException('The payment exceeds this payer receivable on the payment date. Available PKR '.number_format(max(0,$match['balance']),2).'.');$credit=$account;$payer=$match['name'];}
   elseif(!empty($source['payerSelected'])&&!in_array($payer,pl_all_payer_parties($s,$e),true))throw new DomainException('Choose a saved payer party.');
   $extra=['counterparty'=>$payer,'subledger'=>$payer,'payerRelationship'=>$rel];$label=$payer;}
  else throw new DomainException('Use a bank or third-party payment source.');if($payerAlloc)foreach($payerAlloc as $pa)$lines[]=ss_line($pa['account'],0,$pa['amount'],$catalog,$extra);else $lines[]=ss_line($credit,0,$amount,$catalog,$extra);$total+=$amount;$sourceRows[]=array_merge($source,['amount'=>$amount,'label'=>$label,'method'=>$method]);
 }
 $excessDetails=null;$carry=0.;$treatment=(string)($b['excessTreatment']??'');
 if(!$onAccount){
  $full=pl_prepare($s,$e,$raw);$surplus=round($total-$full['netPayment'],2);
  if(isset($b['selectedOutstanding'])&&abs((float)$b['selectedOutstanding']-$full['netPayment'])>.005)throw new DomainException('Selected bill balances or withholding changed. Review the current bills before posting.');
  if($surplus>.005){
   if(!in_array($treatment,['NEXT_DUE','ON_ACCOUNT'],true)||$discount>.005||!empty($b['applyPaymentDifferenceAsDiscount']))throw new DomainException('Payment exceeds selected bills by PKR '.number_format($surplus,2).'. Choose how to treat the excess before reviewing.');
   if(!isset($b['selectedOutstanding']))throw new DomainException('Review the selected bill balances before allocating the excess.');
   $extra=[];
   if($treatment==='NEXT_DUE'){
    $additional=pl_next_due_excess($s,$u,$plan,$group,$date,$keys,$full,$surplus);$extra=$additional['rows'];
    $additionalRaw=array_map(static fn($r)=>['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$r['amount']],$extra);
    $p=pl_prepare($s,$e,array_merge($raw,$additionalRaw));
   }else{
    if($plan['mode']!=='PARTY')throw new DomainException('Carry an excess on account through the commodity supplier payment workflow.');
    $p=$full;$carry=$surplus;
   }
   $excessDetails=['treatment'=>$treatment,'amount'=>$surplus,'selectedNet'=>$full['netPayment'],'allocations'=>$extra,'onAccountAmount'=>$carry];
   $hash=hash('sha256',json_encode([$e,$group,$date,$p['rows'],$sourceRows,$excessDetails],JSON_THROW_ON_ERROR));
   if(!$preview&&(!isset($b['excessReviewHash'])||!hash_equals($hash,(string)$b['excessReviewHash'])))throw new DomainException('The excess allocation needs a fresh accounting review. The next due truck or balance may have changed.');
   $excessDetails['reviewHash']=$hash;
  }elseif($fellowReceipts||array_key_exists('applyPaymentDifferenceAsDiscount',$b)||($discount<=0&&round($p['netPayment']-$total,2)>0&&round($p['netPayment']-$total,2)<100)){
   $adjusted=pl_payment_difference($s,$e,$raw,round($total,2),!empty($b['applyPaymentDifferenceAsDiscount']),!$fellowReceipts);$p=$adjusted['prepared'];$discount=$adjusted['discount'];$discountReason=$discount>0?($discount<100?'Automatic settlement difference below PKR 100':'Agreed settlement difference'):'';
  }
 }
 $excess=$onAccount?max(0,round($total-$p['netPayment'],2)):$carry;if(!$onAccount&&abs(round($total,2)-$p['netPayment']-$excess)>.005)throw new DomainException('Payment sources must equal the selected and explicitly allocated net payment of PKR '.number_format($p['netPayment']+$excess,2).'.');
 $lines=array_merge($lines,pl_debit_lines($p,$catalog));if($excess>.005)$lines[]=ss_line('1250',$excess,0,$catalog,['counterparty'=>$group,'subledger'=>$group]);if($p['withholding']>0)$lines[]=ss_line('2300',0,$p['withholding'],$catalog);
 if($discount>0)foreach($p['rows'] as $allocation)if(($allocation['discountAmount']??0)>0)$lines[]=ss_line('4400',0,$allocation['discountAmount'],$catalog,['counterparty'=>$allocation['broker'],'subledger'=>'Supplier Settlement Discounts','billNo'=>$allocation['billNo'],'narration'=>$discountReason]);$id=ss_next_id((array)($s['supplierSettlements']??[]),'SP');$summary=pl_payment_summary($s,$p);$narration=trim((string)($b['narration']??''));if(strlen($narration)>4000)throw new DomainException('Payment narration is too long.');$summaryText='Gross dues PKR '.number_format($summary['grossDues'],2).'; brokerage WHT PKR '.number_format($summary['brokerageWht'],2).'; net paid PKR '.number_format(round($total,2),2).($discount>0?'; discount PKR '.number_format($discount,2):'').($excessDetails?'; excess PKR '.number_format($excessDetails['amount'],2).' — '.($treatment==='NEXT_DUE'?'allocated to next due truck(s)':'carried on account'):'');$narration=($narration!==''?$narration.' — ':'').$summaryText;$j=ss_post_journal($s,$u,$e,$date,'SUPPLIER_PAYMENT',$id,($onAccount?'On-account supplier / broker payment':'Payment plan '.$plan['id']).' — '.$group.' — '.$narration,$lines,['paymentSummary'=>$summary,'paymentNarration'=>$narration,'settlementId'=>$id,'planId'=>$plan['id'],'broker'=>$group,'discountAmount'=>$discount,'discountReason'=>$discountReason,'allocations'=>$p['rows'],'sources'=>$sourceRows]+($fellowReceipts?['receiptKind'=>'FELLOW_EXPORTER']:[])+($excessDetails?['excessPayment'=>$excessDetails]:[]));$set=['id'=>$id,'entity'=>$e,'date'=>$date,'type'=>$onAccount?'On Account Payment':'Planned Party Payment','broker'=>$group,'amount'=>$p['total'],'netPayment'=>round($total,2),'onAccountAmount'=>$excess,'discountAmount'=>$discount,'discountReason'=>$discountReason,'withholding'=>$p['withholding'],'paymentSummary'=>$summary,'narration'=>$narration,'status'=>'Posted','journalId'=>$j['id'],'allocations'=>$p['rows'],'sources'=>$sourceRows,'planId'=>$plan['id'],'createdAt'=>gmdate('c'),'createdBy'=>pl_actor($u)];if($excess>.005){$aid=ss_next_id((array)($s['supplierAdvances']??[]),'SA');$s['supplierAdvances'][$aid]=['id'=>$aid,'entity'=>$e,'date'=>$date,'supplier'=>$group,'amount'=>$excess,'allocatedAmount'=>0.0,'availableAmount'=>$excess,'allocationScope'=>'COMMODITY_GROUP','status'=>'Available / Unallocated','journalId'=>$j['id'],'settlementId'=>$id,'payer'=>implode(' / ',array_column($sourceRows,'label')),'createdAt'=>gmdate('c')];$set['unallocatedAdvanceId']=$aid;}if($excessDetails)$set['excessPayment']=$excessDetails;$s['supplierSettlements'][$id]=$set;pl_native_register($s,$set);
 if($plan['mode']==='BROKER')foreach($p['rows'] as $a){$pid=ss_next_id((array)($s['brokeragePayments']??[]),'BRPAY');$s['brokeragePayments'][$pid]=['id'=>$pid,'entity'=>$e,'brokerageSourceId'=>'SEPARATE|'.$a['billId'],'amount'=>$a['amount'],'date'=>$date,'journalId'=>$j['id'],'settlementId'=>$id,'status'=>'Posted'];}
 $plan['groups'][$group]['rowKeys']=$keys;$plan['groups'][$group]['settlementId']=$id;$plan['groups'][$group]['postedAt']=gmdate('c');$plan['groups'][$group]['voucher']=$set;pl_audit($s,$u,'PAYMENT_PLAN_POST',['planId'=>$plan['id'],'settlementId'=>$id]);return $set;
}

/** Known commodity parties plus active supplier / broker master identities for payments before a bill arrives. */
function pl_parties(array $s,string $e):array{
 $names=[];foreach((array)($s['commodityBills']??[]) as $b)if(($b['entity']??'')===$e&&!in_array($b['status']??'',['Draft','Cancelled','Deleted','Reversed'],true))foreach([pl_group($b),$b['relationshipName']??$b['supplier']??''] as $name){$name=trim((string)$name);if($name!=='')$names[strtolower($name)]=$name;}
 foreach((array)(tt_list_masters()['business_parties']??[]) as $r){$v=(array)($r['values']??[]);if(strcasecmp((string)($v[10]??'Active'),'Inactive')===0)continue;if(tt_business_party_has_category($v[2]??'','Supplier')||tt_business_party_has_category($v[2]??'','Broker')){$name=trim((string)($v[0]??''));if($name!=='')$names[strtolower($name)]=$name;}}natcasesort($names);return array_values($names);
}
function pl_on_account(array &$s,array $u,string $e,array $b):array{
 $party=trim((string)($b['party']??''));$known=pl_parties($s,$e);if(!in_array($party,$known,true))throw new DomainException('Choose a supplier / broker from the commodity parties or Master.');$rows=pl_raw_rows($s,$e,'PARTY');$groups=[];foreach($rows as $r)if(!$r['held']&&($r['group']===$party||$r['broker']===$party))$groups[$r['group']][]=$r['rowKey'];foreach($groups as $g=>$keys)pl_apply_advances($s,$u,$e,'PARTY',$keys,$g,ss_date((string)($b['date']??'')));
 $keys=[];foreach(pl_raw_rows($s,$e,'PARTY') as $r)if(!$r['held']&&($r['group']===$party||$r['broker']===$party))$keys[]=$r['rowKey'];$plan=['id'=>'ON-ACCOUNT','entity'=>$e,'mode'=>'PARTY','onAccount'=>true,'bankIds'=>array_column(pl_bank_rows($s,$e),'id'),'groups'=>[$party=>['rowKeys'=>$keys,'settlementId'=>'']]];$b['group']=$party;$b['rowKeys']=$keys;$set=pl_post($s,$u,$plan,$b);pl_audit($s,$u,'ON_ACCOUNT_PAYMENT',['settlementId'=>$set['id'],'party'=>$party,'allocations'=>$set['allocations'],'onAccountAmount'=>$set['onAccountAmount']]);return $set;
}

/** Company-book receivables, grouped by exact account and canonical party identity. */
function pl_payer_key(string $name):string{return strtolower(preg_replace('/[\s\p{P}]+/u','',trim($name)));}
function pl_payer_accounts(array $s,string $e,string $through='9999-12-31'):array{
 $catalog=ss_catalog();$rows=[];$allowed=['1210','1220','1230','1250'];
 foreach((array)($s['journals']??[]) as $j){if(!is_array($j)||($j['entity']??'')!==$e||($j['status']??'')!=='Posted'||($j['date']??'')>$through)continue;
  foreach((array)($j['lines']??[]) as $l){$account=(string)($l['account']??'');if(!in_array($account,$allowed,true))continue;
   // Linked local fellow-exporter balances must be settled through the original SODA,
   // never as an unlinked generic debtor.
   $deal=$s['exporterDeals'][(string)($l['exporterDealId']??'')]??null;
   if($account==='1230'&&is_array($deal)&&($deal['entity']??'')===$e&&($deal['arrangement']??'')==='EX_MILL'&&($deal['direction']??'')==='SALE')continue;
   $name=trim((string)($l['counterparty']??$l['party']??$l['customer']??$l['supplier']??$l['subledger']??''));if($name===''||$name===($catalog[$account]??'')||$name==='Sales Tax Recoverable / Refund Receivable')continue;$key=$account.'|'.pl_payer_key($name);$rows[$key]??=['id'=>$key,'name'=>$name,'account'=>$account,'accountName'=>$catalog[$account]??$account,'balance'=>0.0];$rows[$key]['balance']+=((float)($l['debit']??0)-(float)($l['credit']??0));}
 }
 foreach($rows as &$r)$r['balance']=round($r['balance'],2);unset($r);uasort($rows,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name'])?:strcmp($a['account'],$b['account']));return array_values($rows);
}
function pl_all_payer_parties(array $s,string $e):array{
 $names=[];foreach(pl_payer_accounts($s,$e) as $r)$names[pl_payer_key($r['name'])]=$r['name'];
 foreach((array)($s['journals']??[]) as $j)if(is_array($j)&&($j['entity']??'')===$e)foreach((array)($j['lines']??[]) as $line){$name=trim((string)($line['counterparty']??$line['party']??$line['customer']??$line['supplier']??''));if($name!=='')$names[pl_payer_key($name)]=$name;}
 $masters=tt_list_masters();foreach(['business_parties','customers','export_customers','companies'] as $kind)foreach((array)($masters[$kind]??[]) as $r){$v=(array)($r['values']??[]);$name=trim((string)($v[0]??''));if($name!=='')$names[pl_payer_key($name)]=$name;}natcasesort($names);return array_values($names);
}
function pl_payment_summary(array $s,array $p):array{
 $atBill=0.0;$brokerage=0.0;
 foreach($p['rows'] as $a){$bill=$s['commodityBills'][$a['billId']]??$s['brokerageBills'][$a['billId']]??[];$billWht=(float)($bill['brokerageWithholding']??$bill['whtAmount']??0);$net=max(0,(float)($bill['brokerageGross']??$bill['acceptedBrokerage']??$bill['grossBrokerage']??0)-$billWht);$part=(float)($a['brokerageAmount']??0)+(($a['payableAccount']??'')==='2120'?(float)($a['logisticsAmount']??0):0);$tax=$net>.005?round($billWht*$part/$net,2):0;$atBill+=$tax;$brokerage+=$part+$tax;}
 return ['grossDues'=>round($p['total']+$atBill,2),'brokerageGross'=>round($brokerage,2),'whtAtBill'=>round($atBill,2),'whtNow'=>round($p['withholding'],2),'brokerageWht'=>round($atBill+$p['withholding'],2),'netPayment'=>$p['netPayment']];
}
/** Read-only settlement projection shared by payment planning and SODA completion. */
function pl_project_settlement_store(array $s,string $e,array $original,bool $byPayee):array{
 $preview=$s;
 foreach($original as $mode=>$rows){$groups=[];foreach($rows as $r)if(!$r['held'])$groups[$byPayee?$r['broker']:$r['group']][]=$r['rowKey'];foreach($groups as $group=>$keys)pl_apply_advances($preview,['username'=>'Advance allocation preview'],$e,$mode,$keys,$group,(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d'),$byPayee,true);}
 return $preview;
}
function pl_project_rows(array $s,string $e,array $original,bool $byPayee):array{
 $preview=pl_project_settlement_store($s,$e,$original,$byPayee);
 foreach($original as $mode=>&$rows){$left=array_column(pl_raw_rows($preview,$e,$mode),'outstanding','rowKey');foreach($rows as &$r){$r['beforeAdvance']=$r['outstanding'];$r['advanceApplied']=round($r['outstanding']-(float)($left[$r['rowKey']]??0),2);$r['outstanding']=$left[$r['rowKey']]??0.0;$prepared=$r['outstanding']>.005?pl_prepare($preview,$e,[['billId'=>$r['billId'],'sourceKey'=>$r['sourceKey'],'amount'=>$r['outstanding']]]):['rows'=>[],'total'=>0.0,'netPayment'=>0.0,'withholding'=>0.0];$r['cashOutstanding']=$prepared['netPayment'];$r['paymentSummary']=pl_payment_summary($preview,$prepared);}unset($r);}unset($rows);
 return $original;
}
/** Dashboard reads the same JV/advance projection as the planning table, on an isolated copy. */
function pl_dashboard_commodity_rows(array $s,string $e):array{
 pl_link_round_journals($s,$e);
 $projected=pl_project_rows($s,$e,['PARTY'=>pl_raw_rows($s,$e,'PARTY')],true);
 return array_values(array_filter($projected['PARTY'],static fn($r)=>isset($s['commodityBills'][$r['billId']])&&(float)$r['outstanding']>.005));
}
function pl_payload(array $s,string $e):array{
 pl_link_round_journals($s,$e);$plans=[];foreach((array)($s['paymentPlans']??[]) as $p)if($p['entity']===$e&&$p['status']==='Open')$plans[]=$p;
 $raw=['PARTY'=>pl_raw_rows($s,$e,'PARTY'),'BROKER'=>pl_raw_rows($s,$e,'BROKER')];$table=pl_project_rows($s,$e,$raw,true);$original=pl_project_rows($s,$e,$raw,false);
 $payerAccounts=pl_payer_accounts($s,$e);$commercial=array_values(array_filter($payerAccounts,static fn($r)=>$r['account']==='1220'&&$r['balance']>.005));
 return ['ok'=>true,'entity'=>$e,'history'=>array_slice(array_reverse(array_values(array_filter((array)($s['paymentPlans']??[]),static fn($p)=>$p['entity']===$e&&$p['status']==='Closed'))),0,50),'fellowReceivables'=>array_values(pl_fellow_receivables($s,$e)), 'payerAccounts'=>$payerAccounts,'commercialPayerAccounts'=>$commercial,'payerParties'=>pl_all_payer_parties($s,$e),'banks'=>pl_bank_rows($s,$e),'parties'=>pl_parties($s,$e),'onAccountPayments'=>array_slice(array_reverse(array_values(array_filter((array)($s['supplierSettlements']??[]),static fn($a)=>($a['entity']??'')===$e&&($a['type']??'')==='On Account Payment'))),0,50),'tableRows'=>$table['PARTY'],'tableBrokerRows'=>$table['BROKER'],'rows'=>$original['PARTY'],'brokerRows'=>$original['BROKER'],'plans'=>$plans,'adjustments'=>array_values(array_filter((array)($s['supplierSettlements']??[]),static fn($x)=>($x['entity']??'')===$e&&($x['status']??'')==='Posted'&&in_array($x['type']??'',['Round JV Allocation','Supplier Advance Applied'],true))),'advances'=>array_values(array_filter((array)($s['supplierAdvances']??[]),static fn($a)=>($a['entity']??'')===$e&&!in_array($a['status']??'',['Cancelled','Reversed'],true)&&(float)($a['amount']??0)>(float)($a['allocatedAmount']??0)+.005)),'revision'=>$s['revision']??0];
}
