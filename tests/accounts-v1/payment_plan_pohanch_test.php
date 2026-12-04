<?php
require_once __DIR__.'/../../api/payment_plan_pohanch.php';
$soda=['entity'=>'TTI','sodaNo'=>'26009','paymentTermType'=>'CREDIT','creditDays'=>30,'ratePerKg'=>110];
$slip=['entity'=>'TTI','slip'=>'PH-A','millId'=>'M','bridgeId'=>'A','sourceSodaId'=>'S','soda'=>'26009','payableWeight'=>1000,'truck'=>'T','unloadingDate'=>'2026-12-05'];
$state=['purchaseSodas'=>['S'=>$soda]];
$values=['tt30slips'=>[$slip,$slip,array_replace($slip,['entity'=>'BRM']),array_replace($slip,['slip'=>'PH-C','cancelled'=>true])]];
$rows=pl_unbilled_pohanch($state,'TTI',$values);
if(count($rows)!==1||$rows[0]['dueDate']!=='2027-01-04'||$rows[0]['estimate']!==110000.0)throw new RuntimeException('Wrong credit due forecast.');
$state['commodityBills'][]=['entity'=>'TTI','sourceKeys'=>['POHANCH|M|A'],'status'=>'Paid'];
if(pl_unbilled_pohanch($state,'TTI',$values))throw new RuntimeException('Billed receipt forecast twice.');
$state['commodityBills'][0]['status']='Cancelled';
$state['purchaseSodas']['S']['paymentTermType']='CASH';
if(pl_unbilled_pohanch($state,'TTI',$values)[0]['dueDate']!=='2026-12-07')throw new RuntimeException('Cash term or cancelled bill failed.');
echo "PASS unbilled Pohanch planning\n";
