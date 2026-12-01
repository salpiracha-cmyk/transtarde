'use strict';
const fs=require('node:fs'),assert=require('node:assert/strict'),{JSDOM}=require('jsdom');
const dom=new JSDOM('<div id="app"></div><div id="printRoot"></div>',{url:'https://fixture.test/exports/',runScripts:'outside-only'}),w=dom.window;
w.structuredClone=structuredClone;w.TextEncoder=TextEncoder;w.setInterval=()=>0;
w.TT_MODULE_ACCESS={user:'HS fixture',masters:{}};
let source=fs.readFileSync('exports/app.js','utf8');
source=source.replace('mount();restoreContractCheckpoint();','window.hsFixture={state,makeShipment,customsHsCode,docHsCode,customsDescriptionHTML,renderCustoms,commitCustomsEdit,commercialInvoiceDoc,packingListDoc,phytoInvoiceDoc};');
w.eval(source);
const t=w.hsFixture,c={id:'C',ref:'TG/MGT/02',seller:'TG',customerId:'B',product:'IRRI-6 White',variety:'IRRI-6',riceType:'White',brokenText:'100%',hsCode:'1006.4000',qty:280,containers:10,packingUnit:'KG',currency:'USD',incoterm:'CFR',paymentCode:'CAD100',packings:[{size:50,type:'P.P. Bags',brand:'MEGA',tare:110,containers:10,weightPer:28,price:416}],versions:[{snapshot:{id:'C',hsCode:'1006.3090'}}]};
t.state.customers=[{id:'B',name:'Fixture Buyer',address:'Fixture Address'}];t.state.contracts=[c];
const s=t.makeShipment(c);s.kind='lot';s.contractRef=c.ref;s.seller='TG';
s.millActuals=[{number:'MSCU0000001',bags:5600,netKg:280000,tareKg:616,grossKg:280616,brand:'MEGA',packing:'50 KG'}];
s.customs={...s.customs,saved:true,hsCode:'1006.3090',description:'IRRI-6 White, 100% broken',rate:350,invoiceNo:c.ref,fiAllocations:[],gdRefs:[]};
delete s.customs.hsCodeContractSource;t.state.shipments=[s];
try{
 const before=JSON.stringify(s);
 assert.equal(t.customsHsCode(s,c),'1006.4000','Already amended legacy contract follows the new code');
 for(const render of [()=>t.commercialInvoiceDoc(s,c,true),()=>t.packingListDoc(s,c,true),()=>t.phytoInvoiceDoc(s,c)]){
  const html=render();assert.match(html,/HS CODE: 1006\.4000/);assert.doesNotMatch(html,/HS CODE: 1006\.3090/);
 }
 assert.equal(JSON.stringify(s),before,'Preview/download rendering never saves or rewrites its source');
 const downloaded=t.packingListDoc(s,c,true);
 s.customs.hsCodeContractSource=c.hsCode;s.customs.hsCode='MANUAL-CODE';
 assert.equal(t.customsHsCode(s,c),'MANUAL-CODE','Manual override survives while the contract code is unchanged');
 assert.match(t.packingListDoc(s,c,true),/HS CODE: MANUAL-CODE/);
 assert.match(downloaded,/HS CODE: 1006\.4000/,'Previously generated output stays unchanged');
 c.hsCode='1006.3090';assert.equal(t.customsHsCode(s,c),'1006.3090','Next contract-code change replaces the manual override');
 s.customs.hsCode='1006.3090';s.customs.hsCodeContractSource='10063090';
 assert.equal(t.customsHsCode(s,c),'1006.3090','Dot formatting is not a contract change');
 delete s.customs.hsCodeContractSource;s.customs.hsCode='LEGACY-MANUAL';
 assert.equal(t.customsHsCode(s,c),'LEGACY-MANUAL','Unrelated legacy manual codes are preserved');
 s.customs.hsCode='';assert.equal(t.customsHsCode(s,c),'1006.3090','Empty Customs code autofills from contract');
 console.log('PASS Customs HS: amended contract, legacy mismatch, invoice/packing/phyto outputs, manual edits, next amendment, formatting and immutable prior output');
}finally{dom.window.close()}
