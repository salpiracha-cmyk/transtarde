'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

(async()=>{
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({viewport:{width:390,height:850}});
    const errors = [];
    page.on('pageerror', error=>errors.push(error.message));
    const marketAsset = {id:'ASSET-PLOT',type:'PROPERTY',sign:'+',entity:'TG',owner:'Personal owner',
      label:'Trading plot',currency:'PKR',amount:null,source:'PLOT',purchaseCost:79000};
    const data = {ok:true,date:'2026-02-19',records:[],legacy:false,header:{},canCreate:true,canEdit:true,
      source:{cash:{date:'2026-02-19',amountPKR:5000000,missing:[],saved:true},rates:{PKR:1},
        assets:[marketAsset],stamp:'source'}};
    const markup = fs.readFileSync('accounts/annual-zakat-form.php','utf8').split('<!doctype html>')[1]
      .replace(/<\?=.+?\?>/gs,'').replace(/<script[\s\S]*?<\/script>/g,'');
    let count = 0;
    await page.route('http://zakat.test/**',async route=>{
      const url = new URL(route.request().url());
      if (url.pathname.startsWith('/api/')) {
        if (route.request().method()==='POST') {
          count++;
          const body=route.request().postDataJSON();
          assert.equal(body.action,'post-zakat-sheet');
          assert.equal(body.sourceStamp,'refreshed');
          assert.equal(body.rows.length,3);
          assert.equal(body.rows[0].amount,'2000000');
          assert.equal(body.rows[1].unit,'TOLA');
          assert.equal(body.rows[2].sign,'-');
          data.sheet={version:1,rows:body.rows,savedAt:'2026-12-05',savedBy:'Fixture'};
          data.header={hijriYear:body.hijriYear,ramadanDateConfirmed:true};
          data.summary={controlLedger:{assessmentRecorded:true,rows:[{date:data.date,reference:'ZAKAT|2026-02-19',
            description:'Yearly assessed Zakat',debitPKR:156250,creditPKR:0,balancePKR:156250}]}};
        }
        return route.fulfill({json:data});
      }
      if (url.pathname.endsWith('.css')) {
        const file=url.pathname.slice(1);
        return route.fulfill(fs.existsSync(file)?{path:file,contentType:'text/css'}:{status:404});
      }
      return route.fulfill({body:'<!doctype html>'+markup,contentType:'text/html'});
    });
    await page.goto('http://zakat.test/accounts/group-management.php');
    await page.evaluate(()=>{window.TT_ANNUAL_ZAKAT={origin:'directors',today:'2026-02-19',csrf:'fixture',gramsPerTola:11.6638};});
    await page.addScriptTag({path:'brand-theme.js'});
    await page.addScriptTag({path:'accounts/annual-zakat.js'});
    await page.locator('.az-cash').waitFor({timeout:5000}).catch(async error=>{throw new Error((await page.locator('#azStatus').textContent())+' '+JSON.stringify(errors),{cause:error});});
    assert.match(await page.locator('.az-cash').innerText(),/Net company cash position/);
    assert.equal(await page.locator('#azPost').isDisabled(),true);
    assert.equal(await page.locator('[data-field="amount"]').inputValue(),'');
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth),390);
    await page.locator('#azYear').fill('1447');
    await page.getByRole('checkbox',{name:'Assessment date is 1 Ramadan'}).check();
    const asset=page.locator('[data-id="ASSET-PLOT"]');
    const fill=async (row,field,value)=>{
      await row.locator('label').filter({has:page.locator('[data-field="'+field+'"]')}).locator('input:not(.tt-number-source)').fill(value);
    };
    await fill(asset,'amount','2000000');
    await page.getByRole('button',{name:'+ Add line'}).click();
    const gold=page.locator('#azLines tr').last();
    await gold.getByRole('combobox',{name:'Line type'}).selectOption('GOLD');
    await fill(gold,'label','Gold ring');
    await fill(gold,'owner','Personal owner');
    await fill(gold,'grams','11.6638');
    await fill(gold,'purity','22k');
    await fill(gold,'rate','250000');
    await gold.getByLabel('Rate per').selectOption('TOLA');
    await page.getByRole('button',{name:'+ Add line'}).click();
    const deduction=page.locator('#azLines tr').last();
    await deduction.getByLabel('Add or deduct').selectOption('-');
    await fill(deduction,'label','Deduction');
    await fill(deduction,'amount','1000000');
    assert.equal(await page.locator('#azNet').innerText(),'PKR 6,250,000.00');
    assert.equal(await page.locator('#azDue').innerText(),'PKR 156,250.00');
    assert.equal(count,0);
    data.source.stamp='refreshed';
    data.records=[];
    await page.getByRole('button',{name:'Refresh sources'}).click();
    await page.getByText('Sources refreshed.',{exact:true}).waitFor();
    assert.equal(await asset.locator('[data-field="amount"]').inputValue(),'2000000');
    await page.getByRole('button',{name:'Post to Zakat Ledger'}).click();
    await page.getByText('Posted to the TTI Zakat Ledger.',{exact:true}).waitFor();
    assert.equal(count,1);
    await page.getByRole('heading',{name:'TTI Zakat Ledger'}).waitFor();
    await page.evaluate(()=>window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({media:'print'});
    assert.match(await page.locator('#azPrintBody').innerText(),/Gold ring/);
    assert.equal(await page.locator('#azForm').isVisible(),false);
    assert.deepEqual(errors,[]);
    console.log('PASS Annual Zakat mobile worksheet, live calculations, refresh, posted ledger and print');
  } finally {
    await browser.close();
  }
})().catch(error=>{console.error(error);process.exitCode=1;});
