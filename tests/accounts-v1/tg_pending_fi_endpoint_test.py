"""Execute the pending-TG endpoint against temporary Accounts records and actual permission helpers."""
import json,subprocess,shutil,tempfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2];auth=(ROOT/'auth_store.php').read_text();a=auth.index('function tt_business_modules(');b=auth.index('function tt_user_can_access_masters(',a)
with tempfile.TemporaryDirectory(prefix='tg-pending-fi-') as directory:
 root=Path(directory);(root/'api').mkdir();(root/'data').mkdir()
 for name in ['export_tg_unallocated.php','fi_credit_advice_link.php','receipt_invoice_links.php']:
  shutil.copy(ROOT/'api'/name,root/'api'/name)
 (root/'auth_store.php').write_text("<?php define('TT_DATA_DIR',__DIR__.'/data');define('TT_DB_HOST','');function tt_release_read_session(){}function tt_require_login(){return json_decode(file_get_contents(__DIR__.'/user.json'),true);}"+auth[a:b])
 (root/'request.php').write_text("<?php $_SERVER['REQUEST_METHOD']=$argv[1];register_shutdown_function(function(){file_put_contents(__DIR__.'/status.json',json_encode(http_response_code()?:200));});require __DIR__.'/api/export_tg_unallocated.php';")
 tx={'id':'TG1','kind':'Payment','paymentType':'LIABILITY','referenceType':'UNALLOCATED','pakistanCandidateId':'PK1','amountNative':100,'currency':'USD','date':'2026-09-01','status':'Accounts Approved / Posted','bankReference':'BANK1','invoiceRef':'INV1'}
 receipt={'id':'R1','entity':'TTI','tgPaymentId':'TG1','foreignAmount':35,'correspondentForeignAmount':5,'transactionCurrency':'USD','date':'2026-09-02','bankAdviceRef':'AD1','allocations':[{'targetType':'UNAPPLIED_TG','foreignAmount':35}]}
 store={'exportCandidates':{'PK1':{'entity':'TTI'}},'tgBankTransactions':{'TG1':tx,'TG2':{**tx,'id':'TG2','status':'Reversed for Amendment'}},'exportReceipts':{'R1':receipt,'OLD':{**receipt,'id':'OLD','status':'Reversed for Amendment','foreignAmount':1000}}};path=root/'data/accounts.json';path.write_text(json.dumps(store))
 allowed={'role':'Exports','permissions':{'Exports':{'fi':['View']}}}
 def request(user=allowed,method='GET',expected=200):
  (root/'user.json').write_text(json.dumps(user));before=path.read_bytes();r=subprocess.run(['php',str(root/'request.php'),method],capture_output=True,text=True);assert r.returncode==0,r.stderr;d=json.loads(r.stdout);assert json.loads((root/'status.json').read_text())==expected,d;assert before==path.read_bytes();return d
 rows=request()['payments'];assert len(rows)==2,rows;assert next(r for r in rows if r['id']=='TG1')['amount']==60;assert next(r for r in rows if r['id']=='R1-1')['amount']==35;assert {r['pakistanExporter'] for r in rows}=={'TTI'}
 posted={**receipt,'remitter':'TG','journalId':'J1','status':'Accounts Approved / Posted'}
 with_fi={**store,'exportReceipts':{**store['exportReceipts'],'R1':posted,'R2':{**posted,'id':'R2','date':'2026-07-01','tgPaymentId':''}},'journals':{'J1':{'entity':'TTI','status':'Posted'}}}
 path.write_text(json.dumps(with_fi))
 operations=root/'data/operations.json'
 def save_fi(amount,saved=True,mirrored=True,date='2026-09-02'):
  allocation={'id':'A1','lotId':'LOT1','contractRef':'C1','amount':amount}
  fi={'id':'FI1','number':'F-1','date':date,'exporter':'TTI','customer':'TG','currency':'USD','value':35,'allocations':[allocation]}
  customs={'saved':saved,'exporter':'TTI','invoiceNo':'INV1','currency':'USD','fiAllocations':[{'fiId':'FI1','allocationId':'A1','amount':amount}] if mirrored else []}
  exports={'fi':[fi],'shipments':[{'id':'LOT1','contractRef':'C1','seller':'TG','customs':customs}]}
  operations.write_text(json.dumps({'values':{'transtrade_export_v3_operational':json.dumps(exports)}}))
 def pending_amounts():
  return {row['id']:row['amount'] for row in request()['payments']}
 save_fi(35);assert pending_amounts()=={'TG1':60,'R2-1':35}
 save_fi(20);assert pending_amounts()=={'TG1':60,'R1-1':15,'R2-1':35}
 save_fi(35,saved=False);assert pending_amounts()['R1-1']==35
 save_fi(35,mirrored=False);assert pending_amounts()['R1-1']==35
 confirmed=root/'data/receipt-history-invoice-references.json'
 reference={'entity':'TTI','receiptId':'R1','bankAdviceRef':'AD1','fiNumber':'F-1'}
 save_fi(35,date='2026-09-20');assert pending_amounts()=={'TG1':60,'R1-1':35,'R2-1':35}
 confirmed.write_text(json.dumps([reference]))
 assert pending_amounts()=={'TG1':60,'R2-1':35}
 save_fi(20,date='2026-09-20');assert pending_amounts()=={'TG1':60,'R1-1':15,'R2-1':35}
 save_fi(35,saved=False,date='2026-09-20');assert pending_amounts()['R1-1']==35
 save_fi(35,date='2026-09-20')
 confirmed.write_text(json.dumps([{**reference,'bankAdviceRef':'OTHER'}]))
 assert pending_amounts()['R1-1']==35
 confirmed.unlink()
 operations.unlink()
 path.write_text(json.dumps(store))
 request({'role':'Exports','permissions':{'Exports':{'reports':['View']}}},expected=403);request(method='POST',expected=405)
 path.write_text(json.dumps({**store,'tgBankTransactions':'bad'}));request(expected=500)
 path.write_text(json.dumps({**store,'tgBankTransactions':{'TG1':{**tx,'amountNative':'bad'}}}));request(expected=500)
 path.write_text('{broken');request(expected=500)
 path.write_text(json.dumps({**store,'exportCandidates':{}}));request(expected=500)
 print('PASS TG pending endpoint: partial receipts/correspondent deductions, reversed source exclusion, source exporter, FI permission, corrupt-source error and unchanged books.')
