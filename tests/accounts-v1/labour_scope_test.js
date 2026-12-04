const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync('milling/Transtrade_Master_Milling_V3_3_2_AUDITED.html','utf8'),data=new Map(),alerts=[];let rendered=0,writes=0;
const ctx={millSourceAmendButton:()=>'',canPrintMillBill:()=>false,STORE_LABOURRATES:'rates',STORE_SLIPS:'slips',STORE_PROD:'prod',STORE_SHIP:'ship',STORE_LABOURFEED:'feed',STORE_LABOURBILLS:'bills',STORE_KEBILLS:'ke',STORE_EXPENSES:'expenses',currentMill:{id:1,name:'TTI Rice Mills',entity:'TTI'},labFrom:{value:'2026-09-01'},labTill:{value:'2026-09-30'},labCommodity:{value:'Rice'},labContractor:{value:'Azad Labour Contractor'},get:(k,d)=>data.get(k)||d,set:()=>writes++,millLocationIdentity:v=>String(v).toLowerCase().replace(/[^a-z0-9]/g,''),stockEntityForView:()=> 'TTI',defaultShipments:()=>[],renderLabourDraft:()=>rendered++,alert:m=>alerts.push(m),today:()=> '2026-10-17',Date,console,window:{},document:{getElementById:id=>id==='labContractor'?ctx.labContractor:null}};vm.createContext(ctx);
for(const name of ['dateInRange','stockScopeMatches','defaultLabourRates','labourRateState','labourCommodityMatches','labourBillMessage','nextOperationalDay','previousLabourTill','operationalAccountsStatus','allProcessingBills','renderProcessingExpenses']){const start=source.indexOf('function '+name+'('),end=source.indexOf('\n',start);vm.runInContext(source.slice(start,end),ctx);}
vm.runInContext(source.slice(source.indexOf('function pendingPaltaiLabour('),source.indexOf('function addLabourManualLine(')),ctx);
vm.runInContext(source.slice(source.indexOf('const labourText='),source.indexOf('function labourAmount(')),ctx);
vm.runInContext(source.slice(source.indexOf('function labourPeriodMinimum('),source.indexOf('function nextLabourTill(')),ctx);
const own={entity:'TTI',millId:1,millName:'TTI Rice Mills'},otherMill={entity:'TTI',millId:2,millName:'Other mill'},otherCompany={entity:'BRM',millId:1,millName:'TTI Rice Mills'};
data.set('rates',{...own,effective:'2026-09-01',thresholdMT:27.5,rates:ctx.defaultLabourRates()});data.set('slips',[{...own,arrivalDate:'2026-09-10',payableWeight:1000},{...otherMill,arrivalDate:'2026-09-10',payableWeight:9000},{...otherCompany,arrivalDate:'2026-09-10',payableWeight:4000}]);data.set('prod',[{...own,date:'2026-09-10',rows:[{product:'Ready Rice — A',bagWeight:25,bags:5}]},{...otherMill,date:'2026-09-10',rows:[{product:'Ready Rice — B',bagWeight:25,bags:500}]}]);data.set('ship',[{...own,containers:[{date:'2026-09-10',weight:30000},{date:'2026-09-11',weight:27000}]},{...otherMill,containers:[{date:'2026-09-10',weight:90000}]}]);data.set('feed',[{...own,date:'2026-09-10',particular:'50 kg',quantity:3},{...otherCompany,date:'2026-09-10',particular:'50 kg',quantity:900},{...own,particular:'50 kg',quantity:700}]);
ctx.labourDraftLines=[{key:'manual',qty:1,rate:5,auto:false}];ctx.generateLabourDraft();assert.equal(rendered,1);assert.equal(ctx.labourDraftLines.some(line=>line.key==='manual'),true);const lines=ctx.labourDraftLines;assert.equal(lines.find(x=>x.key==='milling').qty,1000);assert.equal(lines.find(x=>x.key==='small').qty,5);assert.equal(lines.find(x=>x.key==='paper').qty,2);assert.equal(lines.find(x=>x.key==='extra').qty,1);assert.equal(lines.find(x=>x.key==='paltai50').qty,3,'Undated work is not assigned a guessed period');
// A Maize bill must never pull Rice arrivals, packing or container work.
data.set('slips',[{...own,commodity:'Rice',arrivalDate:'2026-09-10',payableWeight:1000},{...own,commodity:'Corn',arrivalDate:'2026-09-10',payableWeight:2000},{...otherMill,commodity:'Maize',arrivalDate:'2026-09-10',payableWeight:9000}]);
data.set('ship',[{...own,commodity:'Rice',containers:[{date:'2026-09-10',weight:30000}]},{...own,commodity:'Makai',containers:[{date:'2026-09-10',weight:27000}]}]);
ctx.labCommodity.value='Maize';ctx.generateLabourDraft();assert.equal(ctx.labourDraftLines,lines,'Maize must use its own work routes');assert.match(alerts.at(-1),/separate Maize work routes/i);data.set('rates',{...data.get('rates'),commodity:'Maize'});ctx.generateLabourDraft();assert.equal(ctx.labourDraftLines,lines,'Relabelled Rice rates must not generate Maize work');assert.equal(ctx.labourCommodityMatches({commodity:'Makai'},'Corn'),true);assert.equal(ctx.labourCommodityMatches({},'Maize'),false,'Unlabelled legacy Rice does not become Maize');ctx.labCommodity.value='Rice';data.set('rates',{...data.get('rates'),commodity:'Rice'});ctx.labourDraftLines=lines;rendered=1;
ctx.labFrom.value='2026-08-01';ctx.generateLabourDraft();assert.match(alerts.at(-1),/Historical rates cannot be inferred/);assert.equal(ctx.labourDraftLines,lines,'Invalid rate period preserves entered draft');assert.equal(rendered,1);ctx.labFrom.value='2026-09-01';data.set('rates',{...data.get('rates'),...otherCompany});ctx.labourDraftLines=[{key:'manual',qty:1,rate:5,auto:false}];ctx.generateLabourDraft();assert.equal(rendered,1);assert.equal(ctx.labourDraftLines.some(line=>line.key==='manual'),true);data.delete('rates');ctx.generateLabourDraft();assert.equal(rendered,1,'Default example rates cannot become agreed charges');
data.set('bills',[{...own,till:'2026-09-30'},{...otherCompany,till:'2026-12-31'}]);assert.equal(ctx.previousLabourTill(),'2026-10-01');assert.equal(ctx.nextOperationalDay('2024-02-28'),'2024-02-29');assert.equal(ctx.nextOperationalDay('2026-12-31'),'2027-01-01');data.set('ke',[{...own,amount:1},{...otherMill,amount:2}]);data.set('expenses',[{...otherCompany,amount:3}]);assert.equal(ctx.allProcessingBills().length,2);ctx.window={processingExpenseBody:true};ctx.processingExpenseTotal={};ctx.processingProductionKg={};ctx.processingUnitCost={};ctx.processingExpenseBody={};ctx.productionTotalKg=x=>x.total||0;ctx.escHtml=String;data.set('prod',[]);ctx.renderProcessingExpenses();assert.match(ctx.processingUnitCost.textContent,/Unavailable/);data.set('prod',[{...own,total:1000},{...otherMill,total:9000}]);ctx.renderProcessingExpenses();assert.equal(ctx.processingProductionKg.textContent,'1,000 kg');assert.equal(writes,0);console.log('PASS labour quantities/periods use selected mill/company, explicit effective agreement required, undated work excluded and invalid autofill preserves draft');

