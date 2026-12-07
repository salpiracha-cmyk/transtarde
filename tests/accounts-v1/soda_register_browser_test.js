'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),{chromium}=require('playwright');
const source=fs.readFileSync('accounts/accounts-accounting-desk.js','utf8').replace("if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true}); else init();",'installStyle();').replace(/const today = .*?;\n/,"const today = () => '2026-11-11';\n");
const rows=[{id:'P2',productStage:'READY',purchaseProductId:'READY',buyingForAllocations:[{targetId:'EXPORT|PRIVATE-CONTRACT',quantityKg:1000}],entity:'TTI',sodaNo:'26002',sodaDate:'2026-09-11',broker:'JJ broker /shayan',party:'Indus rice mill',displayName:'IRRI-6 White 5% Broken Ready Rice',commodity:'RICE',variety:'IRRI-6',qtyFromKg:81000,qtyToKg:81000,rate:111,rateUnit:'KG',paymentTermType:'CASH',terms:'Historical delivery terms',calculatedStatus:'Completed',receivedKg:81000,billedAmount:8991000,paidAmount:8991000,payableOutstanding:0,completionBlockers:[],deliveryReceivedKg:81000,deliveryBalanceMinKg:0,deliveryBalanceMaxKg:0,location:'Indus rice mill',arrivalDueDate:'2026-09-22'}, {id:'P1',entity:'TTI',sodaNo:'25001',sodaDate:'2025-01-01',broker:'Other broker',party:'Old supplier',displayName:'Older rice',qtyFromKg:1000,qtyToKg:1000,rate:90,calculatedStatus:'Open',deliveryReceivedKg:0,deliveryBalanceMinKg:1000,deliveryBalanceMaxKg:1000,balanceToArrive:true}];
rows.unshift({id:'P3',entity:'TTI',sodaNo:'26003',sodaDate:'2026-10-01',broker:'Marjan Broker',party:'',displayName:'IRRI-6 Raw Rice',rate:4200,ratePerKg:105,rateUnit:'MAUND'});
(async()=>{const browser=await chromium.launch({headless:true});try{
 const page=await browser.newPage({viewport:{width:1280,height:900}});const errors=[];page.on('pageerror',error=>errors.push(error.message));let writes=0;
 const submissions=[];
 const locations=[
  {id:'TTI-MILL',name:'TTI Rice Mills',type:'Own Mill'},
  {id:'PROCESSOR',name:'Fixture Processing Mill',type:'Reprocessing Mill'},
  {id:'WAREHOUSE',name:'Fixture Warehouse',type:'Warehouse'},
  {id:'EX-MILL',name:'Fixture Outside Mill',type:'External Mill'}
 ];
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url());
  if(!url.pathname.endsWith('/purchase_sodas.php'))return route.fulfill({contentType:'text/html',body:'<html><title>Accounts</title><body></body></html>'});
  const result={ok:true,sodas:rows,nextSodaNo:'26004',locations,suppliers:[],brokers:[],
   defaults:{rawPurchaseProductId:'RAW',rawLocationId:'TTI-MILL'},
   purchaseProducts:[{id:'READY',productStage:'READY',commodity:'RICE',baseVariety:'IRRI-6',displayName:'IRRI-6 Ready Rice'},{id:'RAW',productStage:'RAW',commodity:'RICE',baseVariety:'IRRI-6',displayName:'IRRI-6 Raw Rice'}],
   buyingForTargets:[{id:'EXPORT|PRIVATE-CONTRACT',kind:'EXPORT',reference:'PRIVATE-CONTRACT',commodity:'RICE',product:'IRRI-6',quantityKg:100000}]};
  if(url.searchParams.get('action')==='delivery_statement')result.statement={sodaNo:'26003',canClose:true,deliveries:[],orderedMinKg:10000,orderedMaxKg:12000,minKg:10000,maxKg:12950,receivedKg:9500,shortKg:500,shortToleranceKg:1000,truckTrips:1};
  if(route.request().method()!=='GET'){
   writes++;
   const posted=route.request().postDataJSON();
   submissions.push(posted);
   if(posted.action==='create'){
    result.created={...posted,id:'P4',entity:'TTI',sodaNo:'26004',sodaDate:'2026-11-11',status:'Open',locationName:locations.find(location=>location.id===posted.locationId).name};
    rows.unshift(result.created);
   }else if(posted.action==='close_delivery'){
    const closed=rows.find(row=>row.id===posted.id);
    Object.assign(closed,{status:'Short Closed',calculatedStatus:'Short Closed',audit:[{at:'2026-11-11',by:'Fixture Director',reason:posted.reason,changes:{status:{from:'Open',to:'Short Closed'}}}]});
   }
  }
  return route.fulfill({json:result});
 });
 await page.goto('http://soda-fixture.test/accounts/');await page.evaluate(()=>{window.TT_ACCOUNT_ACCESS={entities:['TTI'],role:'Staff',permissions:'all',super:false};window.printed=[];window.TT_PRINT={create:()=>{const f=document.createElement('iframe');document.body.appendChild(f);f.contentWindow.print=()=>{window.printed.push(f.contentDocument.documentElement.outerHTML);f.contentWindow.dispatchEvent(new f.contentWindow.Event('afterprint'));};return f.contentWindow;}};});
 await page.addScriptTag({content:fs.readFileSync('document-filenames.js','utf8')});
 await page.addScriptTag({content:source});await page.addScriptTag({content:fs.readFileSync('accounts/master-autocomplete.js','utf8')});await page.evaluate(()=>window.TT_ACCOUNTING_DESK.openSoda());await page.evaluate(()=>window.TT_ACCOUNTS_MASTER_CHOICES.refresh());
 assert.equal(await page.locator('#ttSodaSearch').getAttribute('data-master-role'),null,'Free SODA search must never become a supplier picker');
 const headers=page.locator('.tt-soda-table th');
 const brokerOnly=page.locator('[data-soda-view="P3"]');
 assert.deepEqual((await headers.allTextContents()).slice(2,5),['Supplier / Broker','Price','Product']);
 assert.equal(await brokerOnly.locator('td').nth(2).innerText(),'Marjan Broker');
 assert.equal(await brokerOnly.locator('td strong').innerText(),'Marjan Broker');
 assert.equal(await brokerOnly.locator('td').nth(3).innerText(),'PKR 4,200.00 / maund');
 const supplierAndBroker=page.locator('[data-soda-view="P2"]');
 assert.match(await supplierAndBroker.locator('td').nth(2).innerText(),/^Indus rice mill/);
 assert.equal(await supplierAndBroker.locator('td small').innerText(),'JJ broker /shayan');
 assert.equal(await supplierAndBroker.locator('td').nth(3).innerText(),'PKR 111.00 / kg');
 assert.equal(await page.getByText('Search / Amend Soda',{exact:true}).count(),0);
 assert.equal(await page.locator('#ttSdTerms').inputValue(),'CREDIT','New SODAs default to Credit');assert.equal(await page.locator('#ttSdCredit').inputValue(),'30','New SODAs default to 30 days');assert.ok(await page.locator('#ttSdCredit').isEnabled());
 assert.equal(await page.locator('#ttSdFreeMoisture').inputValue(),'16');
 assert.deepEqual(await page.locator('#ttSdFreeMoisture option').allTextContents(),['14%','15%','15.5%','16%']);
 await page.locator('#ttSdTerms').selectOption('CASH');assert.ok(await page.locator('#ttSdCreditWrap').isHidden());await page.locator('#ttSdTerms').selectOption('CREDIT');assert.equal(await page.locator('#ttSdCredit').inputValue(),'30');
 await page.locator('#ttSdRemarks').fill('Unfinished new SODA');
 await page.getByRole('textbox',{name:'Search recent SODAs'}).fill('25001');assert.equal(await page.locator('[data-soda-view]').count(),0,'The Centre excludes SODAs older than two calendar months');assert.equal(await page.locator('#ttSdRemarks').inputValue(),'Unfinished new SODA');
 await page.getByRole('textbox',{name:'Search recent SODAs'}).fill('11-09-2026');await page.locator('[data-soda-view="P2"]').click();assert.equal(await page.locator('#ttSodaForm').count(),0,'Row opens read-only');assert.equal(await page.locator('.tt-soda-details').evaluate(el=>getComputedStyle(el).display),'grid','Detail styling survives leaving the register');assert.ok(await page.getByText('SODA 26002 · SODA COMPLETE AND CLOSED',{exact:true}).isVisible());
 await page.getByRole('button',{name:'Print Contract',exact:true}).click();let printed=await page.evaluate(()=>window.printed.at(-1));assert.match(printed,/<title data-tt-filename(?:="")?>JJ broker -shayan - SODA - 26002 - TTI<\/title>/);assert.match(printed,/<strong class="soda-number">SODA 26002<\/strong>/);const prominence=await page.locator('iframe').last().evaluate(el=>{const number=el.contentDocument.querySelector('.soda-number'),date=number.nextElementSibling,w=el.contentWindow;return {numberSize:parseFloat(w.getComputedStyle(number).fontSize),dateSize:parseFloat(w.getComputedStyle(date).fontSize),weight:Number(w.getComputedStyle(number).fontWeight)};});assert.ok(prominence.numberSize>=24&&prominence.numberSize>prominence.dateSize&&prominence.weight>=800,'Broker copy must prominently emphasize the SODA number');assert.match(printed,/111.00 per kg/);assert.match(printed,/22-09-2026/);assert.doesNotMatch(printed,/Unfinished new SODA|PRIVATE-CONTRACT|Buying for|internal only/);assert.equal(await page.title(),'Accounts','Print must restore the Accounts tab title');
 await page.getByRole('button',{name:'Edit SODA 26002',exact:true}).click();assert.equal(await page.locator('#ttSdReason').count(),1,'Pencil enables original amendment form');assert.equal(await page.locator('#ttSdConditions').inputValue(),'Historical delivery terms');assert.equal(await page.locator('#ttSdTerms').inputValue(),'CASH','Amendments retain saved payment terms');assert.ok(await page.locator('#ttSdCreditWrap').isHidden());assert.ok(await page.locator('#ttSdBuyingWrap').isVisible(),'Ready rice shows internal allocation');assert.equal(await page.locator('[data-buying-target]').inputValue(),'EXPORT|PRIVATE-CONTRACT','Saved contract restores for amendment');assert.equal(await page.locator('[data-buying-kg]').inputValue(),'1','Saved allocation restores in MT');await page.evaluate(()=>{const stage=document.querySelector('#ttSdStage');stage.value='RAW';stage.dispatchEvent(new Event('change'));});assert.ok(await page.locator('#ttSdBuyingWrap').isHidden(),'Raw rice uses FIFO with no buying dropdown');await page.getByRole('button',{name:'Cancel',exact:true}).click();assert.equal(await page.locator('#ttSodaForm').count(),0,'Cancel returns to read-only');
 await page.getByRole('button',{name:'← SODAs',exact:true}).click();assert.equal(await page.locator('#ttSdRemarks').inputValue(),'Unfinished new SODA','Detail round trip keeps unfinished form');
 await page.getByRole('button',{name:'Print SODAs',exact:true}).click();const filter=page.locator('.tt-soda-print-filters');await filter.locator('[name=from]').fill('2026-09-11');await filter.locator('[name=to]').fill('2026-09-11');await filter.locator('[name=broker]').selectOption('JJ broker /shayan');await filter.getByRole('button',{name:'Print',exact:true}).click();printed=await page.evaluate(()=>window.printed.at(-1));assert.match(printed,/26002/);assert.doesNotMatch(printed,/25001/);assert.match(printed,/SODA Register/);assert.match(printed,/<th>Supplier \/ Broker<\/th><th>Price<\/th>/);assert.match(printed,/PKR 111.00 \/ kg/);assert.doesNotMatch(printed,/Rate \/ basis/);
 await filter.locator('[name=format]').selectOption('contracts');await filter.getByRole('button',{name:'Print',exact:true}).click();printed=await page.evaluate(()=>window.printed.at(-1));assert.match(printed,/PURCHASE SODA \/ CONTRACT/);assert.doesNotMatch(printed,/SODA Register/);
 await filter.locator('[name=from]').fill('2026-09-12');await filter.getByRole('button',{name:'Print',exact:true}).click();assert.match(await filter.locator('[role=alert]').innerText(),/on or before/);
 await page.getByRole('textbox',{name:'Search recent SODAs'}).fill('');const table=page.locator('.tt-soda-table');assert.ok(await table.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Table must fit');
 await page.evaluate(()=>window.TT_ACCOUNTING_DESK.openSodaSummary());
 let report=page.locator('#ttSodaSummaryLayer');
 assert.deepEqual(await report.locator('tbody tr').evaluateAll(rows=>rows.map(row=>row.cells[1].textContent)),['26003','26002','25001']);
 assert.match(await report.locator('tbody tr').nth(1).innerText(),/81\.000 MT/);
 await report.locator('[name=from]').fill('2026-09-11');
 await report.getByRole('button',{name:'Apply dates'}).click();
 assert.deepEqual(await report.locator('tbody tr').evaluateAll(rows=>rows.map(row=>row.cells[1].textContent)),['26003','26002']);
 await report.locator('[name=to]').fill('2026-09-11');
 await report.getByRole('button',{name:'Apply dates'}).click();
 assert.deepEqual(await report.locator('tbody tr').evaluateAll(rows=>rows.map(row=>row.cells[1].textContent)),['26002']);
 await page.evaluate(()=>window.TT_ACCOUNTING_DESK.openSodaSummary(true));
 report=page.locator('#ttSodaSummaryLayer');
 assert.equal(await report.locator('tbody tr').count(),1);
 assert.match(await report.locator('tbody tr').innerText(),/25001/);
 assert.equal(writes,0,'Viewing, searching and printing make no writes');
 await page.evaluate(()=>window.TT_ACCOUNTING_DESK.openSoda());
 assert.equal(await page.getByRole('button',{name:'Close SODA 26003',exact:true}).count(),0,'Accounts write rights alone do not authorize a close');
 const clauses=['1) Kindly ensure delivery on and before delivery date','2) Double Trala with single or two containers will not be offloaded.'].join('\n');
 const conditions=page.locator('#ttSdConditions');
 assert.equal(await conditions.inputValue(),clauses,'TTI Rice Mills is the new raw SODA destination');
 await conditions.fill(clauses+'\nCustom packing terms');
 const select=(id,value)=>page.locator('#'+id).evaluate((el,value)=>{el.value=value;el.dispatchEvent(new Event('change',{bubbles:true}));},value);
 await select('ttSdStock','WAREHOUSE');
 assert.equal(await conditions.inputValue(),'Custom packing terms','Warehouses do not receive mill terms');
 await select('ttSdStage','READY');
 await select('ttSdRoute','DELIVER_TO_STOCK');
 await select('ttSdStock','PROCESSOR');
 assert.equal(await conditions.inputValue(),clauses+'\nCustom packing terms','Third-party processing adds each clause once');
 await select('ttSdRoute','EX_MILL');
 await select('ttSdExMill','EX-MILL');
 assert.equal(await conditions.inputValue(),'Custom packing terms','Ex-Mill omits the mill terms and keeps custom terms');
 await select('ttSdRoute','DELIVER_TO_STOCK');
 await select('ttSdStock','PROCESSOR');
 await page.locator('#ttSdRate').fill('110');
 await page.locator('#ttSdDue').fill('2026-11-20');
 await page.getByRole('button',{name:'Save & Print',exact:true}).click();
 await page.waitForFunction(()=>window.printed.at(-1)?.includes('SODA 26004'));
 assert.equal(writes,1,'Save and Print creates one SODA');
 assert.equal(submissions[0].terms,clauses+'\nCustom packing terms');
 printed=await page.evaluate(()=>window.printed.at(-1));
 assert.ok(printed.includes(clauses),'The saved mill terms appear on the contract');
 await page.evaluate(()=>{window.TT_ACCOUNT_ACCESS.role='Director';return window.TT_ACCOUNTING_DESK.openSoda();});
 assert.equal(await page.getByRole('button',{name:'Close SODA 26002',exact:true}).count(),0,'Completed SODAs do not offer Close');
 await page.getByRole('button',{name:'Close SODA 26003',exact:true}).click();
 const reason=page.getByRole('textbox',{name:'Reason for closing'});
 await reason.fill('   ');
 await page.getByRole('button',{name:'Close SODA deliveries',exact:true}).click();
 assert.equal(writes,1,'Blank reason must not POST');
 await reason.fill('Supplier confirmed the final delivery');
 await page.getByRole('button',{name:'Close SODA deliveries',exact:true}).click();
 await page.getByRole('heading',{name:'SODA 26003 · Short Closed',exact:true}).waitFor();
 assert.equal(submissions[1].reason,'Supplier confirmed the final delivery');
 await page.getByRole('button',{name:'← SODAs',exact:true}).click();
 assert.equal(await page.getByRole('button',{name:'Close SODA 26003',exact:true}).count(),0);
 assert.match(await page.locator('[data-soda-view="P3"]').innerText(),/Short Closed/);
 assert.deepEqual(errors,[]);
 console.log('PASS SODA UI: read-only register, mill delivery clauses, Save and Print, and audited Director close');
}finally{await browser.close();}})().catch(error=>{console.error(error);process.exitCode=1;});
