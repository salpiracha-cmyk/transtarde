const fs=require('fs');
const assert=require('assert');
const vm=require('vm');

const html=fs.readFileSync(__dirname+'/../milling/Transtrade_Master_Milling_V3_3_2_AUDITED.html','utf8');
const start=html.indexOf('function containerFormat');
const end=html.indexOf('function containerExists');
assert.ok(start>=0&&end>start,'container helper functions must exist');

let clock=10;
const context={Date:{now:()=>++clock}};
vm.runInNewContext(html.slice(start,end),context);

assert.equal(context.containerFormat('ttqu0000083'),'TTQU000008-3','container input is normalized');
assert.equal(context.containerIdentity('TTQU000008-3'),'TTQU000008','permanent identity excludes the derived check digit');
assert.equal(context.containerIdentity('TTQU000008-6'),'TTQU000008','changing only the check digit cannot create another identity');
assert.equal(context.validContainer('TTQU000008-3'),true,'valid ISO 6346 check digit is accepted');
assert.equal(context.validContainer('TTQU000008-6'),false,'wrong ISO 6346 check digit is rejected');
assert.match(html,/function containerExists\(c\)[\s\S]{0,700}containerIdentity\(v\)===id/,'duplicate lookup compares permanent container identities');
assert.ok(html.includes('Changing only the check digit is not allowed.'),'operator receives a clear duplicate-identity message');

