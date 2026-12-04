'use strict';
const fs=require('fs'),assert=require('node:assert/strict'),{chromium}=require('playwright');
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.TT_BROWSER_EXECUTABLE?{executablePath:process.env.TT_BROWSER_EXECUTABLE}:{}),args:['--no-sandbox','--disable-dev-shm-usage']});
 try{
 const page=await browser.newPage({viewport:{width:1440,height:1000}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('https://fellow.test/**',r=>r.fulfill({contentType:'text/html',body:'<html><body class="tradingPage"></body></html>'}));await page.goto('https://fellow.test/directors/exporter-trading.php');
 await page.setContent('<body class="tradingPage"><main><select id="dtEntity"><option>TTI</option></select><button id="dtRefresh">Refresh</button><nav id="dtTabs"></nav><p id="dtMessage"></p><section id="dtWorkspace"></section></main></body>');
 for(const path of ['brand-theme.css','directors/exporter-trading.css'])await page.addStyleTag({content:fs.readFileSync(path,'utf8')});
 await page.evaluate(()=>{window.TT_TRADING_CONFIG={origin:'Directors',csrf:'fixture'};window.writes=[];window.rejectSave=false;window.fetch=async(url,o)=>{if(o?.body){writes.push(JSON.parse(o.body));if(rejectSave)return {ok:false,json:async()=>({ok:false,error:'The saved contract needs review.'})};}return{ok:true,json:async()=>({ok:true,entity:'TTI',asOf:'2026-10-29',profiles:[],deals:[],outsideMills:{M1:'Outside mill'},outsideMillDefaults:{F1:'M1'},parties:[{id:'F1',name:'Khan Rice',code:'KR',isExporter:true}],lots:[],contracts:[{ref:'TG/AMT/14',product:'PK-386 White Rice',brand:'STAR',packing:'50 KG PP Bags',commodity:'RICE',port:'Mombasa',fullSpecification:'Broken 5% max',quantityMT:270}],nativeSales:[],costings:[],rules:[],cashflow:[],facilities:[],banks:[],bagSuppliers:[{id:'F1',name:'Khan Rice'}],canCreate:true,canEdit:true,canDelete:true,fellowExporterAccess:{canCreate:true,canEdit:true,canDelete:true},dailyRates:{fx:280}})};};});
 await page.addScriptTag({content:fs.readFileSync('brand-theme.js','utf8')});await page.addScriptTag({content:fs.readFileSync('accounts/accounts-form-layout.js','utf8')});await page.addScriptTag({content:fs.readFileSync('directors/exporter-trading.js','utf8')});
 await page.click('#dtNew');await page.waitForTimeout(100);
 const tops=await page.evaluate(()=>['arrangement','partyId','price'].map(n=>document.querySelector('#dtDealForm [name='+n+']').getBoundingClientRect().top));assert(Math.max(...tops)-Math.min(...tops)<2,'Exporter action buttons misalign the first input row');
 await page.selectOption('[name=arrangement]','MARGIN');await page.fill('[name=price]','590');await page.fill('[name=quantityMT]','120');await page.selectOption('[name=contractRef]','TG/AMT/14');await page.selectOption('[name=partyId]','F1');
 for(const [name,value]of Object.entries({product:'PK-386 White Rice',brand:'STAR',packing:'50 KG PP Bags',port:'Mombasa',fullSpecification:'Broken 5% max',quantityMT:'120',price:'590'}))assert.equal(await page.inputValue('#dtDealForm [name='+name+']'),value,name);
 assert.equal(await page.inputValue('[name=bagArrangementId]'),'','Historical and new unconfirmed terms cannot silently default to company ownership');await page.selectOption('[name=bagArrangementId]','SHARED');await page.selectOption('[name=bagOwner]','FELLOW');await page.selectOption('[name=bagSupplierId]','F1');assert.equal(await page.inputValue('[name=bagCostBearer]'),'SHARED');assert.equal(await page.locator('[name=bagCostBearer]').isVisible(),false);await page.fill('[name=bagOurSharePct]','35');assert.equal(await page.inputValue('[name=bagFellowSharePct]'),'65');await page.selectOption('[name=bagSettlement]','REIMBURSEMENT');await page.selectOption('[name=bagCostBasis]','PER_BAG');await page.fill('[name=bagRatePKRPerBag]','20');assert.equal(await page.evaluate(()=>writes.length),0,'Bag responsibility selection or pricing posted money or stock');await page.selectOption('[name=bagCostBasis]','ACTUAL');assert.equal(await page.locator('[name=bagRatePKRPerBag]').isVisible(),false);await page.selectOption('[name=bagArrangementId]','BULK');assert.equal(await page.locator('[name=bagOwner]').isDisabled(),true);await page.selectOption('[name=bagArrangementId]','');
 assert.equal(await page.locator('[data-soda-product]').getAttribute('open'),null,'Linked contract details do not repeat on the main form');
 await page.locator('[data-soda-product] > summary').click();await page.fill('[name=product]','Agreed edited specification');assert.equal(await page.inputValue('[name=product]'),'Agreed edited specification');assert.equal(await page.evaluate(()=>writes.length),0,'Selection/typing saved an agreement');
 if(process.env.TT_QA_OUTPUT){fs.mkdirSync(process.env.TT_QA_OUTPUT,{recursive:true});await page.screenshot({path:process.env.TT_QA_OUTPUT+'/fellow-soda-planning.png'});}
 for(const width of [1024,600,390]){await page.setViewportSize({width,height:900});await page.waitForTimeout(60);assert(await page.evaluate(()=>{const dialog=document.querySelector('dialog'),r=dialog.getBoundingClientRect();return r.left>=-1&&r.right<=innerWidth+1&&dialog.scrollWidth<=dialog.clientWidth+2;}),'SODA form overflows narrow viewport '+width);}
 assert.equal(await page.locator('a[href*="master=business_parties"]').getAttribute('target'),'_blank');
 assert.equal(await page.locator('[data-exporter-action]').count(),0);
 assert.equal(await page.locator('#dtDate').count(),0,'The SODA register has no editable report date');
 await page.locator('[name=date]').evaluate(el=>{el.value='2026-10-26';el.dispatchEvent(new Event('input',{bubbles:true}));});
 await page.evaluate(()=>{rejectSave=true;});
 await page.getByRole('button',{name:'Save SODA',exact:true}).click();
 await page.getByRole('alert').getByText('The saved contract needs review.').waitFor();
 assert.equal(await page.inputValue('[name=price]'),'590','Failed save preserves the draft');
 const failed=await page.evaluate(()=>writes.at(-1));
 assert.equal(failed.date,'2026-10-26');assert.equal(failed.asOf,undefined,'Agreement save uses the server reporting date');
 await page.evaluate(()=>{rejectSave=false;});
 await page.getByRole('button',{name:'Save SODA',exact:true}).click();
 await page.locator('#dtDealForm').waitFor({state:'detached'});
 const retried=await page.evaluate(()=>writes.at(-1));assert.equal(retried.requestKey,failed.requestKey,'An unchanged retry keeps its original save key');
 assert.deepEqual(errors,[]);
 await page.close();
 console.log('PASS rendered aligned SODA controls at desktop/mobile, saved contract planning with brand, editable draft preservation/no autosave and single Business Parties entry point');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
