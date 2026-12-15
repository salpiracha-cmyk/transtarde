const {JSDOM}=require('jsdom'),assert=require('node:assert/strict'),fs=require('node:fs');
const src=fs.readFileSync('milling/Transtrade_Master_Milling_V3_3_2_AUDITED.html','utf8');
const section=(a,b)=>src.slice(src.indexOf('<section id="'+a+'"'),src.indexOf('<section id="'+b+'"'));
const loading=src.slice(src.indexOf('let outsideLoadingView;'),src.indexOf('function saveContainerOnly()'));
const bags=src.slice(src.indexOf('let bagOrderLoad,'),src.indexOf('function renderBagOrders()'));
(async()=>{
 const dom=new JSDOM('<main>'+section('newbags','oldbags')+section('exmill','petty')+'</main>',{runScripts:'dangerously',url:'https://fixture.test/module.php?id=milling'});
 const w=dom.window,d=w.document;
 const q=id=>d.getElementById(id);
 const tick=()=>new Promise(resolve=>setImmediate(resolve));
 const script=d.createElement('script');script.textContent=` let currentMill={id:1},currentBagOrder=null,currentShipment=null,exOpenKey='';
 const STORE_BAGS='tt30bags',STORE_BAGRECEIPTS='tt33bagreceipts',STORE_SHIP='tt30ship',STORE_EXMILL='tt35exmill',STORE_EXINSTR='tt40exinstructions',STORE_EXLOAD='tt35exload';
 const activate=id=>{document.querySelectorAll('.panel.active').forEach(p=>p.classList.remove('active'));document.getElementById(id).classList.add('active');};
 const openPanel=id=>{activate(id);openLoadingView(id);};
 const renderShipments=()=>shipmentBody.innerHTML='<tr data-shipment-id="1" data-loading-search="TG-01 ABC123"><td>MEGA</td></tr><tr data-shipment-id="2"><td>Another brand</td></tr>';
 const refreshInstructionBadges=()=>{},loadPurchaseSodas=()=>Promise.resolve();
 const renderBagOrders=()=>bagOrdersBody.innerHTML='<tr><td>MEGA</td></tr>';
 let releaseShared,releaseReceipts,failReceipts=false,failShared=false;
 window.TT_SHARED_SYNC={refresh:async ({keys})=>{if(keys.includes(STORE_BAGS))await new Promise((r,j)=>releaseShared=()=>failShared?j(Error('Order read failed')):r());}};
 window.TT_BAG_TRANSFERS={loadCurrentReceipts:()=>new Promise((resolve,reject)=>{releaseReceipts=()=>failReceipts?reject(Error('Receipt read failed')):resolve(true);})};
 window.TT_MODULE_ACCESS={csrf:'fixture'};
 window.fetch=async(url,options)=>({ok:true,json:async()=>({ok:true,today:'2026-11-12',userId:1,rows:[{id:'LOT1',contract:'TG/AMT/14',site:'Khan Rice Mills',lot:'LOT-A',brand:'GHAZAL',assignment:{assigneeId:1,route:'MILL'},actuals:[],expected:1,canEdit:true,specifications:[]}]})});
 `+loading+bags;d.body.append(script);
 w.eval(fs.readFileSync('accounts/outside-export-loading.js','utf8'));
 w.eval("activate('newbags');bagOrdersBody.innerHTML='<tr><td>GHAZAL stale row</td></tr>';void loadCurrentBagOrders();");
 assert(q('currentBagOrders').hidden);
 w.eval('releaseShared()');await tick();assert(!q('currentBagOrders').hidden,'Committed orders appear before physical stock returns');
 w.eval('releaseReceipts()');await tick();
 assert(!q('currentBagOrders').hidden);assert.match(q('bagOrdersBody').textContent,/MEGA/);
 w.eval('failReceipts=true;void loadCurrentBagOrders();releaseShared();');await tick();
 w.eval('releaseReceipts()');await tick();
 assert(!q('currentBagOrders').hidden,'Physical stock errors leave committed orders visible');
 w.eval('failShared=true;void loadCurrentBagOrders();releaseShared();');await tick();
 assert(q('currentBagOrders').hidden);assert(!q('retryBagOrders').hidden);
 w.eval("openPanel('export')");await tick();
 const search=q('loadingInstructionSearch');
 search.value='ABC123';search.dispatchEvent(new w.Event('input'));
 assert(q('shipmentBody').lastElementChild.hidden);
 d.querySelector('[data-loading-view="outsideLoadingPanel"]').click();await tick();
 const lot=d.querySelector('#oelWorkspace [data-lot]');
 assert.match(lot.textContent,/Khan Rice Mills/);
 search.value='no match';search.dispatchEvent(new w.Event('input'));assert(!d.querySelector('#oelWorkspace [data-lot]'));
 search.value='GHAZAL';search.dispatchEvent(new w.Event('input'));d.querySelector('#oelWorkspace [data-lot]').click();
 d.querySelector('#oelActual input[name=truck]').value='DRAFT';
 d.querySelector('[data-loading-view="export"]').click();await tick();
 d.querySelector('[data-loading-view="outsideLoadingPanel"]').click();await tick();
 assert.equal(d.querySelector('#oelActual input[name=truck]').value,'DRAFT');
 w.close();console.log('PASS Milling loading tabs, active search, outside draft preservation, and bag-order readiness and retry');
})().catch(e=>{console.error(e);process.exitCode=1;});

