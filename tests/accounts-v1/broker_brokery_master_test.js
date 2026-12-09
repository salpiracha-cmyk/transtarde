'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const read=file=>fs.readFileSync(file,'utf8');

const admin=read('admin/app.js');
const auth=read('master_store.php');
const masters=read('api/masters.php');
const workflows=read('api/accounts_workflows_v1.php');
const bills=read('api/commodity_bills.php');
const bundle=read('accounts/app-bundle.php');
const lookup=read('api/commodity_lookup.php');
const bridge=read('api/pohanch_receipt_core.php');
const billUi=read('accounts/commodity-calculation-ui.js');
const localSales=read('api/local_sales_control.php');
const localSalePosting=read('api/local_sales_posting_core.php');
const exportAccounting=read('api/export_accounting.php');
const exportReceipts=read('api/export_receipts.php');
const chart=read('accounts/accounting_master_v1.json');
const exportsApp=read('exports/app.js');

assert.match(masters,/'business_parties'=>13/);
assert.match(admin,/Buying Brokery/);
assert.match(admin,/Selling Brokery/);
for(const basis of ['PER_100_KG','PER_50_KG_BAG','PER_BAG','PER_MAUND','PER_TON']){
  assert.match(admin,new RegExp(basis));
  assert.match(masters,new RegExp(basis));
}
assert.match(admin,/data-add-brokery-rate/);
assert.match(admin,/data-remove-brokery-rate/);
assert.match(auth,/function tt_broker_profiles/);
assert.match(auth,/function tt_broker_profile/);
assert.match(auth,/function tt_brokery_amount/);
assert.match(workflows,/tt_broker_profile\(\$broker,\$date,'buying'\)/);
assert.match(bills,/tt_broker_profiles\(\(string\)\(\$soda\['sodaDate'\]/);
assert.match(bills,/function cb_brokery_amount/);
assert.match(bills,/\$brokerageGross=cb_brokery_amount\(\$brokeryRate,\$brokeryWeightKg,\$brokeryBags\)/);
assert.match(bills,/Per bag Buying Brokery/);
assert.match(bridge,/\x27bags\x27=>pr_number\(\$slip\[\x27bags\x27\]\s*\?\?\s*null\)/);
assert.match(lookup,/'bags'=>\(float\)/);
assert.match(billUi,/input\.readOnly=true/);
assert.match(billUi,/Buying Brokery is taken from the selected Soda broker/);
assert.doesNotMatch(workflows,/brokerageRsPer100Kg|brokerageRsPerMaund/);
assert.doesNotMatch(bundle,/'brokerage-ui\.js'/);
assert.doesNotMatch(bundle,/'commodity-kat-master-ui\.js'/);
assert.doesNotMatch(admin,/<label>Brokerage rule<input/);
assert.doesNotMatch(admin,/<label>Inventory account<input/);
assert.match(localSales,/tt_broker_profile\(\$broker,\$date,'selling'\)/);
assert.match(localSales,/tt_brokery_amount\(\$sellingRate,\$kg,\$bags\)/);
assert.match(localSalePosting,/ls_line\('5600',\$brokery/);
assert.match(localSalePosting,/ls_line\('2120',0,\$brokery/);
assert.match(admin,/"Indentor"/);
assert.match(auth,/function tt_indentor_profile/);
assert.match(exportsApp,/>Indentor<\/option>/);
assert.match(exportsApp,/Indentor Commission \/ MT/);
assert.match(exportsApp,/indentorCommissionPerMT/);
assert.match(exportsApp,/Enter the Indentor Commission \/ MT for this deal/);
assert.doesNotMatch(exportsApp,/Selling Broker/);
assert.doesNotMatch(exportAccounting,/tt_broker_profile\(\$broker,\$onBoard,'selling'\)/);
assert.doesNotMatch(exportAccounting,/sellingBrokeryAmount/);
assert.match(exportAccounting,/tt_indentor_profile\(\$indentor\)/);
assert.match(exportAccounting,/indentorEstimatedAmount/);
assert.match(exportReceipts,/EXPORT_INDENTOR_COMMISSION_ACCRUAL/);
assert.match(exportReceipts,/er_line\('5610',\$pkrAmount/);
assert.match(exportReceipts,/er_line\('2170',0,\$pkrAmount/);
assert.match(exportReceipts,/Estimated — loaded, awaiting full invoice payment/);
assert.match(exportReceipts,/creditAdviceRate/);
assert.match(chart,/"code": "5600"[\s\S]*"name": "Sales Brokery \/ Commission"/);
assert.match(chart,/"code": "5610"[\s\S]*"name": "Export Indentor Commission"/);
assert.match(chart,/"code": "2170"[\s\S]*"name": "Export Indentor Commission Payables"/);

const vm=require('node:vm');
const start=admin.indexOf('  function businessPartyMasterFieldsHtml(');
const end=admin.indexOf('  function toggleNewPartyRole(',start);
const editor=vm.runInNewContext(admin.slice(start,end)+'\nbusinessPartyMasterFieldsHtml',{
 MASTER_TYPES:[{id:'business_parties',fields:[{},{},{options:['Supplier','Broker','Indentor','Shipping Line / Carrier']}]}],
 brokeryProfile:()=>({buying:[],selling:[]}),serviceProviderProfile:()=>({}),masterInputId:i=>'m'+i,escapeHtml:String,state:{}
});
const markup=editor(['Fixture','','Supplier']);
const legacy=editor(['Fixture','','Supplier / BROKER | indentor, Shipping Line / Carrier; Legacy role']);
assert.match(markup,/value="Supplier" checked/);
for(const role of ['Broker','Indentor','Shipping Line / Carrier','Legacy role'])assert.ok(legacy.includes('value="'+role+'" checked'),role+' should survive editing a legacy party');
assert.doesNotMatch(legacy,/id="brokeryProfileSection" hidden/);

console.log('Local Broker Brokery and export Indentor commission audit passed.');
