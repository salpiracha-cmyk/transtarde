'use strict';
const fs=require('node:fs'),assert=require('node:assert/strict'),vm=require('node:vm');
const source=fs.readFileSync('exports/app.js','utf8'),start=source.indexOf('function accountsFor('),end=source.indexOf('function commercialAdvanceTotal(',start);
const context={state:{accountsReceipts:[{id:'TG1',receiptType:'TG_PACK_PAYMENT',invoiceRef:'PACK1',contractRef:'C1',currency:'USD',amount:60,date:'2026-10-01',realizationRate:280,paymentPartRef:'1'},{id:'TG2',receiptType:'TG_PACK_PAYMENT',invoiceRef:'PACK1',contractRef:'C1',currency:'USD',amount:40,date:'2026-10-02',realizationRate:282,paymentPartRef:'2'},{id:'CU1',receiptType:'CUSTOMER_PAYMENT',invoiceRef:'CI1',contractRef:'C1',currency:'USD',amount:30,date:'2026-10-03'},{id:'CU2',receiptType:'CUSTOMER_PAYMENT',invoiceRef:'CI2',contractRef:'C1',currency:'USD',amount:50,date:'2026-10-03'},{id:'REV',receiptType:'CUSTOMER_PAYMENT',invoiceRef:'CI1',contractRef:'C1',currency:'USD',amount:999,status:'Reversed'}]},localStorage:{getItem:()=> '[]'},num:Number,esc:String,fmt:String,customsCurrencyFor:()=> 'USD',commercialMoney:(amount,currency)=>currency+' '+amount};vm.createContext(context);vm.runInContext(source.split('\n').filter(line=>line.startsWith('const fmtHTML=')).join('\n')+'\n'+source.slice(start,end),context);
const shipment={id:'LOT1',lotId:'LOT1',contractRef:'C1',commercial:{invoiceNo:'CI1'},customs:{invoiceNo:'PACK1'}},contract={ref:'C1',currency:'USD'};
assert.equal(context.accountsTotal(shipment,contract),30,'customer invoice excludes TG Pack and other lots');assert.equal(context.accountsFor(shipment,contract,'TG_PACK').reduce((n,r)=>n+r.amount,0),100);const history=context.invoiceReceiptHistory(shipment,contract,'TG_PACK');assert(history.includes('2026-10-01')&&history.includes('2026-10-02')&&history.includes('Rate 282')&&history.includes('Part 1'));
console.log('Exports receipt scope: customer/TG Pack/other-lot separation, reversals and dated split-rate history passed');

const receiptUI=fs.readFileSync('accounts/export-receipts-ui.js','utf8');
const rowStart=receiptUI.indexOf('  function sourceRows()'),rowEnd=receiptUI.indexOf('  function payers()',rowStart);
const scope={data:{sources:{invoices:[{id:'POSTED',recognized:true,candidateType:'CUSTOMER_EXPORT_SALE',outstandingForeign:800,contractRef:'C2',reference:'CI2',customer:'Test Buyer',currency:'USD'},{id:'DRAFT',recognized:false,candidateType:'CUSTOMER_EXPORT_SALE',outstandingForeign:300}],pendingCustomerInvoices:[{candidateId:'PENDING',deferredValuation:true,contractRef:'C1',reference:'CI1',label:'Test Buyer',currency:'USD',amount:1000}],contracts:[{id:'C1',seller:'TTI',customer:'Test Buyer',currency:'USD',outstandingAdvance:0,expectedAdvance:200},{id:'C3',seller:'TTI',customer:'Test Buyer',currency:'USD',ref:'C3',outstandingAdvance:50}]},receipts:[]},currency:'USD',entity:()=> 'TTI',amendmentOf:''};
vm.createContext(scope);vm.runInContext(receiptUI.slice(rowStart,rowEnd),scope);
const items=scope.sourceRows();
assert.equal(items.find(x=>x.invoiceRef==='CI1').amount,1000);
assert.equal(items.find(x=>x.invoiceRef==='CI1').pendingRecognition,false);
assert.equal(items.find(x=>x.invoiceRef==='CI1').deferredValuation,true);
assert.equal(items.find(x=>x.invoiceRef==='CI1').targetType,'EXPORT_RECEIVABLE');
assert.equal(items.find(x=>x.invoiceRef==='CI1').recognized,false);
assert.equal(items.find(x=>x.invoiceRef==='CI2').targetType,'EXPORT_RECEIVABLE');
assert(!items.some(x=>x.targetId==='DRAFT'||x.key==='CON|C1'));
assert.equal(items.find(x=>x.key==='CON|C3').amount,50);
const presetStart=source.indexOf('function fullDocumentPaymentWording('),presetEnd=source.indexOf('function defaultPaymentPreset(',presetStart);
const termScope={num:Number};vm.createContext(termScope);vm.runInContext(source.slice(presetStart,presetEnd),termScope);
for(const code of ['CAD100','LC_SIGHT','LC_USANCE','CUSTOM']){
 const term={paymentCode:'ADV_SCAN',advancePct:20};termScope.selectPaymentPreset(term,code==='CUSTOM'?null:{id:code,code,label:code});assert.equal(term.advancePct,0);
}
const term={paymentCode:'ADV_SCAN',advancePct:20};termScope.selectPaymentPreset(term,{id:'SCAN100',code:'ADV_SCAN',label:'100% Scan',advance:'0'});assert.equal(term.advancePct,0);
assert(termScope.fullDocumentPaymentWording({paymentCode:'ADV_SCAN',balanceAdditionalEnabled:true,paymentSectionOverride:'100% against scan copies'}));
assert(!termScope.fullDocumentPaymentWording({paymentCode:'ADV_SCAN',balanceAdditionalEnabled:true,paymentSectionOverride:'20% advance and balance on scan copies'}));
console.log('PASS pending issued full invoice, posted balance, true advance, and payment preset reset');

const recognitionUI=fs.readFileSync('accounts/export-recognition-ui.js','utf8');
const rs=recognitionUI.indexOf('  const isRevenueCandidate='),re=recognitionUI.indexOf('  function estimates()',rs);
const recognitionScope={data:{candidates:[{id:'old-final',entity:'TTI',candidateType:'CUSTOMER_EXPORT_SALE',status:'Pending Accounting Recognition',meta:{invoiceStage:'Final'}},{id:'new-final',entity:'BRM',candidateType:'CUSTOMER_EXPORT_SALE',status:'Issued — awaiting Credit Advice',meta:{invoiceStage:'Final'}},{id:'tg',entity:'TG',candidateType:'CUSTOMER_EXPORT_SALE',status:'Pending Accounting Recognition',meta:{invoiceStage:'Final'}},{id:'pack',entity:'TTI',candidateType:'TG_PAKISTAN_INTERCOMPANY',status:'Pending Accounting Recognition'}]}};
vm.createContext(recognitionScope);vm.runInContext(recognitionUI.slice(rs,re),recognitionScope);
assert.equal(JSON.stringify(recognitionScope.pending().map(c=>c.id)),JSON.stringify(['tg','pack']));
console.log('PASS no routine recognition approval for old/new final direct customer invoices; TG recognition still present');
