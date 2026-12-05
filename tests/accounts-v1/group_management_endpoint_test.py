"""Exercise shared assessment persistence, conflicts and access against disposable books."""
import json, pathlib, shutil, subprocess, tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='group-management-') as tmp:
 root=pathlib.Path(tmp);shutil.copytree(ROOT/'api',root/'api');shutil.copytree(ROOT/'accounts',root/'accounts');(root/'data').mkdir();(root/'directors').mkdir();shutil.copy(ROOT/'directors/costing-profiles.json',root/'directors/costing-profiles.json')
 (root/'auth_store.php').write_text('''<?php
define('TT_DATA_DIR',__DIR__.'/data');define('TT_DB_HOST','');
function tt_require_login(){return ['id'=>1,'username'=>'Fixture','role'=>($_GET['mode']??'')==='super'?'Super Admin':'Staff'];}
function tt_user_can_module_action($u,$m,$i,$a){$mode=$_GET['mode']??'all';return $mode==='create'?$a!=='Edit':($mode==='read'?$a==='View':true);}
function tt_user_can_access_entity($u,$e,$a){return ($_GET['mode']??'')!=='limited'||$e!=='TG';}
function tt_user_business_entity($u,$e,$a='View'){return tt_user_can_access_entity($u,$e,$a);}
function tt_release_read_session(){}function tt_verify_csrf($v){return $v==='fixture';}function tt_accounts_input(){return $GLOBALS['fixtureBody'];}
''')
 books={'revision':7,'journals':{'BOOK1':{'id':'BOOK1','entity':'TTI','status':'Posted','date':'2026-10-01','lines':[{'account':'1110','debit':100,'credit':0}]}}};path=root/'data/accounts.json';path.write_text(json.dumps(books));before=path.read_bytes()
 (root/'runner.php').write_text("""<?php
$r=json_decode(stream_get_contents(STDIN),true);$_GET=$r['query'];$_SERVER['REQUEST_METHOD']=$r['body']===null?'GET':'POST';$GLOBALS['fixtureBody']=json_encode($r['body']);register_shutdown_function(function(){fwrite(STDERR,'STATUS:'.(http_response_code()?:200));});require __DIR__.'/api/group_management.php';
""")
 def req(body=None,mode='all',kind='CASHFLOW',origin='accounts',postId=None,date='2026-10-17',worksheet=False):
  query={'kind':kind,'date':date,'mode':mode,'origin':origin};data=None if body is None else {'csrf':'fixture','kind':kind,'date':date,**body}
  if postId is not None:query['postId']=postId
  if worksheet:query['worksheet']='1'
  r=subprocess.run(['php',str(root/'runner.php')],input=json.dumps({'query':query,'body':data}),text=True,capture_output=True,check=True)
  return int(r.stderr.rsplit('STATUS:',1)[1]),json.loads(r.stdout)
 def save(section,version=0,requestKey='fixture-save-001',**extra):return {'action':'save-section','section':section,'version':version,'requestKey':requestKey,**extra}
 try:
  status,d=req()
  assert status==200,d;assert not (root/'data/group-management.json').exists();assert not (root/'data/group-management.json.lock').exists(),'GET created report storage'
  status,detail=req(postId='BOOK1');assert status==200 and detail['post']['lines'][0]['debit']==100,detail
  assert req(postId='MISSING')[0]==422
  assert req(postId='BOOK1',mode='limited')[0]==403
  assert not (root/'data/group-management.json.lock').exists(),'Drilldown created report storage'
  assert req(mode='limited')[0]==403
  assert req(mode='limited',origin='directors')[0]==403,'Directors origin bypassed company restriction'
  h=save('header',data={'rates':{'AED':76,'USD':280}});status,d=req(h,mode='create');assert status==200,d
  assert req(save('header',1,'fixture-save-002',data={'rates':{'AED':77}}),mode='create')[0]==403,'Create-only changed existing section'
  assert req(h,mode='create')[0]==403,'Retry with lost permission must not write'
  # First successful request can be replayed by an editor without repeating the save.
  status,d=req(h);assert status==200 and d['result']['duplicate'],d
  row={'id':'MANUAL-001','label':'Cash adjustment','amount':100,'currency':'PKR'}
  b=save('financials',requestKey='fixture-fin-001',rows=[row]);status,d=req(b);assert status==200,d;report=(root/'data/group-management.json').read_bytes()
  status,d=req(save('financials',0,'fixture-save-003',rows=[dict(row,amount=200)]));assert status==409,d;assert (root/'data/group-management.json').read_bytes()==report
  status,d=req(save('financials',1,'fixture-save-004',rows=[dict(row,amount=200)],complete=True,reviewConfirmed=True),origin='directors');assert status==200,d;assert d['summary']['totalPKR']==200
  status,d=req(save('financials',2,'fixture-save-005',rows=[dict(row,amount=300)]));assert status==422,d
  status,d=req(save('financials',2,'fixture-save-006',rows=[dict(row,amount=300)],reason='Correct amount'));assert status==200,d
  assert req(save('adjustments',requestKey='fixture-adj-001',rows=[row]),mode='read')[0]==403
  assert req(save('adjustments',rows=[row],csrf='bad'))[0]==419
  assert req(save('adjustments',requestKey='fixture-adj-001',rows=[row]))[0]==422,'Duplicate source allowed across sections'
  status,d=req();assert status==200 and d['record']['sections']['financials']['rows'][0]['amount']==300,d
  source=d['source']['rows'][0];source['amount']=50;source['originalAmount']=999;source['source']='forged'
  status,d=req(save('financials',3,'fixture-fin-002',rows=[source],reason='Reviewed valuation'));assert status==200,d
  saved=d['record']['sections']['financials']['rows'][0];assert saved['amount']==50 and saved['originalAmount']==100 and saved['source']=='Accounts journals',saved
  source['id']='BOOK-forged';status,d=req(save('adjustments',0,'fixture-adj-002',rows=[source]));assert status==422,d
  run={'id':'ACTUAL-1','entity':'TTI','millName':'Selected Mill','date':'2026-09-21','variety':'IRRI-6','rawInputs':[{'grossKg':1000}],'rows':[{'product':'Ready Rice — Test','systemKg':600},{'product':'B2','systemKg':400}]}
  (root/'data/operations.json').write_text(json.dumps({'revision':4,'values':{'tt30prod':json.dumps([run])}}));ops_before=(root/'data/operations.json').read_bytes()
  scenario={'commodity':'RICE','fx':280,'saleUSDPerMT':600,'purchaseRate':100,'purchaseUnit':'KG','outputs':[{'product':'READY','kind':'finished','recoveryPct':60},{'product':'B2','kind':'byproduct','recoveryPct':40,'ratePKRPerKg':50}],'actualSelection':{'enabled':True,'entity':'TTI','from':'2026-09-01','to':'2026-09-30','mill':'Selected Mill','variety':'IRRI-6'},'actualComparison':{'readyRecoveryPct':999}}
  status,d=req(save('costing',requestKey='fixture-actual-001',data=scenario),kind='COSTING');assert status==200,d
  actual=d['record']['sections']['costing']['data']['actualComparison'];assert actual['sourceRunIds']==['ACTUAL-1'] and actual['readyRecoveryPct']==60 and actual['productionCostPKRPerMT'] is None,actual
  assert actual['accountsRevision']==7 and actual['operationsRevision']==4,'Report revision replaced original source revision'
  assert path.read_bytes()==before and (root/'data/operations.json').read_bytes()==ops_before,'Comparison changed original sources'
  persisted=json.loads((root/'data/group-management.json').read_text());assert 'journals' not in persisted and path.read_bytes()==before,'Assessment changed canonical books'
  # The completed annual form records one assessment debit in its control ledger, never another expense journal.
  status,d=req(save('header',requestKey='zakat-header-001',data={'rates':{},'hijriYear':'1448','ramadanDateConfirmed':True,'openingCarryPKR':-50}),kind='ZAKAT');assert status==200,d
  for name,rows in [('financials',[{'id':'Z-WEALTH','label':'Reviewed wealth','amount':10000}]),('properties',[]),('gold',[{'id':'G-'+str(i),'label':'Gold '+str(i),'type':'GOLD','holder':'Wife '+str(i),'purity':'22K','grams':0,'ratePerGram':0} for i in range(1,4)]),('shares',[]),('adjustments',[])]:
   status,d=req(save(name,requestKey='zakat-'+name+'-001',rows=rows,complete=True,reviewConfirmed=True),kind='ZAKAT');assert status==200,d
  ledger=d['summary']['controlLedger'];assert ledger['assessmentRecorded'] and ledger['annualDebitPKR']==250 and ledger['paidExpensePKR']==0 and ledger['balancePKR']==200,ledger
  assert ledger['rows'][1]['reference']=='ZAKAT|2026-10-17' and ledger['rows'][1]['debitPKR']==250
  saved_report=(root/'data/group-management.json').read_bytes();status,replay=req(save('adjustments',requestKey='zakat-adjustments-001',rows=[],complete=True,reviewConfirmed=True),kind='ZAKAT');assert status==200 and replay['result']['duplicate'] and (root/'data/group-management.json').read_bytes()==saved_report
  assert path.read_bytes()==before and (root/'data/operations.json').read_bytes()==ops_before,'Annual control debit must not duplicate monetary journals or stock'
  status,d=req(save('header',requestKey='compare-header-001',data={'rates':{'AED':76,'USD':280}}),date='2026-10-18');assert status==200,d
  status,d=req(save('financials',requestKey='compare-financials-001',rows=[{'id':'NEW-REPORT','label':'Reviewed position','amount':400,'currency':'PKR'}]),date='2026-10-18');assert status==200,d
  comparison=d['record']['cashflowComparison'];assert comparison['available'] and comparison['previousDate']=='2026-10-17' and comparison['previousTotalPKR']==50 and comparison['currentTotalPKR']==400,comparison
  frozen_report=(root/'data/group-management.json').read_bytes();status,d=req(date='2026-10-18');assert status==200 and d['record']['cashflowComparison']==comparison and (root/'data/group-management.json').read_bytes()==frozen_report
  assert path.read_bytes()==before,'Comparison must not create journal entries'
  print('PASS shared group report GET zero writes; own atomic store; row persistence, section conflicts, permission/CSRF checks, duplicate protection and original books unchanged')
  assessment_date='2026-02-19'
  report_path=root/'data/group-management.json'
  saved=json.loads(report_path.read_text())
  saved['groupManagementRecords']['DAILY|'+assessment_date]={'kind':'DAILY','date':assessment_date,'sections':{
   'daily':{'complete':True,'version':1,'data':{'cashOnly':True,'source':{'financials':{
    'cashflowBasis':'PARTY_V2','rows':[{'label':'Bank','account':'1110','entity':'TTI','currency':'PKR','amount':100000}]
   }}}}
  }}
  report_path.write_text(json.dumps(saved))
  opening=report_path.read_bytes()
  def annual(body=None,mode='all',selected=assessment_date,origin='directors',worksheet=True):
   return req(body,mode=mode,kind='ZAKAT',date=selected,origin=origin,worksheet=worksheet)
  code,p=annual();assert code==200 and p['source']['cash']['amountPKR']==100000,p
  assert report_path.read_bytes()==opening
  post={'action':'post-zakat-sheet','requestKey':'worksheet-fixture-001','version':0,'sourceStamp':p['source']['stamp'],
   'hijriYear':'1447','ramadanDateConfirmed':True,'rows':[
    {'id':'MANUAL-LOAN','type':'LOAN','sign':'+','label':'Personal loan','currency':'PKR','amount':20000}
   ]}
  assert annual(post,mode='limited')[0]==403
  assert annual(post,mode='read')[0]==403
  assert annual({**post,'sourceStamp':'changed'})[0]==409
  code,p=annual(post);assert code==200 and p['summary']['controlLedger']['annualDebitPKR']==3000,p
  completed=report_path.read_bytes()
  assert annual(post,origin='accounts')[0]==200,'Both origins see the same assessment and deduplicate'
  assert report_path.read_bytes()==completed
  assert annual({**post,'requestKey':'worksheet-fixture-002'})[0]==409
  assert annual(save('header',1),worksheet=False)[0]==422
  assert path.read_bytes()==before,'Posting the annual worksheet must preserve company books'
  print('PASS Annual Zakat endpoint permissions, one assessment, duplicate/revision checks and original books unchanged')

 finally:pass
