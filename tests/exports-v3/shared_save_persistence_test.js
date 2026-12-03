'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../module.php'),'utf8').match(/<script id="tt-shared-operations-bootstrap">([\s\S]*?)<\/script>/)[1];
const STORE='transtrade_export_v3_operational';
const tick=async()=>{for(let i=0;i<12;i++)await Promise.resolve()};
function fixture({quota=false,initial='{"shipments":[]}',moduleId='exports'}={}){
 const classes=new Set(),requests=[],timers=[],listeners={};
 const c=vm.createContext({console:{error(){},log(){}},Date,JSON,Map,Set,Promise,Error,Number,String,Math,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options?.detail}},setTimeout:fn=>{timers.push(fn);return timers.length},clearTimeout(){},dispatchEvent:event=>(listeners[event.type]||[]).forEach(fn=>fn(event)),addEventListener:(type,fn)=>(listeners[type]??=[]).push(fn),document:{documentElement:{classList:{add:k=>classes.add(k),remove:k=>classes.delete(k),contains:k=>classes.has(k),toggle:(k,on)=>on?classes.add(k):classes.delete(k)}},addEventListener(){},hidden:false},TT_MODULE_ACCESS:{moduleId,module:moduleId==='exports'?'Exports':'Milling',csrf:'QA'}});
 vm.runInContext(`window=globalThis;class TestStorage{constructor(){this.values=new Map();this.quota=false}getItem(k){return this.values.get(String(k))??null}setItem(k,v){if(this.quota){const e=new Error('full');e.name='QuotaExceededError';throw e}this.values.set(String(k),String(v))}removeItem(k){this.values.delete(String(k))}clear(){this.values.clear()}};Storage=TestStorage;localStorage=new Storage();sessionStorage=new Storage();`,c);
 c.localStorage.quota=quota;
 c.XMLHttpRequest=class{open(){}send(){this.status=200;this.responseText=JSON.stringify({ok:true,revision:1,values:{[STORE]:initial},meta:{[STORE]:{version:1}}})}};
 c.fetch=(url,opts)=>new Promise((resolve,reject)=>requests.push({body:opts.body?JSON.parse(opts.body):null,resolve,reject}));
 vm.runInContext(source,c);
 return{c,requests,timers,classes,ack:(n,value)=>{const r=requests[n];r.resolve({ok:true,json:async()=>({ok:true,revision:n+2,keyVersion:n+2,value:value??r.body.value})})}};
}
(async()=>{
 let f=fixture({quota:true});assert.equal(f.c.localStorage.getItem(STORE),'{"shipments":[]}');
 const a='{"shipments":[{"id":"L1","completed":true}]}';f.c.localStorage.setItem(STORE,a);let done=false;
 let p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:a}).then(()=>done=true);assert.equal(f.requests[0].body.value,a);assert.equal(f.c.localStorage.getItem(STORE),a);assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),'{"shipments":[]}');f.ack(0);await p;assert.equal(done,true);assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),a);
 console.log('PASS initial inbound and staged quota fallback share one reader and durable acknowledgement');
 f=fixture();f.c.localStorage.setItem(STORE,a);f.c.TT_SHARED_SYNC.flush();const b='{"shipments":[{"id":"L1","completed":true,"reason":"newer"}]}';f.c.localStorage.setItem(STORE,b);done=false;p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:b}).then(()=>done=true);f.ack(0);await tick();assert.equal(done,false);assert.equal(f.requests.length,2);assert.equal(f.requests[1].body.baseVersion,2);assert.equal(f.requests[1].body.value,b);f.ack(1);await p;assert.equal(done,true);
 console.log('PASS older acknowledgement cannot satisfy newer pending write; newer write rebases after acknowledgement');
 f=fixture();f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:a});const canonical=JSON.stringify({shipments:[{id:'L1',completed:true},{id:'L2',completed:false}]});f.ack(0,canonical);await p;assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),canonical);
 console.log('PASS packaging reads canonical merged server snapshot rather than transient cache');
 for(const mode of ['network','conflict','session']){
  f=fixture();f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:a});const rejected=assert.rejects(p);if(mode==='network')f.requests[0].reject(new Error('lost'));else f.requests[0].resolve({ok:false,json:async()=>({ok:false,conflict:mode==='conflict',error:'Session expired'})});await rejected;
  assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),'{"shipments":[]}');assert.equal(f.c.localStorage.getItem(STORE),a);assert.equal(f.requests.length,1);
  assert.equal(f.c.TT_SHARED_SYNC.restoreStaged(STORE,'{"shipments":[]}',a),true);await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1);
 }
 console.log('PASS connection, conflict and authentication failures reject; local rollback never posts an old root');
 for(const moduleId of ['milling','exports']){f=fixture({moduleId});f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow();const rejected=assert.rejects(p,/not confirmed/);f.requests[0].resolve({ok:true,json:async()=>({ok:true})});await rejected;assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),'{"shipments":[]}');assert.equal(f.c.localStorage.getItem(STORE),a);}console.log('PASS incomplete shared acknowledgements never confirm Milling/Exports saves');
 for(const moduleId of ['milling','exports']){f=fixture({moduleId,initial:a});f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow();f.requests[0].resolve({ok:true,json:async()=>({ok:true,value:a,keyVersion:1,revision:1})});await p;assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),a);}console.log('PASS exact no-op server acknowledgements do not require a fabricated version increment');
 f=fixture();f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:a});const rejected=assert.rejects(p,/not confirmed/);f.timers[0]();await rejected;f.c.TT_SHARED_SYNC.restoreStaged(STORE,'{"shipments":[]}',a);f.ack(0);await tick();assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),a);assert.equal(f.requests.length,1);
 console.log('PASS timeout then late commit retains receipt without automatically reopening server lot');
 f=fixture();f.c.localStorage.setItem(STORE,a);
 p=f.c.TT_SHARED_SYNC.saveNow({key:STORE,value:a});const lost=assert.rejects(p,/not confirmed/);
 f.requests[0].reject(new Error('Response lost after commit'));await lost;
 let verify=f.c.TT_SHARED_SYNC.confirmExportSave(a,value=>value===a);
 assert.equal(f.requests[1].body,null,'Checking a lost response must not post a second write');
 f.requests[1].resolve({ok:true,json:async()=>({ok:true,revision:2,values:{[STORE]:b},meta:{[STORE]:{version:2}}})});
 assert.equal(await verify,false,'Different server facts cannot confirm the save');
 verify=f.c.TT_SHARED_SYNC.confirmExportSave(a,value=>value===a);
 f.requests[2].resolve({ok:true,json:async()=>({ok:true,revision:2,values:{[STORE]:a},meta:{[STORE]:{version:2}}})});
 assert.equal(await verify,true);await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,3);
 assert.equal(f.c.TT_SHARED_SYNC.readCommitted(STORE),a);
 console.log('PASS contract recovery confirms exact server facts without sending a duplicate write');
 f=fixture();const release=f.c.TT_SHARED_SYNC.hold();assert.equal(f.classes.has('tt-save-waiting'),true);await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.classes.has('tt-save-waiting'),true);release();assert.equal(f.classes.has('tt-save-waiting'),false);
 f.c.localStorage.setItem('archiveMarker','new');f.c.localStorage.removeItem('archiveMarker');assert.equal(f.c.localStorage.getItem('archiveMarker'),null);
 assert.throws(()=>{f.c.sessionStorage.quota=true;f.c.sessionStorage.setItem('x','y')},/full/);
 console.log('PASS pipeline hold releases correctly and non-local storage keeps native errors');
 f=fixture({moduleId:'milling',quota:true});f.c.localStorage.setItem('tt30bags','[{"id":1}]');p=f.c.TT_SHARED_SYNC.saveNow();f.ack(0);await p;assert.equal(f.c.TT_SHARED_SYNC.readCommitted('tt30bags'),'[{"id":1}]');assert.equal(f.requests[0].body.sourceModule,'Milling');
 console.log('PASS Milling storage keys retain acknowledged save semantics');
 for(const [cash,source] of [['tt30petty','tt37usedbags'],['tt33pettyexp','tt37processingexpenses']]){
  f=fixture({moduleId:'milling'});f.c.localStorage.setItem(cash,'[{"id":2}]');f.c.localStorage.setItem(source,'[{"id":1}]');
  p=f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1);assert.equal(f.requests[0].body.key,source);
  f.ack(0);await tick();assert.equal(f.requests.length,2);assert.equal(f.requests[1].body.key,cash);f.ack(1);await p;
  f=fixture({moduleId:'milling'});f.c.localStorage.setItem(cash,'[{"id":2}]');f.c.localStorage.setItem(source,'[{"id":1}]');
  p=f.c.TT_SHARED_SYNC.saveNow();const denied=assert.rejects(p);f.requests[0].resolve({ok:false,json:async()=>({ok:false,error:'Source rejected'})});await denied;
  assert.equal(f.requests.length,1,'Failed source must not post linked cash');
 }
 console.log('PASS Milling linked cash waits for acknowledged source and rejects when that source fails');
 for(const source of ['tt30ship','tt35exload']){
  f=fixture({moduleId:'milling'});f.c.localStorage.setItem(STORE,a);f.c.localStorage.setItem(source,'[{"id":101}]');p=f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1);assert.equal(f.requests[0].body.key,source);f.ack(0);await tick();assert.equal(f.requests[1].body.key,STORE);f.ack(1);await p;
  f=fixture({moduleId:'milling'});f.c.localStorage.setItem(STORE,a);f.c.localStorage.setItem(source,'[{"id":101}]');p=f.c.TT_SHARED_SYNC.saveNow();const denied=assert.rejects(p);f.requests[0].resolve({ok:false,json:async()=>({ok:false,error:'Source rejected'})});await denied;assert.equal(f.requests.length,1,'Failed physical source posted its Exports return');
 }
 console.log('PASS Milling physical sources commit before their dependent Exports return; rejected sources cannot post derived loading');

 const millSource='tt30ship',bagOrders='tt30bags';
 const firstContainer=JSON.stringify([{id:101,containers:[{id:1,container:'MRSU112925-7'}]}]);
 const bothContainers=JSON.stringify([{id:101,containers:[{id:1,container:'MRSU112925-7'},{id:2,container:'CAAU318310-0'}]}]);
 f=fixture({moduleId:'milling'});
 f.c.localStorage.setItem(bagOrders,'[{"id":"stale-bag-order"}]');
 p=f.c.TT_SHARED_SYNC.saveNow();
 const rejectedBag=assert.rejects(p,/cached record/);
 f.requests[0].resolve({ok:false,json:async()=>({ok:false,error:'A cached record is outside your current access'})});
 await rejectedBag;
 f.c.localStorage.setItem(millSource,firstContainer);
 f.c.localStorage.setItem(STORE,a);
 p=f.c.TT_SHARED_SYNC.saveContainerLoading();
 assert.deepEqual(f.requests.map(r=>r.body.key),[bagOrders,millSource]);
 f.ack(1);await tick();
 assert.deepEqual(f.requests.map(r=>r.body.key),[bagOrders,millSource,STORE]);
 const exportRejected=assert.rejects(p,{message:'Exports update rejected',sourceConfirmed:true});
 f.requests[2].resolve({ok:false,json:async()=>({ok:false,error:'Exports update rejected'})});
 await exportRejected;
 assert.equal(f.c.TT_SHARED_SYNC.readCommitted(millSource),firstContainer);
 f.c.localStorage.setItem(millSource,bothContainers);
 f.c.localStorage.setItem(STORE,b);
 p=f.c.TT_SHARED_SYNC.saveContainerLoading();
 f.ack(3);await tick();f.ack(4);await p;
 assert.deepEqual(f.requests.map(r=>r.body.key),[bagOrders,millSource,STORE,millSource,STORE]);
 assert.equal(f.c.TT_SHARED_SYNC.readCommitted(millSource),bothContainers);
 assert.equal(f.c.localStorage.getItem(bagOrders),'[{"id":"stale-bag-order"}]');
 console.log('PASS container saves ignore stale bag writes and report a confirmed Milling save separately from Exports');

 const storedContainer={id:1,container:'ABCD123456-7',seal:'S1',bags:560,weight:28084,truck:'TR-1',gate:'EGP-001'};
 const native={id:101,_ttBridge:'exports',_ttShipmentId:'lot-main',_ttLotId:'C1/L01',contractRef:'C1',brand:'TEST',containers:[storedContainer]};
 const freshRoot={contracts:[{ref:'C1',packings:[{brand:'TEST',size:50,tare:110}]}],shipments:[
  {id:'lot-main',kind:'lot',contractRef:'C1',lotId:'C1/L01',containers:1,plannedQty:28,millActuals:[
   {number:storedContainer.container,seal:'',bags:0,netKg:28000,millNetKg:0,contributions:[{id:'TTI|lot-main|ABCD123456-7|TEST|',bags:0,netKg:0}]}]},
  {id:'other',kind:'lot',contractRef:'C1',lotId:'C1/L02',completed:true}
 ],alerts:[{id:'kept-alert',message:'unchanged'}]};
 const snapshot=(root,version)=>({ok:true,values:{[STORE]:JSON.stringify(root),tt30ship:JSON.stringify([native])},meta:{[STORE]:{version}}});
 f=fixture({moduleId:'milling'});
 const stagedBag='[{"id":"independent-bag"}]';
 f.c.localStorage.setItem(bagOrders,stagedBag);
 const stagedRoot=JSON.stringify({shipments:[{id:'independent'}]});
 f.c.localStorage.setItem(STORE,stagedRoot);
 p=f.c.TT_SHARED_SYNC.syncSavedContainerLoading(native.id);
 assert.equal(f.requests.length,1);assert.equal(f.requests[0].body,null);
 f.requests[0].resolve({ok:true,json:async()=>snapshot(freshRoot,12)});await tick();
 let request=f.requests[1].body;
 assert.equal(request.baseVersion,12);
 let payload=JSON.parse(request.value);
 assert.deepEqual(payload.shipments[1],freshRoot.shipments[1]);assert.deepEqual(payload.alerts,freshRoot.alerts);
 let repaired=payload.shipments[0].millActuals[0];
 assert.equal(repaired.millNetKg,28084);assert.equal(repaired.bags,560);assert.equal(repaired.seal,'S1');
 f.requests[1].resolve({ok:false,json:async()=>({ok:false,conflict:true})});await tick();
 f.requests[2].resolve({ok:true,json:async()=>snapshot(freshRoot,13)});await tick();
 assert.equal(f.requests[3].body.baseVersion,13);
 f.ack(3,f.requests[3].body.value);await assert.rejects(p,/Retry|retry/);
 // A real acknowledgement is at or beyond the version used for the write.
 p=f.c.TT_SHARED_SYNC.syncSavedContainerLoading(native.id);
 f.requests[4].resolve({ok:true,json:async()=>snapshot(freshRoot,13)});await tick();
 f.requests[5].resolve({ok:true,json:async()=>({ok:true,keyVersion:14,value:f.requests[5].body.value})});
 await p;
 assert.equal(f.c.localStorage.getItem(bagOrders),stagedBag);
 assert.equal(f.c.localStorage.getItem(STORE),stagedRoot,'Unrelated pending Export projection is retained');
 assert.equal(JSON.parse(f.c.TT_SHARED_SYNC.readCommitted(STORE)).shipments[0].millActuals[0].millNetKg,28084);
 p=f.c.TT_SHARED_SYNC.syncSavedContainerLoading(native.id);
 f.requests[6].resolve({ok:true,json:async()=>snapshot(payload,14)});await p;
 assert.equal(f.requests.length,7,'A confirmed existing handoff does not write a duplicate');
 console.log('PASS saved native loading repairs the exact Export lot, rebases over a version conflict and verifies a no-op without resending the Mill record');


 f=fixture();f.c.localStorage.setItem('tt40exportreceipts','[{"id":"CACHE"}]');await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,0);assert.equal(f.c.localStorage.getItem('tt40exportreceipts'),'[{"id":"CACHE"}]');console.log('PASS Accounts receipt projection remains local and never enters shared write queue');
 f=fixture();f.c.localStorage.setItem('tt30bags','[{"id":"B1"}]');f.c.localStorage.setItem(STORE,a);p=f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1);assert.equal(f.requests[0].body.key,STORE);f.ack(0);await tick();assert.equal(f.requests.length,2);assert.equal(f.requests[1].body.key,'tt30bags');f.ack(1);await p;console.log('PASS Export root acknowledges before dependent bridge writes');
 f=fixture({moduleId:'milling'});f.c.localStorage.setItem('tt39localsales','[]');await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,0);
 f.c.localStorage.setItem('tt30bags','[{"id":"B1"}]');p=f.c.TT_SHARED_SYNC.saveNow();f.ack(0);await p;f.c.localStorage.setItem('tt30bags','[{"id":"B1"}]');await f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1);
 f.c.localStorage.setItem('tt30bags','[]');p=f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,2);f.ack(1);await p;
  f=fixture();f.c.localStorage.setItem(STORE,'{"shipments":[]}');p=f.c.TT_SHARED_SYNC.saveNow();assert.equal(f.requests.length,1,'Explicit Export root save must obtain fresh server validation');f.ack(0);await p;
 console.log('PASS empty initialization and unchanged receipts do not stage writes; clearing existing data still saves');

 // Exercise the active amendment handler with a failed print after a successful save.
 const app=fs.readFileSync(require('node:path').join(__dirname,'../../exports/app.js'),'utf8');
 const filenameMetadata=app.slice(app.indexOf('function salesContractDownloadMeta('),app.indexOf('function printSavedSalesContract('));
 const handler=app.slice(app.indexOf('function saveContract(print)'),app.indexOf('function nextBagPoNo()'));
 const original={id:'CONTRACT-1',ref:'QA/001',status:'Awaiting Customer Confirmation',issued:true,qty:25};
 const shipment={id:'PROCESS-1',kind:'process',contractRef:original.ref};
 const state={contracts:[original],shipments:[shipment],millSync:{},fi:[]};
 const button={disabled:false},feedback={hidden:true},saves=[],prints=[];
 const ctx=vm.createContext({
  state,contractDraft:{...original,qty:26},structuredClone,view:'contracts',activeWorkspace:'contract',
  document:{getElementById:id=>id==='issueContract'?button:feedback},
  window:{TT_SHARED_SYNC:{}},validateContractStep:()=>'',contractNeedsPaymentDeadline:()=>false,
  documentsPresented:()=>[],incotermBase:()=> 'FOB',syncDocumentSources(){},paymentText:()=> '100% CAD',
  effectiveTerms:()=>['Existing agreement retained'],
  customer:()=>({name:'QA Buyer'}),buyerOf:()=>({name:'QA Buyer'}),shipmentModeOf:()=> 'FCL',isBreakBulk:()=>false,
  refreshContractMillHandoffs(){},audit(){},save:()=>JSON.stringify(state),
  confirmSalesContract:async(payload,contract,processId)=>saves.push({payload,contract,processId}),
  clearContractCheckpoint(){},salesContractPrint:()=>'<p>Contract</p>',
  directPrint:async(...args)=>{prints.push(args);return prints.length>1;},render(){}
 });
 const saveAndPrint=vm.runInContext(filenameMetadata+handler+';saveContract(true)',ctx);
 assert.equal(await saveAndPrint,false);
 assert.equal(saves[0].processId,'PROCESS-1');
 assert.equal(JSON.parse(saves[0].payload).contracts[0].qty,26);
 assert.deepEqual(JSON.parse(saves[0].payload).contracts[0].terms,['Existing agreement retained']);
 assert.equal(JSON.parse(saves[0].payload).contracts[0].termsInitialized,true);
 assert.equal(button.textContent,'PRINT SAVED CONTRACT');
 assert.equal(feedback.hidden,false);
 assert.equal(await button.onclick(),true);
 assert.equal(saves.length,1);
 assert.equal(state.contracts[0].versions.length,1);
 assert.equal(state.shipments.length,1);
 assert(prints.every(args=>args[3]===true),'Printing an amendment must not start another save');
 assert(prints.every(([, , , , meta])=>meta.party==='QA Buyer'&&meta.reference===original.ref&&meta.format==='party-reference'),'The original print and retry use the saved importer and reference');
 const large='X'.repeat(17*1024*1024);
 const full={contracts:[original],shipments:[{...shipment,bagOrders:[{artwork:large}]}],audits:[],customers:[{id:'BUYER',nextSeq:1}]};
 const scoped=fixture({initial:JSON.stringify(full),quota:true});
 const builder=app.slice(app.indexOf('function exportWorkspaceChanges('),app.indexOf('async function commitScopedContractSave('));
 vm.runInContext(builder,scoped.c);
 const wording={...full,contracts:[{...original,paymentText:'New wording'}]};
 scoped.c.localStorage.setItem(STORE,JSON.stringify(wording));
 const generic=scoped.c.TT_SHARED_SYNC.saveNow();
 assert.equal(scoped.requests[0].body.value,undefined);
 assert(JSON.stringify(scoped.requests[0].body).length<1024);
 assert.deepEqual(JSON.parse(scoped.requests[0].body.contractChanges),[{action:'set',path:['contracts',{id:original.id},'paymentText'],value:'New wording'}]);
 scoped.ack(0,JSON.stringify(wording));await generic;
 const created={id:'NEW',ref:'QA/002',issued:false,status:'Draft'};
 const drafted={...wording,contracts:[...wording.contracts,created]};
 const changes=scoped.c.TT_EXPORT_WORKSPACE_CHANGES(wording,drafted);
 const draftSave=scoped.c.TT_SHARED_SYNC.commitContractChanges(changes,raw=>JSON.parse(raw).contracts.some(row=>row.id==='NEW'));
 assert(JSON.stringify(scoped.requests[1].body).length<1024);
 assert.equal(scoped.requests[1].body.baseVersion,2);
 scoped.ack(1,JSON.stringify(drafted));await draftSave;
 assert.equal(JSON.parse(scoped.c.TT_SHARED_SYNC.readCommitted(STORE)).shipments[0].bagOrders[0].artwork.length,large.length);
 const browserSave=fixture({initial:JSON.stringify({contracts:[original],shipments:[shipment],audits:[]})});
 const browser=browserSave.c;
 browser.state={};browser.normalize=value=>value;
 const scopedHandler=app.slice(app.indexOf('async function commitScopedContractSave('),app.indexOf('function contractSaveBaseline('));
 vm.runInContext(scopedHandler,browser);
 const auditId='AUD-browser-issue',identity={id:original.id,auditId,processId:shipment.id};
 const browserChanges=[{action:'set',path:['contracts',{id:original.id},'qty'],value:31}];
 const saveWithReceipt=browser.commitScopedContractSave(browserChanges,{...original,qty:31},shipment.id,identity);
 assert.equal(browserSave.requests[0].body.contractSave.guards.contracts[original.id].qty,25);
 const canonicalWithReceipt=JSON.stringify({contracts:[{...original,qty:31}],shipments:[{...shipment,millActuals:[]}],audits:[{id:auditId,saveContractId:original.id,saveFingerprint:'test'}]});
 browserSave.requests[0].resolve({ok:true,json:async()=>({ok:true,keyVersion:3,value:canonicalWithReceipt,contractReceipt:{id:original.id,auditId}})});
 assert.equal((await saveWithReceipt).qty,31);
 assert.equal(browser.state.shipments[0].millActuals.length,0);
 assert.equal(browserSave.requests.length,1,'Canonical differences caused an unnecessary confirmation read');
 const poBase={contracts:[original],shipments:[{...shipment,bagOrders:[],commercial:{history:large}}],audits:[]};
 const poBrowser=fixture({initial:JSON.stringify(poBase),quota:true});
 const poIdentity={kind:'bagOrder',id:original.id,processId:shipment.id,poNo:'PO-QA',auditId:'AUD-PO-BROWSER'};
 const poChanges=[{action:'append',path:['shipments',{id:shipment.id},'bagOrders',null],value:[{poNo:'PO-QA'}]}];
 const poSave=poBrowser.c.TT_SHARED_SYNC.commitContractChanges(poChanges,raw=>JSON.parse(raw).shipments[0].bagOrders.length===1,poIdentity);
 const poBody=poBrowser.requests[0].body;
 assert.deepEqual(Object.keys(poBody.contractSave.guards).sort(),['bagOrders','contract']);
 assert.equal(JSON.stringify(poBody).includes(large),false,'PO conflict guards must not send unrelated shipment document history');
 assert.equal(poBody.contractSave.guards.contract.ref,original.ref);
 const poCanonical=JSON.stringify({...poBase,shipments:[{...poBase.shipments[0],bagOrders:[{poNo:'PO-QA'}]}]});
 poBrowser.requests[0].resolve({ok:true,json:async()=>({ok:true,keyVersion:2,value:poCanonical,contractReceipt:{id:original.id,auditId:poIdentity.auditId}})});
 await poSave;
 console.log('PASS Bag PO confirmation uses only its order and packing guards, excluding unrelated document history');
 console.log('PASS contract form adopts a canonical server receipt without comparing the complete browser snapshot');
 console.log('PASS Exports sends field changes and new contract records instead of a 17 MiB workspace');
 console.log('PASS amended contract confirms the exact save, preserves the linked shipment, and retries printing without a second amendment');
})().catch(error=>{console.error(error);process.exitCode=1});
