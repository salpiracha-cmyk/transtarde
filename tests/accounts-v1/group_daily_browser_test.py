"""Native browser -> real PHP -> saved Daily snapshot, using disposable source files only."""
import json, os, pathlib, shutil, socket, subprocess, tempfile, time, urllib.request
from playwright.sync_api import sync_playwright
ROOT=pathlib.Path(__file__).resolve().parents[2]
def stock_working(page):
 if not page.locator('details[data-stock-working]').evaluate('(el)=>el.open'):page.get_by_text('Stock and commitment working · excluded from this cash-flow total',exact=True).click()
with tempfile.TemporaryDirectory(prefix='daily-browser-') as tmp:
 root=pathlib.Path(tmp);shutil.copytree(ROOT/'api',root/'api');shutil.copytree(ROOT/'accounts',root/'accounts');(root/'data').mkdir()
 for name in ['inventory_reconciliation.php','product_stage.php','runtime_html.php','brand-theme.css']:shutil.copyfile(ROOT/name,root/name)
 # Unrelated shell scripts are outside this isolated report flow.
 for name in ['session-activity.js','brand-theme.js']:(root/name).write_text('')
 (root/'auth_store.php').write_text('''<?php
define('TT_DATA_DIR',__DIR__.'/data');define('TT_DB_HOST','');
function tt_require_login(){return ['id'=>1,'username'=>'Fixture','role'=>'Staff'];}
function tt_user_can_module_action($u,$m,$i,$a){return true;}function tt_user_can_access_entity($u,$e,$a){return true;}
function tt_release_read_session(){if(($_SERVER['REQUEST_METHOD']??'')!=='GET')throw new LogicException('Only reads may release their session.');}function tt_list_masters(){return [];}function tt_verify_csrf($v){return $v==='fixture';}function tt_csrf(){return 'fixture';}
''')
 books={'revision':7,'journals':{'BOOK1':{'id':'BOOK1','entity':'TTI','status':'Posted','date':'2026-10-01','lines':[{'account':'1110','debit':100,'credit':0}]}}}
 ops={'revision':4,'values':{'transtrade_export_v3_operational':json.dumps({'contracts':[{'ref':'TG/C1','seller':'TG','date':'2026-09-01','product':'Test Rice','commodity':'RICE','qty':100,'received':True}],'shipments':[]})}}
 bp=root/'data/accounts.json';op=root/'data/operations.json';bp.write_text(json.dumps(books));op.write_text(json.dumps(ops));before=(bp.read_bytes(),op.read_bytes())
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 with open(root/'server.log','wb') as log:
  server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],stdout=log,stderr=log,env={k:v for k,v in os.environ.items() if not k.startswith('TT_DB_')})
  try:
   url=f'http://127.0.0.1:{port}/accounts/group-management.php?kind=DAILY'
   for _ in range(60):
    try:urllib.request.urlopen(url);break
    except OSError:time.sleep(.05)
   with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,**({'executable_path':os.environ['PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH']} if os.environ.get('PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH') else {}));page=browser.new_page(viewport={'width':1440,'height':950},accept_downloads=True);errors=[];posts=[]
    page.on('pageerror',lambda e:errors.append(str(e)));page.on('request',lambda r:posts.append(r.url) if r.method=='POST' else None)
    page.goto(url);page.locator('#gmDate').fill('2026-10-17');page.locator('#gmOpen').click();page.get_by_text('Saved report opened.',exact=False).wait_for();page.locator('[data-field="rates.USD"]').fill('280');page.locator('[data-field="rates.AED"]').fill('76');page.locator('#gmSave').click();page.get_by_text('Cash Flow saved.',exact=False).wait_for()
    stock_working(page);page.locator('#gmDailyAdd').click();page.locator('[data-daily-label]').fill('Test Rice reviewed');page.locator('[data-daily-selected]').check();page.locator('[data-daily-recovery]').fill('60');assert len(posts)==1,'Entry caused a background write'
    page.locator('#gmReviewed').check();page.locator('#gmSave').click();page.get_by_text('Cash Flow saved.',exact=False).wait_for();stock_working(page);page.locator('#gmEditor').get_by_text('SHORT',exact=False).wait_for();assert len(posts)==2
    saved=json.loads((root/'data/group-management.json').read_text());part=saved['groupManagementRecords']['DAILY|2026-10-17']['sections']['daily'];assert part['complete'] and part['calculation']['positions'][0]['positionMinMT']==round(-100/.6,6);assert all(saved['groupManagementRecords']['DAILY|2026-10-17']['sections'][k]['complete'] for k in ['header','daily','adjustments'])
    with page.expect_download() as downloaded:page.locator('#gmCSV').click()
    csv=pathlib.Path(downloaded.value.path()).read_text(encoding='utf-8-sig');assert 'SHORT' not in csv and 'Physical stock' not in csv and 'Party balance' in csv and 'BOOK1' in csv
    # Capture the actual print DOM without invoking the OS dialog.
    page.add_init_script('window.print=()=>{}')
    with page.expect_popup() as popup:page.locator('#gmPrint').click()
    printed=popup.value;printed.wait_for_load_state();assert 'SHORT' not in printed.locator('body').inner_text() and 'BOOK1' in printed.locator('body').inner_text();assert printed.locator('details:not([open])').count()==0;printed.close()
    # Real endpoint source conflict leaves the native input and its draft untouched.
    page.locator('[data-daily-recovery]').fill('65');page.locator('#gmReason').fill('Review changed recovery');ops['revision']=5;op.write_text(json.dumps(ops));page.locator('#gmSave').click();page.get_by_text('Daily sources changed.',exact=False).wait_for();assert page.locator('[data-daily-recovery]').input_value()=='65';assert page.locator('#gmReason').input_value()=='Review changed recovery'
    assert (bp.read_bytes(),before[1])==before,'Report flow changed canonical books'
    assert op.read_text()==json.dumps(ops),'Report flow changed physical stock source'
    # Pending TG evidence is captured on explicit save and shown as unconfirmed in all outputs.
    books['tgRemittanceDrafts']={'TGRD1':{'id':'TGRD1','status':'Pending','date':'2026-10-01','currency':'USD','amountNative':100,'pakJournalIds':['BOOK1']}};books['revision']=8;bp.write_text(json.dumps(books));pending_before=(bp.read_bytes(),op.read_bytes())
    page.reload();page.locator('#gmDate').fill('2026-10-17');page.locator('#gmOpen').click();page.get_by_text('Saved report opened.',exact=False).wait_for();stock_working(page);assert 'Pending TG remittance confirmations' in page.locator('#gmEditor').inner_text();page.locator('#gmReason').fill('Review pending original TG confirmation');page.locator('#gmReviewed').uncheck();page.locator('#gmSave').click();page.get_by_text('Cash Flow saved.',exact=False).wait_for();stock_working(page);page.locator('#gmEditor').get_by_text('Pending TG remittance confirmations (1)',exact=True).first.click();page.locator('#gmEditor').get_by_text('TGRD1',exact=True).first.wait_for()
    page.locator('#gmReviewed').check();page.locator('#gmSave').click();page.get_by_text('Review the party source warnings',exact=False).wait_for();assert not json.loads((root/'data/group-management.json').read_text())['groupManagementRecords']['DAILY|2026-10-17']['sections']['daily']['complete']
    with page.expect_download() as downloaded:page.locator('#gmCSV').click()
    pending_csv=pathlib.Path(downloaded.value.path()).read_text(encoding='utf-8-sig');assert 'Pending TG remittance' in pending_csv and 'TGRD1' in pending_csv and 'Awaiting TG bank confirmation' in pending_csv and 'BOOK1' in pending_csv and 'pending only' in pending_csv
    with page.expect_popup() as popup:page.locator('#gmPrint').click()
    printed=popup.value;printed.wait_for_load_state();text=printed.locator('body').inner_text();assert 'TGRD1' in text and 'Awaiting TG bank confirmation' in text and 'Draft source section' in text;printed.close();assert (bp.read_bytes(),op.read_bytes())==pending_before,'Pending report flow changed original books or stock'
    page.set_viewport_size({'width':390,'height':844});assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), 'Daily editor overflows the mobile viewport'
    # Save a shipment working through the real report endpoint with the production read-session guard.
    exports=json.loads(ops['values']['transtrade_export_v3_operational'])
    exports['contracts'][0].update(seller='TTI',currency='USD',incoterm='FOB',packings=[{'price':420,'size':50}])
    exports['shipments']=[{'id':'PNL-LOT','kind':'lot','seller':'TTI','contractRef':'TG/C1','lotId':'TG/C1/L01',
                           'millActuals':[{'number':'TEST1000011','netKg':27000,'grossKg':27100}],
                           'commercial':{'saved':True,'date':'2026-10-15','invoiceNo':'PNL-INVOICE'}}]
    ops['values']['transtrade_export_v3_operational']=json.dumps(exports)
    op.write_text(json.dumps(ops));report_before=(bp.read_bytes(),op.read_bytes())
    page.goto(f'http://127.0.0.1:{port}/accounts/business-reports.php?report=shipment')
    page.locator('#brDate').fill('2026-10-17');page.locator('#brRefresh').click()
    page.locator('#brShipment').select_option('PNL-LOT')
    page.get_by_role('button',name='Prepare working',exact=True).click()
    with page.expect_response(lambda r:r.request.method=='POST' and 'business_reports.php' in r.url) as saved_working:
     page.get_by_role('button',name='Save P&L working',exact=True).click()
    response=saved_working.value;assert response.ok,(response.status,response.text())
    page.get_by_text('P&L working saved.',exact=True).wait_for()
    assert json.loads((root/'data/shipment-pnl-working.json').read_text())
    assert (bp.read_bytes(),op.read_bytes())==report_before,'Shipment P&L working changed the source books'
    assert not errors,errors;browser.close()
    print('PASS native Daily browser -> PHP -> snapshot, explicit completion, original bank/commitment facts, actual CSV/print, source conflict draft retention and mobile fit; no original book/stock writes')
  finally:server.terminate();server.wait(timeout=5)
