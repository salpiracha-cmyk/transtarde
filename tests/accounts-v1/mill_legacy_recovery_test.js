'use strict';
const fs=require('node:fs'),assert=require('node:assert/strict'),{JSDOM}=require('jsdom'),bootstrap=fs.readFileSync('module.php','utf8').match(/<script id="tt-shared-operations-bootstrap">([\s\S]*?)<\/script>/)[1];
(async()=>{
 let values={tt30ship:'[]'},versions={tt30ship:1},posts=0,lost=true;
 function fixture(){const dom=new JSDOM('<section id="export" class="panel active"><input id="draft" value="current draft"></section>',{url:'https://fixture.test/module.php?id=milling',runScripts:'outside-only'}),w=dom.window;w.TT_MODULE_ACCESS={moduleId:'milling',module:'Mill',userId:7,csrf:'fixture'};
  const snapshot=()=>({ok:true,values:{...values},meta:Object.fromEntries(Object.entries(versions).map(([k,version])=>[k,{version}])),revision:Math.max(...Object.values(versions))});w.XMLHttpRequest=class{open(){}send(){this.status=200;this.responseText=JSON.stringify(snapshot());}};
  w.fetch=async(url,opts={})=>{if(!opts.method)return {ok:true,json:async()=>snapshot()};posts++;const b=JSON.parse(opts.body);assert.equal(b.baseVersion,versions[b.key]||0);assert(w.localStorage.getItem('tt_ui_mill_shared_pending_7_'+b.key),'The legacy write was sent without a durable recovery copy');values[b.key]=b.key==='tt30ship'?JSON.stringify(JSON.parse(b.value).map(row=>({...row,containers:(row.containers||[]).map(c=>({...c,loadingAt:'2026-11-03T12:00:00Z',productionShift:'Day',productionShiftDate:'2026-11-03'}))}))):b.value;versions[b.key]=(versions[b.key]||0)+1;if(lost)throw Error('ACK lost');return {ok:true,json:async()=>({ok:true,value:values[b.key],keyVersion:versions[b.key],revision:versions[b.key]})};};w.eval(bootstrap);w.eval(fs.readFileSync('milling/shared-recovery.js','utf8'));return {dom,w};
 }
 let {dom,w}=fixture();const value='[{"id":101,"containers":[{"id":"LOAD-1","truck":"FIX-123"}]}]';w.localStorage.setItem('tt30ship',value);await assert.rejects(w.TT_SHARED_SYNC.saveNow(),/not confirmed/);const raw=w.localStorage.getItem('tt_ui_mill_shared_pending_7_tt30ship');assert(raw);assert.equal(w.draft.value,'current draft');lost=false;await w.TT_SHARED_SYNC.saveNow();assert.equal(posts,1,'Retry after lost ACK duplicated the legacy source write');assert.equal(w.localStorage.getItem('tt_ui_mill_shared_pending_7_tt30ship'),null);dom.window.close();
 // An original recovery survives reload; confirming an already saved value is GET-only.
 ({dom,w}=fixture());w.localStorage.setItem('tt_ui_mill_shared_pending_7_tt30ship',raw);w.TT_MILL_SHARED_RECOVERY.show();await new Promise(r=>setTimeout(r,15));assert.equal(posts,1);assert.equal(w.draft.value,'current draft');assert(w.document.querySelector('[data-mill-shared-recovery]').textContent.includes('Saved on server'));assert.equal(w.localStorage.getItem('tt_ui_mill_shared_pending_7_tt30ship'),null);dom.window.close();
 // A later, unrelated saved row does not invalidate the original matching record.
 values.tt30ship=JSON.stringify([...JSON.parse(values.tt30ship),{id:202,containers:[]}]);versions.tt30ship++;
 ({dom,w}=fixture());const matched=await w.TT_SHARED_SYNC.inspectLegacy(JSON.parse(raw));assert.equal(matched.status,'saved');assert.equal(posts,1);dom.window.close();
 // A newer source must never be overwritten by a retained old collection snapshot.
 ({dom,w}=fixture());values.tt30ship='[{"id":101,"changed":"by another operator"}]';versions.tt30ship++;await assert.rejects(w.TT_SHARED_SYNC.recoverLegacy(JSON.parse(raw)),/source changed/);assert.equal(posts,1);assert(values.tt30ship.includes('another operator'));dom.window.close();
 // A never-posted, unchanged source can be explicitly recovered once.
 values={tt30ship:'[]'};versions={tt30ship:1};({dom,w}=fixture());const original={key:'tt30ship',value,baseVersion:1};assert.equal((await w.TT_SHARED_SYNC.inspectLegacy(original)).status,'retry');assert.equal(posts,1);await w.TT_SHARED_SYNC.recoverLegacy(original);assert.equal(posts,2);assert.equal(JSON.parse(values.tt30ship)[0].containers[0].truck,'FIX-123');dom.window.close();
 // An older bag copy with no recorded base delta lists server differences but has no replay action.
 const bag={id:40,poNo:'PO-40',brand:'QA MARK',supplier:'QA Supplier',received:100};
 values={tt30bags:JSON.stringify([{...bag,received:80}])};versions={tt30bags:6};({dom,w}=fixture());
 const bagToken='tt_ui_mill_shared_pending_7_tt30bags';w.localStorage.setItem(bagToken,JSON.stringify({key:'tt30bags',value:JSON.stringify([bag]),baseVersion:5,savedAt:'2026-12-03T09:56:42.400Z'}));
 w.TT_MILL_SHARED_RECOVERY.show();await new Promise(r=>setTimeout(r,15));const notice=w.document.querySelector('[data-mill-shared-recovery]');
 assert.match(notice.textContent,/Export bag orders/);assert.match(notice.textContent,/PO-40.*QA MARK/);assert.match(notice.textContent,/80 on server, 100 on this device/);assert.match(notice.textContent,/did not record which rows were edited/);assert(notice.querySelectorAll('button')[1].hidden);assert(w.localStorage.getItem(bagToken));assert.equal(posts,2);dom.window.close();
 // Old browser copies of already issued order lines are retired without a POST.
 const exportKey='transtrade_export_v3_operational';
 const issued=[{contractRef:'QA/41',poNo:'PO-41',line:1,brand:'TEST',size:50,totalOrdered:560,supplier:'QA Supplier',deliverTo:'TTI Rice Mills'},
  {contractRef:'QA/42',poNo:'PO-42',line:1,brand:'TEST TWO',size:50,totalOrdered:560,supplier:'QA Supplier',deliverTo:'TTI Rice Mills'}];
 const order={id:41,_ttBridge:'exports',contractRef:'QA/41',poNo:'PO-41',poLineKey:'L1',brand:'TEST',received:0};
 const newOrder={...order,id:42,contractRef:'QA/42',poNo:'PO-42',brand:'TEST TWO'};
 values={tt30bags:JSON.stringify([order]),[exportKey]:JSON.stringify({millSync:{newExportBags:issued}})};
 versions={tt30bags:6,[exportKey]:9};({dom,w}=fixture());
 const projection={key:'tt30bags',value:JSON.stringify([{...order,supplier:'QA Supplier'},newOrder]),baseVersion:6};
 w.localStorage.setItem(bagToken,JSON.stringify(projection));w.TT_MILL_SHARED_RECOVERY.show();
 assert(w.document.querySelector('[data-mill-shared-recovery]').hidden,'An unchecked background bag copy flashed a notice');
 await new Promise(r=>setTimeout(r,15));assert.equal(w.localStorage.getItem(bagToken),null);
 assert.equal(w.document.querySelector('[data-mill-shared-recovery]'),null);assert.equal(posts,2);
 assert.equal(w.draft.value,'current draft');
 assert.equal((await w.TT_SHARED_SYNC.inspectLegacy({...projection,value:JSON.stringify([order,{...newOrder,received:20}])})).status,'retry','A real receipt quantity must remain recoverable');
 assert.equal((await w.TT_SHARED_SYNC.inspectLegacy({...projection,value:JSON.stringify([order,{...newOrder,poNo:'UNKNOWN'}])})).status,'retry','An order missing from Exports requires review');
 await w.TT_SHARED_SYNC.recoverLegacy(projection);assert.equal(posts,2,'An old tab must never retry an already issued order projection');
 w.TT_SHARED_SYNC.bridge();assert(w.localStorage.getItem('tt30bags').includes('PO-42'),'Issued orders still project for Milling display');
 await w.TT_SHARED_SYNC.saveNow();assert.equal(posts,2,'Viewing issued orders must not enqueue a Milling write');
 dom.window.close();
 console.log('PASS durable legacy-source intent before POST, lost-ACK GET-only confirmation, reload recovery with current draft retained, stale-source overwrite rejection and explicit unchanged-source replay');
})().catch(e=>{console.error(e);process.exitCode=1});
