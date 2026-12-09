const fs=require('node:fs'),assert=require('node:assert/strict'),{JSDOM}=require('jsdom');
const source=fs.readFileSync('accounts/mill-action-save.js','utf8');
const dom=new JSDOM('<section class="panel active"><input id="draft" value="keep me"></section>',{url:'https://fixture.invalid',runScripts:'outside-only'}),w=dom.window;
w.eval(source);let remote=[],version=0,posts=0,fail=false,lost=false,incomplete=false,alerts=[],clears=0;
w.alert=s=>alerts.push(s);w.TT_MODULE_ACCESS={userId:7,module:'Mill'};
w.fetch=async(url,opts={})=>{if(!opts.method)return {ok:true,json:async()=>({ok:true,values:{tt37usedbags:JSON.stringify(remote)},meta:{tt37usedbags:{version}}})};posts++;if(fail)throw Error('offline');const b=JSON.parse(opts.body);assert.equal(b.key,'tt37usedbags');assert.equal(b.baseVersion,version);remote=JSON.parse(b.value);version++;if(lost){lost=false;throw Error('ack lost');}if(incomplete)return {ok:true,json:async()=>({ok:true})};return {ok:true,json:async()=>({ok:true,value:JSON.stringify(remote),keyVersion:version})};};
w.TT_SHARED_SYNC={commitMillAction:(key,record,before,prefix)=>w.TT_MILL_ACTION_SAVE.commit({endpoint:'/fixture',access:w.TT_MODULE_ACCESS,key,record,before,prefix}).then(x=>x.record)};
const rec={id:1,entity:'TTI',millId:1,millName:'Fixture Mill',date:'2026-10-27',qty:5};
const save=r=>w.TT_MILL_ACTION_SAVE.save('tt37usedbags',r,{label:'Used bags',onSaved:()=>{clears++;w.draft.value='';}});
(async()=>{
 fail=true;await save(rec);assert.equal(clears,0);assert.equal(w.draft.value,'keep me');assert.equal(remote.length,0);assert(w.document.querySelector('[data-mill-action-recovery]'));
 fail=false;lost=true;await save({...rec,id:2});assert.equal(remote.length,1);const id=remote[0].id;assert.equal(clears,0);
 await save({...rec,id:3});assert.equal(remote.length,1);assert.equal(remote[0].id,id);assert.equal(posts,2,'Lost acknowledgement replay must read the same source, without posting twice');assert.equal(clears,1);
 fail=true;w.draft.value='second draft';await save({...rec,qty:6});const previousPosts=posts;await save({...rec,qty:7});assert.equal(posts,previousPosts,'Changed draft must not silently replace uncertain save');assert.equal(w.draft.value,'second draft');
 fail=false;w.document.querySelector('[data-mill-action-recovery] button').click();await new Promise(r=>setTimeout(r,20));assert.equal(remote.length,2);assert.equal(remote[1].qty,6);assert.equal(w.draft.value,'second draft');
 w.draft.value='third draft';incomplete=true;const oldClears=clears;await save({...rec,qty:8});assert.equal(clears,oldClears,'Incomplete server acknowledgement cleared the form');assert.equal(w.draft.value,'third draft');assert(w.localStorage.length>0);incomplete=false;const sentBeforeRetry=posts;await save({...rec,qty:8});assert.equal(posts,sentBeforeRetry,'Retry duplicated a record saved before an incomplete acknowledgement');assert.equal(clears,oldClears+1);
 const before=JSON.parse(JSON.stringify(remote[0]));remote[0].qty=99;
 await assert.rejects(()=>w.TT_MILL_ACTION_SAVE.commit({endpoint:'/fixture',access:w.TT_MODULE_ACCESS,key:'tt37usedbags',record:{...before,qty:8},before}),/changed elsewhere/);
 assert.equal(remote[0].qty,99);assert.equal(remote[1].qty,6);
 // Confirmation retries accept server-computed fields without posting twice.
 let confirmations=[],confirmationPosts=0,confirmationVersion=0,loseConfirmation=true;
 w.fetch=async(url,opts={})=>{if(!opts.method)return {ok:true,json:async()=>({ok:true,values:{tt39physicalconfirmations:JSON.stringify(confirmations)},meta:{tt39physicalconfirmations:{version:confirmationVersion}}})};const body=JSON.parse(opts.body);assert.equal(body.key,'tt39physicalconfirmations');confirmationPosts++;confirmations=JSON.parse(body.value).map(r=>({...r,status:'Awaiting current-shift production',date:'2026-11-14'}));confirmationVersion++;if(loseConfirmation){loseConfirmation=false;throw Error('ack lost');}return {ok:true,json:async()=>({ok:true,value:JSON.stringify(confirmations),keyVersion:confirmationVersion})};};
 const confirmation={id:'PC-retry',entity:'TTI',millId:1,millName:'Fixture Mill',locationId:'',stockName:'Powder',physicalKg:0,sourceShipmentId:''};
 const submit=()=>w.TT_MILL_ACTION_SAVE.commit({endpoint:'/fixture',access:w.TT_MODULE_ACCESS,key:'tt39physicalconfirmations',record:confirmation});
 await assert.rejects(submit,/ack lost/);const confirmed=await submit();assert.equal(confirmationPosts,1);assert.equal(confirmed.record.id,'PC-retry');assert.equal(confirmed.record.status,'Awaiting current-shift production');
 // Confirming a saved truck retries bookkeeping without another operational update.
 const local={id:52,entity:'TTI',soda:'LS-52',loads:[{bridgeId:'LOAD-1',kg:100}]};
 const savedLocal={...local,loads:[{...local.loads[0],autoRecognitionRequested:true}]};
 let recognitionRetries=0;
 w.fetch=async(url,opts={})=>{
  if(!opts.method)return {ok:true,json:async()=>({ok:true,values:{tt35localsales:JSON.stringify([savedLocal])},meta:{tt35localsales:{version:2}}})};
  assert.equal(url,'/api/local_sales_control.php');
  assert.equal(JSON.parse(opts.body).sourceId,'52');
  recognitionRetries++;
  return {ok:true,json:async()=>({ok:true,localSalesPostings:{'LOAD-1':'Posted'}})};
 };
 const localResult=await w.TT_MILL_ACTION_SAVE.commit({endpoint:'/fixture',access:w.TT_MODULE_ACCESS,key:'tt35localsales',record:local});
 assert.equal(recognitionRetries,1);
 assert.equal(localResult.record.loads[0].autoRecognitionRequested,true);
 assert.equal(localResult.localSalesPostings['LOAD-1'],'Posted');
 dom.window.close();console.log('PASS isolated operational saves, failed form retention, lost acknowledgement replay, changed-draft recovery and stale amendment rejection');
})().catch(e=>{console.error(e);dom.window.close();process.exitCode=1;});
