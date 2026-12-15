/* Explicit, isolated saves for the remaining operational Milling forms. */
(()=>{'use strict';
 const keys=new Set(['tt30queue','tt30slips','tt30directoralerts','tt37usedbags','tt33pettyexp','tt32stockadj','tt35localsales','tt35exportersale','tt39physicalconfirmations']);
 const canonical=x=>JSON.stringify(x&&typeof x==='object'?Array.isArray(x)?x.map(v=>JSON.parse(canonical(v))):Object.fromEntries(Object.keys(x).sort().map(k=>[k,JSON.parse(canonical(x[k]))])):x);
 const same=(a,b)=>canonical(a)===canonical(b);
 const confirms=(found,want)=>found&&Object.keys(want).every(k=>same(found[k],want[k]));
 const rows=v=>{const a=JSON.parse(v||'[]');if(!Array.isArray(a))throw Error('Saved operational records are invalid.');return a;};
 async function retryLocalSale(sourceId,access){
  const response=await fetch('/api/local_sales_control.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({action:'retry_dispatch',sourceId:String(sourceId),csrf:access.csrf})});
  const data=await response.json();
  if(!response.ok||!data.ok)throw Error('The loading is saved. Accounts posting could not be checked.');
  return data.localSalesPostings||{};
 }
 async function commit({endpoint,access,key,record,before=null,prefix='',arrivalBefore=null,checkOnly=false}){
  const identity=r=>r?.id??(key==='tt35localsales'?r?.soda:key==='tt35exportersale'?r?.ref:undefined),refField=key==='tt35localsales'?'soda':key==='tt35exportersale'?'ref':'slip';
  if(!keys.has(key)||!identity(record))throw Error('A supported record and stable identity are required.');
  const response=await fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin'}),snapshot=await response.json();
  if(!response.ok||!snapshot.ok||(snapshot.restrictedKeys||[]).includes(key))throw Error(snapshot.error||'Saved operational records could not be checked.');
  const absent=snapshot.values&&snapshot.meta&&!Object.prototype.hasOwnProperty.call(snapshot.values,key)&&!Object.prototype.hasOwnProperty.call(snapshot.meta,key);
  if(!absent&&(typeof snapshot.values?.[key]!=='string'||!Number.isInteger(snapshot.meta?.[key]?.version)||snapshot.meta[key].version<0))throw Error('The server did not return the saved collection and version. Your entry is retained.');
  const baseVersion=absent?0:snapshot.meta[key].version;
  const current=rows(absent?'[]':snapshot.values[key]),matches=current.filter(r=>String(identity(r))===String(identity(record)));
  const confirmedFacts=r=>{
    const x={...r};
    if(key==='tt30slips')delete x.accountsReceiptRequested;
    if(key==='tt35localsales'&&x.loads)x.loads=x.loads.map(({autoRecognitionRequested,...load})=>load);
    return x;
  };
  const comparable=r=>{const x=confirmedFacts(r);if(prefix)delete x[refField];return x;};
  const related=source=>Object.fromEntries((key==='tt32stockadj'?['tt32labourfeed']:key==='tt39physicalconfirmations'?['tt32stockadj']:arrivalBefore?['tt30queue']:[]).filter(k=>typeof source.values?.[k]==='string').map(k=>[k,{value:source.values[k],version:Number(source.meta?.[k]?.version||0)}]));
  if(matches.length===1&&confirms(comparable(matches[0]),comparable(record))){
    const saved=matches[0];
    const postings=!checkOnly&&key==='tt35localsales'&&saved.loads?.some(load=>load.autoRecognitionRequested)
      ?await retryLocalSale(identity(saved),access).catch(()=>null):null;
    return {record:saved,value:JSON.stringify(current),version:Number(snapshot.meta?.[key]?.version||0),related:related(snapshot),localSalesPostings:postings};
  }
  if(matches.length>1||(before?!same(matches[0],before):matches.length))throw Object.assign(Error('This record changed elsewhere. Reload and review it before amending.'),{editable:true});
  if(checkOnly)return null;
  const candidate=JSON.parse(JSON.stringify(record));
  if(prefix&&!before){candidate[refField]=prefix+String(current.reduce((n,r)=>Math.max(n,Number(String(r[refField]||'').replace(prefix,''))||0),0)+1).padStart(5,'0');}
  if(before)current[current.indexOf(matches[0])]=candidate;else current.push(candidate);
  const write=await fetch(endpoint+'?asset_refs=1',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:access.csrf,key,value:JSON.stringify(current),baseVersion:Number(snapshot.meta?.[key]?.version||0),sourceModule:access.module,...(arrivalBefore?{arrivalBefore}:{})})}),saved=await write.json();
  if(!write.ok||!saved.ok)throw Object.assign(Error(saved.conflict?'Another record was saved meanwhile. Retry to check the current records.':saved.error||'The save was not confirmed.'),{editable:[403,422].includes(write.status)});
  if(typeof saved.value!=='string'||!Number.isInteger(saved.keyVersion)||saved.keyVersion<=baseVersion)throw Error('The server acknowledgement is incomplete. Retry the same save to verify it before clearing your entry.');
  const value=saved.value,confirmed=rows(value).filter(r=>String(identity(r))===String(identity(candidate)));
  if(confirmed.length!==1||!confirms(confirmedFacts(confirmed[0]),confirmedFacts(candidate)))throw Error('The server did not confirm these details. Retry the same save.');
  return {record:confirmed[0],value,version:Number(saved.keyVersion||0),related:saved.related||{},localSalesPostings:saved.localSalesPostings||null};
 }
 const access=()=>window.TT_MODULE_ACCESS||{};
 const tokenFor=(key,record)=>'tt_ui_mill_action_'+access().userId+'_'+key+'_'+(record.entity||'TTI')+'_'+(record.millId||record.millName||record.locationName||'');
 const signature=(record,before)=>{const r={...record};for(const k of ['id','time','clientRequestId','slip',...(before?[]:['soda','bridgeId'])])delete r[k];if(!before&&Array.isArray(r.containers)&&/^ES-/.test(r.ref||''))delete r.ref;if(Array.isArray(r.containers))r.containers=r.containers.map(({id,...c})=>c);if(Array.isArray(r.pay))r.pay=r.pay.map(({bridgeId,...p})=>p);if(Array.isArray(r.loads))r.loads=r.loads.map(({bridgeId,gatePassRef,...p})=>p);return canonical({record:r,before});};
 let busy=false;
 const pohanchRetryDelay=60_000;
 function showPohanchSave(token,intent,onSaved,checkFirst=false){
  if(busy||document.querySelector('[data-pohanch-save-dialog]'))return;
  const dialog=document.createElement('dialog');
  dialog.dataset.pohanchSaveDialog='';
  dialog.className='card';
  dialog.style.maxWidth='min(28rem, 90vw)';
  dialog.style.margin='auto';
  dialog.setAttribute('aria-labelledby','pohanch-save-title');
  const heading=document.createElement('h3');heading.id='pohanch-save-title';
  const details=document.createElement('p');
  const {truck,soda,unloadingDate}=intent.record;
  const date=window.TT_DATE?.display(unloadingDate)||unloadingDate;
  details.textContent=[truck,soda&&'SODA '+soda,date].filter(Boolean).join(' · ');
  const status=document.createElement('p');status.setAttribute('role','status');
  const actions=document.createElement('div');actions.className='actions';
  const button=label=>{const element=document.createElement('button');element.type='button';element.textContent=label;return element;};
  const retry=button('Retry same save'),back=button('Back to entry'),ok=button('OK');
  actions.append(retry,back,ok);
  dialog.append(heading,details,status,actions);
  let retained=localStorage.getItem(token), timer;
  const clearCheck=()=>clearTimeout(timer);
  dialog.addEventListener('close',()=>{clearCheck();dialog.remove();});
  dialog.addEventListener('cancel',event=>{if(busy||back.hidden&&ok.hidden)event.preventDefault();});
  back.onclick=ok.onclick=()=>dialog.close();

  function scheduleCheck(minimumDelay=0){
   clearCheck();
   timer=setTimeout(()=>{if(dialog.open)void resolve(true);},
    Math.max(minimumDelay,(intent.retryAfter||0)-Date.now()));
  }
  async function resolve(checkOnly){
   if(busy||!dialog.open)return;
   if(checkOnly&&Date.now()<(intent.retryAfter||0)){scheduleCheck();return;}
   clearCheck();
   busy=true;retry.disabled=true;retry.hidden=false;back.hidden=ok.hidden=true;
   heading.textContent=checkOnly?'Checking Pohanch save…':'Saving Pohanch…';
   status.textContent='Please wait for the server.';
   try{
    if(!retained||localStorage.getItem(token)!==retained){
     throw Object.assign(Error('This pending save changed. Go back and open the latest entry.'),{review:true});
    }
    if(!checkOnly){
     intent.retryAfter=Date.now()+pohanchRetryDelay;
     const pending=JSON.stringify(intent);
     try{localStorage.setItem(token,pending);}catch{
      throw Object.assign(Error('The pending save could not be kept on this device.'),{review:true});
     }
     retained=pending;
    }
    const saved=await window.TT_SHARED_SYNC.commitMillAction(intent.key,intent.record,intent.before,intent.prefix,intent.arrivalBefore,checkOnly);
    if(!saved){
     heading.textContent='Pohanch not saved yet';
     status.textContent='The server found no matching save. Tap Retry same save.';
     retry.disabled=back.hidden=false;
     pendingPanel(token,intent);
     retry.focus();
     return;
    }
    if(!saved.slip)throw Error('The server did not return a Pohanch number.');
    if(localStorage.getItem(token)===retained)localStorage.removeItem(token);
    document.querySelectorAll('[data-mill-action-recovery]').forEach(e=>{if(e.dataset.millActionRecovery===token)e.remove();});
    heading.textContent='Pohanch '+saved.slip+' saved';
    status.textContent=onSaved?'Saved on the server.':'Saved on the server. Your current entry is still on this screen.';
    try{onSaved?.(saved);}catch{status.textContent='Saved on the server. Reopen the screen to see the saved Pohanch.';}
    retry.hidden=true;ok.hidden=false;
    ok.focus();
    return saved;
   }catch(error){
    const review=error.editable||error.review;
    heading.textContent=review?'Review this Pohanch':'Waiting for server confirmation';
    status.textContent=review?error.message+' Go back to review the entry.':'Your entry is kept. The app will check this same save automatically.';
    if(error.editable&&localStorage.getItem(token)===retained){
     intent.editable=true;
     try{const editable=JSON.stringify(intent);localStorage.setItem(token,editable);retained=editable;}catch{}
    }
    back.hidden=false;
    pendingPanel(token,intent);
    if(!review)scheduleCheck(checkOnly?15_000:0);
   }finally{busy=false;}
  }
  retry.onclick=()=>{if(!retry.disabled)void resolve(false);};
  retry.disabled=true;back.hidden=ok.hidden=true;
  heading.textContent='Waiting for server confirmation';
  status.textContent='The app will check this same save automatically.';
  document.body.append(dialog);
  dialog.showModal();
  return resolve(checkFirst);
 }
 function pendingPanel(token,intent){
  document.querySelectorAll('[data-mill-action-recovery]').forEach(e=>{if(e.dataset.millActionRecovery===token)e.remove();});
  const host=document.querySelector('.panel.active');if(!host)return;
  const box=document.createElement('section');box.className='card';box.dataset.millActionRecovery=token;
  if(intent.key==='tt30slips'){
   const note=document.createElement('p');
   note.textContent='An earlier Pohanch is waiting for confirmation. Your current entry stays on this screen.';
   const button=document.createElement('button');
   button.type='button';button.textContent='Check earlier Pohanch';
   button.onclick=()=>void showPohanchSave(token,intent,undefined,true);
   box.append(note,button);host.prepend(box);
   return;
  }
  const note=document.createElement('p');note.textContent='Previous '+intent.label+' save awaiting confirmation. Confirm it before entering another record; your current draft will be retained.';
  const button=document.createElement('button');button.textContent='Confirm previous save';box.append(note,button);host.prepend(box);
  button.onclick=async()=>{if(busy)return;busy=true;button.disabled=true;try{await window.TT_SHARED_SYNC.commitMillAction(intent.key,intent.record,intent.before,intent.prefix,intent.arrivalBefore);localStorage.removeItem(token);note.textContent=intent.label+' saved. Reopen the screen to review it. Your current draft is retained.';button.remove();}catch(e){note.textContent=e.message;button.disabled=false;}finally{busy=false;}};
 }
 // The owner resolved this one arrival on the PC. Match the exact user,
 // proposed edit and original baseline before removing a device retry.
 const resolvedArrivalEdit='7c20c6aa395578c648b58d1da04f5ade71005b8f4cb1c35c313cde33c118d86f';
 async function discardResolvedArrivalEdit(token,raw,intent){
  if(intent?.key!=='tt30queue'||!intent.before||!globalThis.crypto?.subtle)return false;
  const input=new TextEncoder().encode(canonical([access().userId,intent.record,intent.before]));
  const bytes=await crypto.subtle.digest('SHA-256',input);
  const hash=Array.from(new Uint8Array(bytes),byte=>byte.toString(16).padStart(2,'0')).join('');
  if(hash!==resolvedArrivalEdit||localStorage.getItem(token)!==raw)return false;
  localStorage.removeItem(token);
  document.querySelectorAll('[data-mill-action-recovery]').forEach(panel=>{if(panel.dataset.millActionRecovery===token)panel.remove();});
  return true;
 }
 async function showRecovery(){
  const tokens=Array.from({length:localStorage.length},(_,index)=>localStorage.key(index));
  for(const token of tokens){
   if(!token?.startsWith('tt_ui_mill_action_'+access().userId+'_'))continue;
   try{
    const raw=localStorage.getItem(token),intent=JSON.parse(raw);
    if(!intent||token!==tokenFor(intent.key,intent.record))continue;
    const mill=typeof currentMill==='undefined'?null:currentMill;
    if(mill&&String(intent.record.millId||'')&&String(mill.id)!==String(intent.record.millId))continue;
    if(intent?.key==='tt30queue'&&intent.before&&await discardResolvedArrivalEdit(token,raw,intent)){
     const status=document.getElementById('queueSaveStatus');
     if(status)status.textContent='The earlier phone edit was discarded. The saved Arrival entry is available in the list.';
     continue;
    }
    if(localStorage.getItem(token)===raw)pendingPanel(token,intent);
   }catch{}
  }
 }
 async function save(key,record,{before=null,arrivalBefore=null,prefix='',label='Operational record',onSaved}={}){
  if(busy)return;
  if(!access().userId||!window.TT_SHARED_SYNC?.commitMillAction){alert('Reload Milling before saving. Your entry is retained.');return;}
  const token=tokenFor(key,record),sig=signature(record,before);let intent;
  try{
   const raw=localStorage.getItem(token);
   intent=JSON.parse(raw||'null');
   if(intent?.key==='tt30queue'&&intent.before&&await discardResolvedArrivalEdit(token,raw,intent)){
    alert('The earlier phone edit was discarded. Review the current form before saving.');
    return;
   }
   if(busy||localStorage.getItem(token)!==raw)return;
  }catch{alert('The previous save needs review. Your entry is retained.');return;}
  if(intent&&intent.signature!==sig){if(intent.editable){try{localStorage.setItem(token+'_history_'+intent.record.id,JSON.stringify(intent));}catch{alert('The earlier unsaved entry could not be preserved. Recover it before replacing it.');return;}intent=null;}else{if(key==='tt30slips')return showPohanchSave(token,intent,undefined,true);pendingPanel(token,intent);alert('Confirm the previous save first. Your current entry is retained.');return;}}
  if(key==='tt30slips'&&intent)return showPohanchSave(token,intent,onSaved,true);
  if(!intent)intent={key,label,prefix,before,arrivalBefore,signature:sig,record:{...record,id:before?record.id:Date.now()*1000+Math.floor(Math.random()*1000)}};
  try{localStorage.setItem(token,JSON.stringify(intent));}catch{alert('The retry identity could not be retained. No request was sent.');return;}
  if(key==='tt30slips')return showPohanchSave(token,intent,onSaved);
  busy=true;const form=document.querySelector('.panel.active'),wasInert=form?.inert;if(form)form.inert=true;
  try{const saved=await window.TT_SHARED_SYNC.commitMillAction(key,intent.record,before,prefix,intent.arrivalBefore);localStorage.removeItem(token);document.querySelectorAll('[data-mill-action-recovery]').forEach(e=>{if(e.dataset.millActionRecovery===token)e.remove();});try{onSaved?.(saved);}catch{alert(label+' is saved. Reopen the screen to refresh its display.');}return saved;}
  catch(e){if(key==='tt30queue'){const status=document.getElementById('queueSaveStatus');if(status){status.textContent='NOT SAVED TO SERVER — '+e.message+' Your original entry is retained for confirmation.';status.style.color='#b42318';}}if(e.editable){intent.editable=true;localStorage.setItem(token,JSON.stringify(intent));}pendingPanel(token,intent);window.TT_ARRIVAL_RECOVERY?.capturePending();alert(e.message+' Your entry is retained. Retry Save to confirm the same record.');}
  finally{busy=false;if(form)form.inert=wasInert;}
 }
 window.TT_MILL_ACTION_SAVE={commit,save,showRecovery,retryLocalSale:sourceId=>retryLocalSale(sourceId,access())};
})();
