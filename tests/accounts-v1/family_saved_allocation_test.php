<?php
declare(strict_types=1);
require __DIR__.'/../../api/accounts_subaccounts_core.php';

// A recipient, purpose, or current master name must not override Allocate To.
$s=['journals'=>[]];
foreach(['FAM-SALMAN','FAM-TALHA','FAM-TAYYAB','SHARED','FAM-ABU'] as $i=>$owner){
 $id='ALLOC-'.$i;
 $s['journals'][$id]=['id'=>$id,'entity'=>'TTI','date'=>'2026-11-01','status'=>'Posted',
  'narration'=>'Private household purpose', 'lines'=>[
   ['account'=>'3200','debit'=>100,'credit'=>0,'category'=>'HOME_MONTHLY_GIVE','person'=>'MRS SRP','expenseFor'=>$owner],
   ['account'=>'2230','debit'=>0,'credit'=>100,'person'=>'MRS SRP'],
  ]];
}
$s['journals']['LEGACY']=['id'=>'LEGACY','entity'=>'TTI','date'=>'2026-11-01','status'=>'Posted','lines'=>[
 ['account'=>'3200','debit'=>50,'credit'=>0,'category'=>'HOME_MONTHLY_GIVE','person'=>'MRS TAYYAB'],
 ['account'=>'2230','debit'=>0,'credit'=>50,'person'=>'MRS TAYYAB'],
]];
$before=serialize($s);
$rows=array_column(sac_expense_activity($s,'TTI','2026-11-01','2026-11-30'),null,'voucher');
foreach(['FAM-SALMAN','FAM-TALHA','FAM-TAYYAB','SHARED','FAM-ABU'] as $i=>$owner){
 if($rows['ALLOC-'.$i]['expenseFor']!==$owner||$rows['ALLOC-'.$i]['amount']!==100.0)
  throw new RuntimeException('Saved allocation was replaced or split: '.$owner);
}
if($rows['ALLOC-4']['expenseForName']!=='ARP')throw new RuntimeException('ARP allocation mislabeled as shared');
if($rows['LEGACY']['expenseFor']!=='FAM-TAYYAB')throw new RuntimeException('Unallocated legacy Mrs identity was lost');
if(serialize($s)!==$before)throw new RuntimeException('A report mutated original journals');
$home=['journals'=>[]];
foreach(['SHARED','FAM-SALMAN','FAM-TALHA','FAM-TAYYAB','FAM-ABU'] as $i=>$owner){
 $id='HOME-'.$i;
 $home['journals'][$id]=['id'=>$id,'entity'=>'TTI','date'=>'2026-11-01','status'=>'Posted','sourceType'=>'EXPENSE','lines'=>[
  ['account'=>'6910','debit'=>100+$i,'credit'=>0,'expenseArea'=>'HOME','expenseFor'=>$owner,'counterparty'=>'ABDUL SAMAD ABDUL AZIZ'],
  ['account'=>'1120','debit'=>0,'credit'=>100+$i],
 ]];
}
foreach(['SALMAN'=>101.0,'TALHA'=>102.0,'TAYYAB'=>103.0] as $owner=>$amount){
 $statement=sac_family_statement($home,'TTI','FAMILY|'.$owner.'|HOME','2026-11-01','2026-11-30');
 if($statement['closing']!==$amount)throw new RuntimeException('Recipient inferred ownership or moved shared costs to '.$owner);
}
$arp=sac_family_statement($home,'TTI','FAMILY|ARP|EXPENSE','2026-11-01','2026-11-30');
if($arp['closing']!==104.0)throw new RuntimeException('Explicit ARP allocation missing or another family expense included');
$s['journals']['META']=['id'=>'META','entity'=>'TTI','date'=>'2026-11-01','status'=>'Posted','meta'=>['expenseFor'=>'FAM-TALHA'],'lines'=>[
 ['account'=>'3200','debit'=>25,'credit'=>0,'category'=>'HOME_MONTHLY_GIVE','person'=>'MRS SRP'],
 ['account'=>'2230','debit'=>0,'credit'=>25],
]];
$rows=array_column(sac_expense_activity($s,'TTI','2026-11-01','2026-11-30'),null,'voucher');
if($rows['META']['expenseFor']!=='FAM-TALHA')throw new RuntimeException('Saved journal allocation ignored');
echo "PASS saved family allocation wins over recipient identity; no splitting, legacy fallback, immutable journals\n";