const syncStart=html.indexOf('function syncContainerToExport');
const syncEnd=html.indexOf('function clearContainerForm',syncStart);
const syncBody=html.slice(syncStart,syncEnd);
assert.doesNotMatch(syncBody,/set\(STORE_EXPORTSYNC/,'new container saves must use one canonical tt30ship write, not a second partial Export-sync write');

assert.match(html,/RETRY OR CORRECT CONTAINER SAVE/,'the operator must be told that the pending record can be corrected');

assert.match(html,/Gate Pass Locked/,'partial container saves must display their locked gate pass');
assert.ok(!html.includes('Save a valid container number and any loading details'),'saved containers do not need a standing prompt');
assert.match(html,/function canCompleteShipment[\s\S]{0,700}containerLoadingComplete/,'a shipment cannot complete while any saved container remains partial');
assert.match(html,/SHIPMENT: \$\{escHtml\(x\._ttShipmentId[\s\S]{0,300}CONTRACT: \$\{escHtml\(x\.contractRef[\s\S]{0,300}LOT: \$\{escHtml\(x\.ref/,'selected Milling loading instructions must show the exact shipment, contract, and lot identity');
const shipment={id:1,status:'Open',totalContainers:10,bagsPerContainer:560,containers:[],audit:[]};
const field=(value='')=>({value,checked:false});
const saveButton={disabled:false,classList:{toggle(){}},title:''};
Object.assign(context,{
  containerCommitPending:null,containerSaveInFlight:false,currentShipment:1,editingContainerId:null,STORE_SHIP:'shipments',
  get:()=>[shipment],defaultShipments:()=>[],set:()=>{},clearContainerFeedback:()=>{},
  window:{},document:{getElementById:()=>null},localStorage:{getItem:()=>null},
  containerExists:number=>shipment.containers.some(row=>row.container===number),
  TT_COMMODITY_FLOW:{isLooseBulk:()=>false,isCorn:()=>false},
  formatTruckNo:value=>value,validTruckNo:value=>value==='PT-1061',
  contNo:{...field('MRSU112925-7'),closest:()=>({querySelector:()=>saveButton})},contDate:field('2026-12-02'),contTruck:field('PT-1061'),
  contSeal:field(),contBags:field('560'),contWeight:field('27980'),contDriver:field(),
  contPhone:field(),emptyBagTick:field(),emptyBagQty:field(),shortShipment:field(),
  lastContainerShortWrap:{classList:{contains:()=>true}},
  toggleEmpty:()=>{},updateLastContainerUI:()=>{},showContainerFeedback:message=>assert.fail(message),
  today:()=> '2026-12-03',nowText:()=> '2026-12-03 14:17',syncContainerToExport:()=>{},
  confirmContainerSharedSave:()=>{context.containerCommitPending=null}
});
function runSource(from,to){
  const begin=html.indexOf('function '+from+'('),finish=html.indexOf('function '+to+'(',begin);
  assert.ok(begin>=0&&finish>begin);
  vm.runInNewContext(html.slice(begin,finish),context);
}
runSource('shipmentAskedBags','renderShipments');
runSource('updateContainerSaveAvailability','toggleEmpty');
runSource('saveContainerOnly','printLastSavedGate');
runSource('editContainer','openCompletionBox');
assert.equal(context.validContainer('MRSU112925-7'),true);
context.saveContainerOnly();
assert.equal(shipment.containers.length,1);
const saved=shipment.containers[0];
assert.equal(saved.loadingComplete,false);
assert.equal(saved.gate,'');
assert.equal(context.shipmentLoadedBags(shipment),0,'draft bags are excluded from loading totals');
assert.equal(context.shipmentLoadedWeight(shipment),0,'draft weight is excluded from stock movement');
assert.equal(context.canCompleteShipment(shipment),false);
context.contTruck.value=context.contWeight.value=context.contBags.value=context.contDate.value='';
context.showContainerFeedback=(_message,type)=>assert.equal(type,'success');
context.editContainer(saved.id);
assert.equal(context.contDate.value,'2026-12-02');
assert.equal(context.contTruck.value,'PT-1061');
assert.equal(context.contWeight.value,27980);
assert.equal(context.contBags.value,560);
context.contSeal.value='S1234';
context.saveContainerOnly();
assert.equal(shipment.containers.length,1);
assert.equal(saved.loadingComplete,true);
assert.equal(saved.gate,'EGP-001');
assert.equal(saved.pendingLoading,undefined);
assert.equal(context.shipmentLoadedBags(shipment),560);
assert.equal(context.shipmentLoadedWeight(shipment),27980);

context.containerCommitPending={s:shipment,c:saved};
context.contNo.value='CAAU318310-0';
assert.equal(context.validContainer(context.contNo.value),true);
let warning='';
context.showContainerFeedback=message=>{warning=message};
context.saveContainerOnly();
assert.match(warning,/MRSU112925-7 is still unconfirmed/);
assert.deepEqual(shipment.containers.map(row=>row.container),['MRSU112925-7']);

context.containerCommitPending=null;
context.window.ttContainerEditSnapshot=null;
context.saveContainerOnly();
assert.match(warning,/Use a new entry/,'An existing container ID cannot be reused for a different container');
assert.equal(shipment.containers.length,1);

context.editingContainerId=null;
context.contSeal.value='';
context.contTruck.value='TKU-650';
context.contWeight.value='28084';
context.saveContainerOnly();
assert.deepEqual(shipment.containers.map(row=>row.container),['MRSU112925-7','CAAU318310-0']);
assert.notEqual(shipment.containers[0].id,shipment.containers[1].id);

shipment.totalContainers=2;
context.updateContainerSaveAvailability(shipment);
assert.equal(saveButton.disabled,true,'the full lot has no room for another container');
context.showContainerFeedback=(_message,type)=>assert.equal(type,'success');
context.editContainer(shipment.containers[1].id);
assert.equal(saveButton.disabled,false,'the pending row remains editable at capacity');
assert.equal(context.contTruck.value,'TKU-650');
assert.equal(context.contWeight.value,28084);
assert.equal(context.contNo.readOnly,true);
context.validTruckNo=value=>value==='TKU-650';
context.contSeal.value='S5678';
context.saveContainerOnly();
assert.equal(shipment.containers.length,2);
assert.equal(shipment.containers[1].loadingComplete,true);
assert.equal(shipment.containers[1].gate,'EGP-002');
assert.equal(context.shipmentLoadedWeight(shipment),56064);
shipment.status='Completed';
context.updateContainerSaveAvailability(shipment);
assert.equal(saveButton.disabled,true,'completed shipments stay locked');

console.log('PASS milling container audit: ISO identity, partial-save gate lock, canonical persistence, and failed-save correction are enforced');
