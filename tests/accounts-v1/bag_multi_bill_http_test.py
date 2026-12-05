"""Exercise cumulative bag invoices and short PO closure through real locked endpoints."""
import json,pathlib,shutil,socket,subprocess,tempfile,time,urllib.request,urllib.error
ROOT=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='bag-multi-bill-') as tmp:
 root=pathlib.Path(tmp)
 for d in ['api','accounts','data']:(root/d).mkdir()
 for n in ['bag_purchases.php','nonwoven_bag_bills.php','bag_acceptance_core.php','opening_balance_core.php','tg_native_currency.php','historical_bag_core.php','supplier_opening_core.php','accounts_posting_preview.php']:shutil.copy(ROOT/'api'/n,root/'api'/n)
 shutil.copy(ROOT/'pending_uploads.php',root/'pending_uploads.php')
 for helper in ['bag_read_scope.php','operations_scope.php','export_permission_policy.php','bag_transfers_store.php','bag_receipt_quantities.php','bag_transfer_core.php','bag_inventory_core.php','outside_bag_receipts_core.php','shipment_estimates_core.php']:shutil.copy(ROOT/'api'/helper,root/'api'/helper)
 shutil.copy(ROOT/'accounts/accounting_master_v1.json',root/'accounts/accounting_master_v1.json')
 (root/'auth_store.php').write_text('''<?php
 define('TT_DATA_DIR',__DIR__.'/data');function tt_ensure_data_dir(){}function tt_accounts_input(){return file_get_contents('php://input');}
 function tt_require_login(){return ['id'=>7,'username'=>'fixture','full_name'=>($_SERVER['HTTP_X_ROLE']??'Staff'),'role'=>($_SERVER['HTTP_X_ROLE']??'Staff'),'permissions'=>['Accounts'=>'all']];}
 function tt_user_can_module_action($u,$m,$i,$a){$p=$u['permissions'][$m]??[];return $p==='all'||in_array($a,(array)$p,true);}
 function tt_user_can_open_module($u,$m){return true;}function tt_verify_csrf($v){return $v==='fixture';}
 function tt_list_masters(){return ['business_parties'=>[['id'=>'BAG','values'=>['BAG SUPPLIER']]]];}
 function tt_active_business_party_for_role($n,$r){return $n==='BAG SUPPLIER'?['id'=>'BAG','values'=>[$n]]:null;}
 function tt_next_post_id($a,$m,$area){return 'POST-'.(count($a)+1);}function tt_user_can_director_approve($u){return in_array($u['role'],['Director','Super Admin'],true);}
 function tt_api_record_entity_allowed($u,$b,$e){return $e==='TTI'&&($b['entity']??$e)===$e;}
 ''')
 store={'revision':0,'journals':{},'bagPurchaseOrders':{'PO1':{'poNo':'PO1','shipmentRef':'EXPORT-1','entity':'TTI','supplier':'BAG SUPPLIER','lines':[{'lineKey':'L1','bagType':'Non Woven','packingSize':'50kg','brand':'TEST','orderedQty':3000,'receivedQty':2985,'agreedTareGrams':75}]}}}
 datafile=root/'data/accounts.json';datafile.write_text(json.dumps(store))
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 def req(body=None,endpoint='bag_purchases',role='Staff'):
  r=urllib.request.Request(f'http://127.0.0.1:{port}/api/{endpoint}.php?entity=TTI',data=json.dumps({'csrf':'fixture','entity':'TTI',**body}).encode() if body else None,headers={'Content-Type':'application/json','X-Role':role})
  try:
   with urllib.request.urlopen(r,timeout=5) as response:return response.status,json.load(response)
  except urllib.error.HTTPError as e:return e.code,json.load(e)
 def bill(qty,invoice,endpoint='bag_purchases'):
  status,result=req({'action':'create_bill','poNo':'PO1','lineKey':'L1','bags':qty,'ratePerBag':10,'sellerInvoice':invoice,'sellerInvoiceDate':'2026-10-16'},endpoint)
  assert status==200,result
  return result['result']
 try:
  for _ in range(50):
   try:status,overview=req();break
   except urllib.error.URLError:time.sleep(.1)
  assert status==200 and overview['purchaseOrders'][0]['receiptClosure']=={'closed':True,'shortBags':15,'reason':'Closed short — within 20 bags'},overview
  for route in ['bag_purchases','nonwoven_bag_bills']:
   for qty in [1.5,0,-1,'NaN']:
    assert req({'action':'create_bill','poNo':'PO1','lineKey':'L1','bags':qty,'ratePerBag':10,'sellerInvoice':'INVALID','sellerInvoiceDate':'2026-10-16'},route)[0]==422
  a=bill(1000,'ONE');b=bill(1000,'TWO','nonwoven_bag_bills');c=bill(985,'THREE')
  assert all(x['status']=='Posted' for x in [a,b,c]),[a,b,c]
  before=json.loads(datafile.read_text());assert len(before['journals'])==3
  held=bill(25,'LAST-OVER-PO')
  assert held['status']=='Hold - Director Approval Required' and not held['journalId'],held
  assert any('3010 exceed PO quantity 3000' in x for x in held['acceptanceIssues']),held
  assert any('actual bags received 2985' in x for x in held['acceptanceIssues']),held
  assert len(json.loads(datafile.read_text())['journals'])==3,'Pending quantity exception must not create a journal'
  status,result=req({'action':'try_post_bill','billId':held['id']});assert status==409,result
  approval={'action':'approve_rate_exception','billId':held['id'],'reason':'Supplier confirmed extra bags; accepted excess'}
  assert req(approval)[0]==403,'Accounts cannot approve its exception'
  assert req(approval,role='Director')[0]==422,'Current reviewed fingerprint required before approval'
  assert req({'action':'settle_bag_discrepancy','billId':held['id'],'reason':'Called supplier; confirmed extra invoice bags'})[0]==200
  current=next(x for x in req()[1]['bills'] if x['id']==held['id']);approval['expectedAcceptanceFingerprint']=current['acceptanceFingerprint']
  assert req({**approval,'expectedAcceptanceFingerprint':'outdated'},role='Director')[0]==422,'Stale decisions cannot release a changed invoice'
  assert req({**approval,'entity':'BRM'},role='Director')[0]==403,'Approval cannot cross company books'
  status,approved=req(approval,role='Director');assert status==200 and approved['result']['status']=='Posted',approved
  jid=approved['result']['journalId'];assert req(approval,role='Super Admin')[1]['result']['journalId']==jid,'Approval replay cannot post twice'
  saved=json.loads(datafile.read_text());assert len(saved['journals'])==4 and saved['bagPurchaseOrders']['PO1']['lines'][0]['receivedQty']==2985
  assert saved['bagSupplierBills'][held['id']]['acceptanceApprovedBy']=='Director'
  assert saved['bagAcceptanceAudit'][-1]['issues'],'Approval retains the exact excess evidence'
  # A late genuine invoice may use an administratively closed PO, without fabricated receipts.
  datafile.write_text(json.dumps(before))
  ops={'values':{'tt30bags':json.dumps([{'id':11,'entity':'TTI','_ttBridge':'exports','_ttBridgeId':'PO1|1|CONTRACT|BRAND|50|75','poNo':'PO1','ordered':3000,'received':3000,'tare':75,'keepReceiptOpen':False}]),'tt33bagreceipts':json.dumps([{'id':1,'bagId':11,'qty':3000,'actualTareGrams':75}])}}
  (root/'data/operations.json').write_text(json.dumps(ops))
  late=bill(15,'LATE-15');assert late['status']=='Posted',late
  assert req()[1]['purchaseOrders'][0]['receiptClosure']['reason']=='Fully received'
  # Keep-open is a user choice, independently read from the committed Mill state.
  ops['values']['tt30bags']=json.dumps([{'id':11,'entity':'TTI','_ttBridge':'exports','_ttBridgeId':'PO1|1|CONTRACT|BRAND|50|75','poNo':'PO1','ordered':3000,'received':2985,'tare':75,'keepReceiptOpen':True}])
  ops['values']['tt33bagreceipts']=json.dumps([{'id':1,'bagId':11,'qty':2985,'actualTareGrams':75}])
  (root/'data/operations.json').write_text(json.dumps(ops));assert not req()[1]['purchaseOrders'][0]['receiptClosure']['closed']
  # A conflicting physical source must not take down unrelated bills or reports.
  saved=json.loads(datafile.read_text())
  saved['bagPurchaseOrders']['PO2']={**store['bagPurchaseOrders']['PO1'],'poNo':'PO2'}
  saved['bagSupplierBills']['CONFLICT']={**a,'id':'CONFLICT','journalId':None,'sellerInvoice':'CONFLICT','status':'Ready to Post'}
  datafile.write_text(json.dumps(saved))
  receipts=json.loads(ops['values']['tt33bagreceipts']);receipts[0]['brand']='ORIGINAL BRAND'
  ops['values']['tt33bagreceipts']=json.dumps(receipts)
  (root/'data/operations.json').write_text(json.dumps(ops))
  snapshot=datafile.read_bytes();physical=(root/'data/operations.json').read_bytes()
  status,view=req();assert status==200,view
  conflict=next(p for p in view['purchaseOrders'] if p['poNo']=='PO1')['lines'][0]
  healthy=next(p for p in view['purchaseOrders'] if p['poNo']=='PO2')['lines'][0]
  assert conflict['billingBlocked'] and conflict['receivedNotBilled'] is None
  assert 'Receipt 1' in conflict['receiptConflict'] and 'Brand' in conflict['receiptConflict']
  assert not healthy.get('billingBlocked') and healthy['receivedNotBilled']==2985
  assert 'Brand' in next(b for b in view['bills'] if b['id']=='CONFLICT')['acceptanceIssues'][0]
  assert next(b for b in view['bills'] if b['id']==a['id'])['journalId']==a['journalId']
  assert datafile.read_bytes()==snapshot and (root/'data/operations.json').read_bytes()==physical
  for route in ['bag_purchases','nonwoven_bag_bills']:
   status,result=req({'action':'create_bill','poNo':'PO1','lineKey':'L1','bags':1,'ratePerBag':10,'sellerInvoice':'REVIEW-'+route,'sellerInvoiceDate':'2026-10-16'},route)
   assert status==200 and not result['result']['journalId'] and 'Brand' in result['result']['acceptanceIssues'][0],result
  status,result=req({'action':'try_post_bill','billId':'CONFLICT'});assert status==409,result
  # Staff may request an exception, but only Director/Super Admin can approve.
  current=next(b for b in req()[1]['bills'] if b['id']=='CONFLICT')
  decision={'action':'approve_rate_exception','billId':'CONFLICT','reason':'Reviewed original receipt; accept the documented brand discrepancy','expectedAcceptanceFingerprint':current['acceptanceFingerprint']}
  assert req(decision)[0]==403
  assert req({**decision,'expectedAcceptanceFingerprint':'outdated'},role='Director')[0]==422
  # A change to the original physical evidence invalidates even a same-field discrepancy approval.
  receipts[0]['brand']='SECOND ORIGINAL BRAND';ops['values']['tt33bagreceipts']=json.dumps(receipts)
  (root/'data/operations.json').write_text(json.dumps(ops))
  assert req(decision,role='Director')[0]==422
  decision['expectedAcceptanceFingerprint']=next(b for b in req()[1]['bills'] if b['id']=='CONFLICT')['acceptanceFingerprint']
  physical=(root/'data/operations.json').read_bytes()
  status,result=req(decision,role='Director');assert status==200 and result['result']['journalId'],result
  posted=result['result']['journalId'];assert req(decision,role='Super Admin')[1]['result']['journalId']==posted
  saved=json.loads(datafile.read_text());audit=saved['bagAcceptanceAudit'][-1]
  assert audit['actor']=='Director' and audit['reason']==decision['reason'] and audit['receiptEvidence']
  assert saved['bagSupplierBills'][a['id']]['journalId']==a['journalId']
  assert (root/'data/operations.json').read_bytes()==physical
  status,result=req({'action':'create_bill','poNo':'PO2','lineKey':'L1','bags':1,'ratePerBag':10,'sellerInvoice':'HEALTHY','sellerInvoiceDate':'2026-10-16'})
  assert status==200 and result['result']['journalId'],result
  assert (root/'data/operations.json').read_bytes()==physical
  print('PASS isolated conflict, held staff requests, Director approval with original evidence, stale-review rejection, idempotent posting and healthy bill')
  # Bad evidence cannot be treated as a clean receipt or overwrite the Accounts file.
  (root/'data/operations.json').write_text('{broken');snapshot=datafile.read_bytes()
  assert req({'action':'create_bill','poNo':'PO1','lineKey':'L1','bags':1,'ratePerBag':10,'sellerInvoice':'BROKEN','sellerInvoiceDate':'2026-10-16'})[0]==500
  assert snapshot==datafile.read_bytes()
  # A saved B/L at the order's external delivery mill is sufficient evidence of the counted bags.
  site='Outside Rice Mill'
  cargo={'number':'ABCU1234567','location':site,'brand':'TEST','packing':'50 KG','bags':540,'date':'2026-10-10'}
  outside={'contractRef':'CONTRACT','seller':'TTI','id':'LOT','kind':'lot',
   'loadingPlan':{'allocations':[{'name':site,'type':'Ex-Mill','packIndex':0}]},
   'bl':{'draftSaved':True,'containers':[cargo]}}
  exports={'contracts':[{'ref':'CONTRACT','seller':'TTI','packingUnit':'KG','packings':[{'size':50,'brand':'TEST'}]}],
   'shipments':[{'contractRef':'CONTRACT','seller':'TTI','bagOrders':[{'poNo':'PO1','supplier':'BAG SUPPLIER',
    'issuedAt':'2026-10-01','lines':[{'brand':'TEST','size':50,'unit':'KG','type':'Non Woven'}]}]},outside]}
  handoff={'id':11,'entity':'TTI','_ttBridge':'exports','poLineKey':'L1','poNo':'PO1','contractRef':'CONTRACT',
   'supplier':'BAG SUPPLIER','brand':'TEST','mill':site,'ordered':550,'received':0}
  fresh=json.loads(json.dumps(store));fresh['bagPurchaseOrders']['PO1']['lines'][0].update(orderedQty=550,receivedQty=0)
  datafile.write_text(json.dumps(fresh))
  (root/'data/operations.json').write_text(json.dumps({'values':{
   'transtrade_export_v3_operational':json.dumps(exports),'tt30bags':json.dumps([handoff])}}))
  physical=(root/'data/operations.json').read_bytes()
  assert req()[1]['purchaseOrders'][0]['lines'][0]['receivedQty']==540
  assert bill(540,'OUTSIDE-540')['status']=='Posted'
  held= bill(1,'OUTSIDE-EXCESS')
  assert not held['journalId'] and any('exceed actual bags received 540' in issue for issue in held['acceptanceIssues'])
  assert (root/'data/operations.json').read_bytes()==physical
  print('PASS multi-route bills, cumulative excess hold, Director-only approval, replay, no invented receipts, short closure, keep-open, late bill and committed Mill evidence')
 finally:server.terminate();server.wait(timeout=5)