$reviewBook=['accountSubaccounts'=>[
 'TTI-ARP-DETAIL'=>['id'=>'TTI-ARP-DETAIL','entity'=>'TTI','name'=>'ARP staff expense','parentCode'=>'6910','parentId'=>'TTI-EXPENSE-TYPE-ARP','active'=>true],
], 'journals'=>[]];
$cases=[
 'shared'=>['expenseFor'=>'SHARED'],
 'linked-shared'=>['subaccountId'=>'TTI-HOME-SHARED'],
 'linked-srp'=>['subaccountId'=>'TTI-HOME-FAM-SALMAN'],
 'linked-talha'=>['subaccountId'=>'TTI-HOME-FAM-TALHA'],
 'linked-tayyab'=>['subaccountId'=>'TTI-HOME-FAM-TAYYAB'],
 'linked-arp'=>['subaccountId'=>'TTI-ARP-DETAIL'],
 'historical-household-payroll'=>['account'=>'6210','category'=>'HOME_STAFF','accountingTreatment'=>'STAFF_COST'],
 'household-allowance'=>['account'=>'6220','category'=>'HOME_STAFF'],
 'new-household-payroll'=>['account'=>'6210','category'=>'HOME_STAFF','expenseFor'=>'SHARED','expenseForName'=>'Shared–Common'],
 'office-payroll-with-home-area'=>['account'=>'6210','category'=>'OFFICE_STAFF'],
 'unconfirmed-home-payroll'=>['account'=>'6210','category'=>'HOME_STAFF','accountingTreatment'=>'TO_CONFIRM'],
 'household-detail'=>['expenseFor'=>'SHARED','subaccountId'=>'TTI-HOME-DETAIL-GAS_CYLINDER'],
 'agreeing'=>['expenseFor'=>'FAM-ABU','subaccountId'=>'TTI-ARP-DETAIL'],
 'conflict'=>['expenseFor'=>'SHARED','subaccountId'=>'TTI-HOME-FAM-TALHA'],
 'missing'=>['counterparty'=>'Talha'],
 'no-household-owner-on-detail'=>['subaccountId'=>'TTI-HOME-DETAIL-GAS_CYLINDER'],
 'unknown'=>['expenseFor'=>'NOT-A-SAVED-ASSIGNMENT'],
 'outside-company'=>['subaccountId'=>'BRM-HOME-FAM-TALHA'],
];
foreach($cases as $id=>$line){
 $reviewBook['journals'][$id]=['id'=>$id,'entity'=>'TTI','date'=>'2026-11-01','status'=>'Posted','lines'=>[
  $line+['account'=>'6910','debit'=>100,'credit'=>0,'expenseArea'=>'HOME'],
  ['account'=>'1120','debit'=>0,'credit'=>100],
 ]];
}
$unchanged=serialize($reviewBook);
$reviews=array_column(sac_ledger_reviews($reviewBook,'TTI'),null,'postId');
if(array_keys($reviews)!==['office-payroll-with-home-area','unconfirmed-home-payroll','conflict','missing','no-household-owner-on-detail','unknown','outside-company'])
 throw new RuntimeException('Unexpected household review flags: '.implode(', ',array_keys($reviews)));
if(!str_contains($reviews['conflict']['detail'],'Combined Home Expense')||!str_contains($reviews['conflict']['detail'],'Talha Home Expense'))
 throw new RuntimeException('Both saved assignments should be shown for a conflict.');
$activity=array_column(sac_expense_activity($reviewBook,'TTI','2026-11-01','2026-11-30'),null,'voucher');
foreach(['historical-household-payroll','household-allowance','new-household-payroll'] as $id)
 if(($activity[$id]['homeLedgerId']??'')!=='TTI-HOME-SHARED'||($activity[$id]['amount']??null)!==100.0)
  throw new RuntimeException('Household salary should appear once as Combined Home: '.$id);
if(serialize($reviewBook)!==$unchanged)throw new RuntimeException('Ledger review changed saved postings.');
echo "PASS household review honors explicit allocation and same-company subledgers, flags conflicts, and leaves postings intact\n";
