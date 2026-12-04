/* Check saved records before offering an explicit retry of a device copy. */
(()=>{'use strict';
 const sources={tt30bags:'Export bag orders',tt33bagreceipts:'Bag receipts',tt30ship:'Export loading',tt35exload:'Outside mill loading',tt30prod:'Production',tt30slips:'Pohanch slips',tt30queue:'Truck arrivals',tt32stockadj:'Stock movements',tt39physicalconfirmations:'Physical stock confirmations',tt35localsales:'Local sales',tt35exportersale:'Fellow exporter sales',tt38labourbills:'Labour bills',transtrade_export_v3_operational:'Exports workspace'};
 const checked=new Map();
 const make=(tag,text)=>{const node=document.createElement(tag);if(text)node.textContent=text;return node;};
 function timestamp(value){
  const date=new Date(value);
  return Number.isNaN(date.getTime())?'':new Intl.DateTimeFormat('en-PK',{timeZone:'Asia/Karachi',dateStyle:'medium',timeStyle:'short'}).format(date)+' PKT';
 }
 function show(){
  const access=window.TT_MODULE_ACCESS||{},host=document.querySelector('.panel.active');if(!access.userId||!host)return;
  if(host.querySelector('[data-mill-shared-recovery]'))host.querySelector('[data-mill-shared-recovery]').remove();
  const prefix='tt_ui_mill_shared_pending_'+access.userId+'_',entries=[];
  for(let i=0;i<localStorage.length;i++){
   const key=localStorage.key(i);if(!key.startsWith(prefix)||key.includes('_history_'))continue;
   try{const intent=JSON.parse(localStorage.getItem(key));if(intent?.key&&key===prefix+intent.key&&typeof intent.value==='string')entries.push({intent,key,raw:localStorage.getItem(key)});}catch{}
  }
  if(!entries.length)return;
  const panel=make('section');panel.className='card';panel.dataset.millSharedRecovery='';panel.append(make('h3','Check saved entries'));
  const refreshVisibility=()=>{panel.hidden=![...panel.children].slice(1).some(row=>!row.hidden);};
  for(const {intent,key,raw} of entries){
   const row=make('div'),note=make('p'),details=make('div'),actions=make('div');actions.className='actions';
   row.hidden=intent.key==='tt30bags';
   const label=intent.bagProjection?'Export bag order sync':sources[intent.key]||'Milling entry';
   const check=make('button','Check server'),retry=make('button','Retry original save');
   check.type=retry.type='button';retry.hidden=true;note.setAttribute('role','status');
   row.append(make('h4',[label,timestamp(intent.savedAt)].filter(Boolean).join(' · ')),note,details,actions);actions.append(check,retry);panel.append(row);
   function showResult(result){
    retry.hidden=result.status!=='retry';check.hidden=result.status==='saved';
    note.textContent=result.status==='saved'?'Saved on server.':result.status==='retry'?'Original change is not on the server. Review the entry before retrying.':'The server records have changed. The original copy is available for review.';
    details.replaceChildren();
    if(!result.originalIdentified&&result.status!=='saved')details.append(make('p','This older copy did not record which rows were edited. The differences below may include later changes.'));
    if(result.records.length){
     const list=make('ul');
     for(const entry of result.records){
      const action=({add:'Added',edit:'Changed',remove:'Removed'})[entry.action];
      list.append(make('li',[action,entry.label,...entry.quantities].filter(Boolean).join(' · ')));
     }
     if(result.records.length>6){const disclosure=make('details');disclosure.append(make('summary','View '+result.records.length+' records'),list);details.append(disclosure);}
     else details.append(list);
     if(result.count>result.records.length)details.append(make('p',(result.count-result.records.length)+' more records differ.'));
    }
   }
   async function checkServer(force=false){
    if(check.disabled)return;
    check.disabled=true;retry.hidden=true;note.textContent='Checking the original against saved server records…';
    try{
     let request=checked.get(raw);
     if(force||!request){request=window.TT_SHARED_SYNC.inspectLegacy(intent);checked.set(raw,request);}
     const result=await request;
     const current=localStorage.getItem(key);
     if(result.status==='projection'&&current===null){checked.delete(raw);row.remove();if(!panel.querySelector('h4'))panel.remove();return;}
     if(current!==raw&&!(current===null&&result.status==='saved')){show();return;}
     showResult(result);
    }catch{checked.delete(raw);note.textContent='Server status is unavailable. The device copy is retained.';}
    finally{check.disabled=false;row.hidden=false;refreshVisibility();}
   }
   check.onclick=()=>void checkServer(true);
   retry.onclick=async()=>{
    if(retry.disabled)return;retry.disabled=true;check.disabled=true;
    try{
     if(localStorage.getItem(key)!==raw){note.textContent='The device copy changed. Reopen this screen before retrying.';retry.hidden=true;return;}
     const result=await window.TT_SHARED_SYNC.recoverLegacy(intent);checked.delete(raw);
     if(result.status==='projection'){show();return;}
     note.textContent='Saved on server.';retry.hidden=check.hidden=true;
    }catch(error){checked.delete(raw);note.textContent=error.message;retry.hidden=true;}
    finally{retry.disabled=check.disabled=false;}
   };
   void checkServer();
  }
  refreshVisibility();
  host.prepend(panel);
 }
 const original=window.openPanel;if(typeof original==='function')window.openPanel=function(){const result=original.apply(this,arguments);show();return result;};window.TT_MILL_SHARED_RECOVERY={show};
})();