(async()=>{
 const bootstrap=fs.readFileSync('module.php','utf8').match(/<script id="tt-shared-operations-bootstrap">([\s\S]*?)<\/script>/)[1];
 const dom=new JSDOM('<main></main>',{runScripts:'outside-only',url:'https://fixture.test/module.php?id=milling'});
 const w=dom.window,orders='tt30bags',receipts='tt33bagreceipts',exportsKey='transtrade_export_v3_operational',unrelated='tt30ship';
 const issued={contracts:[],shipments:[],millSync:{newExportBags:[{poNo:'PO-1',brand:'MEGA',deliverTo:'TTI Rice Mills',requiredBags:125}]}};
 const committed=[{id:4,poNo:'PO-1',brand:'MEGA',mill:'TTI Rice Mills',ordered:125,received:30}];
 const state=(version,bagOrders)=>({ok:true,revision:version,values:{
  [orders]:JSON.stringify(bagOrders),[receipts]:'[]',[exportsKey]:JSON.stringify(issued),[unrelated]:'[]'
 },meta:Object.fromEntries([orders,receipts,exportsKey,unrelated].map(key=>[key,{version}]))});
 w.TT_MODULE_ACCESS={moduleId:'milling'};
 w.XMLHttpRequest=class{open(){} send(){this.status=200;this.responseText=JSON.stringify(state(1,[]));}};
 const requests=[];
 let respond=async()=>state(2,committed);
 w.fetch=async(url,options)=>{requests.push(options);return {ok:true,json:respond};};
 w.eval(bootstrap);
 const sync=w.TT_SHARED_SYNC;
 const loadOrders=()=>sync.refresh({keys:[orders,receipts,exportsKey]});
 sync.bridge();
 assert.match(w.localStorage.getItem(orders),/MEGA/,'the browser bridge has staged a projected order');
 w.localStorage.setItem(unrelated,'[{"id":"keep-my-draft"}]');
 await assert.rejects(sync.refresh(),/Finish the current save/);
 await loadOrders();
 assert.equal(w.localStorage.getItem(orders),JSON.stringify(committed));
 assert.equal(sync.readVersion(orders),2);
 assert.equal(w.localStorage.getItem(unrelated),'[{"id":"keep-my-draft"}]');
 assert.equal(requests.length,1);
 assert.ok(requests.every(options=>!options.method),'loading orders never submits a write');

 let resolveRead;
 respond=()=>new Promise(resolve=>{resolveRead=resolve;});
 const pendingRead=loadOrders();
 await new Promise(resolve=>setImmediate(resolve));
 const receiptDraft='[{"id":"my-receipt"}]';
 w.localStorage.setItem(receipts,receiptDraft);
 resolveRead(state(3,[]));
 await assert.rejects(pendingRead,/Finish the current bag order or receipt save/);
 assert.equal(w.localStorage.getItem(receipts),receiptDraft);
 assert.equal(w.localStorage.getItem(orders),JSON.stringify(committed));
 assert.equal(sync.readVersion(orders),2);
 await assert.rejects(loadOrders(),/Finish the current bag order or receipt save/);
 assert.equal(requests.length,2,'a draft on a bag source blocks the next refresh before the read');
 w.close();
 console.log('PASS committed bag orders load over bridge projections while unrelated drafts and real receipt changes are retained');
})().catch(e=>{console.error(e);process.exitCode=1;});

