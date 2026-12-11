(()=>{
  'use strict';
  const access=window.TT_MODULE_ACCESS||{};
  const accountsApi='api/accounts.php', exportApi='api/export_accounting.php', localApi='api/local_sales_control.php', localPayApi='api/local_sales_payments.php', millBanksApi='api/mill_visible_banks.php', outboxApi='api/bridge_outbox.php';
  const OUTBOX='tt39accountsoutbox';
  const parse=(k,d)=>{try{const v=JSON.parse(localStorage.getItem(k));return v??d}catch{return d}};
  const put=(k,v)=>localStorage.setItem(k,JSON.stringify(v));

  function exMillDraft(x){return x?.kind==='exMillLifting'&&x.body&&x.body.kg!==null&&x.body.kg!==''&&Number.isFinite(Number(x.body.kg))&&Number(x.body.kg)===0&&!x.body.reversed}
  function outbox(){const a=parse(OUTBOX,[]);return Array.isArray(a)?a.filter(x=>!exMillDraft(x)):[]}
  function saveOutbox(a){put(OUTBOX,a)}
  async function outboxReq(body){const opt={method:body?'POST':'GET',credentials:'same-origin',headers:{Accept:'application/json'}};if(body){opt.headers['Content-Type']='application/json';opt.body=JSON.stringify({csrf:access.csrf,...body})}const r=await fetch(outboxApi,{...opt,signal:AbortSignal.timeout(20000)});let d={};try{d=await r.json()}catch{}if(!r.ok||!d.ok)throw new Error(d.error||'Accounts handoff outbox is unavailable.');return d}
  async function persistItem(item){return outboxReq({action:'enqueue',key:item.key,kind:item.kind,body:item.body})}
  async function markSent(item,{fingerprint,...result}){return outboxReq({action:'mark_sent',key:item.key,fingerprint,result})}
  async function recordFailure(item,error){try{await outboxReq({action:'record_failure',key:item.key,error:String(error?.message||error)})}catch{}}
  async function mergeServerOutbox(){try{const d=await outboxReq(),a=outbox().filter(local=>!(d.confirmed||[]).some(receipt=>receipt.key===local.key&&receipt.kind===local.kind&&JSON.stringify(receipt.body)===JSON.stringify(local.body)));for(const server of (d.items||[])){if(!server?.key||!server?.kind||!server?.body||exMillDraft(server))continue;const old=a.find(x=>x.key===server.key);if(old){old.kind=server.kind;old.body=server.body;old.status='Pending';old.tries=Math.max(Number(old.tries||0),Number(server.tries||0));old.lastError=server.lastError||old.lastError||''}else a.push({key:server.key,kind:server.kind,body:server.body,status:'Pending',createdAt:server.createdAt||new Date().toISOString(),tries:Number(server.tries||0),lastError:server.lastError||''})}saveOutbox(a)}catch(e){console.error('Accounts server outbox sync',e)}}
  function sameHandoff(a,b){return a.kind===b.kind&&JSON.stringify(a.body)===JSON.stringify(b.body)}
  function addItem(event){
    const items=outbox(),old=items.find(item=>item.key===event.key);
    if(old&&sameHandoff(old,event)&&old.status==='Posted')return Promise.resolve(true);
    const item={...event,status:'Pending',createdAt:old?.createdAt||new Date().toISOString(),tries:old?.tries||0,lastError:''};
    saveOutbox([...items.filter(row=>row.key!==item.key),item]);
    return item.kind==='exportCandidate'?sendItem(item):flush();
  }
  async function postItem(item){
    const queued=await persistItem(item);
    if(item.kind==='exportCandidate'&&queued.item?.status==='Posted')return {...queued.item.result,alreadyConfirmed:true};
    let endpoint=accountsApi,body={action:'post_event',csrf:access.csrf,...item.body};
    if(item.kind==='exportCandidate'){endpoint=exportApi;body={action:'queue_candidate',csrf:access.csrf,...item.body}}
    else if(item.kind==='loadingProgramme'){endpoint='api/accounts_workflows_v1.php';body={csrf:access.csrf,...item.body}}
    else if(item.kind==='localSaleCandidate'){endpoint=localApi;body={action:'queue_candidate',csrf:access.csrf,...item.body}}
    else if(item.kind==='localPaymentCandidate'){endpoint=localPayApi;body={action:'queue_payment',csrf:access.csrf,...item.body}}
    else if(item.kind==='exMillLifting'){endpoint='api/milling_purchase_sodas.php';body={action:'sync_lifting',csrf:access.csrf,...item.body}}
    const r=await fetch(endpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify(body),signal:AbortSignal.timeout(35000)});let d={};try{d=await r.json()}catch{}
    if(r.status===409&&d.existing)return {ok:true,duplicate:true,journal:d.existing?.journalId||'',candidate:d.existing?.id||'',fingerprint:queued.item?.fingerprint};
    if(!r.ok||!d.ok)throw new Error(d.error||'Automatic Accounts handoff failed.');
    if(item.kind==='exportCandidate'&&!d.candidate?.id)throw new Error('Accounts returned no shipment confirmation.');
    return {ok:true,journal:d.journal?.id||'',candidate:d.candidate?.id||d.payment?.id||'',fingerprint:queued.item?.fingerprint};
  }
  const activeHandoffs=new Map();
  function sendItem(item){
    const active=activeHandoffs.get(item.key);
    if(active){
      if(sameHandoff(active.item,item))return active.result;
      return active.result.then(()=>{
        const latest=outbox().find(row=>row.key===item.key);
        return latest&&sameHandoff(latest,item)?sendItem(latest):false;
      });
    }
    if(item.status==='Posted')return Promise.resolve(true);
    const result=(async()=>{
      let confirmation,error;
      try{
        confirmation=await postItem(item);
        if(!confirmation.alreadyConfirmed)await markSent(item,confirmation);
      }catch(failure){
        error=failure;
        await recordFailure(item,error);
      }
      const items=outbox(),current=items.find(row=>row.key===item.key);
      if(current&&sameHandoff(current,item)){
        if(error)Object.assign(current,{tries:(current.tries||0)+1,lastError:String(error.message||error),lastTriedAt:new Date().toISOString()});
        else Object.assign(current,{status:'Posted',postedAt:new Date().toISOString(),journalId:confirmation.journal||'',candidateId:confirmation.candidate||'',lastError:''});
        saveOutbox(items);
      }
      return !error;
    })().finally(()=>{activeHandoffs.delete(item.key);showOutboxAttention()});
    activeHandoffs.set(item.key,{item,result});
    return result;
  }
  let flushing=false;
  async function flush(){
    if(flushing)return;
    flushing=true;
    const attempted=new Map();
    const next=()=>outbox().find(item=>item.status!=='Posted'&&(!attempted.has(item.key)||!sameHandoff(attempted.get(item.key),item)));
    try{
      for(let item=next();item;item=next()){
        attempted.set(item.key,item);
        await sendItem(item);
      }
    }finally{flushing=false;showOutboxAttention()}
  }
  function signal(msg,good=true){if(!good&&window.TT_ACCOUNTS_NOTICE)return window.TT_ACCOUNTS_NOTICE.error(msg);if(typeof window.showNonBlockingMessage==='function')return window.showNonBlockingMessage(msg);let e=document.getElementById('ttAccountingBridgeNotice');if(!e){e=document.createElement('div');e.id='ttAccountingBridgeNotice';e.style.cssText='position:fixed;left:50%;top:12px;transform:translateX(-50%);z-index:100001;color:#fff;padding:10px 14px;border-radius:10px;font:700 12px Arial;box-shadow:0 7px 24px #0003';document.body.appendChild(e)}e.style.background=good?'#147a5b':'#a93a34';e.textContent=msg;e.hidden=false;clearTimeout(e._t);e._t=setTimeout(()=>e.hidden=true,2400)}
  // Ex-Mill saves own their Accounts transaction in saveExMillLoad. A draft
  // container is not a financial event; never queue a second posting here.

  function exportState(){try{return typeof state!=='undefined'?state:null}catch(e){return null}}
  function exportRefs(s){let fi=[],st=exportState();try{fi=(s.customs?.fiAllocations||[]).map(a=>st?.fi?.find(f=>f.id===a.fiId)?.number).filter(Boolean)}catch(e){}let gd=[...(s.commercial?.gd||[]),...(s.bl?.gd||[])].map(g=>g?.no).filter(Boolean);gd=[...new Set(gd)];return {fi,gd}}
  function exportNetAmount(s,c){const qty=Number(s.actualShippedQty||((typeof window.shipmentActualQtyFor==='function')?window.shipmentActualQtyFor(s):s.plannedQty)||0),rate=Number(s.commercial?.rate||c?.packings?.[0]?.price||c?.price||0);return {qty,rate,amount:Math.round(qty*rate*100)/100}}
  function queueExportInvoice(body){
    const seller=String(body?.sellerEntity||'').toUpperCase(),sourceKey=String(body?.sourceKey||'');
    if(!['TTI','BRM','TG'].includes(seller)||!sourceKey)return Promise.resolve(false);
    return addItem({key:seller+'|EXPORT_CANDIDATE|'+sourceKey,kind:'exportCandidate',body:{...body,sellerEntity:seller,sourceKey}});
  }
  function bridgeExportCompletion(){
    if(access.moduleId!=='exports'||typeof window.markComplete!=='function'||window.markComplete._ttAccountsWrapped)return;
    const original=window.markComplete;
    function wrappedMarkComplete(){let s=null,c=null,before=false;try{s=window.getShip();c=window.getContract(s.contractRef);before=!!s.completed}catch(e){}const result=original.apply(this,arguments);try{if(s&&!before&&s.completed){const val=exportNetAmount(s,c),refs=exportRefs(s),sourceKey='EXPORT|'+String(s.id||s.lotNo||s.contractRef),seller=String(s.seller||c?.seller||'TTI').toUpperCase();if(val.qty>0&&val.amount>0&&s.bl?.onBoardDate){addItem({key:seller+'|EXPORT_CANDIDATE|'+sourceKey,kind:'exportCandidate',body:{sellerEntity:seller,sourceKey,lotRef:String(s.lotNo||s.id||s.contractRef),contractRef:String(s.contractRef||''),customer:String(s.buyer||c?.customer||''),product:String(c?.product||''),currency:String(c?.currency||'USD'),transactionAmount:val.amount,actualQtyMT:val.qty,incoterm:String(c?.incoterm||'OTHER'),onBoardDate:String(s.bl.onBoardDate),blNo:String(s.bl?.blNo||''),commercialInvoiceDate:String(s.commercial?.date||''),fiRefs:refs.fi,gdRefs:refs.gd,tgInternalValue:seller==='TG'?Number(s.customs?.tgInternalValue||0):0}});signal('Export lot completed · Accounts review queued')}}}catch(e){console.error('Export → Accounts bridge',e)}return result}
    wrappedMarkComplete._ttAccountsWrapped=true;wrappedMarkComplete._ttOriginal=original;window.markComplete=wrappedMarkComplete;
  }

  let millBankChoices=[];
  async function loadMillBanks(){try{const r=await fetch(millBanksApi,{credentials:'same-origin',headers:{Accept:'application/json'}});const d=await r.json();if(r.ok&&d.ok)millBankChoices=Array.isArray(d.banks)?d.banks:[]}catch(e){millBankChoices=[]}}
  function localFrame(){const f=document.querySelector('#partySaleWrap iframe');try{return f?.contentWindow||null}catch(e){return null}}
  function bankById(id){return millBankChoices.find(x=>String(x.id)===String(id))||null}
  function saleEntity(sale){const e=String(sale?.accountEntity||'').toUpperCase();if(['TTI','BRM'].includes(e))return e;const found=new Set((sale?.pay||[]).map(p=>String(p?.bankEntity||bankById(p?.bankAccountId)?.entity||'').toUpperCase()).filter(x=>['TTI','BRM'].includes(x)));return found.size===1?[...found][0]:''}
  function bridgeHtml(value){return String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
  function fillLocalBankChoices(w){const sel=w?.document?.getElementById('payBank');if(!sel)return;const oldId=sel.selectedOptions?.[0]?.dataset?.bankId||'',old=sel.value;sel.innerHTML='<option value="">Select Transtrade Bank Account</option>'+millBankChoices.map(x=>`<option value="${bridgeHtml(x.id)}" data-bank-id="${bridgeHtml(x.id)}" data-entity="${bridgeHtml(x.entity)}">${bridgeHtml(x.display)}</option>`).join('');const match=[...sel.options].find(o=>o.dataset.bankId===oldId||o.value===old);if(match)sel.value=match.value}
  function queueLocalLoad(w,sale,load,index){if(sale.byProductSale||load?.autoRecognitionRequested)return;if(!load||!load.printed)return;const entity=saleEntity(sale);if(!['TTI','BRM'].includes(entity)){load.accounts='Waiting for bank/company';try{w.persistSales?.()}catch(e){}return}sale.accountEntity=entity;if(!load.bridgeId)load.bridgeId='LSL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7);if(!load.gatePassRef)load.gatePassRef='LGP-'+String(sale.soda||'SALE')+'-'+String(index+1).padStart(2,'0');try{w.persistSales?.()}catch(e){}const gross=Number(load.weighbridgeGrossKg??load.kg??0),tare=Number(load.emptyTareKg||0),billingWeightBasis=sale.billingWeightBasis||'GROSS',kg=gross-(billingWeightBasis==='NET'?tare:0),rate=Number(sale.rate||0),amount=Math.round(kg*rate*100)/100;if(kg<=0||rate<=0||amount<=0)return;const sourceKey='LOCAL|'+String(sale.soda||'')+'|'+load.bridgeId;addItem({key:entity+'|LOCAL_SALE|'+sourceKey,kind:'localSaleCandidate',body:{entity,sourceKey,byProductSale:!!sale.byProductSale,soda:String(sale.soda||''),saleDate:String(load.date||sale.date||new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Karachi',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())),party:String(sale.party||''),broker:String(sale.broker||''),product:String(sale.product||''),productIdentityCode:String(sale.productIdentityCode||''),baseVariety:String(sale.baseVariety||''),riceType:String(sale.riceType||''),productStage:String(sale.productStage||'FINISHED'),displayName:String(sale.displayName||sale.product||''),loadedKg:kg,billingWeightBasis,weighbridgeGrossKg:gross,emptyTareKg:tare,bags:Number(load.bags||0),ratePerKg:rate,amount,truck:String(load.truck||''),gatePass:String(load.gatePassRef||''),stockLocation:String(window.currentMill?.name||'TTI Rice Mills'),stockReference:String(sale.product||'')}});load.accounts='Pending';signal('Local Gate Pass saved · Accounts review queued')}
  function queueExporterSale(sale){if(!sale||sale.status!=='Closed'||sale.exporterDealId)return;const entity=String(sale.accountEntity||window.currentMill?.entity||window.currentMill?.companyCode||'TTI').toUpperCase();if(!['TTI','BRM'].includes(entity))return;const containers=Array.isArray(sale.containers)?sale.containers:[],kg=Number(sale.finalNet||containers.reduce((n,c)=>n+Number(c.net||0),0)),bags=containers.reduce((n,c)=>n+Number(c.bags??c.b??0),0),rate=Number(sale.rate||0),amount=Number(sale.finalBill||kg*rate);if(kg<=0||amount<=0)return;const sourceKey='EXPORTER|'+String(sale.ref||'');addItem({key:entity+'|LOCAL_SALE|'+sourceKey,kind:'localSaleCandidate',body:{entity,sourceKey,saleKind:'EXPORTER',soda:String(sale.ref||''),saleDate:String(sale.date||new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Karachi',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())),party:String(sale.buyer||''),broker:String(sale.broker||''),product:String(sale.product||'Ready Rice'),displayName:[sale.product,sale.brand].filter(Boolean).join(' — '),brand:String(sale.brand||''),loadedKg:sale.finalChargeableKg??kg,...(sale.billingWeightBasis?{billingWeightBasis:sale.billingWeightBasis,weighbridgeGrossKg:containers.reduce((n,c)=>n+Number(c.g||0),0),emptyTareKg:containers.reduce((n,c)=>n+Number(c.tare||0),0)}:{}),bags,ratePerKg:rate,amount,truck:containers.map(c=>c.truck||c.t).filter(Boolean).join(', '),gatePass:String(sale.ref||''),stockLocation:String(window.currentMill?.name||'TTI Rice Mills'),stockReference:String(sale.brand||sale.product||''),containers,charges:sale.charges||{},loadingMode:containers.some(c=>(c.container||c.c)&&String(c.container||c.c).toUpperCase()!=='BREAK BULK')?'CONTAINER':'BREAK_BULK'}});signal('Sale to exporter closed · Accounts review queued')}
  function bridgeExporterSales(){if(access.moduleId!=='milling'||typeof window.closeExporterSale!=='function'||window.closeExporterSale._ttAccountsWrapped)return;const original=window.closeExporterSale;async function wrapped(){const before=window.currentExporterRecord?.(),ref=before?.ref,result=await original.apply(this,arguments),sale=(window.exporterSalesData?.()||[]).find(x=>x.ref===ref);if(result)queueExporterSale(sale);return result}wrapped._ttAccountsWrapped=true;wrapped._ttOriginal=original;window.closeExporterSale=wrapped}
  function queueLocalPayment(w,sale,payment){if(sale.byProductSale)return;if(!payment)return;const entity=String(payment.bankEntity||saleEntity(sale)||'').toUpperCase();if(!['TTI','BRM'].includes(entity)){payment.accounts='Waiting for bank/company';try{w.persistSales?.()}catch(e){}return}sale.accountEntity=entity;if(!payment.bridgeId)payment.bridgeId='LSP-'+Date.now()+'-'+Math.random().toString(36).slice(2,7);try{w.persistSales?.()}catch(e){}const sourceKey='LOCALPAY|'+String(sale.soda||'')+'|'+payment.bridgeId;addItem({key:entity+'|LOCAL_PAYMENT|'+sourceKey,kind:'localPaymentCandidate',body:{entity,sourceKey,byProductSale:!!sale.byProductSale,soda:String(sale.soda||''),party:String(sale.party||''),product:String(sale.product||''),paymentDate:String(payment.date||sale.date||new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Karachi',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())),amount:Number(payment.amount||0),paymentType:String(payment.type||''),reference:String(payment.where||''),bankAccountId:String(payment.bankAccountId||''),sourceSoda:String(payment.sourceSoda||''),sourceProduct:String(payment.sourceProduct||''),sourceParty:String(payment.sourceParty||'')}});payment.accounts='Pending'}
  function bridgeLocalSales(){
    if(access.moduleId!=='milling')return;const w=localFrame();if(!w||!w.document||!Array.isArray(w.sales))return;fillLocalBankChoices(w);
    if(typeof w.openSale==='function'&&!w.openSale._ttAccountsWrapped){const original=w.openSale;function wrapped(){const result=original.apply(this,arguments);setTimeout(()=>fillLocalBankChoices(w),0);return result}wrapped._ttAccountsWrapped=true;wrapped._ttOriginal=original;w.openSale=wrapped}
    if(typeof w.paymentTypeChanged==='function'&&!w.paymentTypeChanged._ttAccountsWrapped){const original=w.paymentTypeChanged;function wrapped(){const result=original.apply(this,arguments);fillLocalBankChoices(w);return result}wrapped._ttAccountsWrapped=true;wrapped._ttOriginal=original;w.paymentTypeChanged=wrapped}
    if(typeof w.savePay==='function'&&!w.savePay._ttAccountsWrapped){const original=w.savePay;async function wrapped(){if(!w.sel)return original.apply(this,arguments);const type=String(w.document.getElementById('payType')?.value||''),bankSel=w.document.getElementById('payBank'),bankOpt=bankSel?.selectedOptions?.[0],bankId=bankOpt?.dataset?.bankId||'',bankEntity=String(bankOpt?.dataset?.entity||'').toUpperCase(),existing=saleEntity(w.sel);if(type==='Transtrade Bank'){if(!bankId||!['TTI','BRM'].includes(bankEntity))return w.alert('Select the Transtrade bank account receiving this payment.');if(existing&&existing!==bankEntity)return w.alert('This Local Soda is already linked to '+existing+'. Please use a '+existing+' bank account for this Soda.')}const before=(w.sel.pay||[]).map(x=>JSON.parse(JSON.stringify(x))),result=await original.apply(this,arguments),after=w.sel.pay||[];if(!result)return;let changed=-1;if(after.length>before.length)changed=after.length-1;else for(let i=0;i<after.length;i++){if(JSON.stringify(after[i])!==JSON.stringify(before[i])){changed=i;break}}if(changed>=0){const p=after[changed],old=before[changed];if(old?.bridgeId&&!p.bridgeId)p.bridgeId=old.bridgeId;if(type==='Transtrade Bank'){p.bankAccountId=bankId;p.bankEntity=bankEntity;p.where=bankOpt?.textContent||p.where||'';w.sel.accountEntity=bankEntity}else if(existing){p.bankEntity=existing;w.sel.accountEntity=existing}queueLocalPayment(w,w.sel,p);w.persistSales?.();w.renderPayments?.()}return result}wrapped._ttAccountsWrapped=true;wrapped._ttOriginal=original;w.savePay=wrapped}
    if(typeof w.gate==='function'&&!w.gate._ttAccountsWrapped){const original=w.gate;async function wrapped(i){if(!w.sel)return original.apply(this,arguments);const load=w.sel.loads?.[i];if(load&&!load.bridgeId)load.bridgeId='LSL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7);if(load&&!load.gatePassRef)load.gatePassRef='LGP-'+String(w.sel.soda||'SALE')+'-'+String(i+1).padStart(2,'0');w.persistSales?.();const result=await original.apply(this,arguments);if(!result)return;queueLocalLoad(w,w.sel,w.sel.loads?.[i],i);w.persistSales?.();return result}wrapped._ttAccountsWrapped=true;wrapped._ttOriginal=original;w.gate=wrapped}
  }

  let statusSyncing=false,statusRetryAfter=0;
  function simpleStatus(s){s=String(s||'');if(/Approved|Posted/.test(s))return 'Approved';if(/Returned|Rejected/.test(s))return 'Returned';if(/Needs/.test(s))return 'Needs Details';return 'Pending'}
  async function syncLocalStatuses(){if(access.moduleId!=='milling'||statusSyncing||Date.now()<statusRetryAfter)return;const w=localFrame();
    if(!Array.isArray(w?.sales)||!w.sales.some(sale=>sale.pay?.some(payment=>payment.bridgeId)||sale.loads?.some(load=>load.bridgeId)))return;
    statusSyncing=true;try{const r=await fetch(localPayApi+'?r='+Date.now(),{credentials:'same-origin',headers:{Accept:'application/json'}});
    if(r.status===429||r.status===503){
      const retrySeconds=Number(r.headers.get('Retry-After'))||0;
      statusRetryAfter=Date.now()+Math.max(10,retrySeconds)*1000;
      return;
    }
    let d={};try{d=await r.json()}catch{}if(!r.ok||!d.ok)return;const pm=new Map((d.paymentStatuses||[]).map(x=>[x.sourceKey,x])),sm=new Map((d.saleStatuses||[]).map(x=>[x.sourceKey,x]));let changed=false;for(const sale of w.sales){for(const p of (sale.pay||[])){if(!p.bridgeId)continue;const st=pm.get('LOCALPAY|'+String(sale.soda||'')+'|'+p.bridgeId);if(!st)continue;const label=simpleStatus(st.status);if(p.accounts!==label){p.accounts=label;changed=true}if((p.accountsNote||'')!==(st.note||'')){p.accountsNote=st.note||'';changed=true}}for(const l of (sale.loads||[])){if(!l.bridgeId)continue;const st=sm.get('LOCAL|'+String(sale.soda||'')+'|'+l.bridgeId);if(!st)continue;const label=simpleStatus(st.status);if(l.accounts!==label){l.accounts=label;changed=true}}}if(changed){w.persistSales?.();const ae=w.document?.activeElement,editing=ae&&/INPUT|TEXTAREA|SELECT/.test(ae.tagName);if(!editing){if(w.sel){w.renderPayments?.();w.renderLoads?.()}else w.render?.()}}}catch(e){console.error('Local Sales Accounts status sync',e)}finally{statusSyncing=false}}

  function showOutboxAttention(){
    document.getElementById('ttAccountsOutboxBadge')?.remove();
    if(access.moduleId==='milling')return;
    const pending=outbox().filter(item=>item.status!=='Posted'&&!activeHandoffs.has(item.key));if(!pending.length)return;
    const box=document.createElement('div');box.id='ttAccountsOutboxBadge';box.setAttribute('role','alert');box.style.cssText='padding:12px 18px;background:#fee2e2;color:#991b1b;border-bottom:1px solid #fca5a5';
    const title=document.createElement('strong');title.textContent=pending.length+' Accounts handoff'+(pending.length===1?'':'s')+' awaiting confirmation';box.append(title);
    const detail=document.createElement('div');detail.textContent='Saved operational records do not need to be entered again. '+(pending.find(item=>item.lastError)?.lastError||'Ask Accounts to check the handoff status.');box.append(detail);
    if(access.role==='Super Admin'){const link=document.createElement('a');link.href='/accounts-integrity-review.php';link.textContent='Review pending handoffs';box.append(link);}
    document.body.prepend(box);
  }
  async function boot(){bridgeExportCompletion();bridgeExporterSales();await loadMillBanks();bridgeLocalSales();const frame=document.querySelector('#partySaleWrap iframe');if(frame&&!frame._ttAccountsLoadBound){frame._ttAccountsLoadBound=true;frame.addEventListener('load',bridgeLocalSales)}await mergeServerOutbox();await syncLocalStatuses();showOutboxAttention()}
  addEventListener('DOMContentLoaded',boot,{once:true});window.TT_ACCOUNTS_SOURCE_BRIDGE={flush,outbox,syncLocalStatuses,mergeServerOutbox,queueExportInvoice};
  if(access.moduleId==='milling'){const s=document.createElement('script');s.src='accounts/local-sales-entity-rule.js?v=20260908-1';document.head.appendChild(s)}
})();
