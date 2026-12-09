"""Party statements against the real endpoint, using disposable books only."""
import json, os, pathlib, shutil, socket, subprocess, tempfile, time
import urllib.request, urllib.error, urllib.parse

ROOT = pathlib.Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='party-ledger-qa-') as temp:
    root = pathlib.Path(temp)
    shutil.copy(ROOT/'document_filenames.php',root/'document_filenames.php')
    for folder in ['api', 'data', 'accounts']:
        (root/folder).mkdir()
    for name in ['report_workload.php', 'journal_activity_core.php','supplier_opening_core.php','accounts_subaccounts_core.php','accounts_receipts_core.php','accounts_ledger_visibility.php','assets_registry_core.php','service_ledger_groups.php','accounts_ledger_browser.php','accounts_ledger_pagination.php','accounts_ledger_page_cache.php','accounts_read_policy.php','accounts_post_delete_core.php','accounts_post_delete_tg.php','tg_native_currency.php', 'accounts_reference.php', 'accounts_search.php', 'tg_remittance_core.php', 'fi_credit_advice_link.php', 'receipt_invoice_links.php','customer_receivables_core.php', 'tg_native_currency.php']:
        shutil.copy(ROOT/'api'/name, root/'api'/name)
    for path in (ROOT/'accounts').glob('*.json'):
        shutil.copy(path, root/'accounts'/path.name)
    shutil.copy(ROOT/'accounts/all-ledgers-ui.js',root/'accounts/all-ledgers-ui.js')
    shutil.copy(ROOT/'accounts/print-dialog.js',root/'accounts/print-dialog.js')
    (root/'accounts/index.html').write_text('''<!doctype html><html><head></head><body>
    <script src="print-dialog.js"></script><script src="all-ledgers-ui.js"></script><script>localStorage.setItem('tt_accounts_entity','TTI');
    window.TT_ALL_LEDGERS.open('','party');</script></body></html>''')
    (root/'auth_store.php').write_text('''<?php
    define('TT_DATA_DIR',__DIR__.'/data');
    function tt_require_login(){return ['id'=>1,'role'=>'Staff','permissions'=>['Accounts'=>'all']];}
    function tt_read_store(){return ['masters'=>tt_list_masters()];}
    function tt_user_can_open_module($u,$m){return ($_GET['denyModule']??'')!=='1';}
    function tt_user_can_access_entity($u,$e,$a){return ($e!=='BRM'||isset($_GET['postingActions']))&&($a==='View'||!isset($_GET['viewOnly']));}
    function tt_user_accounts_entities($u){return isset($_GET['postingActions'])?['TTI','TG','BRM']:['TTI','TG'];}
    function tt_list_masters(){return ['business_parties'=>[['id'=>'P1','values'=>['ACME Rice','HKM']]]];}
    ''')
    # Exercise the actual production permission helper with this disposable identity.
    import re
    auth_source=(ROOT/'auth_store.php').read_text()
    with (root/'auth_store.php').open('a') as auth_fixture:
        for name in ['tt_user_can_module_action','tt_post_workflow_icons','tt_post_correction_allowed']:
            auth_fixture.write('\n'+re.search(r'function '+name+r'\([^\n]*\n.*?\n}',auth_source,re.S).group(0)+'\n')
    def line(account, debit=0, credit=0, **extra):
        return dict(account=account, debit=debit, credit=credit, **extra)
    def journal(id, date, lines, entity='TTI', **extra):
        return dict(id=id, date=date, entity=entity, status='Posted', lines=lines,
                    reference=id, narration='TEST '+id, totalDebit=sum(x['debit'] for x in lines),totalCredit=sum(x['credit'] for x in lines),**extra)
    books = {'journals': {
        'POST-2026-00001': journal('POST-2026-00001','2026-06-30',[
            line('2110',credit=100,counterparty='ACME Rice'),line('1310',debit=100)],meta={'supplier':'ACME Rice'}),
        'POST-2026-00002': journal('POST-2026-00002','2026-07-01',[
            line('2110',debit=40,counterparty='P1'),line('1110',credit=40)],meta={'supplier':'ACME Rice','chequeNo':'A-58129043','bankPaymentMethod':'CHEQUE'}),
        'POST-2026-00003': journal('POST-2026-00003','2026-07-02',[
            line('1210',debit=30,subledger='ACME Rice'),line('4100',credit=30)]),
        'POST-2026-00004': journal('POST-2026-00004','2026-07-03',[
            line('1250',debit=10,party=' acme   rice '),line('1110',credit=10)]),
        'POST-2026-00005': journal('POST-2026-00005','2026-07-04',[
            line('2110',credit=7),line('1310',debit=7)]),
        'POST-2026-00006': journal('POST-2026-00006','2026-07-04',[
            line('2140',credit=15),line('6800',debit=15)],meta={'payee':'','supplierBillId':'B1'}),
        'POST-2026-00007': journal('POST-2026-00007','2026-07-05',[
            line('2110',credit=900,counterparty='SECRET BRM'),line('1310',debit=900)],entity='BRM'),
        'POST-2026-00008': journal('POST-2026-00008','2026-08-01',[
            line('2110',credit=50,counterparty='ACME Rice'),line('1310',debit=50)]),
        'POST-2026-00009': journal('POST-2026-00009','2026-07-05',[
            line('1210',debit=500,customer='Draft customer'),line('4100',credit=500)]),
        'POST-2026-00010': journal('POST-2026-00010','2026-07-06',[
            line('2500',credit=367,counterparty='TTI',currency='USD',nativeDebit=0,nativeCredit=100),line('1310',debit=367)],entity='TG',meta={'currency':'USD'}),
        'POST-2026-00011': journal('POST-2026-00011','2026-07-07',[
            line('2500',debit=36.7,counterparty='TTI',currency='USD'),line('1110',credit=36.7)],entity='TG',meta={'currency':'USD'}),
    }, 'supplierBills': {'B1': {'vendor':'ACME Rice'}}}
    books['creditCardMasters']={'C1':{'entity':'TTI','cardName':'Fixture card'}}
    books['creditCardStatements']={'S1':{'entity':'TTI','cardMasterId':'C1','cardName':'Fixture card'}}
    books['journals']['POST-2026-00012']=journal('POST-2026-00012','2026-07-10',[line('2400',credit=25,statementId='S1',cardMasterId='C1'),line('6900',debit=25)],sourceType='CREDIT_CARD_STATEMENT')
    books['journals']['POST-2026-00013']=journal('POST-2026-00013','2026-07-11',[line('2400',debit=25,statementId='S1',cardMasterId='C1'),line('1110',credit=25)],sourceType='CREDIT_CARD_PAYMENT')
    books['exportCandidates']={'CAND1':{'entity':'TTI','meta':{'vendor':'ACME Rice'}}}
    books['journals']['POST-2026-00014']=journal('POST-2026-00014','2026-07-12',[line('6500',debit=3),line('6900',credit=3)],meta={'candidateId':'CAND1'})
    books['journals']['POST-2026-00009']['status']='Draft'
    path=root/'data/accounts.json';path.write_text(json.dumps(books));original=path.read_bytes()
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    env=os.environ.copy()
    for key in ['TT_DB_HOST','TT_DB_NAME','TT_DB_USER','TT_DB_PASS']:env.pop(key,None)
    server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    timing=[]
    def get(**extra):
        params=dict(entity='TTI',category='party',from_='2026-07-01',to='2026-07-31')
        params.update(extra);params['from']=params.pop('from_')
        url=f'http://127.0.0.1:{port}/api/accounts_ledger_browser.php?'+urllib.parse.urlencode(params)
        try:
            with urllib.request.urlopen(url,timeout=5) as response:
                timing.append(response.headers.get('Server-Timing',''))
                raw=response.read();return response.status, raw.decode() if params.get('format')=='csv' else json.loads(raw)
        except urllib.error.HTTPError as err:return err.code,json.load(err)
    try:
        for _ in range(40):
            try:status,result=get();break
            except urllib.error.URLError:time.sleep(.1)
        assert status==200 and result['rows']==[], result
        assert set(result['parties'])=={'ACME Rice','Fixture card'}, result
        assert result['missingPartyLines']==1
        assert len(result['unmatchedPartyRows'])==1 and result['unmatchedPartyRows'][0]['account']=='2110',result
        status,card=get(party='Fixture card');assert status==200 and len(card['rows'])==2 and card['closing']==0,card
        status,result=get(party='acme rice')
        assert status==200, result
        assert result['opening']==-100 and result['closing']==-35, result
        assert sum(r['debit'] for r in result['rows'])==80 and sum(r['credit'] for r in result['rows'])==15, result
        assert {r['account'] for r in result['rows']}=={'2110','1210','1250','2140'}
        assert result['rows'][0]['voucher']=='POST-2026-00002'
        assert result['rows'][-1]['voucher']=='POST-2026-00006'
        assert result['rows'][-1]['balance']==-35
        assert get(party='ACME Rice',q='2')[1]['rows'][0]['voucher']=='POST-2026-00002'
        # Exercise real cache reads against disposable data, including invalidation
        # when an existing posting changes without increasing the book revision.
        ledger_args=dict(category='other',account='2110')
        cache_books=json.loads(original)
        for number in range(100,205):
            post=f'POST-2026-{number:05d}'
            cache_books['journals'][post]=journal(post,'2026-07-21',[
                line('2110',debit=12),line('1110',credit=12)])
        path.write_text(json.dumps(cache_books))
        baseline=[get(page=page,**ledger_args)[1] for page in (1,2,3)]
        release=root/'.transtrade-release';release.write_text('a'*40)
        assert get(page=1,**ledger_args)[1]==baseline[0]
        for page in (2,3):
            assert get(page=page,**ledger_args)[1]==baseline[page-1]
            assert timing[-1]=='ledger-page-cache;desc=hit'
        changed=cache_books['journals']['POST-2026-00110']
        changed['lines'][0]['debit']=15;changed['lines'][1]['credit']=15
        changed['totalDebit']=changed['totalCredit']=15
        path.write_text(json.dumps(cache_books))
        status,updated=get(page=2,**ledger_args)
        assert status==200 and timing[-1]=='' and updated['closing']==baseline[1]['closing']+3
        assert get(page=2,denyModule='1',**ledger_args)[0]==403
        release.unlink();path.write_bytes(original)
        fixture=json.loads(path.read_text())
        j=journal('POST-2026-01999','2026-07-15',[line('1110',credit=12,bankAccountId='BANK-1'),line('6900',debit=12)],meta={'publicPostId':'POST-2026-01239'})
        fixture['journals'][j['id']]=j;path.write_text(json.dumps(fixture));snapshot=path.read_bytes()
        for term in ['239','1239','01239']:
            status,found=get(category='other',account='POSTS',q=term)
            assert status==200 and any(r['voucher']==j['id'] for r in found['rows']),(term,found)
            url=f'http://127.0.0.1:{port}/api/accounts_search.php?'+urllib.parse.urlencode({'entity':'TTI','q':term})
            with urllib.request.urlopen(url,timeout=5) as response: searched=json.load(response)
            assert any(r['data'].get('id')==j['id'] for r in searched['results']),(term,searched)

        assert path.read_bytes()==snapshot,'Suffix search must not change saved vouchers'
        path.write_bytes(original)

        brm_post='POST-2026-98761'
        tg_post='POST-2026-98762'
        books['journals'][brm_post]=journal(brm_post,'2026-07-15',[line('6910',debit=100),line('1110',credit=100)],entity='BRM',sourceType='DIRECT_EXPENSE_PAYMENT',meta={'generalExpenseId':'EXP1','directExpense':True})
        books['generalExpenses']={'EXP1':{'entity':'BRM','journalId':brm_post,'expenseType':'DIRECT'}}
        books['journals'][tg_post]=journal(tg_post,'2026-07-15',[line('6910',debit=100),line('1110',credit=100)],entity='TG',sourceType='BANK_ENTRY')
        path.write_text(json.dumps(books));action_fixture=path.read_bytes()
        for company,post_id in [('BRM',brm_post),('TG',tg_post)]:
            for view_only in [False,True]:
                params={'entity':company,'q':post_id,'postingActions':'1'}
                if view_only:params['viewOnly']='1'
                url=f'http://127.0.0.1:{port}/api/accounts_search.php?'+urllib.parse.urlencode(params)
                with urllib.request.urlopen(url,timeout=5) as response: actions=json.load(response)['results'][0]['postingActions']
                assert actions=={'entity':company,'publicPostId':post_id,'canEdit':not view_only,'canDelete':not view_only},actions
        assert path.read_bytes()==action_fixture,'Loading posting actions must preserve both company books'
        path.write_bytes(original)

        assert get(party='ACME Rice',postId='POST-2026-00002')[1]['post']['lines'][1]['account']=='1110'
        assert get(party='HKM')[1]['closing']==-35, 'Saved party codes resolve to the same canonical ledger'
        status,register=get(category='other',account='POSTS');assert status==200 and any(r['voucher']=='POST-2026-00003' for r in register['rows']), 'Non-cash journals must be in the Post ID Register'
        headings={row['voucher']:row['party'] for row in register['rows']}
        assert headings['POST-2026-00014']=='ACME Rice','Accepted source candidate must name its supplier in the register'
        assert headings['POST-2026-00006']=='ACME Rice','Source-linked supplier bill must name the party in the register'
        assert headings['POST-2026-00004']=='acme   rice','Explicit party survives without an invented ledger label'
        assert get(party='SECRET BRM')[0]==422
        assert get(entity='BRM')[0]==403
        assert get(entity='ALL')[0]==403
        status,all_posts=get(entity='ALL',category='other',account='POSTS');assert status==200 and all_posts['currency']=='MIXED',all_posts
        assert set(all_posts['registerEntities'])=={'TTI','TG'} and all(row['entity']!='BRM' for row in all_posts['rows'])
        assert any(row['entity']=='TG' and row['bookCurrency']=='USD' and row['credit']==100 for row in all_posts['rows'])
        assert all(row['bookCurrency']=='PKR' for row in all_posts['rows'] if row['entity']=='TTI')
        status,tg_posts=get(entity='ALL',category='other',account='POSTS',registerEntity='TG');assert status==200 and tg_posts['currency']=='AED' and all(row['entity']=='TG' for row in tg_posts['rows'])
        assert get(entity='ALL',category='other',account='POSTS',registerEntity='BRM')[0]==403
        status,post_csv=get(entity='ALL',category='other',account='POSTS',format='csv');assert status==200 and 'Book currency' in post_csv and 'USD' in post_csv and 'PKR' in post_csv and 'Subtotal' in post_csv and 'SECRET BRM' not in post_csv
        sample=json.loads(original)
        buyer_name, broker_name = 'Fixture Powder Buyer', 'Fixture Powder Broker'
        payment, sale, application, mismatched = ('POST-2026-00021','POST-2026-00022','POST-2026-00023','POST-2026-00024')
        prior_sale, prior_payment, prior_application = ('POST-2026-00025','POST-2026-00026','POST-2026-00027')
        sample['journals'].update({
            prior_sale: journal(prior_sale,'2026-11-12',[
                line('1220',debit=222704,party=buyer_name,broker=broker_name),line('4300',credit=222704)],sourceType='LOCAL_SALE_RECOGNIZED'),
            prior_payment: journal(prior_payment,'2026-11-13',[
                line('2510',credit=222704,party=buyer_name),line('1110',debit=222704)],sourceType='LOCAL_SALE_PAYMENT_APPROVED'),
            prior_application: journal(prior_application,'2026-11-13',[
                line('2510',debit=222704,party=buyer_name),line('1220',credit=222704,party=buyer_name)],sourceType='LOCAL_SALE_ADVANCE_APPLIED'),
            payment: journal(payment,'2026-12-07',[
                line('2510',credit=400000,party=buyer_name),line('1110',debit=400000)],sourceType='LOCAL_SALE_PAYMENT_APPROVED'),
            sale: journal(sale,'2026-12-07',[
                line('1220',debit=397234,counterparty=buyer_name,broker=broker_name),line('4300',credit=397234),
                line('5600',debit=500),line('2120',credit=500,broker=broker_name,party=buyer_name)],
                sourceType='LOCAL_SALE_RECOGNIZED',meta={'party':buyer_name,'broker':broker_name}),
            application: journal(application,'2026-12-08',[
                line('2510',debit=397234,party=buyer_name),line('1220',credit=397234,party=buyer_name)],sourceType='LOCAL_SALE_ADVANCE_APPLIED'),
            mismatched: journal(mismatched,'2026-12-09',[
                line('2510',debit=15,party=buyer_name),line('1220',credit=15,party='Different Buyer')],sourceType='LOCAL_SALE_ADVANCE_APPLIED'),
        })
        before=path.read_bytes()
        path.write_text(json.dumps(sample))
        local_period={'from_':'2026-12-01','to':'2026-12-08'}
        status,statement=get(party=buyer_name,**local_period)
        assert status==200 and statement['closing']==-2766,statement
        assert {row['voucher'] for row in statement['rows']}=={payment,sale},statement
        first_period=get(party=buyer_name,from_='2026-11-13',to='2026-11-30')[1]
        assert first_period['opening']==222704 and first_period['closing']==0,first_period
        status,broker=get(party=broker_name,**local_period)
        assert status==200 and broker['closing']==-500 and len(broker['rows'])==1,broker
        assert application not in get(party=buyer_name,format='csv',**local_period)[1]
        registered={row['voucher']:row['party'] for row in get(category='other',account='POSTS',**local_period)[1]['rows']}
        assert registered[sale]==registered[application]==buyer_name,registered
        assert any(row['voucher']==application for row in get(category='other',account='2510',**local_period)[1]['rows'])
        assert any(row['voucher']==mismatched for row in get(party=buyer_name,from_='2026-12-01',to='2026-12-09')[1]['rows'])
        assert path.read_bytes()==json.dumps(sample).encode()
        path.write_bytes(before)
        assert get(denyModule='1')[0]==403
        assert get(party='ACME Rice',account='2110')[0]==422
        assert get(from_='2026-08-01',to='2026-07-01')[0]==422
        assert get(category='other',account='1110')[1]['rows'], 'Existing account-head ledger remains available'
        status,reference_search=get(party='ACME Rice',q='58129043')
        assert status==200 and len(reference_search['rows'])==1 and reference_search['rows'][0]['displayReference']=='Cheque A-58129043',reference_search
        status,csv=get(party='ACME Rice',format='csv')
        assert status==200 and 'ACME Rice' in csv and 'SECRET BRM' not in csv and 'Cheque A-58129043' in csv
        status,tg=get(entity='TG',party='TTI',currency='USD')
        assert status==200 and tg['balanceUnavailable'] and tg['closing'] is None, tg
        assert all(r['balance'] is None for r in tg['rows'])
        assert get(entity='TG',party='TTI',currency='AED')[1]['closing']==0,'AED native ledger must exclude USD postings'
        status,tg_books=get(entity='TG',category='other',account='2500')
        assert status==200 and abs(tg_books['closing']-(-330.3))<.005,'Existing no-currency integrations retain the historical AED account balance'
        assert path.read_bytes()==original,'Party ledger reads must not change journals or book balances'
        books['exportCandidates']={'CF-BUYER':{'id':'CF-BUYER','entity':'TTI','candidateType':'CUSTOMER_EXPORT_SALE','transactionCurrency':'USD','transactionAmount':600,'pendingValuation':True,'journalId':'','counterparty':'Ali Sulaiman','meta':{'customer':'Ali Sulaiman','contractRef':'CF-1','commercialInvoiceNo':'CF-INV-1','commercialInvoiceDate':'2026-06-30','invoiceOriginalAmount':1000,'receivedBeforeCutoff':400,'carryForwardShipmentId':'CF-1','invoiceStage':'Final'}}}
        books['exportReceipts']={'R1':{'id':'R1','entity':'TTI','status':'Accounts Approved / Posted','receiptDate':'2026-07-10','transactionCurrency':'USD','allocations':[{'targetType':'EXPORT_RECEIVABLE','targetId':'CF-BUYER','foreignAmount':100}]}}
        path.write_text(json.dumps(books));unchanged=path.read_bytes()
        status,result=get(party='Ali Sulaiman',from_='0001-01-01')
        assert status==200 and result['rows']==[] and result['invoiceTotals']=={'USD':500},result
        assert result['invoiceRows'][0]['received']==500 and result['invoiceRows'][0]['invoiceAmount']==1000
        assert 'Carry-forward' in result['invoiceRows'][0]['status'] and result['closing']==0
        assert get(party='Ali Sulaiman',from_='0001-01-01',to='2026-07-09')[1]['invoiceTotals']=={'USD':600}
        assert 'CF-INV-1' in get(party='Ali Sulaiman',from_='0001-01-01',format='csv')[1]
        assert path.read_bytes()==unchanged,'Invoice linkage must not create journals or mutate balances'
        buyer='Loading Fixture Customer'
        contract=dict(ref='QA-LOAD',seller='TG',issued=True,customer=buyer,currency='USD',packings=[dict(brand='FIXTURE',contractRate=400)])
        actual=dict(number='TEST001234-5',seal='QA1',truck='TR1',loadedDate='2026-07-15',bags=550,millNetKg=27000,netKg=28000)
        lot=dict(id='LOT-LOADED',lotId='QA-LOAD/L01',kind='lot',seller='TG',contractRef=contract['ref'],buyer=buyer,containers=1,millActuals=[actual])
        ops_file=root/'data/operations.json'
        def write_loading():
            source=dict(contracts=[contract],shipments=[lot])
            ops_file.write_text(json.dumps(dict(values={'transtrade_export_v3_operational':json.dumps(source)})))
        write_loading()
        status,listing=get(entity='TG')
        assert status==200 and buyer in listing['parties'],listing
        status,loaded=get(entity='TG',party=buyer)
        assert status==200 and loaded['rows']==[] and loaded['closing']==0,loaded
        estimate,=loaded['invoiceRows']
        assert estimate['quantityMT']==27 and estimate['invoiceAmount']==10800 and estimate['provisional'],estimate
        assert loaded['provisionalTotals']=={'USD':10800} and not loaded['invoiceTotals'],loaded
        csv=get(entity='TG',party=buyer,format='csv')[1]
        assert 'Quantity (MT)' in csv and 'QA-LOAD/L01' in csv and '10800' in csv,csv
        assert get(entity='TTI',party=buyer)[0]==422
        lot['commercial']=dict(saved=True,status='Final',invoiceNo='ISSUED-LOAD',lastInvoiceValue=10900,currency='USD',date='2026-07-16')
        write_loading()
        status,issued=get(entity='TG',party=buyer)
        assert status==200 and not issued['provisionalTotals'] and issued['invoiceTotals']=={'USD':10900},issued
        assert [r['reference'] for r in issued['invoiceRows']]==['ISSUED-LOAD'],issued
        assert path.read_bytes()==unchanged,'Loading and invoice projections must leave the books untouched'
        ops_file.unlink()
        books['journals']['POST-2026-00012']=journal('POST-2026-00012','2026-07-10',[line('1210',credit=25,candidateId='CF-BUYER'),line('1110',debit=25)],meta={'customer':'Different remitter'})
        path.write_text(json.dumps(books));status,result=get(party='Ali Sulaiman',from_='0001-01-01')
        assert status==200 and result['rows'][0]['party']=='Ali Sulaiman' and result['closing']==-25,result
        # Existing cancelled journal pairs disappear without rewriting stored books.
        books['journals']['CANCELLED']=journal('CANCELLED','2026-07-11',[line('2110',credit=75,counterparty='ACME Rice'),line('1310',debit=75)])
        books['journals']['REVERSAL']=journal('REVERSAL','2026-07-12',[line('2110',debit=75,counterparty='ACME Rice'),line('1310',credit=75)],reversalOf='CANCELLED')
        path.write_text(json.dumps(books));cancelled_bytes=path.read_bytes()
        current=get(party='ACME Rice',to='2026-07-31')[1]
        assert not any(r['voucher'] in ['CANCELLED','REVERSAL'] for r in current['rows']),current
        for end in ['2026-07-11','2026-07-31']:
            _,register=get(category='other',account='POSTS',to=end);assert not any(r['voucher'] in ['CANCELLED','REVERSAL'] for r in register['rows']),register
        historical=get(party='ACME Rice',to='2026-07-11')[1]
        assert any(r['voucher']=='CANCELLED' for r in historical['rows']),historical
        _,statement=get(party='ACME Rice',to='2026-07-31',format='csv')
        import csv as csv_module,io
        dates=[r[0] for r in csv_module.reader(io.StringIO(statement)) if r and len(r[0])==10 and r[0][:4].isdigit()]
        assert dates==sorted(dates),'CSV is oldest first'
        assert path.read_bytes()==cancelled_bytes,'Cancellation display must preserve audit journals'
        path.write_bytes(original)
        # Company provisional clearing must never inherit the broker from a purchase header.
        audit_books=json.loads(path.read_text());audit_books['journals']['JJ-BILL']=journal('JJ-BILL','2026-07-15',[line('2210',debit=100),line('2110',credit=100),line('2120',credit=5),line('1310',debit=5)],sourceType='COMMODITY_BILL_VERIFIED',meta={'broker':'JJ Broker','relationshipName':'Real Supplier'})
        path.write_text(json.dumps(audit_books))
        status,jj=get(party='JJ Broker');assert status==200 and {(r['account'],r['debit'],r['credit']) for r in jj['rows']}=={('2120',0,5)},jj
        status,supplier=get(party='Real Supplier');assert status==200 and supplier['closing']==-100,supplier
        status,bank=get(category='bank',account='1110',party='ACME Rice');assert status==200,(status,bank)
        assert bank['rows'] and all(r['account']=='1110' and 'ACME Rice' in r['party'] for r in bank['rows'])
        assert len({r['voucher'] for r in bank['rows']})==len(bank['rows']),'A party filter must never duplicate bank movements'
        path.write_bytes(original)
        # Salary cost and individual payable views do not mix office, mill or home expenses.
        previous=path.read_bytes()
        books['salaryMasters']={key:{'id':key,'entity':'TTI','name':key,'category':category} for key,category in [('Office worker','OFFICE_STAFF'),('Mill worker','MILL_STAFF'),('Home worker','HOME_STAFF')]}
        for index,(person,category) in enumerate([('Office worker','OFFICE_STAFF'),('Mill worker','MILL_STAFF'),('Home worker','HOME_STAFF')]):
            books['journals']['SALARY-'+str(index)]=journal('SALARY-'+str(index),'2026-07-15',[line('6210',debit=100+index,category=category,salaryMasterId=person),line('2140',credit=100+index,category=category,salaryMasterId=person)],sourceType='SALARY_MONTH')
        path.write_text(json.dumps(books));salary_bytes=path.read_bytes()
        for index,(person,category) in enumerate([('Office worker','OFFICE_STAFF'),('Mill worker','MILL_STAFF'),('Home worker','HOME_STAFF')]):
            status,cost=get(category='other',account='SALARY_COST|'+category);assert status==200 and len(cost['rows'])==1 and cost['closing']==100+index,cost
            status,payable=get(category='other',account='PAYROLL|'+person);assert status==200 and len(payable['rows'])==1 and payable['closing']==-(100+index),payable
            assert any(a['code']=='PAYROLL|'+person for a in payable['accounts'])
        assert path.read_bytes()==salary_bytes,'Salary views must not rewrite historical journal accounts'
        path.write_bytes(previous)
        print('Separate salary cost groups and employee payable views passed without changing journals')
        print('Cancellation projection, historical date, ascending CSV, correct broker/supplier scope and party-wise bank movements passed')
        print('Party ledgers: opening/running balances, cross-head links, master IDs, native-currency gaps, scope, search, CSV and read-only books passed')
        try:
            from playwright.sync_api import sync_playwright
        except ImportError:
            print('Browser checks run in the CI browser runtime; Playwright is not installed locally.')
        else:
            with sync_playwright() as pw:
                browser=pw.chromium.launch(headless=True)
                page=browser.new_page(viewport={'width':1000,'height':740})
                errors=[];page.on('pageerror',lambda error:errors.append(str(error)))
                page.goto(f'http://127.0.0.1:{port}/accounts/index.html')
                page.wait_for_selector('#tal-party')
                assert page.locator('#tal-account').count()==0
                assert page.locator('#tal-export').is_disabled()
                matching=page.locator('details').filter(has=page.get_by_text('Company-wide party matching review',exact=False))
                matching.wait_for(state='attached')
                assert matching.count()==1,'Unassigned company lines must remain available for source review'
                matching.locator('summary').click()
                assert 'POST-2026-00005' in matching.inner_text() and 'do not create another payment' in matching.inner_text()
                assert page.locator('#tal-period').input_value()=='range'
                page.locator('#tal-from').fill('2026-07-01');page.locator('#tal-to').fill('2026-07-31')
                with page.expect_response(lambda r:'accounts_ledger_browser.php?' in r.url and 'from=2026-07-01' in r.url) as dated:
                    page.locator('#tal-go').click()
                assert dated.value.json()['ok']
                page.wait_for_function("!document.querySelector('#tal-result').textContent.includes('Loading ledger')")
                page.locator('#tal-party').fill('ACME Rice')
                with page.expect_response(lambda r:'accounts_ledger_browser.php?' in r.url and 'from=2026-07-01' in r.url and 'party=ACME' in r.url) as buyer:
                    page.locator('#tal-party').press('Enter')
                assert buyer.value.json()['ok']
                page.wait_for_selector('[data-post-id="POST-2026-00002"]')
                page.wait_for_function("!document.querySelector('#tal-export').disabled")
                content=page.locator('#tal-result').inner_text()
                assert 'Opening -100.00' in content and 'Closing -35.00' in content
                assert 'Company-wide party matching review' not in page.locator('#tt-all-ledgers').inner_text(),'Company review must not be attributed to the selected party'
                with page.expect_download() as download:
                    page.locator('#tal-export').click()
                assert download.value.suggested_filename.endswith('.xlsx')
                page.locator('#tal-print').click()
                printed=page.frame_locator('iframe[title="Print document"]')
                assert 'ACME Rice' in printed.locator('body').inner_text()
                assert 'Closing Balance' in printed.locator('body').inner_text()
                page.locator('[data-post-id="POST-2026-00002"]').click();page.wait_for_selector('#tal-back')
                assert page.locator('.tal-table tbody tr').count()==2
                assert '40.00' in page.locator('.tal-table').inner_text()
                page.locator('#tal-back').click();page.wait_for_selector('#tal-party')
                page.locator('#tal-party').fill('Unknown')
                with page.expect_response(lambda r:'accounts_ledger_browser.php?' in r.url and 'party=Unknown' in r.url) as refreshed:
                    page.locator('#tal-party').press('Enter')
                result=refreshed.value.json()
                assert not result['ok'] and 'No posted entries or issued invoices match this party' in result['error']
                page.wait_for_function("!document.querySelector('#tal-result').textContent.includes('Loading ledger')")
                assert result['error'] in page.locator('#tal-result').inner_text()
                assert page.locator('#tal-export').is_disabled()
                assert page.locator('#tal-party').input_value()=='Unknown'
                assert page.locator('.tal-posting-row').count()==0,'Unknown name must not retain the previous party entries'
                page.locator('#tal-view').select_option('other');page.wait_for_selector('#tal-account')
                assert not errors,errors
                browser.close()
                print('Party Ledger browser: name search, separate tab, date filters, balances, details, Print, Excel and stale-result protection passed')
    finally:
        server.terminate();server.wait(timeout=5)

