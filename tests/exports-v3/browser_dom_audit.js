const fs=require('fs');
const assert=require('assert');
const {JSDOM,VirtualConsole}=require('jsdom');
let app=fs.readFileSync(__dirname+'/../../exports/app.js','utf8');
app=app.replace('mount();',`window.__DOM_AUDIT__={openFI:openFIModal,showFIRegister:()=>{view='fi';renderFI()},state,makeShipment,makeLotRecord,render,openShipment,openContract,openFIAllocation,persistContractStepDraft,saveContract,commercialPaymentLabel,contractPaymentSectionText,getState:()=>state,setContractDraft:value=>contractDraft=value,getContractDraft:()=>contractDraft,setContractStep:value=>contractStep=value,showHome:()=>{contractDraft=null;view='home';render()},contractSpecRows,defaultDocsFor,millLocations,registerMillLocation,millActualsIssues};mount();`);
const css=fs.readFileSync(__dirname+'/../../exports/app.css','utf8');
const html=`<!doctype html><html><head><style>${css}</style></head><body><div id="app"></div><div id="printRoot"></div></body></html>`;
const errors=[],vc=new VirtualConsole();vc.on('jsdomError',e=>errors.push(e.message));vc.on('error',e=>errors.push(String(e)));
const dom=new JSDOM(html,{runScripts:'dangerously',pretendToBeVisual:true,url:'https://exports.audit.local/',virtualConsole:vc,beforeParse(w){w.TT_MODULE_ACCESS={user:'Jazib',module:'Exports',masters:{},workflowSelectors:{locations:[{values:['DOM External Mill','','External Mill']}],documentBanks:[{entity:'TTI',values:['Company Account','TTI','','TTI','Fixture TTI Bank','','Pakistan','USD','','TTI-FIXTURE-IBAN']},{entity:'BRM',values:['Company Account','BRM','','BRM','Fixture BRM Bank','','Pakistan','USD','','BRM-FIXTURE-IBAN']},{entity:'TG',values:['Company Account','TG','','TG','Fixture TG Bank','','UAE','AED','','TG-FIXTURE-IBAN']}]}};w.alert=m=>{throw Error(String(m))};w.confirm=()=>true;w.print=()=>{};w.scrollTo=()=>{};w.setInterval=()=>0;w.structuredClone=value=>JSON.parse(JSON.stringify(value));w.FileReader=class{};w.fetch=async url=>String(url).includes('outside_export_loading.php')?{ok:true,json:async()=>({ok:true,choices:[{id:'S-1',millId:'M-1',millName:'SODA-only Loading Mill',label:'SODA 1',remainingMT:54}]})}:String(url).includes('milling_purchase_sodas.php')?{ok:true,json:async()=>({ok:true,sodas:[{id:'S-DOM',entity:'TTI',readyRoute:'EX_MILL',locationName:'DOM External Mill',baseVariety:'IRRI-6',riceType:'',brokenGrade:'5%',qtyToKg:54000}]})}:{ok:true,json:async()=>({ok:true})};w.HTMLElement.prototype.scrollIntoView=()=>{};}});
dom.window.eval(app);
const w=dom.window,d=w.document,t=w.__DOM_AUDIT__;
(async()=>{
assert.ok(t,'test API is available: '+errors.join(' | '));
assert.equal(t.state.contracts.length,0,'release must start without dummy contracts');

const numberingCustomer={id:'AMT-NUMBERING',name:'AMT Numbering Buyer',code:'AMT',nextSeq:1};
t.state.customers.push(numberingCustomer);
const numberingRows=[
 {id:'NUMBERING-TG13',ref:'tg/amt/13',seller:'TG'},
 {id:'NUMBERING-TTI32',ref:'TTI/AMT/32',seller:'TTI'},
 {id:'NUMBERING-ADJ',ref:'TG/AMT/99-ADD-01',seller:'TG'},
 {id:'NUMBERING-TG14',ref:'TG/AMT/14',seller:'TG'}
].map(row=>({...row,customerId:numberingCustomer.id,status:'Draft',issued:false}));
t.state.contracts.push(...numberingRows);
d.getElementById('newContract').click();
const buyerSearch=d.getElementById('cCustomerSearch');
buyerSearch.value=numberingCustomer.name;
buyerSearch.dispatchEvent(new w.Event('input',{bubbles:true}));
d.querySelector('[data-customer-pick="AMT-NUMBERING"]').click();
const contractReference=()=>d.getElementById('cRef').value;
assert.equal(contractReference(),'TG/AMT/15','AMT continues from the highest TG reference even with 01–12 absent');
for(const [entity,expected] of [['TTI','TTI/AMT/33'],['BRM','BRM/AMT/01'],['TG','TG/AMT/15']]){
 const seller=d.getElementById('cSeller');
 seller.value=entity;
 seller.dispatchEvent(new w.Event('change',{bubbles:true}));
 assert.equal(contractReference(),expected);
}
d.getElementById('closeContract').click();
t.openContract('NUMBERING-TG14');
d.querySelector('[data-step="1"]').click();
assert.equal(contractReference(),'TG/AMT/14','Reopening an existing contract keeps its saved reference');
d.getElementById('closeContract').click();
assert.deepEqual(t.state.contracts.map(row=>row.ref),numberingRows.map(row=>row.ref));
t.state.contracts.splice(0,numberingRows.length);
t.state.customers.pop();
t.showHome();
console.log('PASS Sales Contract reference continues the highest saved buyer and entity sequence');

const beforeFI=JSON.stringify(t.state.fi);t.openFI();
const fiType=d.getElementById('mFIType'),lcNo=d.getElementById('mFILC'),lcDate=d.getElementById('mFILCDate'),fiCustomer=d.getElementById('mFICustomer');
assert.equal(lcNo.closest('.field').hidden,true,'Advance FI must not show L/C-only fields');
assert.equal(lcDate.closest('.field').hidden,true);
fiType.value='L/C';fiType.dispatchEvent(new w.Event('change',{bubbles:true}));
assert.equal(lcNo.closest('.field').hidden,false);assert.equal(lcNo.required,true);
lcNo.value='LC-RETAINED';lcDate.value='2026-09-20';
for(const type of ['CAD','TG Unallocated','Advance']){
 fiType.value=type;fiType.dispatchEvent(new w.Event('change',{bubbles:true}));
 assert.equal(lcNo.closest('.field').hidden,true,type+' must hide L/C fields');assert.equal(lcNo.required,false);
 assert.equal(fiCustomer.closest('.field').hidden,type==='TG Unallocated','Only TG unallocated hides the irrelevant customer picker');
}
fiType.value='L/C';fiType.dispatchEvent(new w.Event('change',{bubbles:true}));
assert.equal(lcNo.value,'LC-RETAINED');assert.equal(lcDate.value,'2026-09-20','Switching type preserves entered L/C details');
d.querySelector('[data-modal-close]').click();assert.equal(JSON.stringify(t.state.fi),beforeFI,'Inspection and Cancel must not save any FI');
console.log('PASS actual FI form conditional fields, retained L/C facts, TG customer context and cancel without records');

const originalRole=w.TT_MODULE_ACCESS.role;
const deletableFI={id:'FI-DELETE-DOM',number:'FI-DELETE',date:'2026-12-01',currency:'USD',value:12000,allocations:[]};
t.state.fi.push(deletableFI,{...deletableFI,id:'FI-USED-DOM',allocations:[{id:'ALLOCATION',amount:1000}]});
w.TT_MODULE_ACCESS.role='Exports';t.showFIRegister();
assert.equal(d.querySelectorAll('[data-fi-delete]').length,0,'Exports staff cannot see FI deletion');
for(const role of ['Director','Super Admin']){
 w.TT_MODULE_ACCESS.role=role;t.showFIRegister();
 assert.equal(d.querySelector('[data-fi-delete="FI-USED-DOM"]').disabled,true);
 d.querySelector('[data-fi-delete="FI-DELETE-DOM"]').click();
 assert.match(d.querySelector('.modalBody').textContent,/FI-DELETE.*USD.*12,000/);
 d.querySelector('[data-fi-delete-confirm]').click();
 assert.ok(d.querySelector('#fiDeleteReason').validationMessage,'Reason is required before deleting');
 d.querySelector('[data-modal-close]').click();
 assert.ok(t.state.fi.includes(deletableFI),'Cancel keeps the saved FI');
}
t.state.fi.splice(-2);w.TT_MODULE_ACCESS.role=originalRole;t.showHome();
console.log('PASS FI Register deletion visibility, eligibility, reason and cancel');


const customer={id:'DOM-C',name:'DOM Buyer',code:'DOM',address:'Dubai',packingDefault:'KG',nextSeq:1};
t.state.customers.push(customer);
const contract={id:'DOM-CT',ref:'TTI/DOM/01',seller:'TTI',customerId:customer.id,date:'2026-09-08',product:'IRRI-6 White Rice',broken:5,brokenText:'5%',finish:'Silky Polished & Sortexed',cropYear:'2025/2026',quality:'Free from live insects, bad odour and rice fit for human consumption.',specMode:'Contract Specific',specRows:[{name:'Moisture',value:'14% MAX'}],containers:4,weightPer:27,qty:108,tolerance:5,pol:'Port Qasim',podPort:'Jebel Ali',packingUnit:'KG',currency:'USD',incoterm:'CIF',inspection:'SGS',insurance:"Seller's Account",paymentCode:'LC_SIGHT',docs:t.defaultDocsFor({incoterm:'CIF'}),terms:[],signedDeadline:'2026-09-10',paymentDeadline:'2026-09-12',issued:true,received:true,status:'Contract Received',packings:[{type:'PP Bags',size:25,brand:'DOM BRAND',tare:80,containers:4,weightPer:27,price:400,freight:20,insurance:2,extraBagPct:2,masterBag:{enabled:true,bagsPerMaster:2,qty:2204,tare:120}}]};
// Exercise the live payment step with Master Records presets and an issued wording snapshot.
const presetRows=[
 {id:'MADE-INACTIVE',values:['Inactive term','ADV_CAD','Do not select','5','Inactive','','']},
 {id:'CAD100',values:['100% CAD','CAD100','','20','Active','','']},
 {id:'PRESET-30',values:['30% advance / scans','ADV_SCAN','{{advance}}% advance and {{balance}}% against scan copies.','10','Active','30','']}
];
w.TT_MODULE_ACCESS.masters.export_payment_terms=presetRows;
const paymentDraft={...contract,id:'DOM-PAYMENT',ref:'TTI/DOM/PAYMENT',issued:false,status:'Draft',draftStep:6,paymentCode:'CAD100'};
t.state.contracts.push(paymentDraft);
t.openContract(paymentDraft.id);
const choosePayment=d.getElementById('cPayment');
assert.deepEqual([...choosePayment.options].map(option=>option.value),['PRESET-30','CAD100','CUSTOM']);
choosePayment.value='PRESET-30';
choosePayment.dispatchEvent(new w.Event('change',{bubbles:true}));
let selectedPayment=t.getContractDraft();
assert.equal(selectedPayment.paymentCode,'ADV_SCAN');
assert.equal(selectedPayment.advancePct,30);
assert.equal(d.getElementById('cAdvance').readOnly,true);
assert.match(d.getElementById('salesContractPreview').textContent,/30% advance and 70% against scan copies/);
Object.assign(paymentDraft,structuredClone(selectedPayment),{issued:true,status:'Received'});
presetRows[2].values[0]='Edited label';
presetRows[2].values[2]='Edited wording.';
presetRows[2].values[4]='Inactive';
t.openContract(paymentDraft.id);
assert.match(d.getElementById('salesContractPreview').textContent,/30% advance and 70% against scan copies/);
assert.doesNotMatch(d.getElementById('salesContractPreview').textContent,/Edited wording/);
t.state.contracts.pop();
const scanWording='100% by TT upon reciept of scan copies of shipment documents by the buyer.';
presetRows.push({id:'SCAN100',values:['100% on scan copies of shipments','ADV_SCAN',scanWording,'70','Active','0','']});
const scanDraft={...contract,id:'DOM-SCAN100',ref:'TTI/DOM/SCAN100',issued:false,status:'Draft',draftStep:6,paymentCode:'CAD100',advancePct:30};
t.state.contracts.push(scanDraft);t.openContract(scanDraft.id);
const scanSelect=d.getElementById('cPayment');assert.ok([...scanSelect.options].some(option=>option.value==='SCAN100'));
scanSelect.value='SCAN100';scanSelect.dispatchEvent(new w.Event('change',{bubbles:true}));
assert.equal(t.getContractDraft().advancePct,0);assert.equal(t.commercialPaymentLabel(t.getContractDraft()),scanWording);assert.equal(t.contractPaymentSectionText(t.getContractDraft()),scanWording);assert.equal(d.getElementById('cAdvance').readOnly,true);
assert.match(d.getElementById('salesContractPreview').textContent,/100% by TT upon reciept of scan copies of shipment documents by the buyer\./);
assert.doesNotMatch(d.getElementById('salesContractPreview').textContent,/Payment to be received latest by/);
assert.doesNotMatch(d.querySelector('.contractPaymentBlock').textContent,/ADVANCE|BALANCE|shall be received latest by/i,'Zero-advance payment output must not print a 0% advance deadline or balance clause');
assert.match(d.querySelector('.contractPaymentBlock').textContent,/PAYMENT TO BE REMITTED/);
assert.doesNotMatch(d.getElementById('main').textContent,/Seller Bank Account for Advance/);
d.querySelector('[data-step="7"]').click();
assert.equal(t.getContractDraft().paymentPreset.id,'SCAN100');
assert.equal(d.getElementById('cPaymentDeadline'),null,'No advance validity field for zero-advance scan-copy terms');
t.state.contracts.pop();
delete w.TT_MODULE_ACCESS.masters.export_payment_terms;
console.log('PASS Sales Contract payment presets: active order, method fields, saved wording and deactivation');

const firstIssue={...contract,id:'DOM-DRAFT',ref:'TTI/DOM/DRAFT',issued:false,received:false,status:'Draft'};t.state.contracts.push(firstIssue);const firstIssueContractCount=t.state.contracts.length,firstIssueProcessCount=t.state.shipments.filter(x=>x.kind!=='lot').length;t.openContract(firstIssue.id);t.saveContract(false);assert.equal(t.state.contracts.length,firstIssueContractCount,'first issue finalizes the existing draft instead of duplicating it');assert.equal(t.state.shipments.filter(x=>x.kind!=='lot').length,firstIssueProcessCount+1,'first issue creates exactly one active shipment');assert.equal(t.state.shipments.filter(x=>x.kind!=='lot'&&x.contractRef===firstIssue.ref).length,1,'first issue has one parent shipment for its contract reference');
t.state.contracts.push({...contract,id:'DOM-AMEND',ref:'TTI/DOM/00',received:false,status:'Awaiting Customer Confirmation'});const amendmentProcess=t.makeShipment(t.state.contracts.at(-1));t.state.shipments.push(amendmentProcess);const amendmentProcessId=amendmentProcess.id,contractCountBefore=t.state.contracts.length,processCountBefore=t.state.shipments.filter(x=>x.kind!=='lot').length;t.openContract('DOM-AMEND');t.setContractStep(2);t.getContractDraft().shipmentDate='2026-10-01';assert.equal(t.persistContractStepDraft(),true);assert.equal(t.state.contracts.find(x=>x.id==='DOM-AMEND').issued,true,'Next does not demote an issued contract to a new Draft');t.saveContract(false);assert.equal(t.state.contracts.length,contractCountBefore,'amendment updates the existing Sales Contract record');assert.equal(t.state.shipments.filter(x=>x.kind!=='lot').length,processCountBefore,'amendment does not create another active shipment');assert.equal(t.state.shipments.find(x=>x.contractRef==='TTI/DOM/00').id,amendmentProcessId,'amendment preserves the original active shipment ID');
t.state.contracts.push(contract);const process=t.makeShipment(contract);process.bagOrders=[{poNo:'PO-DOM',lines:[{packingIndex:0,totalBags:4407}]}];process.production.sentToMill=true;t.state.shipments.push(process);t.showHome();
assert.equal(d.querySelectorAll('.summaryBox').length,3);
assert.equal(d.querySelector('.millPopover').textContent.trim(),'No unread Mill updates.');
d.querySelector(`[data-open-process="${process.id}"]`).click();
assert.equal(d.querySelector('#workspaceDetail').innerHTML,'','workspace starts closed');
d.querySelector('[data-workspace="contract"]').click();assert.match(d.querySelector('#workspaceDetail').textContent,/Sales Contract/);d.querySelector('[data-workspace="contract"]').click();
d.querySelector('[data-workspace="bags"]').click();assert.match(d.querySelector('#workspaceDetail').textContent,/Unsaved entries are session-only/);assert.equal(d.querySelector('#newPODraft'),null,'Bag Order has no Reset Draft control');assert.equal(d.querySelector('[data-bo-master-print]').checked,false,'Printed Master Bag defaults unticked even when master packing is required');assert.equal(d.querySelector('[data-master-art-wrap]').classList.contains('hidden'),true,'master artwork stays hidden until Printed Master Bag is selected');d.querySelector('[data-workspace="bags"]').click();
d.querySelector('[data-workspace="production"]').click();
assert.match(d.querySelector('#workspaceDetail').textContent,/Contract Specifications/);
assert.match(d.querySelector('#workspaceDetail').textContent,/14% MAX/);
assert.equal(d.querySelector('#workspaceDetail .stamp')?.textContent.trim(),'PRODUCTION INSTRUCTIONS ALREADY SENT','sent Production Instructions retain the large green status stamp');
assert.ok(d.querySelector('.productionSentState'),'sent Production Instructions show the stamp in a dedicated centred state');
assert.equal(d.querySelector('#sendPI'),null,'sent Production Instructions cannot be sent again');
d.querySelector('[data-workspace="production"]').click();
assert.equal(d.querySelector('#workspaceDetail').innerHTML,'','same tile closes accordion');
d.querySelector('[data-workspace="loading"]').click();
assert.ok(d.querySelector('#addLoadingSource'));
const before=d.querySelectorAll('[data-li-name]').length;d.querySelector('#addLoadingSource').click();
assert.equal(d.querySelectorAll('[data-li-name]').length,before+1,'green plus adds another loading source');
assert.ok(d.querySelector('[data-li-dry]')&&d.querySelector('[data-li-craft]')&&d.querySelector('[data-li-dpp]')&&d.querySelector('[data-li-inspect]'));
assert.ok(t.defaultDocsFor({incoterm:'CIF'}).includes('Insurance Policy / Certificate'));
const set=(el,value,event='input')=>{el.value=value;el.dispatchEvent(new w.Event(event,{bubbles:true}))};
assert.equal(d.querySelector('#liLot'),null,'lot reference is generated automatically');
assert.equal(d.querySelector('[data-li-type]'),null,'loading type is derived from location');
const originalMills=JSON.stringify(t.millLocations());
set(d.querySelector('#liProgramme'),'LP-DOM-01');
set(d.querySelector('#liDate'),'2026-09-09','change');
set(d.querySelector('#liIntendedVessel'),'MV DOM TEST');
set(d.querySelector('#liShippingLine'),'DOM SHIPPING LINE');
set(d.querySelector('[data-li-name="0"]'),'TTI Rice Mills','change');
set(d.querySelector('[data-li-cont="0"]'),'2');
set(d.querySelector('[data-li-name="1"]'),'DOM External Mill','change');
assert.equal(d.querySelector('#liOutsideRoute'),null,'Normal mill handoff keeps its existing route');
set(d.querySelector('[data-li-name="1"]'),'__other__','change');
await new Promise(resolve=>setImmediate(resolve));
assert.ok(d.querySelector('#liOutsideRoute'),'Other Mill shows the loading responsibility choice');
const other=d.querySelector('[aria-label="Other Mill"]');
assert.deepEqual([...other.options].map(o=>o.value),['','M-1']);
set(other,'M-1','change');
assert.equal(d.querySelector('[aria-label="Open purchase SODA"]').value,'S-1','Single eligible SODA is selected automatically');
assert.equal(d.querySelector('[data-li-custom]'),null,'Other Mill does not accept typed names');
set(d.querySelector('[data-li-name="1"]'),'DOM External Mill','change');
set(d.querySelector('[data-li-cont="1"]'),'2');
await d.querySelector('#sendLoading').onclick();
assert.equal(t.state.shipments.filter(x=>x.kind==='lot').length,1,'Loading action creates one separate lot record');
assert.equal(t.state.millSync.exportLoading.length,1,'Loading action hands exact lot to Mill');
assert.equal(JSON.stringify(t.millLocations()),originalMills,'Issuing loading instructions preserves the Master Data mill list');
const lot=t.state.shipments.find(x=>x.kind==='lot');
assert.equal(lot.lotId,'TTI/DOM/01/L01','lot reference follows contract sequence');
assert.equal(lot.loadingProgrammeNo,'LP-DOM-01','loading programme is entered by the user');
assert.equal(lot.loadingPlan.intendedVessel,'MV DOM TEST','intended vessel carries from Loading Instructions to the lot');
assert.equal(lot.loadingPlan.shippingLine,'DOM SHIPPING LINE','shipping line carries from Loading Instructions to the lot');
assert.equal(lot.bl.intendedVessel,'MV DOM TEST','B/L Draft receives the intended vessel');
assert.equal(lot.bl.shippingLine,'DOM SHIPPING LINE','B/L Draft receives the shipping line');
assert.equal(t.state.millSync.exportLoading[0].intendedVessel,'MV DOM TEST','Mill handoff receives intended vessel');
assert.equal(t.state.millSync.exportLoading[0].shippingLine,'DOM SHIPPING LINE','Mill handoff receives shipping line');
assert.ok(d.querySelector('.lotSplitWorkspace'),'lot document opens as a split form and preview workspace');
assert.ok(d.querySelector('.lotEditorShell'),'document editor opens above the original Lot icon screen');
assert.ok(d.querySelector('.lotEditorShell').nextElementSibling.matches('.workspacePanel'),'original Lot icon panel remains directly below the editor');
assert.ok(d.querySelectorAll('.workspaceTile').length>=8,'Lot retains its original document icon grid');
assert.ok(d.querySelector('#closeLotEditor'),'split editor has a top-right close control');
lot.lc={saved:true,lcNo:'LC-DOM',lcDate:'2026-09-08',documents:['Commercial Invoice'],conditions:[]};lot.millActuals=[{number:'MSCU123456-7',seal:'S1',bags:1080,netKg:27000,tareKg:86.4,grossKg:27086.4,brand:'DOM BRAND',packing:'25 KG',location:'TTI Rice Mills'}];d.querySelector('[data-workspace="customs"]').click();d.querySelector('[data-workspace="customs"]').click();
const balancingOpenAccount=d.querySelector('#cuOpenAccount').value;
assert.equal(d.querySelector('#cuOpenAccount').readOnly,true,'Open Account is calculated from invoice less FI allocation');
let customsBaseline=JSON.stringify(t.state);
let customsChanges, rejectCustoms=false, useCustomsBaseline=true;
w.TT_SHARED_SYNC={
 readCommitted:()=>useCustomsBaseline?customsBaseline:null,
 saveNow:()=>Promise.resolve({ok:true}),
 flush(){},
 async commitContractChanges(changes,matches){
  customsChanges=JSON.parse(JSON.stringify(changes));
  if(rejectCustoms)throw new Error('Fixture rejection');
  const next=JSON.parse(customsBaseline);
  for(const {action,path,value} of customsChanges){
   const [collection,selector,field]=path;
   if(action==='prepend')next[collection].unshift(...value);
   else if(action==='append')next[collection].push(...value);
   else next[collection].find(row=>row.id===selector.id)[field]=value;
  }
  customsBaseline=JSON.stringify(next);
  assert.ok(matches(customsBaseline),'the saved lot audit must be in the acknowledgement');
 }
};
const customsArchives=[];
let archiveFails=true;
w.TT_SHIPMENT_FILES={async save(options){
 customsArchives.push(options);
 if(archiveFails)throw new Error('Fixture Office Agent unavailable');
 return {count:options.rows.length};
}};
await d.querySelector('#saveCustoms').onclick();
await Promise.resolve();
assert.match(d.getElementById('customsSaveResult').textContent,/Customs saved\. Office copy failed/);
const retryArchive=d.querySelector('#customsSaveResult button');
assert.equal(retryArchive.hidden,false);
archiveFails=false;
await retryArchive.onclick();
assert.match(d.getElementById('customsSaveResult').textContent,/3 Customs PDFs queued/);
assert.equal(customsArchives.length,2);
for(const archive of customsArchives){
 assert.equal(archive.customsOnly,true);
 assert.deepEqual(Array.from(archive.rows,row=>row.key),['customInvoice','customPacking','phytoInvoice']);
 assert.ok(archive.rows.every(row=>row.ready));
 assert.equal(archive.uploads.length,0);
 assert.equal(archive.bankDocumentRows,null);
}
delete w.TT_SHIPMENT_FILES;
assert.deepEqual(customsChanges.map(change=>change.path),[
 ['shipments',{id:lot.id},'customs'],['shipments',{id:lot.id},'documentActivity'],['audits',null]
]);
assert.equal(lot.customs.saved,true,'calculated FI plus open-account split saves Customs master');
assert.equal(Number(lot.customs.openAccount),Number(balancingOpenAccount),'saved Open Account matches the displayed calculated balance');
assert.equal(d.querySelector('.lotEditorShell'),null,'successful save returns to the Lot icon screen');
d.querySelector('[data-workspace="customs"]').click();
const savedCustomsPrints=[];
const originalSaveNow=w.TT_SHARED_SYNC.saveNow;
w.TT_SHARED_SYNC.saveNow=()=>{throw new Error('Printing must never save the Exports workspace')};
Object.defineProperties(w.HTMLImageElement.prototype,{complete:{configurable:true,get:()=>true},naturalWidth:{configurable:true,get:()=>100}});
w.print=()=>savedCustomsPrints.push(d.getElementById('printRoot').textContent);
d.querySelector('#cuNo').value='UNSAVED-INVOICE-NUMBER';
const originalTimeout=w.setTimeout, pendingCleanup=[];
w.setTimeout=(callback,delay,...args)=>delay===250
 ? pendingCleanup.push(()=>callback(...args))
 : originalTimeout(callback,delay,...args);
for(const [button,title] of [['printCustomPacking','CUSTOM PACKING LIST'],['printCustomInvoice','CUSTOMS INVOICE'],['printPhyto','PHYTOSANITARY INVOICE']]){
 const currentPrint=d.getElementById(button).onclick();
 for(const cleanup of pendingCleanup.splice(0))cleanup();
 assert.equal(await currentPrint,true);
 assert.ok(savedCustomsPrints.at(-1).includes(title));
 assert.ok(savedCustomsPrints.at(-1).includes(lot.customs.invoiceNo));
 assert.ok(!savedCustomsPrints.at(-1).includes('UNSAVED-INVOICE-NUMBER'));
}
w.setTimeout=originalTimeout;
for(const cleanup of pendingCleanup)cleanup();
w.TT_SHARED_SYNC.saveNow=originalSaveNow;
d.querySelector('[data-workspace="bl"]').click();
assert.equal(d.querySelector('.lotFormPane input[readonly]').value,lot.loadingProgrammeNo,'B/L form displays the carried loading programme number');
assert.equal(d.querySelector('.lotPreviewPaper .docBrand img'),null,'B/L Draft preview excludes bag artwork');
assert.ok(d.querySelector('#addBlGD'),'B/L Draft has dedicated GD number/date controls');
d.querySelector('#addBlGD').click();
set(d.querySelector('[data-bl-gd-number]'),'GD-DOM-01');
set(d.querySelector('[data-bl-gd-date]'),'2026-09-10','change');
assert.match(d.querySelector('#blDesc').value,/GD NO\. \/ DATE: GD-DOM-01 \/ 10-09-2026/,'B/L description updates with the entered GD number and date');
d.querySelector('#closeLotEditor').click();
assert.equal(d.querySelector('.lotEditorShell'),null,'top-right cross exits the split editor without leaving the Lot');
d.querySelector('[data-workspace="uploads"]').click();
assert.ok([...d.querySelectorAll('#uploadDocumentType option')].some(x=>x.textContent==='Custom'),'Upload Documents has a known-document dropdown plus Custom');
set(d.querySelector('#uploadDocumentType'),'Custom','change');
assert.equal(d.querySelector('#customUploadNameWrap').classList.contains('hidden'),false,'custom document name opens only for Custom');
d.querySelector('[data-workspace="uploads"]').click();
for(const tile of [...d.querySelectorAll('[data-workspace]')]){tile.click();assert.ok(d.querySelector('#workspaceDetail').textContent.trim(),tile.dataset.workspace+' renders below its icon');d.querySelector(`[data-workspace="${tile.dataset.workspace}"]`).click()}
const tgContract={...contract,id:'DOM-TG-CT',ref:'TG/DOM/01',seller:'TG',currency:'AED',paymentCode:'CAD100',inspection:'None'};
t.state.contracts.push(tgContract);
const tgProcess=t.makeShipment(tgContract);t.state.shipments.push(tgProcess);
const tgLot=t.makeLotRecord(tgProcess,{lotId:'TG/DOM/01/L01',physicalContainers:4,allocations:[{name:'TTI Rice Mills',type:'TTI',packIndex:0,containers:4,weightPer:27}]});t.state.shipments.push(tgLot);
t.state.fi.push({id:'DOM-FI-AED',number:'FI-AED',type:'TG Unallocated',customer:'',currency:'AED',value:50000,bank:'AED Bank',allocations:[]},{id:'DOM-FI-USD',number:'FI-USD',type:'TG Unallocated',customer:'',currency:'USD',value:50000,bank:'USD Bank',allocations:[]});
t.openShipment(tgLot.id);d.querySelector('[data-workspace="customs"]').click();
assert.deepEqual([...d.querySelector('#cuBank').options].map(option=>option.value),['','Fixture TTI Bank']);
set(d.querySelector('#cuBank'),'Fixture TTI Bank','change');
assert.equal(d.querySelector('#cuIBAN').value,'TTI-FIXTURE-IBAN','Jazib can select TTI shipper bank without Bank Master access');

assert.equal(d.querySelector('#cuCurrency').tagName,'SELECT','TG Customs currency uses the managed dropdown');
assert.equal(d.querySelector('#cuCurrency').value,'AED','TG Customs initially retains its own saved/default currency');
assert.ok([...d.querySelectorAll('#cuFISelect option')].some(option=>option.textContent.includes('FI-AED')),'FI selection initially follows the TG Customs currency');
assert.ok(![...d.querySelectorAll('#cuFISelect option')].some(option=>option.textContent.includes('FI-USD')),'FI selection excludes other currencies');
set(d.querySelector('#cuRate'),'318');
set(d.querySelector('#cuDesc'),'Unsaved Customs draft text');
set(d.querySelector('#cuFISelect'),'__ADD_FI__','change');
assert.equal(d.querySelector('#mFICustomer').value,'TRANS GRAINS FOODSTUFF TRADING L.L.C','Customs +FI links the FI to TG');
assert.equal(d.querySelector('#mFICur').value,'AED','Customs +FI inherits the current Customs currency');
assert.equal(d.querySelector('#mFIType').value,'CAD','Customs +FI defaults its type from the current TG Customs payment terms');
set(d.querySelector('#mFINo'),'FI-TG-CUSTOMS-ADD');set(d.querySelector('#mFIValue'),'25000');
d.querySelector('#mFIBank').add(new w.Option('TTI AED BANK','TTI AED BANK'));set(d.querySelector('#mFIBank'),'TTI AED BANK','change');
customsBaseline=JSON.stringify(t.state);
useCustomsBaseline=false;
d.querySelector('#saveFI').click();
await new Promise(resolve=>setTimeout(resolve,0));
useCustomsBaseline=true;
const createdCustomsFI=t.state.fi.find(row=>row.number==='FI-TG-CUSTOMS-ADD');
assert.ok(createdCustomsFI,'Customs +FI saves the new FI');
assert.deepEqual(customsChanges.map(change=>change.path),[['fi',null],['audits',null]]);
assert.equal(customsChanges[1].value[0].entity,'TTI');
assert.equal(d.querySelector('#cuFISelect').value,createdCustomsFI.id,'new Customs FI returns to the same lot and is selected immediately');
assert.equal(d.querySelector('#cuFIAvailable').value,'25000.00','new Customs FI immediately exposes its available balance');
assert.equal(d.querySelector('#cuRate').value,'318','opening the FI register preserves the unsaved rate');
assert.equal(d.querySelector('#cuDesc').value,'Unsaved Customs draft text');
assert.equal(d.querySelector('#cuIBAN').value,'TTI-FIXTURE-IBAN');
assert.ok(!customsChanges.some(change=>change.path[0]==='shipments'),'adding an FI leaves the Customs draft unposted');
d.querySelector('#cuDesc').value=tgLot.customs.description;
set(d.querySelector('#cuCurrency'),'USD','change');
assert.equal(d.querySelector('#cuCurrency').value,'USD','TG Customs currency normalizes independently from the contract');
assert.ok([...d.querySelectorAll('#cuFISelect option')].some(option=>option.textContent.includes('FI-USD')),'changing TG Customs currency refreshes matching FIs');
assert.ok(![...d.querySelectorAll('#cuFISelect option')].some(option=>option.textContent.includes('FI-AED')),'changing TG Customs currency removes non-matching FIs');
set(d.querySelector('#cuRate'),'300');
set(d.querySelector('#cuExporter'),'BRM','change');
assert.deepEqual([...d.querySelector('#cuBank').options].map(option=>option.value),['','Fixture BRM Bank']);
assert.equal(d.querySelector('#cuIBAN').value,'','The prior exporter IBAN clears when the exporter changes');
set(d.querySelector('#cuBank'),'Fixture BRM Bank','change');
assert.equal(d.querySelector('#cuIBAN').value,'BRM-FIXTURE-IBAN');

assert.equal(d.querySelector('#cuRate').value,'300','changing the Pakistan exporter never resets the typed Customs rate');
assert.match(d.querySelector('.lotPreviewPaper').innerHTML,/BRM_header\.png/,'changing the Pakistan exporter refreshes the live Customs letterhead');
set(d.querySelector('#cuImporterChoice'),'BUYER','change');
assert.match(d.querySelector('.lotPreviewPaper').textContent,/Dom Buyer/i,'changing the importer refreshes the live Customs drawee details');
customsBaseline=JSON.stringify(t.state);
const auditCountBeforeRetry=t.state.audits.length;
rejectCustoms=true;
await d.querySelector('#saveCustoms').onclick();
assert.equal(d.querySelector('#customsInlineError').textContent,'Fixture rejection');
assert.equal(d.querySelector('#cuBank').value,'Fixture BRM Bank');
assert.equal(d.querySelector('#cuRate').value,'300');
assert.equal(t.state.audits.length,auditCountBeforeRetry);
rejectCustoms=false;
await d.querySelector('#saveCustoms').onclick();
assert.equal(d.querySelector('#customsInlineError')?.textContent||'','');
assert.equal(tgLot.customs.currency,'USD','TG Customs saves the separate currency');
assert.equal(tgLot.customs.bank,'Fixture BRM Bank');
assert.equal(tgLot.customs.iban,'BRM-FIXTURE-IBAN');
assert.equal(tgContract.currency,'AED','TG Customs currency never rewrites the customer Sales Contract currency');
t.openFIAllocation('DOM-FI-USD');assert.equal(d.querySelector('#faLot').value,tgLot.id,'FI Register allocation follows the TG Customs currency, not the customer Sales Contract currency');d.querySelector('[data-modal-close]').click();
d.querySelector('[data-workspace="tg"]').click();const tgRateField=[...d.querySelectorAll('.field')].find(field=>field.querySelector('label')?.textContent.includes('Customs Invoice Price'));assert.match(tgRateField.querySelector('input').value,/USD/,'TG internal-document screen displays the separate Customs currency, not the customer contract currency');
const outsideContract={...contract,id:'DOM-OUTSIDE',ref:'TTI/DOM/OUTSIDE',containers:2,qty:54,packings:[{...contract.packings[0],containers:2}]};
t.state.contracts.push(outsideContract);
const outsideProcess=t.makeShipment(outsideContract);
t.state.shipments.push(outsideProcess);
t.showHome();
d.querySelector(`[data-open-process="${outsideProcess.id}"]`).click();
d.querySelector('[data-workspace="loading"]').click();
set(d.querySelector('#liProgramme'),'LP-OUTSIDE');
set(d.querySelector('#liDate'),'2026-09-09','change');
set(d.querySelector('#liIntendedVessel'),'MV OUTSIDE');
set(d.querySelector('#liShippingLine'),'DOM SHIPPING LINE');
const originalFetch=w.fetch;
let accountsChecks=0;
let fellowRemaining=0;
w.fetch=async(url,options)=>{
 if(String(url).includes('outside_export_loading.php?contract='))return {ok:true,json:async()=>({ok:true,choices:[{id:'S-1',millId:'M-1',millName:'DOM External Mill',label:'SODA 1',remainingMT:fellowRemaining}]})};
 if(String(url).includes('milling_purchase_sodas.php'))accountsChecks++;
 return originalFetch(url,options);
};
set(d.querySelector('[data-li-name="0"]'),'DOM External Mill','change');
await new Promise(resolve=>setImmediate(resolve));
assert.equal(d.querySelector('[data-li-name="0"]').value,'DOM External Mill','The named mill stays selected');
assert.equal(d.querySelector('[aria-label="Open purchase SODA"]').value,'S-1','A named mill resolves to the Fellow Exporter purchase first');
await d.querySelector('#sendLoading').onclick();
assert.match(d.querySelector('#loadingFeedback').textContent,/0.000 MT remaining/,'A fully reserved agreement must not fall back to Accounts');
assert.equal(accountsChecks,0,'A matched Fellow Exporter SODA takes priority over Accounts');
assert.ok(!t.state.shipments.some(row=>row.kind==='lot'&&row.contractRef===outsideContract.ref),'Looking up the source does not create a lot');
fellowRemaining=54;
assert.ok(!t.millLocations().some(location=>location.name==='SODA-only Loading Mill'),'Restricted Exports masters omit the SODA loading location');
let outsideSaves=0;
w.TT_SHARED_SYNC={saveNow:async()=>{outsideSaves++;return {ok:true};},flush(){}};
w.eval(fs.readFileSync(__dirname+'/../../accounts/outside-export-loading.js','utf8'));
let outsideRow=null,outsideContainerPosts=0,loadingRefreshes=0;
const stockFetch=w.fetch;
w.fetch=async(url,options)=>{
 if(!String(url).startsWith('/api/outside_export_loading.php?origin=exports&lot='))return stockFetch(url,options);
 if(options.method==='POST'){
  const fields=options.body;
  assert.equal(fields.get('lotId'),outsideRow.id);
  assert.equal(fields.get('dealId'),'S-1');
  assert.equal(fields.get('bags'),'1080');
  assert.equal(fields.get('netKg'),'27000');
  for(const optional of ['seal','truck','evidence'])assert.equal(fields.get(optional),'');
  outsideContainerPosts++;
  outsideRow.actuals.push({number:fields.get('number'),seal:fields.get('seal'),outsideDealId:'S-1',bags:1080,netKg:27000,grossKg:Number(fields.get('grossKg')),location:outsideRow.site});
  outsideRow.assignment={route:'EXPORTS',assigneeId:7,version:1,dealId:'S-1'};
  outsideRow.complete=fields.get('confirmComplete')==='yes';
 }
 loadingRefreshes++;
 return {ok:true,json:async()=>({ok:true,today:'2026-09-09',userId:7,rows:outsideRow?[structuredClone(outsideRow)]:[]})};
};
await d.querySelector('#sendLoading').onclick();
const outsideLot=t.state.shipments.find(row=>row.kind==='lot'&&row.contractRef===outsideContract.ref);
assert.equal(outsideSaves,1,'Create Outside Loading Lot reaches the save path');
assert.equal(outsideLot?.loadingPlan.outsideDealId,'S-1','The created lot retains the authorized SODA');
assert.equal(outsideLot.loadingPlan.allocations[0].name,'DOM External Mill');
assert.equal(outsideLot.loadingPlan.allocations[0].type,'Ex-Mill');
assert.ok(!t.state.millSync.exportLoading.some(row=>row.shipmentId===outsideLot.id),'Outside lots do not create a normal mill handoff');
assert.ok(d.querySelector('#blVessel'),'Outside lots open the usual B/L form while loading is pending');
assert.ok(d.querySelector('.lotPreviewPaper'));
assert.ok(d.querySelector('#saveBL').disabled&&d.querySelector('#printBL').disabled);
assert.doesNotMatch(d.querySelector('#workspaceDetail').textContent,/Production and quality specifications/);
outsideRow={id:outsideLot.id,expected:2,site:'SODA-only Loading Mill',canEdit:true,assignment:{},deals:[{id:'S-1',label:'Test SODA'}],actuals:[]};
await new Promise(resolve=>setImmediate(resolve));
d.querySelector('#oelRefresh').click();
await new Promise(resolve=>setImmediate(resolve));
let inline=d.querySelector('#oelActual');
assert.ok(inline,'The pending B/L includes direct container entry');
assert.equal(inline.elements.bags.value,'1080');
assert.equal(inline.elements.netKg.value,'27000');
assert.ok(Number(inline.elements.grossKg.value)>=27000);
assert.equal(inline.elements.number.value,'');
set(d.querySelector('#blVessel'),'MV KEEP THIS DRAFT');
set(d.querySelector('#blDesc'),'Keep the edited goods description');
set(inline.elements.number,'TEST1234567');
d.querySelector('#oelRefresh').click();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(d.querySelector('#oelActual').elements.number.value,'TEST1234567','Reading the same loading preserves the container entry');
assert.ok(inline.checkValidity(),'Blank seal, truck and loading reference do not block Exports container entry');
inline.requestSubmit();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(outsideContainerPosts,1);
assert.equal(d.querySelector('#blVessel').value,'MV KEEP THIS DRAFT');
assert.ok(d.querySelector('#saveBL').disabled);
inline=d.querySelector('#oelActual');
assert.equal(inline.elements.netKg.value,'27000');
outsideRow.actuals.push({number:'TEST1234568',seal:'',outsideDealId:'S-1',bags:1080,netKg:27000,grossKg:27050,location:outsideRow.site});
outsideRow.complete=true;
w.TT_SHARED_SYNC.refresh=async options=>{
 assert.equal(options.outsideLoadingLot,outsideLot.id);
 assert.ok(options.stillOpen());
 const root=structuredClone(t.getState());
 Object.assign(root.shipments.find(lot=>lot.id===outsideLot.id),{millLoadingCompleted:true,millActuals:outsideRow.actuals,outsideLoading:outsideRow.assignment});
 return {values:{transtrade_export_v3_operational:JSON.stringify(root)}};
};
d.querySelector('#oelRefresh').click();
await new Promise(resolve=>setImmediate(resolve));
assert.ok(loadingRefreshes>=3);
assert.ok(!d.querySelector('#oelActual'));
assert.ok(!d.querySelector('#saveBL').disabled&&!d.querySelector('#printBL').disabled);
assert.match(d.querySelector('[data-bl-container-section]').textContent,/TEST1234568/);
assert.match(d.querySelector('.lotPreviewPaper').textContent,/TEST1234568/);
assert.equal(d.querySelector('#blVessel').value,'MV KEEP THIS DRAFT');
assert.equal(d.querySelector('#blDesc').value,'Keep the edited goods description');
const confirmedOutside=t.getState().shipments.find(lot=>lot.id===outsideLot.id);
assert.equal(t.millActualsIssues(confirmedOutside).length,0,'Confirmed Exports SODA containers may have blank seals');
assert.match(t.millActualsIssues({...confirmedOutside,outsideLoading:{...confirmedOutside.outsideLoading,route:'MILL'}}).join(' '),/seal number/,'Mill loading still requires seals');
assert.match(t.millActualsIssues({...confirmedOutside,millActuals:confirmedOutside.millActuals.map((row,index)=>index?row:{...row,outsideDealId:'different-deal'})}).join(' '),/seal number/,'The exemption is restricted to the linked SODA');
const blPrint=d.querySelector('#printBL'),down=d.querySelector('.lotPreviewHead .previewDownload');
assert.ok(down,'Outside SODA B/L has the same downloadable preview');
let printSaves=0,printed=0,allowPrintSave,scopedCommit;
let blAcknowledged=JSON.stringify(t.getState());
w.print=()=>{printed++;assert.match(d.querySelector('#printRoot').textContent,/TEST1234568/);};
w.TT_SHARED_SYNC.saveNow=async()=>{throw Error('Linked bag orders: A cached record is outside your current access and cannot be changed.');};
w.TT_SHARED_SYNC.readCommitted=()=>blAcknowledged;
scopedCommit=async(changes,matches)=>{
 printSaves++;
 const root=JSON.parse(blAcknowledged),lot=root.shipments.find(row=>row.id===outsideLot.id);
 assert.deepEqual(JSON.parse(JSON.stringify(changes.map(change=>change.path))),[
  ['shipments',{id:outsideLot.id},'bl'],['shipments',{id:outsideLot.id},'customs','gdRefs'],
  ['shipments',{id:outsideLot.id},'documentActivity'],['audits',null]
 ]);
 lot.bl=changes[0].value;lot.customs.gdRefs=changes[1].value;
 lot.documentActivity=changes[2].value;root.audits.push(...changes[3].value);
 const saved=JSON.stringify(root);assert.ok(matches(saved));blAcknowledged=saved;
};
w.TT_SHARED_SYNC.commitContractChanges=async(...args)=>{
 await new Promise(resolve=>{allowPrintSave=resolve;});
 return scopedCommit(...args);
};
set(d.querySelector('[data-bl-gd-number]'),'GD-PRINT-QA');
set(d.querySelector('[data-bl-gd-date]'),'2026-09-09','change');
const pendingPrint=blPrint.onclick();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(printed,0,'Printing waits for the server acknowledgement');
assert.equal(typeof allowPrintSave,'function','The request goes through the scoped B/L save');
allowPrintSave();
assert.equal(await pendingPrint,true);
assert.equal(printSaves,1,'One click must issue a single B/L save');
assert.equal(printed,1);
let exported=null,clickedFile='',archiveRequests=0;
set(d.querySelector('#blVessel'),'MV RETRY SCOPED');
w.TT_SHARED_SYNC.commitContractChanges=async()=>{throw Error('Fixture save refused');};
assert.equal(await blPrint.onclick(),false);
assert.equal(printed,1,'A refused save cannot print');
assert.match(d.querySelector('#exportSaveError').textContent,/Fixture save refused/);
assert.equal(d.querySelector('#blVessel').value,'MV RETRY SCOPED');
w.TT_SHARED_SYNC.commitContractChanges=scopedCommit;
w.TT_SHIPMENT_FILES={
 pdf:async markup=>{exported=markup;return new w.Blob(['%PDF-fixture'],{type:'application/pdf'});},
 save:async()=>{archiveRequests++;return {skipped:true};}
};
w.URL.createObjectURL=()=> 'blob:https://exports.audit.local/pdf';
w.URL.revokeObjectURL=()=>{};
const nativeAnchorClick=w.HTMLAnchorElement.prototype.click,downloadTimeout=w.setTimeout;
w.setTimeout=(handler,ms,...args)=>ms===60000?0:downloadTimeout(handler,ms,...args);
w.HTMLAnchorElement.prototype.click=function(){clickedFile=this.download;};
await down.onclick();
w.HTMLAnchorElement.prototype.click=nativeAnchorClick;
w.setTimeout=downloadTimeout;
assert.match(exported,/TEST1234568/);
assert.equal(clickedFile,'B-L Draft.pdf');
assert.equal(printed,1,'A preview download never opens the printer dialog');
assert.equal(printSaves,2,'Preview download saves changed B/L fields only');
assert.equal(archiveRequests,0,'Downloading the preview does not queue the office archive');
set(d.querySelector('#blVessel'),'MV ARCHIVE SCOPED');
assert.equal(await blPrint.onclick(),true);
assert.equal(printed,2);
assert.equal(printSaves,3);
await new Promise(resolve=>setImmediate(resolve));
assert.equal(archiveRequests,1,'The office archive reads the confirmed draft without flushing cached bag orders');
assert.equal(await blPrint.onclick(),true);
assert.equal(printed,3);
assert.equal(printSaves,3,'Reprinting the same saved draft is read-only');



assert.equal(errors.length,0,errors.join('\n'));
console.log('PASS browser DOM audit: clean home, hover summary, accordion, every process/lot tile, Production and multi-source Loading');

// Each Next confirms a scoped draft without cloning unrelated shipment history.
const saveBuyer={id:'FAST-BUYER',name:'Draft Buyer',code:'FAST'};
t.getState().customers.push(saveBuyer);
const untouched={id:'UNRELATED-DRAFT',ref:'TTI/OTHER/01',customerId:saveBuyer.id,issued:false,status:'Draft'};
t.getState().contracts.push(untouched);
let confirmedRoot=JSON.stringify(t.getState()),rejectDraft=false,draftWrites=0;
w.TT_SHARED_SYNC={readCommitted:()=>confirmedRoot,async commitContractChanges(changes,matches,identity){
 draftWrites++;
 assert.ok(changes.every(change=>['contracts','customers','audits','deletedShipments'].includes(change.path[0])), 'draft never writes another workflow');
 assert.ok(changes.filter(change=>change.path[0]==='contracts').every(change=>!change.path[1]?.id||change.path[1].id===identity.id),'only the selected contract is patched');
 if(rejectDraft)throw new Error('Fixture draft save rejected');
 const root=JSON.parse(JSON.stringify(t.getState()));
 const audit=root.audits.find(row=>row.id===identity.auditId);audit.saveContractId=identity.id;audit.saveFingerprint='confirmed';
 confirmedRoot=JSON.stringify(root);assert.ok(matches(confirmedRoot));return confirmedRoot;
}};
const cloneBefore=w.structuredClone;
w.structuredClone=value=>{assert.ok(!value?.shipments&&!value?.millSync,'Draft Next must not clone the entire workspace');return cloneBefore(value)};
t.setContractDraft({...contract,id:'FAST-DRAFT',ref:'TTI/FAST/01',customerId:saveBuyer.id,issued:false,status:'Draft'});
for(let step=2;step<=8;step++){
 t.setContractStep(step);t.getContractDraft().shipmentDate='2026-12-'+String(step).padStart(2,'0');
 assert.equal(await t.persistContractStepDraft(),true);
 const saved=t.getState().contracts.find(row=>row.id==='FAST-DRAFT');
 assert.equal(saved.draftStep,step);assert.equal(saved.shipmentDate,t.getContractDraft().shipmentDate);
 assert.deepEqual(JSON.parse(JSON.stringify(t.getState().contracts.find(row=>row.id===untouched.id))),untouched);
}
assert.equal(draftWrites,7);
assert.equal(t.getState().audits.filter(row=>row.contractRef==='TTI/FAST/01'&&row.action==='Draft created after Buyer & Reference').length,1,'creation is recorded once');
const savedDate=t.getState().contracts.find(row=>row.id==='FAST-DRAFT').shipmentDate;
t.getContractDraft().shipmentDate='2027-01-01';rejectDraft=true;
await assert.rejects(t.persistContractStepDraft(),/Fixture draft save rejected/);
assert.equal(t.getState().contracts.find(row=>row.id==='FAST-DRAFT').shipmentDate,savedDate,'failure rolls back acknowledged state');
assert.equal(t.getContractDraft().shipmentDate,'2027-01-01','failed save retains entered draft for retry');
w.structuredClone=cloneBefore;
console.log('PASS all seven draft Next saves, scoped cloning, creation once, failure rollback and retained input');

})().catch(error=>{console.error(error);process.exitCode=1});
