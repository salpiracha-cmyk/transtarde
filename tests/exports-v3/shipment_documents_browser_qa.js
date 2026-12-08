const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const outputDir = path.join(root, 'tmp', 'qa', 'shipment-documents');
fs.mkdirSync(outputDir, { recursive: true });

let app = fs.readFileSync(path.join(root, 'exports', 'app.js'), 'utf8');
app = app.replace(
  'mount();restoreContractCheckpoint();',
  `window.__renderShipmentDocuments=()=>{
    const buyer={id:'BUYER-QA',name:'North Star Foods L.L.C',address:'Warehouse 18, Jebel Ali Free Zone, Dubai, United Arab Emirates',notifies:[{name:'North Star Clearing L.L.C',address:'Office 210, Port Road, Jebel Ali, Dubai, United Arab Emirates'}]};
    state.customers=[buyer];
    const contract={id:'CONTRACT-QA',ref:'TTI/NS/01',seller:'TTI',customerId:buyer.id,date:'2026-09-16',product:'IRRI-6 White Rice',hsCode:'1006.30',broken:5,finish:'Well milled; silky polished; well sortexed',cropYear:'2026/2027',quality:'Pakistan IRRI-6 long grain White Rice, 5% broken, well milled, silky-polished and well sortexed, new crop 2026/2027. As per contract specifications.',additionalQuality:'Free from live insects, bad odour and rice fit for human consumption.',qty:54,containers:2,tolerance:5,shipmentDate:'2026-09-30',pol:'Port Qasim, Pakistan',podPort:'Jebel Ali',podCountry:'United Arab Emirates',packingUnit:'KG',currency:'USD',incoterm:'CFR',paymentCode:'LC_SIGHT',advancePct:0,docs:['Commercial Invoice','Packing List'],packings:[{size:25,type:'P.P. Bags',brand:'NORTH STAR',tare:80,containers:2,weightPer:27,price:410,freight:20,insurance:0,masterBag:{enabled:true,bagsPerMaster:2,quantity:1080,qty:1080,tare:120}}]};
    const shipment=makeShipment(contract);
    shipment.millActuals=[
      {number:'MSCU1234567',seal:'SL001',bags:1080,netKg:27000,tareKg:86.4,grossKg:27086.4,brand:'NORTH STAR',packing:'25 KG'},
      {number:'TGHU7654321',seal:'SL002',bags:1080,netKg:27000,tareKg:86.4,grossKg:27086.4,brand:'NORTH STAR',packing:'25 KG'}
    ];
    shipment.loadingPlan={loadingProgrammeNo:'LP-QA-01',shippingLine:'MAERSK',portOfLoading:'Port Qasim, Pakistan'};
    shipment.bl={...shipment.bl,blNo:'BL-QA-001',onBoardDate:'2026-09-21',vessel:'MV OCEAN STAR',voyage:'V-108',consignee:buyer.name+' — '+buyer.address,notify:buyer.notifies[0].name+' — '+buyer.notifies[0].address,originals:3,copies:5,showSealNumbers:true};
    shipment.lc={saved:true,lcNo:'LC-QA-9001',lcDate:'2026-09-10',issuingBank:'FIRST INTERNATIONAL BANK, DUBAI',documents:['Commercial Invoice','Packing List'],conditions:[]};
    shipment.customs={...shipment.customs,description:'PAKISTAN LONG GRAIN IRRI-6 WHITE RICE',fiAllocations:[{number:'FI-QA-01',date:'2026-09-12',amount:12000,currency:'USD'}],gdRefs:[{number:'GD-QA-01',date:'2026-09-20'}],bank:'MEEZAN BANK LIMITED',iban:'PK66MEZN0001020103869880'};
    window.__openEditor=(key)=>{
      currentShipmentId=shipment.id;
      const host=document.getElementById('app');
      if(key==='bl')renderBL(host);else renderCOO(host);
    };
    window.__startNotifyFixture=()=>{
      shipment.kind='lot';shipment.bl.descriptionAuto=false;shipment.bl.description='Original editable goods description';
      state.contracts=[contract];state.shipments=[shipment];
      state.customers.push({id:'C-MASTER',masterId:'MASTER-NOTIFY',name:'Fixture Logistics',address:'Warehouse 27\\nDock Road',country:'UAE',email:'office@example.com'});
      let saved=structuredClone(state);
      window.__notifyRegistrations=[];
      window.TT_SHARED_SYNC={readCommitted:()=>JSON.stringify(saved),commitContractChanges:async(changes,matches)=>{
        const next=structuredClone(saved);
        for(const change of changes){
          if(change.path[0]==='audits')next.audits.unshift(...change.value);
          else if(change.path[2]==='customs')next.shipments[0].customs.gdRefs=structuredClone(change.value);
          else next.shipments[0][change.path[2]]=structuredClone(change.value);
        }
        if(!matches(JSON.stringify(next)))throw Error('Draft acknowledgement mismatch.');
        saved=next;
      }};
      const fetchOriginal=window.fetch;
      window.fetch=async(url,init)=>{
        if(url!=='/api/export_customers.php')return fetchOriginal(url,init);
        const request=JSON.parse(init.body),parties=saved.shipments[0].bl.additionalNotifyParties;
        if(!request.partyIds.every(id=>parties.some(party=>party.id===id&&!party.masterId)))throw Error('Customer registration preceded B/L acknowledgement.');
        window.__notifyRegistrations.push(...request.partyIds);
        return new Response(JSON.stringify({ok:true}));
      };
      copyCommittedShipmentFiles=async()=>{};
      closeLotEditor=()=>{};
      window.__savedNotifyFixture=()=>structuredClone(saved.shipments[0]);
      window.__longNotifyDraft=()=>blDraftDoc({...shipment,bl:{...shipment.bl,descriptionAuto:false,description:'Original editable goods description',additionalNotifyParties:Array.from({length:21},(_,i)=>({id:'notify-'+i,name:'Additional company '+(i+2),address:'Warehouse '+(i+2)+'\\nPort dock\\nExport terminal\\nHarbour Road',email:'operations@example.com'}))}},contract);
      window.__openEditor('bl');
    };
    return {
      commercialInvoice:commercialInvoiceDoc(shipment,contract,false),
      packingList:packingListDoc(shipment,contract,false),
      blInstructions:blDraftDoc(shipment,contract),
      coo:cooDoc(shipment,contract,false)
    };
  };
  window.__fitExportPreview=root=>fitCOOPages(root)&&fitTGProformaPages(root);`
);
assert.match(app, /window\.__renderShipmentDocuments/, 'shipment document renderer test hook was not installed');
const css = fs.readFileSync(path.join(root, 'exports', 'app.css'), 'utf8');

