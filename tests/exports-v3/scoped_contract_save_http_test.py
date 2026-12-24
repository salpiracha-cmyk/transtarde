"""Exercise the real Exports operations endpoint against a disposable oversized book."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[2]
KEY = 'transtrade_export_v3_operational'
with tempfile.TemporaryDirectory(prefix='exports-scoped-save-') as tmp:
    app = Path(tmp)
    shutil.copytree(ROOT / 'api', app / 'api')
    for filename in ['backup_lib.php', 'inventory_reconciliation.php', 'product_stage.php']:
        shutil.copy(ROOT / filename, app / filename)
    (app / 'auth_store.php').write_text("""<?php
define('TT_DATA_DIR', __DIR__.'/data');
function tt_require_login(){
    if(in_array($_GET['actor']??'',['mill','other-mill'],true))return ['role'=>'Staff','id'=>11,'location'=>$_GET['actor']==='mill'?'TTI Rice Mills':'BRM Rice Mills','permissions'=>['Mill'=>['export'=>['View','Edit']]]];
    if(($_GET['actor']??'')==='operator')return ['role'=>'Exports','id'=>9,'full_name'=>'Fixture Operator','permissions'=>['Exports'=>['View','Create','Edit']]];
    if(in_array($_GET['actor']??'',['staff','bl','documents','coo'],true)){
        $permissions=['bags'=>['View','Create','Edit']];
        if($_GET['actor']==='bl')$permissions+=['bl'=>['View','Create','Edit'],'customs'=>['View','Create','Edit']];
        if($_GET['actor']==='documents')$permissions=['commercial'=>['View','Create','Edit'],'cover'=>['View','Create','Edit'],'tg'=>['View','Create','Edit']];
        if($_GET['actor']==='coo')$permissions=['coo'=>['View','Edit']];
        return ['role'=>'Staff','id'=>8,'full_name'=>'Fixture Exports Staff','permissions'=>['Exports'=>$permissions]];
    }
    return ['role'=>'Super Admin','id'=>7,'full_name'=>'Fixture Owner'];
}
function tt_verify_csrf($v){return $v==='fixture';}
function tt_ensure_data_dir(){}
function tt_release_read_session(){}
function tt_list_masters(){return is_file(TT_DATA_DIR.'/masters.json')?json_decode(file_get_contents(TT_DATA_DIR.'/masters.json'),true):[];}
function tt_create_master($type,$values){
    $masters=tt_list_masters();$id='fixture-'.(count($masters[$type]??[])+1);
    $masters[$type][]=['id'=>$id,'values'=>$values];file_put_contents(TT_DATA_DIR.'/masters.json',json_encode($masters));return $id;
}
function tt_audit(...$args){}
function tt_user_business_entity($u,$e,$a){return $u['role']!=='Staff'||$e==='TTI';}
function tt_user_can_module_action($u,$m,$i,$a){return $u['role']==='Super Admin'||($m==='Exports'&&$u['role']==='Exports')||in_array($a,$u['permissions'][$m][$i]??[],true);}
function tt_user_can_master($u,$i,$a){return $u['role']==='Super Admin';}
function tt_user_can_open_module($u,$m){return true;}
""")
    (app / 'data').mkdir()
    source = app / 'data' / 'operations.json'
    old = {'id':'OLD','ref':'OLD/001','seller':'TTI','issued':True,'qty':25,'paymentText':'Before'}
    shipment = {'id':'OLD-P','kind':'process','contractRef':'OLD/001','plannedQty':25,'bagOrders':[{'id':'B','historicalContent':'a'*(17*1024*1024)}]}
    workspace = {'contracts':[old], 'shipments':[shipment], 'customers':[{'id':'CU','nextSeq':1}], 'audits':[], 'fi':[]}
    source.write_text(json.dumps({'revision':4,'values':{KEY:json.dumps(workspace)},'meta':{KEY:{'version':4}}}))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    env = {key:value for key,value in os.environ.items() if not key.startswith('TT_DB_')}
    log = (app / 'server.log').open('w+')
    server = subprocess.Popen(['php','-d','memory_limit=256M','-S',f'127.0.0.1:{port}','-t',str(app)],env=env,stdout=log,stderr=log)
    url = f'http://127.0.0.1:{port}/api/operations.mysql.php?asset_refs=1'

    def send(version, changes, identity=None, staff=False, operator=False, bl=False, documents=False):
        body = dict(csrf='fixture',key=KEY,sourceModule='Exports',baseVersion=version,contractChanges=json.dumps(changes))
        if identity: body['contractSave']=identity
        data = json.dumps(body).encode()
        assert len(data)<4096
        try:
            with urlopen(Request(url+('&actor=documents' if documents else '&actor=bl' if bl else '&actor=operator' if operator else '&actor=staff' if staff else ''),data=data,headers={'Content-Type':'application/json'}),timeout=20) as response:
                return response.status, json.load(response)
        except HTTPError as error:
            return error.code, json.load(error)

    def register_notify(lot_id, party_ids, actor=''):
        endpoint=f'http://127.0.0.1:{port}/api/export_customers.php?actor={actor}'
        data=json.dumps(dict(csrf='fixture',action='register_bl_notifies',shipmentId=lot_id,partyIds=party_ids)).encode()
        try:
            with urlopen(Request(endpoint,data=data,headers={'Content-Type':'application/json'}),timeout=20) as response:
                return response.status,json.load(response)
        except HTTPError as error:
            return error.code,json.load(error)

    try:
        for _ in range(80):
            try:
                with socket.create_connection(('127.0.0.1',port),timeout=.1):
                    break
            except OSError:
                time.sleep(.05)
        wording = [{'action':'set','path':['contracts',{'id':'OLD'},'paymentText'],'value':'New wording'}]
        status, saved = send(4, wording)
        assert status==200, saved
        assert saved['keyVersion']==5
        state=json.loads(saved['value'])
        assert state['contracts'][0]['paymentText']=='New wording' and state['shipments'][0]['bagOrders']==shipment['bagOrders']
        assert send(4, wording)[0]==409
        draft={'id':'NEW','ref':'NEW/001','seller':'TTI','issued':False,'status':'Draft','customerId':'CU'}
        draft_audit={'id':'AUD-QA-DRAFT','area':'Sales Contract','action':'Draft created after Buyer & Reference','detail':'NEW/001','contractRef':'NEW/001'}
        status, saved=send(5,[
            {'action':'append','path':['contracts',None],'value':[draft]},
            {'action':'prepend','path':['audits',None],'value':[draft_audit]},
        ],{'id':'NEW','auditId':draft_audit['id'],'guards':{}})
        assert status==200 and saved['keyVersion']==6 and saved['contractReceipt']['auditId']==draft_audit['id'], saved
        premature={'id':'NEW-P','kind':'process','contractRef':'NEW/001','plannedQty':0}
        premature_status,premature_result=send(6,[
            {'action':'append','path':['shipments',None],'value':[premature]},
        ])
        assert premature_status==403 and 'Issue the sales contract' in premature_result['error'], premature_result
        issue_audit={**draft_audit,'id':'AUD-QA-ISSUE','action':'Created'}
        status,saved=send(6,[
            {'action':'set','path':['contracts',{'id':'NEW'},'issued'],'value':True},
            {'action':'set','path':['contracts',{'id':'NEW'},'status'],'value':'Awaiting Customer Confirmation'},
            {'action':'set','path':['contracts',{'id':'NEW'},'qty'],'value':50},
            {'action':'append','path':['shipments',None],'value':[premature]},
            {'action':'set','path':['customers',{'id':'CU'},'nextSeq'],'value':2},
            {'action':'prepend','path':['audits',None],'value':[issue_audit]},
        ],{'id':'NEW','auditId':issue_audit['id'],'processId':'NEW-P','guards':{'contracts':{'NEW':draft}}})
        assert status==200 and saved['keyVersion']==7 and saved['contractReceipt']['auditId']==issue_audit['id'], saved
        state=json.loads(saved['value'])
        assert state['contracts'][1]['issued'] and state['contracts'][1]['qty']==50
        assert state['shipments'][1]['plannedQty']==50
        assert len(state['shipments'])==2 and state['shipments'][0]['bagOrders']==shipment['bagOrders']
        assert state['customers'][0]['nextSeq']==2
        status,saved=send(7,[
            {'action':'set','path':['contracts',{'id':'NEW'},'qty'],'value':60},
            {'action':'append','path':['contracts',{'id':'NEW'},'versions',None],'value':[{'at':'2026-11-05T00:00:00Z','snapshot':{'qty':50}}]},
        ])
        assert status==200 and saved['keyVersion']==8, saved
        state=json.loads(saved['value'])
        assert state['shipments'][1]['plannedQty']==60 and state['contracts'][1]['qty']==60
        assert state['contracts'][1]['versions'][0]['snapshot']['qty']==50
        assert state['shipments'][0]['bagOrders']==shipment['bagOrders']
        original=state['contracts'][1]
        audit={'id':'AUD-QA-AMEND','area':'Sales Contract','action':'Amended','detail':'NEW/001','contractRef':'NEW/001'}
        identity={'id':'NEW','auditId':audit['id'],'processId':'NEW-P','guards':{'contracts':{'NEW':original}}}
        changes=[
            {'action':'set','path':['contracts',{'id':'NEW'},'paymentText'],'value':'Scoped payment'},
            {'action':'prepend','path':['audits',None],'value':[audit]},
        ]
        # An unrelated writer updates the same workspace after the editor opened.
        status,saved=send(8,[{'action':'set','path':['contracts',{'id':'OLD'},'paymentText'],'value':'Concurrent'}])
        assert status==200 and saved['keyVersion']==9, saved
        status,saved=send(8,changes,identity)
        assert status==200 and saved['keyVersion']==10 and saved['contractReceipt']=={'auditId':audit['id'],'id':'NEW'}, saved
        committed=json.loads(saved['value'])
        assert committed['contracts'][0]['paymentText']=='Concurrent' and committed['contracts'][1]['paymentText']=='Scoped payment'
        status,replay=send(8,changes,identity)
        assert status==200 and replay['keyVersion']==10 and replay['contractReceipt']==saved['contractReceipt'], replay
        assert len([a for a in json.loads(replay['value'])['audits'] if a['id']==audit['id']])==1
        changes[-1]['value'][0]['id']='AUD-QA-CONFLICT'
        identity['auditId']='AUD-QA-CONFLICT'
        assert send(8,changes,identity)[0]==409
        # Linked records must exist before the server returns a receipt.
        identity['processId']='MISSING'
        assert send(10,changes,identity)[0]==403
        persisted=json.loads(json.loads(source.read_text())['values'][KEY])
        assert persisted==committed
        existing={'id':'master-1','values':['Existing Company','EXIST','Export Buyer','Original Address']}
        masters=app/'data'/'masters.json'
        masters.write_text(json.dumps({'export_customers':[existing]}))
        notify_parties=[{'id':'np-existing','name':'EXISTING COMPANY','address':'Shipment-specific address','masterId':''},
                        {'id':'np-new','name':'Blue Port Handling','address':'Berth 4\nHarbour Road','email':'notify@example.com','masterId':''}]
        notify_fixture={'contracts':[old], 'shipments':[
            {'id':'NOTIFY-LOT','kind':'lot','contractRef':'OLD/001','seller':'TTI','bl':{'draftSaved':True,'additionalNotifyParties':notify_parties}},
            {'id':'OTHER-LOT','kind':'lot','contractRef':'OLD/001','seller':'BRM','bl':{'draftSaved':True,'additionalNotifyParties':notify_parties}},
            {'id':'CLOSED-LOT','kind':'lot','contractRef':'OLD/001','seller':'TTI','completed':True,'bl':{'draftSaved':True,'additionalNotifyParties':notify_parties}}]}
        source.write_text(json.dumps({'revision':11,'values':{KEY:json.dumps(notify_fixture)},'meta':{KEY:{'version':11}}}))
        with urlopen(url+'&actor=coo',timeout=20) as response:
            projected=json.loads(json.load(response)['values'][KEY])
        assert projected['shipments'][0]['bl']['additionalNotifyParties']==notify_parties
        assert register_notify('NOTIFY-LOT',['np-new'],'coo')[0]==403
        assert register_notify('NOTIFY-LOT',['np-new'],'bl')[0]==403
        assert register_notify('OTHER-LOT',['np-new'],'bl')[0]==404
        assert register_notify('CLOSED-LOT',['np-new'])[0]==404
        assert register_notify('NOTIFY-LOT',['missing'])[0]==422
        assert register_notify('NOTIFY-LOT',['np-existing','np-new'])==(200,{'ok':True,'created':1})
        assert register_notify('NOTIFY-LOT',['np-existing','np-new'])==(200,{'ok':True,'created':0})
        registered=json.loads(masters.read_text())['export_customers']
        assert registered[0]==existing and registered[1]['values'][3]=='Berth 4\nHarbour Road'
        assert json.loads(json.loads(source.read_text())['values'][KEY])==notify_fixture
        masters.unlink()
        # The real restricted Exports path sees one company, with hidden PO rows from another.
        def mill_line(ref, po, index, **extra):
            return {'contractRef':ref,'poNo':po,'line':index,'supplier':'Test Supplier',**extra}
        owner_po={'poNo':'PO-260006','lines':[{'brand':'Hidden'}]}
        staff_root={'contracts':[{'id':'A','ref':'A/001','seller':'TTI'},{'id':'B','ref':'B/001','seller':'BRM'}],
                    'shipments':[{'id':'S1','kind':'process','contractRef':'A/001','seller':'TTI','bagOrders':[]},
                                 {'id':'S2','kind':'process','contractRef':'B/001','seller':'BRM','bagOrders':[owner_po]}],
                    'millSync':{'newExportBags':[{'contractRef':'B/001','poNo':'PO-260006','lineId':i,'brand':'Hidden'} for i in (1,2)]}}
        source.write_text(json.dumps({'revision':20,'values':{KEY:json.dumps(staff_root)},'meta':{KEY:{'version':20}}}))
        po={'poNo':'PO-260007','issuedAt':'2026-11-06T09:00:00Z','lines':[{'brand':'First'},{'brand':'Second'}]}
        handoff={'action':'replaceBagPoLines','path':['millSync','newExportBags'],'shipmentId':'S1','contractRef':'A/001','poNo':po['poNo'],
                 'value':[mill_line('A/001',po['poNo'],i,brand=line['brand']) for i,line in enumerate(po['lines'],1)]}
        po_change={'action':'append','path':['shipments',{'id':'S1'},'bagOrders',None],'value':[po]}
        status,result=send(20,[po_change,handoff],staff=True)
        assert status==200 and result['keyVersion']==21,result
        public=json.loads(result['value'])
        assert [row['id'] for row in public['shipments']]==['S1']
        assert [row['line'] for row in public['millSync']['newExportBags']]==[1,2]
        original=json.loads(json.loads(source.read_text())['values'][KEY])
        assert original['shipments'][1]['bagOrders']==[owner_po] and len(original['millSync']['newExportBags'])==4
        shortened={**po,'lines':po['lines'][:1],'issuedAt':'2026-11-06T09:10:00Z'}
        update={'action':'set','path':['shipments',{'id':'S1'},'bagOrders',0],'value':shortened}
        status,result=send(21,[update,{**handoff,'value':handoff['value'][:1]}],staff=True)
        assert status==200 and result['keyVersion']==22,result
        persisted=json.loads(json.loads(source.read_text())['values'][KEY])
        assert len(persisted['millSync']['newExportBags'])==3
        assert any(row['brand']=='Hidden' for row in persisted['millSync']['newExportBags'])
        assert send(22,[update,{**handoff,'value':[handoff['value'][0]]*2}],staff=True)[0]==422
        assert send(22,[{**handoff,'shipmentId':'S2','contractRef':'B/001','value':[mill_line('B/001',po['poNo'],1)]}],staff=True)[0]==422
        # Existing freight audit events have no ID. The same legacy event may
        # occur twice, while renamed-contract history is hidden from staff.
        legacy={'at':'2026-09-30','type':'FREIGHT AGREEMENT','action':'Updated loading metadata',
                'before':{'bl':{'finalDocument':{'id':'DOC-OLD'},'gdRefs':[{'number':'GD-1'}]}},
                'after':{'loadingProgrammeNo':'LP-OLD'}}
        history=[legacy,dict(legacy),{'id':'AUD-HIDDEN','area':'Sales Contract','contractRef':'RENAMED/OLD','action':'Created'}]
        staff_root['audits']=history
        staff_root['shipments'][0]['bagOrders']=[]
        source.write_text(json.dumps({'revision':30,'values':{KEY:json.dumps(staff_root)},'meta':{KEY:{'version':30}}}))
        with urlopen(url+'&actor=operator') as response:
            visible=json.loads(json.load(response)['values'][KEY])
        assert len(visible['audits'])==2
        draft={'poNo':'PO-FORM','supplier':'Fixture Supplier','deliverTo':'TTI Rice Mills','requiredDate':'2026-11-15',
               'lines':[{'brand':'QA','tare':110,'artworkAttached':True,'artworkData':'fixture','totalBags':5656}]}
        form=subprocess.run(['node',str(ROOT/'tests/exports-v3/bag_po_request_fixture.js')],
                            input=json.dumps({'state':visible,'shipmentId':'S1','order':draft,'auditId':'AUD-FORM'}),
                            text=True,capture_output=True,check=True)
        request=json.loads(form.stdout)
        changes=request['changes']
        identity=request['identity']
        contract=visible['contracts'][0]
        identity['guards']={'bagOrders':visible['shipments'][0]['bagOrders'],
                            'contract':{field:contract.get(field) for field in ['ref','seller','qty','containers','packingUnit','packings']}}
        assert len(changes)==3,changes
        status,unrelated=send(30,[{'action':'set','path':['contracts',{'id':'B'},'paymentText'],'value':'Concurrent unrelated change'}],operator=True)
        assert status==200,unrelated
        status,result=send(30,changes,identity,operator=True)
        assert status==200,result
        persisted=json.loads(json.loads(source.read_text())['values'][KEY])
        assert persisted['audits'][:3]==history and len(persisted['audits'])==4
        assert persisted['shipments'][0]['bagOrders'][0]['poNo']=='PO-FORM'
        assert persisted['shipments'][1]==staff_root['shipments'][1]
        assert result['keyVersion']==32 and result['contractReceipt']['auditId']=='AUD-FORM'
        status,replay=send(30,changes,identity,operator=True)
        assert status==200 and replay['keyVersion']==32,replay
        conflicting=json.loads(json.dumps(changes).replace('AUD-FORM','AUD-CONFLICT'))
        assert send(30,conflicting,{**identity,'auditId':'AUD-CONFLICT'},operator=True)[0]==409
        assert len(json.loads(json.loads(source.read_text())['values'][KEY])['audits'])==4
        # History edits and invented legacy events remain rejected.
        assert send(32,[{'action':'set','path':['audits',0,'action'],'value':'Altered'}],operator=True)[0]==403
        assert send(32,[{'action':'prepend','path':['audits',None],'value':[legacy]}],operator=True)[0]==403
        # The same history is present when a contract is amended. A receipt
        # must survive the scoped projection and preserve every earlier event.
        amendment_audit={'id':'AUD-LEGACY-AMEND','area':'Sales Contract','action':'Amended','contractRef':'A/001'}
        status,result=send(32,[
            {'action':'set','path':['contracts',{'id':'A'},'paymentText'],'value':'Amended terms'},
            {'action':'prepend','path':['audits',None],'value':[amendment_audit]},
        ],{'id':'A','auditId':amendment_audit['id'],'guards':{}},operator=True)
        assert status==200 and result['contractReceipt']['auditId']==amendment_audit['id'],result
        after_amendment=json.loads(json.loads(source.read_text())['values'][KEY])
        assert after_amendment['audits'][:4]==persisted['audits']
        assert after_amendment['shipments']==persisted['shipments']
        assert after_amendment['contracts'][1]['paymentText']=='Concurrent unrelated change'
        # Export B/L output must not submit a cached Mill collection or change another company's PO.
        lot={'id':'LOT-BL','kind':'lot','parentProcessId':'S1','contractRef':'A/001','lotId':'A/001/L01','seller':'TTI',
             'bl':{'blNo':'CARRIER-ISSUED-1','draftSaved':False},'customs':{'saved':True,'gdRefs':[]}}
        after_amendment['shipments'].append(lot)
        mill_bags=json.dumps([{'id':42,'entity':'BRM','poNo':'PO-260006','mill':'BRM Rice Mills','received':12}])
        source.write_text(json.dumps({'revision':51,'values':{KEY:json.dumps(after_amendment),'tt30bags':mill_bags},
                                      'meta':{KEY:{'version':50},'tt30bags':{'version':1}}}))
        gd_refs=[{'number':'GD-QA','date':'2026-11-20'}]
        bl_draft={**lot['bl'],'draftSaved':True,'vessel':'MV FIXTURE','gdRefs':gd_refs}
        bl_event={'id':'AUD-QA-BL','area':'B/L Draft','action':'Saved','contractRef':'A/001'}
        bl_path=['shipments',{'id':'LOT-BL'}]
        bl_activity=[{'document':'B/L Draft','action':'Saved'}]
        status,result=send(50,[
            {'action':'set','path':bl_path+['bl'],'value':bl_draft},
            {'action':'set','path':bl_path+['customs','gdRefs'],'value':gd_refs},
            {'action':'set','path':bl_path+['documentActivity'],'value':bl_activity},
            {'action':'prepend','path':['audits',None],'value':[bl_event]},
        ],bl=True)
        assert status==200 and result['keyVersion']==51,result
        store=json.loads(source.read_text())
        assert store['values']['tt30bags']==mill_bags and store['meta']['tt30bags']['version']==1
        all_shipments=json.loads(store['values'][KEY])['shipments']
        assert all_shipments[:-1]==after_amendment['shipments'][:-1]
        assert all_shipments[-1]['bl']==bl_draft and all_shipments[-1]['customs']['gdRefs']==gd_refs
        print('PASS B/L save preserves cached Mill bag orders, carrier references and unrelated shipments')
        # Document output can save its fields without B/L edit rights or a Mill write.
        commercial={'saved':True,'status':'Final','invoiceNo':'CI-QA','date':'2026-11-20'}
        cover={'saved':True,'bank':'QA BANK','dispatchDate':'2026-11-20','frozen':False}
        for version, field, value in [(51,'commercial',commercial),(52,'covering',cover),(53,'tgdocs',{'saved':True,'covering':cover})]:
            event={'id':'AUD-QA-'+field,'area':field,'action':'Saved for printing','contractRef':'A/001'}
            changes=[
                {'action':'set','path':bl_path+[field],'value':value},
                {'action':'prepend','path':['audits',None],'value':[event]},
            ]
            assert send(version,changes,staff=True)[0]==403
            status,result=send(version,changes,documents=True)
            assert status==200 and result['keyVersion']==version+1,result
        store=json.loads(source.read_text())
        updated=json.loads(store['values'][KEY])['shipments']
        assert store['values']['tt30bags']==mill_bags and store['meta']['tt30bags']['version']==1
        assert updated[:-1]==all_shipments[:-1]
        assert updated[-1]['bl']==bl_draft and updated[-1]['customs']['gdRefs']==gd_refs
        assert updated[-1]['commercial']==commercial and updated[-1]['covering']==cover
        assert updated[-1]['tgdocs']['covering']==cover
        print('PASS document-scoped writes preserve permissions, carrier references, GDs, hidden Mill bags and other shipments')
        print('PASS actual Bag PO handler with legacy duplicate and hidden audit history, stable retry and immutable saved history')
        print('PASS restricted Exports staff can issue and update one Bag PO, preserve hidden POs and all distinct lines, and reject duplicate lines')
        print('PASS scoped Exports HTTP saves: 17 MiB book, draft and issue receipts, linked amendments, unrelated concurrent writes, retry and real conflicts')
        # Native loading uses committed physical records and returns a compact receipt.
        def sync_loading(source_id, actor='mill'):
            body={'csrf':'fixture','key':KEY,'sourceModule':'Milling','nativeLoadingId':str(source_id)}
            try:
                with urlopen(Request(url+'&actor='+actor,data=json.dumps(body).encode(),headers={'Content-Type':'application/json'}),timeout=20) as response:
                    return response.status,json.load(response)
            except HTTPError as error:
                return error.code,json.load(error)

        native_store=json.loads(source.read_text())
        native_root=json.loads(native_store['values'][KEY])
        kept_shipments=list(native_root['shipments'])
        physical=[]
        for i,(brand,product) in enumerate([('BRAND-A','IRRI-6 Rice'),('BRAND-B','Yellow Maize')],1):
            ref,lot_id,number=f'NATIVE/{i}',f'NATIVE-LOT-{i}',f'TTQU00000{i}-3'
            native_root['contracts'].append({'ref':ref,'seller':'TTI','product':product,'packings':[{'brand':brand,'size':50,'tare':90}]})
            native_root['shipments'].append({'id':lot_id,'kind':'lot','contractRef':ref,'lotId':ref+'/L01','containers':1,'plannedQty':28,
                'loadingPlan':{'allocations':[{'type':'Own', 'name':'TTI Rice Mills','containers':1,'weightPer':28}]},
                'millActuals':[{'number':number,'seal':'','bags':0,'millNetKg':0,'contributions':[{'id':f'TTI|{lot_id}|{number}|{brand}|','bags':0,'millNetKg':0}]}]})
            physical.append({'id':100+i,'_ttBridge':'exports','_ttShipmentId':lot_id,'_ttLotId':ref+'/L01','_ttBridgeIndex':0,'contractRef':ref,
                'entity':'TTI','mill':'TTI Rice Mills','brand':brand,
                'containers':[{'container':number,'seal':f'SEAL-{i}','bags':560 if i==1 else 0,'weight':27980+i,'gate':'EGP-001'}]})
        native_store['values'].update({KEY:json.dumps(native_root),'tt30ship':json.dumps(physical)})
        source.write_text(json.dumps(native_store))
        assert sync_loading(101,'staff')[0]==403
        assert sync_loading(101,'other-mill')[0]==403
        assert sync_loading(999)[0]==403
        for i in [1,2]:
            status,result=sync_loading(100+i)
            assert status==200 and result['nativeLoading']=={'shipmentId':str(100+i),'containers':1},result
            assert 'value' not in result,result.keys()
            status,replay=sync_loading(100+i)
            assert status==200 and replay['keyVersion']==result['keyVersion'],replay
        saved_native=json.loads(source.read_text())
        assert saved_native['values']['tt30ship']==native_store['values']['tt30ship']
        result_root=json.loads(saved_native['values'][KEY])
        assert result_root['shipments'][:-2]==kept_shipments
        assert len(result_root['audits'])==len(native_root['audits'])+2
        for i,lot in enumerate(result_root['shipments'][-2:],1):
            actual,=lot['millActuals']
            assert actual['seal']==f'SEAL-{i}' and actual['millNetKg']==27980+i and len(actual['contributions'])==1,actual
            assert actual['documentNetKg']==(28000 if i==1 else 27982),actual
        print('PASS compact native loading scopes access and changes to saved rice and maize instructions, preserves unrelated rows, and retries without duplicates')
    except Exception:
        log.seek(0)
        print(log.read()[-6000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        log.close()