(async()=>{
 const dom=new JSDOM('<section id="reports"><div class="report-icons"></div><div id="reportArea"><div class="reportbox" id="original">Existing report</div></div></section>',{runScripts:'outside-only'});
 const w=dom.window,d=w.document;
 const record=(fields,loads)=>({entity:'TTI',...fields,loads});
 const saved={
  local:[
   record({soda:'LS-B2',product:'B2',displayName:'B2 — GHAZAL',byProductSale:false},[{truck:'AB-1',date:'2026-12-15',kg:200}]),
   record({soda:'LS-READY',product:'Ready Rice',brand:'MEGA'},[{truck:'AB-2',date:'2026-12-14',kg:300}]),
   record({soda:'LS-P',product:'Powder',byProductSale:true},[{truck:'AB-3',date:'2026-12-13',kg:100}]),
   record({soda:'LS-OTHER',entity:'BRM',product:'B2',brand:'OTHER'},[{truck:'AB-4',date:'2026-12-15',kg:90}])
  ],
  exporter:[{entity:'TTI',ref:'FE-1',brand:'MEGA',containers:[{date:'2026-12-15',t:'AB-5',g:500}]}]
 };
 const requests=[];
 Object.assign(w,{
  STORE_LOCALSALES:'local',STORE_EXPORTERSALE:'exporter',get:key=>saved[key],
  today:()=> '2026-12-15',stockScopeMatches:r=>r.entity==='TTI',stockCargoKg:row=>row.kg??row.g,
  showReport:()=>{},
  TT_SHARED_SYNC:{refresh:async args=>requests.push(Array.from(args.keys))}
 });
 w.eval(fs.readFileSync('milling/sales-loading-report.js','utf8'));
 await new Promise(resolve=>setImmediate(resolve));
 d.querySelector('.report-icons button').click();
 await new Promise(resolve=>setImmediate(resolve));
 const table=d.querySelector('#reportArea table');
 assert.match(table.textContent,/LS-B2.*GHAZAL/);
 assert.match(table.textContent,/LS-READY.*MEGA/);
 assert.match(table.textContent,/LS-P/);
 assert.match(table.textContent,/FE-1/);
 assert.doesNotMatch(table.textContent,/LS-OTHER/);
 const select=(id,value)=>{const field=d.getElementById(id);field.value=value;field.dispatchEvent(new w.Event('change'));};
 select('salesLoadingType','local');
 select('salesLoadingBrand','brand:GHAZAL');
 assert.match(table.textContent,/LS-B2/);
 assert.doesNotMatch(table.textContent,/LS-READY|LS-P|FE-1/);
 select('salesLoadingBrand','brand:MEGA');
 assert.match(table.textContent,/LS-READY/);
 assert.doesNotMatch(table.textContent,/LS-B2|FE-1/);
 assert.deepEqual(requests,[['local','exporter']],'Report filters reuse its scoped read');
 w.showReport('original');
 assert(table.closest('.reportbox').classList.contains('hidden'));
 w.close();
 console.log('PASS Mill sales loading categories, scoped read and brand filters');
})().catch(e=>{console.error(e);process.exitCode=1;});