(async () => {
  const browser = await chromium.launch({ headless: true, ...(process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH } : {}) });
  const page = await browser.newPage({ viewport: { width: 1500, height: 1100 } });
  await page.route('http://tt.local/exports/assets/**', async route => {
    const filename = path.basename(new URL(route.request().url()).pathname);
    await route.fulfill({ path: path.join(root, 'exports', 'assets', filename), contentType: 'image/png' });
  });
  await page.route('http://tt.local/exports/qa',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><html><head><meta charset="utf-8"><base href="http://tt.local/exports/"></head><body><div id="app"></div><div id="printRoot"></div></body></html>'}));
  await page.goto('http://tt.local/exports/qa');
  await page.addStyleTag({ content: css });
  await page.evaluate(() => { window.TT_MODULE_ACCESS = { user: 'Browser QA', masters: {} }; });
  await page.addScriptTag({ content: app });
  const documents = await page.evaluate(() => window.__renderShipmentDocuments());

  const required = {
    commercialInvoice: ['COMMERCIAL INVOICE','BUYER — NAME AND ADDRESS','North Star Foods L.L.C','Warehouse 18','VESSEL','VOYAGE','B/L NUMBER','B/L DATE','L/C NUMBER','L/C DATE','L/C ISSUING BANK','PORT OF LOADING','PORT OF DISCHARGE','PAYMENT TERMS','FI-QA-01','GD-QA-01','1,080 MASTER BAGS','2 BAGS × 25 KG IN ONE MASTER BAG'],
    packingList: ['PACKING LIST','North Star Foods L.L.C','Warehouse 18','North Star Clearing L.L.C','Office 210','BL-QA-001','21-09-2026','MSCU1234567','SL001','TGHU7654321','SL002','COUNTRY OF ORIGIN: PAKISTAN','HS CODE: 1006.30','1,080 MASTER BAGS','GROSS WEIGHT','TARE','NET WEIGHT','M.TONS'],
    blInstructions: ['OCEAN BILL OF LADING','North Star Foods L.L.C','Warehouse 18','North Star Clearing L.L.C','Office 210','MSCU1234567','SL001','TGHU7654321','SL002','"NORTH STAR" BRAND','PAKISTAN LONG GRAIN IRRI-6 WHITE RICE','HS CODE: 1006.30','1,080 MASTER BAGS','2 BAGS × 25 KG IN ONE MASTER BAG'],
    coo: ['North Star Foods L.L.C','36453','BY SEA','BL-QA-001','HS CODE: 1006.30','54.173 M.TONS','54.000 M.TONS']
  };

  const report = {};
  for (const [name, html] of Object.entries(documents)) {
    await page.evaluate(html => {
      const node = document.getElementById('printRoot');
      node.setAttribute('aria-hidden', 'false');
      node.style.display = 'block';
      node.innerHTML = html;
    }, html);
    await page.waitForTimeout(100);
    report[name] = await page.evaluate(() => {
      const pages = [...document.querySelectorAll('#printRoot .docPage')];
      return {
        pages: pages.length,
        text: document.getElementById('printRoot').innerText,
        horizontalOverflow: pages.map(node => Math.max(0, node.scrollWidth - node.clientWidth)),
        verticalOverflow: pages.map(node => Math.max(0, node.scrollHeight - node.clientHeight)),
        blBackgrounds: [...document.querySelectorAll('.oceanBlHeader, .oceanBlGoodsTitle, .oceanBlContainers thead th, .oceanBlContainers tfoot th')].map(node => getComputedStyle(node).backgroundColor)
      };
    });
    for (const text of required[name]) assert.ok(report[name].text.toUpperCase().includes(text.toUpperCase()), `${name} is missing ${text}`);
    if(name==='commercialInvoice') assert.ok(!/(^|\n)QUANTITY($|\n)/i.test(report[name].text), 'single-line Commercial Invoice must not show a Quantity column');
    if(name==='blInstructions') assert.equal((report[name].text.match(/"NORTH STAR" BRAND/gi)||[]).length,1,'B/L brand must appear once, in Marks');
    assert.ok(report[name].horizontalOverflow.every(value => value < 2), `${name} has content outside its page width`);
    assert.ok(report[name].verticalOverflow.every(value => value < 2), `${name} has content outside its page height`);
    if (name === 'blInstructions') assert.ok(report[name].blBackgrounds.every(value => value === 'rgb(255, 255, 255)' || value === 'rgba(0, 0, 0, 0)'), 'B/L Draft must remain plain white without coloured bands');
    await page.screenshot({ path: path.join(outputDir, `${name}.png`), fullPage: true });
    if(name!=='coo') await page.pdf({ path: path.join(outputDir, `${name}.pdf`), format: 'A4', printBackground: true, preferCSSPageSize: true, margin: { top: '0', right: '0', bottom: '0', left: '0' } });
  }
  for (const file of ['html2canvas-1.4.1.min.js','jspdf-4.2.1.umd.min.js','pdf-lib-1.17.1.min.js']) {
    await page.addScriptTag({path:path.join(root,'exports','vendor',file)});
  }
  await page.addScriptTag({path:path.join(root,'exports','shipment-files.js')});
  const previewSizes=await page.evaluate(async docs=>{
    const results={};
    for(const [key,size] of [['blInstructions',[210,297]],['coo',[213.36,281.94]]]){
      const blob=await window.TT_SHIPMENT_FILES.pdf(docs[key],window.__fitExportPreview,{pageSize:key==='coo'?size:undefined,preview:true});
      const pdf=await window.PDFLib.PDFDocument.load(await blob.arrayBuffer());
      results[key]={pageCount:pdf.getPageCount(),...pdf.getPage(0).getSize()};
    }
    return results;
  },documents);
  for(const [key,[width,height]] of Object.entries({blInstructions:[210,297],coo:[213.36,281.94]})){
    assert.equal(previewSizes[key].pageCount,1);
    assert.ok(Math.abs(previewSizes[key].width-width*72/25.4)<.1);
    assert.ok(Math.abs(previewSizes[key].height-height*72/25.4)<.1);
  }
  await page.evaluate(()=>{document.getElementById('printRoot').innerHTML='';window.__startNotifyFixture();});
  const seal=page.getByRole('checkbox',{name:'SHOW SEAL NUMBER'}),tg=page.getByRole('checkbox',{name:'ON BEHALF OF TG'});
  assert.equal(await tg.isChecked(),false);
  await tg.check();await seal.uncheck();
  assert.match(await page.locator('.lotPreviewPaper').innerText(),/ON BEHALF OF TRANSGRAINS FOODSTUFF TRADING LLC/);
  assert.equal(await page.locator('.lotPreviewPaper .oceanBlContainers').getByText('SEAL',{exact:true}).count(),0);
  const add=page.getByRole('button',{name:'+ Add Notify Party',exact:true});
  await add.click();await page.locator('[data-notify-master]').selectOption('MASTER-NOTIFY');
  await add.click();
  await page.getByLabel('Company name',{exact:true}).fill('Blue Port Handling');
  await page.getByLabel('Complete address',{exact:true}).fill('Berth 4\nHarbour Road');
  await page.getByLabel('Email',{exact:true}).fill('notify@example.com');
  const save=()=>page.locator('#saveBL').evaluate(button=>button.onclick());
  assert.equal(await save(),true);
  const lot=await page.evaluate(()=>window.__savedNotifyFixture());
  const [master,manual]=lot.bl.additionalNotifyParties;
  assert.equal(lot.bl.showSealNumbers,false);assert.equal(lot.bl.onBehalfOfTG,true);
  assert.equal(master.masterId,'MASTER-NOTIFY');assert.equal(manual.address,'Berth 4\nHarbour Road');
  assert.equal(lot.bl.description,'Original editable goods description');
  assert.deepEqual(await page.evaluate(()=>window.__notifyRegistrations),[manual.id]);
  await page.evaluate(()=>window.__openEditor('coo'));
  assert.equal(await page.locator('#cooConsigneeChoice').inputValue(),'buyer');
  const offsets=()=>page.locator('#cooPreview .cooFixedField').evaluateAll(fields=>fields.map(field=>{const m=new DOMMatrixReadOnly(getComputedStyle(field).transform);return [m.m41*25.4/96,m.m42*25.4/96]}));
  const checkOffsets=async(x,y)=>{const values=await offsets();assert.equal(values.length,12);for(const [left,top] of values){assert.ok(Math.abs(left-x)<.01);assert.ok(Math.abs(top-y)<.01)}};
  assert.equal(await page.locator('[data-coo-value="y"]').innerText(),'+4.00 mm');
  await checkOffsets(0,-1);
  const backgroundBefore=await page.locator('#cooPreview .cooLetterpadBackground').boundingBox();
  const savedBeforeAlignment=await page.evaluate(()=>window.__savedNotifyFixture());
  await page.locator('[data-coo-axis="x"][data-coo-step="1"]').click();
  await page.locator('[data-coo-axis="y"][data-coo-step="1"]').click();
  assert.equal(await page.locator('[data-coo-value="x"]').innerText(),'+0.25 mm');
  assert.equal(await page.locator('[data-coo-value="y"]').innerText(),'+4.25 mm');
  await checkOffsets(.25,-.75);
  assert.deepEqual(await page.locator('#cooPreview .cooLetterpadBackground').boundingBox(),backgroundBefore);
  assert.deepEqual(await page.evaluate(()=>window.__savedNotifyFixture()),savedBeforeAlignment);
  assert.deepEqual(await page.evaluate(()=>JSON.parse(localStorage.getItem('kcci-coo-print-alignment-v1'))),{x:.25,y:4.25});
  await page.evaluate(()=>window.__openEditor('bl'));
  assert.equal(await page.locator('.cooPrintAlignment').count(),0);
  await page.evaluate(()=>window.__openEditor('coo'));
  await checkOffsets(.25,-.75);
  await page.evaluate(()=>{window.print=()=>{const field=document.querySelector('#printRoot .cooFixedField'),m=new DOMMatrixReadOnly(getComputedStyle(field).transform);window.__cooPrintResult={x:m.m41*25.4/96,y:m.m42*25.4/96,background:!!document.querySelector('#printRoot .cooLetterpadBackground')};};});
  assert.equal(await page.locator('#printCOOOverlay').evaluate(button=>button.onclick()),true);
  let printResult=await page.evaluate(()=>window.__cooPrintResult);
  assert.ok(Math.abs(printResult.x-.25)<.01&&Math.abs(printResult.y+.75)<.01);assert.equal(printResult.background,false);
  assert.equal(await page.locator('#printCOODraft').evaluate(button=>button.onclick()),true);
  printResult=await page.evaluate(()=>window.__cooPrintResult);
  assert.ok(Math.abs(printResult.x-.25)<.01&&Math.abs(printResult.y+.75)<.01);assert.equal(printResult.background,true);
  await page.evaluate(()=>{const original=window.TT_SHIPMENT_FILES.pdf;window.TT_SHIPMENT_FILES.pdf=async(markup,fit,options)=>{if(!markup.includes('cooAlignedPrint'))return original(markup,fit,options);const host=document.createElement('div');host.style.cssText='position:absolute;left:-10000px;top:0';host.innerHTML=markup;document.body.append(host);try{const field=host.querySelector('.cooFixedField'),m=new DOMMatrixReadOnly(getComputedStyle(field).transform);window.__cooPdfResult={x:m.m41*25.4/96,y:m.m42*25.4/96,size:options.pageSize,background:!!host.querySelector('.cooLetterpadBackground')};}finally{host.remove()}return original(markup,fit,options);};});
  await page.getByRole('button',{name:'Download preview as PDF'}).evaluate(button=>button.onclick());
  const pdfResult=await page.evaluate(()=>window.__cooPdfResult);
  assert.ok(Math.abs(pdfResult.x-.25)<.01&&Math.abs(pdfResult.y+.75)<.01);assert.deepEqual(pdfResult.size,[213.36,281.94]);assert.equal(pdfResult.background,true);
  assert.equal(await page.locator('.previewDownloadFeedback').innerText(),'');
  // Preserve existing explicitly saved preferences from the prior release.
  await page.evaluate(()=>{localStorage.setItem('kcci-coo-print-alignment-v1',JSON.stringify({x:0,y:8}));window.__openEditor('coo');});
  assert.equal(await page.locator('[data-coo-value="y"]').innerText(),'+8.00 mm');
  await checkOffsets(0,3);
  await page.locator('#cooResetAlignment').click();
  await checkOffsets(0,-1);
  assert.deepEqual(await page.evaluate(()=>JSON.parse(localStorage.getItem('kcci-coo-print-alignment-v1'))),{x:0,y:4});
  await page.locator('#cooConsigneeChoice').selectOption('bl-notify:'+manual.id);
  assert.match(await page.locator('.cooFixedConsignee').innerText(),/Blue Port Handling[\s\S]+Berth 4/);
  await page.locator('#saveCOO').evaluate(button=>button.onclick());
  assert.equal((await page.evaluate(()=>window.__savedNotifyFixture())).coo.consigneeChoice,'bl-notify:'+manual.id);
  await page.evaluate(()=>window.__openEditor('bl'));
  assert.equal(await tg.isChecked(),true);assert.equal(await seal.isChecked(),false);
  await page.getByRole('button',{name:'Move Notify Party 3 up'}).click();
  await page.locator('[data-notify-field="address"]').fill('Berth 9\nHarbour Road');
  await tg.uncheck();await seal.check();
  assert.equal(await save(),true);
  await page.evaluate(()=>window.__openEditor('coo'));
  assert.equal(await page.locator('#cooConsigneeChoice').inputValue(),'bl-notify:'+manual.id);
  assert.match(await page.locator('.cooFixedConsignee').innerText(),/Berth 9/);
  await page.evaluate(()=>window.__openEditor('bl'));
  assert.equal(await tg.isChecked(),false);assert.equal(await seal.isChecked(),true);
  await page.locator('.blNotifyRow').first().getByRole('button',{name:'Remove'}).click();
  assert.equal(await save(),true);
  await page.evaluate(()=>window.__openEditor('coo'));
  assert.equal(await page.locator('#cooConsigneeChoice').inputValue(),'');
  assert.match(await page.locator('#cooConsigneeDetails').innerText(),/no longer/);
  assert.equal(await page.locator('#printCOODraft').isDisabled(),true);
  await page.evaluate(()=>window.__openEditor('bl'));
  for(const width of [1500,380]){
    await page.setViewportSize({width,height:980});
    const flags=await page.locator('.blDraftFlags').evaluate(row=>[...row.querySelectorAll('label')].map(label=>{
      const text=document.createRange();text.selectNode(label.lastChild);
      const input=label.querySelector('input').getBoundingClientRect(),word=text.getBoundingClientRect();
      return {labelTop:label.getBoundingClientRect().top,aligned:input.right<word.left&&Math.abs(input.y+input.height/2-word.y-word.height/2)<5,lines:text.getClientRects().length};
    }));
    assert.ok(flags.every(flag=>flag.aligned&&flag.lines===1));
    if(width===1500)assert.equal(flags[0].labelTop,flags[1].labelTop);
    await page.locator('.blDraftFlags').screenshot({path:path.join(outputDir,'bl-controls-'+width+'.png')});
  }
  await page.setViewportSize({width:1500,height:1100});
  const longPdf=await page.evaluate(async()=>{
    const root=document.getElementById('printRoot');
    root.setAttribute('aria-hidden','false');root.innerHTML=window.__longNotifyDraft();
    if(!window.TT_PAGINATE_OCEAN_BL(root))throw Error('B/L preview did not paginate.');
    const pages=[...root.querySelectorAll('.docPage')];
    const text=root.textContent,blob=await window.TT_SHIPMENT_FILES.pdf(window.__longNotifyDraft(),window.__fitExportPreview,{preview:true});
    const bytes=await blob.arrayBuffer(),pdf=await window.PDFLib.PDFDocument.load(bytes);
    return {pages:pages.length,pdfPages:pdf.getPageCount(),text,bytes:[...new Uint8Array(bytes)]};
  });
  assert.ok(longPdf.pages>1);assert.equal(longPdf.pages,longPdf.pdfPages);
  assert.ok(longPdf.text.indexOf('Original editable goods description')<longPdf.text.indexOf('NOTIFY PARTY 2:'));
  for(let i=2;i<=22;i++)assert.ok(longPdf.text.includes(`NOTIFY PARTY ${i}:`));
  fs.writeFileSync(path.join(outputDir,'bl-notify-continuation.pdf'),Buffer.from(longPdf.bytes));
  fs.writeFileSync(path.join(outputDir, 'report.json'), JSON.stringify(Object.fromEntries(Object.entries(report).map(([name, value]) => [name, { ...value, text: undefined }])), null, 2));
  await browser.close();
  require('node:child_process').execFileSync(process.execPath, [path.join(__dirname, 'document_revision_20260919_browser_qa.js')], { stdio: 'inherit', env: process.env });
  console.log('PASS real-browser Commercial Invoice, Packing List and B/L output QA');
})().catch(error => { console.error(error); process.exit(1); });