const azad={...own,id:1,contractor:'AZAD LABOUR CONTRACTOR',commodity:'Rice',till:'2026-11-24',billNo:'LB-00001',lines:[
 {key:'custom-milling',label:'Rice Process',qty:716940,basis:'Per 100 kg',rate:54},
 {key:'custom-sweep',label:'Sweeping Reprocess',qty:21500,basis:'Per 100 kg',rate:45},
 {key:'custom-paltai',label:'Paltai Broken Mega',qty:199750,basis:'Per 50 kg',rate:20},
 {key:'custom-selai',label:'Token Selai Emrooz',qty:10150,basis:'Per bag',rate:1}
]};
const later={...azad,id:2,till:'2026-12-01',billNo:'LB-00002',lines:[{...azad.lines[0],rate:58}]};
const unrelated={...later,lines:[{...later.lines[0],rate:999}]};
const saved=[azad,later,{...unrelated,...otherMill,id:3},{...unrelated,...otherCompany,id:4},{...unrelated,id:5,contractor:'Other Contractor'},{...unrelated,id:6,commodity:'Maize'}];
const before=JSON.stringify(saved);
ctx.window.TT_SHARED_SYNC={readCommitted:()=>JSON.stringify([azad,...saved.slice(2)])};
data.set('bills',[{...azad,lines:azad.lines.map(row=>({...row,rate:900}))}]);
data.delete('rates');
ctx.labFrom.value='2026-11-24';ctx.labTill.value='2026-11-30';
assert.equal(ctx.labourPeriodMinimum('Azad Labour Contractor','Rice'),'2026-11-25');
ctx.generateLabourDraft();
assert.match(alerts.at(-1),/start on or after 25-11-2026/);
ctx.labFrom.value='2026-11-25';
data.set('slips',[{...own,arrivalDate:'2026-11-28',payableWeight:500}]);
data.set('feed',[
 {...own,date:'2026-11-28',particular:'50 kg',quantity:3},
 {...own,id:'PALTAI|P1',paltaiSourceId:'P1',date:'2026-10-28',particular:'Paltai 50kg',brand:'New brand',quantity:10,bagSize:50,labourContractor:azad.contractor},
 {...own,id:'PALTAI|P2',paltaiSourceId:'P2',date:'2026-11-20',particular:'Paltai 50kg',brand:'MEGA',quantity:10,bagSize:50,labourContractor:azad.contractor,coveredBillId:String(azad.id)}
]);
data.set('ship',[{...own,containers:[{date:'2026-11-28',weight:28000}]}]);
ctx.labourDraftLines=[];ctx.generateLabourDraft();
const price=key=>ctx.labourDraftLines.find(line=>line.key===key).rate;
assert.equal(price('milling'),54);
assert.equal(price('paltai50'),20);
assert.equal(price('PALTAI|P1'),20,'Uncovered late Paltai carries the confirmed same-size rate into the next bill');
assert.equal(ctx.labourDraftLines.some(line=>line.paltaiSourceId==='P2'),false,'Work already covered by an earlier bill stays out of the draft');
assert.equal(price('paper'),null,'An example master rate is never charged when there is no agreement');
assert.match(alerts.at(-1),/blank work lines/);
assert.equal(ctx.rateByKey('reprocess').rate,45);
assert.equal(ctx.draftSavedLabourRates().get(ctx.labourRateIdentity({label:'Token Selai Emrooz',basis:'Per bag'})).rate,1);
assert.equal(ctx.draftSavedLabourRates().get(ctx.labourRateIdentity({label:'Token Selai Emrooz',basis:'Per task'})),undefined);
assert.equal(ctx.savedLabourRates('Someone Else','Rice','2026-11-25').size,0);
assert.equal(ctx.savedLabourRates('AZAD LABOUR CONTRACTOR','Rice','2026-11-24').size,0);
ctx.window.TT_SHARED_SYNC={readCommitted:()=>before};
ctx.labFrom.value='2026-12-02';
assert.equal(ctx.rateByKey('milling').rate,58);
assert.equal(ctx.rateByKey('paltai50').rate,20,'A task can retain its last saved rate when omitted from a later bill');
data.set('rates',{...own,commodity:'Rice',effective:'2026-12-02',rates:ctx.defaultLabourRates().map(row=>row.key==='milling'?{...row,rate:60}:row)});
assert.equal(ctx.rateByKey('milling').rate,60,'A later authorized effective agreement still controls its standard task');
assert.equal(JSON.stringify(saved),before);
assert.equal(writes,0);
console.log('PASS rates carry forward from confirmed, earlier Azad rice bills, including per-50-kg Paltai and extra tasks, with company and mill isolation');
