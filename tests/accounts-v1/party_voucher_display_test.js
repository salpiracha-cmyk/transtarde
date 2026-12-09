'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),{JSDOM}=require('jsdom');
(async()=>{
 const d=new JSDOM('<!doctype html><body></body>',{url:'https://fixture.test/accounts/',runScripts:'outside-only'}),w=d.window;
 w.fetch=async()=>new Response('{}');w.localStorage.setItem('tt_accounts_entity','TTI');w.TT_PRINT={html(){}};
 for(const f of ['bank-payment-details.js','post-confirmation-ui.js'])w.eval(fs.readFileSync('accounts/'+f,'utf8'));
 const j={id:'replacement-internal',publicPostId:'POST-2026-00001',entity:'TTI',date:'2026-10-20',meta:{broker:'Fixture Freight'},bankAccounts:[{id:'B1',label:'Fixture Bank · 123456'}],lines:[{account:'2130',accountName:'Transport / Freight Payables',debit:300},{account:'1110',accountName:'Banks',bankAccountId:'B1',credit:300}]},before=JSON.stringify(j);
 const label=w.TT_VOUCHER_ACCOUNT_LABEL;assert.equal(label(j.lines[0],j),'Fixture Freight');assert.equal(label(j.lines[1],j),'Fixture Bank · 123456');assert.equal(label({account:'2140',party:'Named employee',accountName:'Staff Payable'},j),'Named employee');assert.equal(label({account:'2170',counterparty:'Actual third party'},j),'Actual third party');assert.equal(label({account:'1120',accountName:'Cash'},j),'Petty Cash');assert.equal(label({account:'2300'},j),'Tax withheld');assert.equal(label({account:'3400'},j),'Opening balance adjustment');assert.equal(label({account:'6110',expensePurpose:'Factory electricity'},j),'Factory electricity');assert.equal(label({account:'2130',accountName:'Trade payable'},{}),'Trade payable','Missing historical party must not be invented');
 const commodity={entity:'TTI',sourceType:'COMMODITY_BILL_VERIFIED',meta:{billId:'CB',broker:'JJ',relationshipName:'INDUS',supplier:'INDUS'}};
 assert.equal(label({account:'2110'},commodity),'INDUS');assert.equal(label({account:'2120'},commodity),'JJ');assert.equal(label({account:'2210'},commodity),'INDUS');
 assert.equal(label({account:'2110',counterparty:'Saved explicit payee'},commodity),'Saved explicit payee');
 const purchase={...commodity,id:'purchase',meta:{...commodity.meta,finalCommodityValue:4627597.30,brokerageGross:4703},lines:[
  {account:'2210',debit:4627869.58},{account:'1310',credit:272.28},
  {account:'2110',counterparty:'INDUS',credit:4627597.30},{account:'1310',debit:4703},
  {account:'2120',counterparty:'JJ',credit:4138.64},{account:'2300',credit:564.36}
 ]};
 const originalPurchase=JSON.stringify(purchase),shown=w.TT_VOUCHER_DISPLAY_LINES(purchase);
 assert.equal(shown.length,4);assert.equal(shown[0].debit,4632300.30);
 const purchaseVoucher=new JSDOM(w.TT_VOUCHER_HTML(purchase)).window.document.body.textContent;
 assert.match(purchaseVoucher,/4,632,300.30/);assert.doesNotMatch(purchaseVoucher,/4,627,869.58|272.28/);
 w.TT_POST_CONFIRMATION.showJournal(purchase);
 const confirmation=w.document.querySelector('#tt-post-confirmation').textContent;
 assert.match(confirmation,/4,632,300.30/);assert.doesNotMatch(confirmation,/4,627,869.58|272.28/);
 w.TT_POST_CONFIRMATION.dismiss();assert.equal(JSON.stringify(purchase),originalPurchase);

 assert.equal(label({account:'1140',accountName:'Input VAT',counterparty:'Auditor'}, {entity:'TG',meta:{directExpense:true,payee:'Auditor'}}),'VAT','VAT must not inherit recipient name');
 assert.equal(w.TT_VOUCHER_NATIVE_LINE({entity:'TG'},{account:'1110',currency:'AED',credit:3890,bankCredit:389000}).credit,3890,'Legacy AED bank metadata must agree with ledger');
 w.TT_POST_CONFIRMATION.showJournal(j);let text=w.document.querySelector('#tt-post-confirmation').textContent;assert(text.includes('Fixture Freight'));assert(text.includes('Fixture Bank · 123456'));assert(!text.includes('Transport / Freight Payables'));assert(text.includes(j.publicPostId));w.TT_POST_CONFIRMATION.dismiss();
 const local={id:'local',entity:'TTI',date:'2026-12-07',sourceType:'LOCAL_SALE_RECOGNIZED',meta:{party:'Fixture Buyer',broker:'Fixture Broker'},lines:[
  {account:'1220',accountName:'Local Sale Receivables',party:'Fixture Buyer',broker:'Fixture Broker',debit:397234},
  {account:'4300',accountName:'By-product Sales',subaccountName:'Powder Sales',party:'Fixture Buyer',credit:397234},
  {account:'2120',accountName:'Broker Payables',broker:'Fixture Broker',party:'Fixture Buyer',credit:500}
 ]};
 w.TT_POST_CONFIRMATION.showJournal(local);
 const localRows=[...w.document.querySelectorAll('#tt-post-confirmation tbody tr')].map(row=>row.cells[0].textContent);
 assert.deepEqual(localRows,['Local Sale ReceivablesFixture Buyer','Powder Sales','Broker PayablesFixture Broker']);
 w.TT_POST_CONFIRMATION.dismiss();
 const localPrinted=new JSDOM(w.TT_VOUCHER_HTML(local)).window.document.body.textContent;
 assert.match(localPrinted,/Local Sale ReceivablesFixture Buyer/);assert.match(localPrinted,/Broker PayablesFixture Broker/);
 const review=w.TT_POST_CONFIRMATION.review(j);text=w.document.querySelector('[data-review-cancel]').closest('section').textContent;assert(text.includes('Fixture Freight'));assert(text.includes('Fixture Bank · 123456'));assert(!text.includes('Transport / Freight Payables'));w.document.querySelector('[data-review-cancel]').click();assert.equal(await review,false);
 const voucher=new JSDOM(w.TT_VOUCHER_HTML(j)).window.document;assert.match(voucher.querySelector('.entry').textContent,/Fixture Freight/);assert(!voucher.querySelector('.entry').textContent.includes('Transport / Freight Payables'));assert(voucher.body.textContent.includes(j.publicPostId));assert.equal(JSON.stringify(j),before,'Historical display must not mutate accounting data');d.window.close();console.log('PASS party-first historical/saved/green-review/printed voucher, distinct people and bank/cash sources, unknown historical fallback and immutable journals');
})().catch(e=>{console.error(e);process.exitCode=1});
