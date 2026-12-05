(()=>{
'use strict';
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const money=new Intl.NumberFormat('en-PK',{minimumFractionDigits:2,maximumFractionDigits:2});
const statuses={REVIEW:'Review required',CHECKED:'Reviewed',OMIT:'Not applicable'};
let working,statement,panel,query,csrf,rows,editing,dirty,busy,notice='';
const display=value=>value===null||value===''?'—':money.format(value);
const signed=(row,field)=>row[field]===null||row[field]===''?null:Number(row[field])*Number(row.sign);
const total=()=>rows.reduce((sum,r)=>r.status==='OMIT'||r.pkr===null||r.pkr===''?sum:sum+signed(r,'pkr'),0);
const needsReview=r=>r.status!=='OMIT'&&(r.status==='REVIEW'||r.pkr===null||r.pkr==='');
const pending=()=>rows.filter(needsReview).length;
function currentRows(){
 const saved=working.saved;
 if(!saved)return structuredClone(working.source.rows);
 if(saved.fingerprint===working.source.fingerprint)return structuredClone(saved.rows);
 const previous=new Map(saved.rows.map(r=>[r.id,r]));
 return working.source.rows.map(r=>{
  const prior=previous.get(r.id);
  return prior?.original?.stamp===r.stamp?structuredClone(prior):{...r,status:'REVIEW'};
 }).concat(saved.rows.filter(r=>r.id.startsWith('MANUAL-')));
}
function addRow(){
 const token=window.crypto.randomUUID();
 rows.push({id:'MANUAL-'+token,heading:'',sign:-1,pkr:null,usd:null,status:'REVIEW',source:'',basis:''});
 dirty=true;
 draw();
 panel.querySelector('[data-id="'+token+'"] [data-field="heading"]')?.focus();
}
function rowHtml(r){
 const warning=needsReview(r)?'<strong class="pnlReview">Review required</strong> ':'';
 const details=[r.source,r.basis].filter(Boolean).join(' · ');
 if(!editing)return '<tr><td class="pnlSign '+(r.sign<0?'pnlMinus':'pnlPlus')+'">'+(r.sign<0?'−':'+')+'</td><td>'+warning+esc(r.heading)+(details?'<small>'+esc(details)+'</small>':'')+'</td><td class="number">'+(r.status==='OMIT'?'—':display(r.usd))+'</td><td class="number">'+(r.status==='OMIT'?'—':display(r.pkr))+'</td><td>'+esc(statuses[r.status])+'</td></tr>';
 return '<tr data-row="'+esc(r.id)+'" data-id="'+esc(r.id.replace(/^MANUAL-/,''))+'"><td><div class="pnlSigns">'+
  '<button type="button" class="pnlPlus" data-sign="1" aria-label="Add amount" aria-pressed="'+(r.sign===1)+'">+</button>'+
  '<button type="button" class="pnlMinus" data-sign="-1" aria-label="Deduct amount" aria-pressed="'+(r.sign===-1)+'">−</button></div></td><td>'+
  '<span data-review-required '+(needsReview(r)?'':'hidden')+' class="pnlReview"><strong>Review required</strong></span>'+
  '<input data-field="heading" aria-label="Expense or income heading" maxlength="220" value="'+esc(r.heading)+'">'+
  (details?'<small>'+esc(details)+'</small>':'')+'</td>'+
  ['usd','pkr'].map(field=>'<td><input type="number" inputmode="decimal" min="0" step="0.01" data-field="'+field+'" aria-label="'+field.toUpperCase()+' amount" value="'+esc(r[field]??'')+'"></td>').join('')+
  '<td><select data-field="status" aria-label="Review status">'+Object.entries(statuses).map(([value,label])=>'<option value="'+value+'" '+(value===r.status?'selected':'')+'>'+label+'</option>').join('')+'</select>'+
  (r.id.startsWith('MANUAL-')?'<button type="button" class="pnlRemove" data-remove>Remove</button>':'')+'</td></tr>';
}
function updateTotal(){
 const n=pending();panel.querySelector('[data-pnl-total]').textContent=(n?'Known subtotal':'Shipment profit / loss')+' · PKR '+money.format(total());
 panel.querySelector('[data-pnl-count]').textContent=n?n+' line'+(n===1?'':'s')+' require review.':'';
}
function draw(){
 const saved=working.saved,stale=saved&&saved.fingerprint!==working.source.fingerprint;
 panel.innerHTML='<div class="pnlWorkingHeader"><h2>Shipment P&amp;L working</h2>'+
  (!editing&&working.canWrite?'<button type="button" data-edit-pnl>'+(saved?'Edit working':'Prepare working')+'</button>':'')+'</div>'+
  '<p class="pnlMessage" role="status">'+esc(notice||(stale?'Shipment figures changed. Review the current sources before saving again.':saved?'Saved working · '+(saved.savedBy||'Authorised user'):'Suggested figures'))+'</p>'+
  '<div class="tableWrap"><table class="pnlWorkingTable"><thead><tr><th>+ / −</th><th>Heading</th><th>USD</th><th>PKR</th><th>Status</th></tr></thead><tbody>'+rows.map(rowHtml).join('')+'</tbody></table></div>'+
  '<p><strong data-pnl-total></strong> <span data-pnl-count></span></p>'+
  (editing?'<div class="pnlWorkingActions"><button type="button" class="pnlPlus" data-add-pnl>+ Add expense</button> <button type="button" data-save-pnl>Save P&amp;L working</button> <button type="button" data-cancel-pnl>Cancel</button></div>':'');
 updateTotal();
}
async function save(){
 if(busy)return;
 busy=true;
 const button=panel.querySelector('[data-save-pnl]');button.disabled=true;
 try{
  const response=await fetch('/api/business_reports.php?'+query,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},
   body:JSON.stringify({csrf,rows,version:working.saved?.version||0,fingerprint:working.source.fingerprint})});
  const result=await response.json();
  if(!response.ok||!result.ok)throw Error(result.error||'P&L working could not be saved.');
  working=result.working;rows=currentRows();editing=false;dirty=false;notice='P&L working saved.';draw();
 }catch(e){panel.querySelector('.pnlMessage').textContent=e.message;}
 finally{busy=false;if(button.isConnected)button.disabled=false;}
}
function mount(output,options){
 working=options.working;statement=options.statement;query=options.query;csrf=options.csrf;editing=false;dirty=false;busy=false;notice='';
 rows=currentRows();
 const details=document.createElement('details');const summary=document.createElement('summary');summary.textContent='Source report and reconciliation';
 details.append(summary,...output.childNodes);
 panel=document.createElement('section');panel.className='pnlWorking reportSection';output.append(panel,details);draw();
 panel.addEventListener('input',event=>{
  const el=event.target,field=el.dataset.field,tr=el.closest('[data-row]');
  if(!tr||!field)return;
  const row=rows.find(r=>r.id===tr.dataset.row);
  row[field]=el.value;dirty=true;
  if(field==='status'||field==='pkr')tr.querySelector('[data-review-required]').hidden=!needsReview(row);
  updateTotal();
 });
 panel.addEventListener('click',event=>{
  const button=event.target.closest('button');if(!button||busy)return;
  const tr=button.closest('[data-row]');
  if(button.matches('[data-edit-pnl]')){editing=true;draw();panel.querySelector('[data-field="heading"]')?.focus();}
  if(button.matches('[data-add-pnl]'))addRow();
  if(button.matches('[data-save-pnl]'))void save();
  if(button.matches('[data-cancel-pnl]')&&discard()){editing=false;dirty=false;rows=currentRows();draw();}
  if(button.matches('[data-remove]')){rows=rows.filter(r=>r.id!==tr.dataset.row);dirty=true;draw();}
  if(button.matches('[data-sign]')){
   rows.find(r=>r.id===tr.dataset.row).sign=Number(button.dataset.sign);dirty=true;
   tr.querySelectorAll('[data-sign]').forEach(b=>b.setAttribute('aria-pressed',String(b===button)));updateTotal();
  }
 });
}
function discard(){return !busy&&(!dirty||window.confirm('Discard unsaved changes to the P&L working?'));}
function print(){
 if(!working||!panel?.isConnected)return false;
 const printout=document.createElement('main');printout.className='pnlPrintOnly';printout.id='ttShipmentPnlPrint';
 const lot=statement.shipment;
 printout.innerHTML='<h1>Shipment Profit &amp; Loss</h1><h2>'+esc(lot.contract+' / '+lot.lot)+'</h2><p>'+esc(lot.customer)+' · '+esc(statement.date.split('-').reverse().join('-'))+'</p>'+
  '<table><thead><tr><th>Heading</th><th>USD</th><th>PKR</th></tr></thead><tbody>'+rows.filter(r=>r.status!=='OMIT').map(r=>
   '<tr><td>'+(r.sign<0?'−':'+')+' '+esc(r.heading||'Expense')+(needsReview(r)?' · Review required':'')+'</td><td>'+display(r.usd)+'</td><td>'+display(r.pkr)+'</td></tr>').join('')+
  '<tr><th>'+(pending()?'Known subtotal':'Shipment profit / loss')+'</th><td></td><th>'+money.format(total())+'</th></tr></tbody></table>';
 document.body.append(printout);document.body.classList.add('printShipmentWorking');
 const title=document.title;
 document.title=window.TT_DOCUMENT_NAME?.name({company:lot.seller,party:lot.customer,title:'Shipment Profit and Loss',reference:lot.lot,date:statement.date})||('Shipment Profit and Loss - '+lot.lot);
 try{window.print();}finally{document.title=title;printout.remove();document.body.classList.remove('printShipmentWorking');}
 return true;
}
function csv(){
 if(!working||!panel?.isConnected)return null;
 return [['Heading','USD','PKR','Status'],...rows.map(r=>[r.heading,r.status==='OMIT'?'':signed(r,'usd'),r.status==='OMIT'?'':signed(r,'pkr'),statuses[r.status]]),
  [pending()?'Known subtotal':'Shipment profit / loss','',total(),'']];
}
window.TT_SHIPMENT_PNL={mount,discard,print,csv};
})();
