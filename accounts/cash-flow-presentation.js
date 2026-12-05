(()=>{'use strict';
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),money=v=>Number(v).toLocaleString('en-PK',{minimumFractionDigits:2,maximumFractionDigits:2});
const rateText=v=>Number(v).toLocaleString('en-PK',{minimumFractionDigits:2,maximumFractionDigits:6});
const round=n=>Math.sign(n)*Math.round(Math.abs(n)*100+1e-8)/100;
const symbol=c=>c==='USD'?'$':c;
function rate(currency,rates){const n=currency==='PKR'?1:Number(rates?.[currency]);return Number.isFinite(n)&&n>0?n:null;}
function amountPKR(row,rates){const fx=rate(row.currency,rates);return row.amount!==null&&row.amount!==''&&Number.isFinite(Number(row.amount))&&fx!==null?round(Number(row.amount)*fx):null;}
function total(rows,rates){let sum=0;const missing=new Set();for(const r of rows){if(r.excluded)continue;const value=amountPKR(r,rates);if(value===null)missing.add(rate(r.currency,rates)===null?r.currency+' → PKR':r.label+' amount');else sum=round(sum+value);}return {amount:missing.size?null:sum,missing:[...missing]};}
function bankBalances(rows){const groups=new Map(),out=[];for(const row of rows){if(row.account!=='1110'||!row.bankAccountId){out.push(row);continue;}const key=JSON.stringify([row.entity,row.currency,row.bankAccountId]);let balance=groups.get(key);if(!balance){balance={...row,label:row.bankLabel?'Bank Accounts — '+row.bankLabel:row.label,amount:0};groups.set(key,balance);out.push(balance);}balance.amount=balance.amount===null||row.amount===null?null:round(balance.amount+Number(row.amount));}return out;}
function sections(rows){const included=bankBalances(rows.filter(r=>!r.excluded));if(included.some(r=>r.cashflowSection))return [
 {key:'banks',title:'Bank balances',rows:included.filter(r=>r.cashflowSection==='banks')},
 {key:'receivables',title:'Customer receipts · by party',rows:included.filter(r=>r.cashflowSection==='customers')},
 {key:'advances',title:'Advances recoverable · by party',rows:included.filter(r=>r.cashflowSection==='advances'||r.cashflowSection==='suppliers'&&r.amount>0)},
 {key:'liabilities',title:'Payments outstanding · by party',rows:included.filter(r=>r.cashflowSection==='suppliers'&&(r.amount===null||r.amount<0))},
 {key:'estimates',title:'Estimated bills outstanding',rows:included.filter(r=>r.cashflowSection==='estimates')},
 {key:'adjustments',title:'Reviewed adjustments',rows:included.filter(r=>r.type==='ADJUSTMENT')}
 ].filter(s=>s.rows.length);return [
 {key:'banks',title:'Bank balances',rows:included.filter(r=>['1110','1120'].includes(r.account))},
 {key:'receivables',title:'Recorded receivables',rows:included.filter(r=>r.account?.startsWith('12'))},
 {key:'liabilities',title:'Recorded liabilities',rows:included.filter(r=>r.account?.startsWith('2'))},
 {key:'other',title:'Stock and other balances',rows:included.filter(r=>!['1110','1120'].includes(r.account)&&!r.account?.startsWith('12')&&!r.account?.startsWith('2'))}
 ].filter(s=>s.rows.length);}

function reviewRows(rows,reviews={}){
 return rows.map(row=>{
  const review=reviews[row.id];
  if(!review||review.stamp!==row.reviewStamp)return row;
  return {...row,systemAmount:row.amount,amount:review.amount===''?row.amount:Number(review.amount),cashflowReview:review};
 });
}
function reviewControl(row){
 const r=row.cashflowReview||{};
 const bags=row.sourceKind==='BAGS'&&row.quantity>0;
 return '<details class="cashReview" '+(bags&&row.reviewRequired?'open':'')+'><summary>'+(row.reviewRequired?'Review required':'Review / edit')+'</summary>'+
  (bags?'<label>Gross price per bag ('+esc(row.currency)+') · '+rateText(row.quantity)+' unbilled bags<input type="number" step="any" min="0.000001" data-cash-bag-rate value="'+esc(r.bagRate??'')+'" placeholder="Enter price per bag"></label>':'')+
  '<label>Amount to use ('+esc(row.currency)+')<input type="number" step="0.01" data-cash-amount value="'+esc(r.bagRate?'':r.amount??'')+'" placeholder="Use suggestion"></label>'+
  '<label>Reason for override<input type="text" maxlength="500" data-cash-reason value="'+esc(r.reason??'')+'"></label>'+
  '<label>Expected date<input type="date" data-cash-due value="'+esc(r.due??'')+'"></label>'+
  '<label><input type="checkbox" data-cash-accept '+(r.accepted?'checked':'')+'> Use suggestion</label></details>';
}
function tables(rows,rates,editable=false){
 return sections(rows).map(s=>{
  const body=s.rows.map(r=>{
   const fx=rate(r.currency,rates),converted=amountPKR(r,rates),id=esc(r.id||r.label);
   const original=Object.hasOwn(r,'systemAmount')?r.systemAmount:r.amount;
   const source=original===null?'Amount required':esc(symbol(r.currency))+' '+money(original);
   const note=r.cashflowReview;
   const detail=note?[
    note.amount!==''?'Reviewed amount '+symbol(r.currency)+' '+money(r.amount):note.accepted?'Suggestion accepted':'',
    note.due?'Expected '+(window.TT_DATE?.display(note.due)||note.due):'',note.reason
   ].filter(Boolean).join(' · '):'';
   const label=(r.estimateStatus==='ESTIMATE'?'<strong>ESTIMATE</strong> · ':'')+esc(r.label);
   const rateCell=r.currency==='PKR'?'—':editable?
    '<label class="cashRateLabel"><span>'+esc(r.currency==='AED'&&r.account==='1110'?'AED bank rate':r.currency+' rate')+'</span><input type="number" min="0.000001" step="any" data-cash-rate="'+esc(r.currency)+'" aria-label="'+esc(r.currency+' to PKR rate — '+r.label)+'" value="'+esc(rates?.[r.currency]??'')+'" placeholder="Rate required"></label>':
    fx===null?'Rate required':rateText(fx);
   return '<tr data-cash-row="'+id+'"><td>'+esc(r.entity)+'</td><td>'+label+(r.reviewRequired?'<div>'+esc(r.basis)+'</div>':'')+
    (editable?reviewControl(r):detail?'<div>'+esc(detail)+'</div>':'')+'</td><td class="cashNumber">'+source+'</td><td>'+rateCell+
    '</td><td class="cashNumber" data-cash-pkr="'+id+'">'+(converted===null?'Required':money(converted))+'</td></tr>';
  }).join('');
  const subtotal=total(s.rows,rates).amount;
  return '<section class="cashSection"><h2>'+esc(s.title)+'</h2><div class="tableWrap"><table class="cashPkrTable"><thead><tr><th>Company</th><th>Account</th><th>Original balance</th><th>Rate · PKR per unit</th><th>Amount PKR</th></tr></thead><tbody>'+
   body+'</tbody><tfoot><tr><th colspan="4">'+esc(s.title)+' · PKR</th><th class="cashNumber" data-cash-subtotal="'+s.key+'">'+
   (subtotal===null?'Rate / amount required':money(subtotal))+'</th></tr></tfoot></table></div></section>';
 }).join('');
}
function update(root,rows,rates){const mapped=new Map(bankBalances(rows.filter(r=>!r.excluded)).map(r=>[String(r.id||r.label),r]));root.querySelectorAll('[data-cash-pkr]').forEach(el=>{const r=mapped.get(el.dataset.cashPkr),v=r?amountPKR(r,rates):null;el.textContent=v===null?'Required':money(v);});for(const s of sections(rows)){const el=root.querySelector('[data-cash-subtotal="'+s.key+'"]');if(el){const v=total(s.rows,rates).amount;el.textContent=v===null?'Rate / amount required':money(v);}}root.querySelectorAll('[data-cash-rate]').forEach(el=>el.setAttribute('aria-invalid',String(rate(el.dataset.cashRate,rates)===null)));}
window.TT_CASHFLOW_PRESENTATION={money,symbol,rate,round,amountPKR,total,bankBalances,sections,tables,update,reviewRows};
})();
