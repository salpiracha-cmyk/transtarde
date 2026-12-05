(() => {
  'use strict';
  const config = window.TT_ANNUAL_ZAKAT;
  const el = id => document.getElementById(id);
  const form = el('azForm');
  const lines = el('azLines');
  const currencyFormat = new Intl.NumberFormat('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const types = {
    PROPERTY: 'Property', FIXED_ASSET: 'Other trading fixed asset', TRADING_STOCK: 'Trading stock',
    GOLD: 'Gold', SHARES: 'Shares', SALES_TAX: 'Sales tax', LOAN: 'Loan given', OTHER: 'Other adjustment'
  };
  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const money = amount => amount === null || amount === undefined ? '—' : currencyFormat.format(amount);
  const displayDate = date => date.split('-').reverse().join('-');
  const round = amount => Math.sign(amount) * Math.round(Math.abs(amount) * 100 + 1e-8) / 100;
  const number = value => value === '' || value == null || !Number.isFinite(Number(value)) ? null : Number(value);
  const key = () => globalThis.crypto?.randomUUID?.() ?? Date.now().toString(36)+'-'+Math.random().toString(36).slice(2);
  const options = (choices, selected) => Object.entries(choices).map(([value, title]) =>
    '<option value="'+esc(value)+'"'+(value===selected?' selected':'')+'>'+esc(title)+'</option>').join('');
  let data, rows = [], editing = false, busy = false, dirty = false, pendingBody;
  const query = date => new URLSearchParams({kind:'ZAKAT', worksheet:'1', origin:config.origin, date});
  const read = async (date, body) => {
    const response = await fetch('/api/group_management.php?'+query(date), body ?
      {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body)} :
      {cache:'no-store'});
    const result = await response.json();
    if (!response.ok || !result.ok) throw new Error(result.error || 'Could not open the Zakat worksheet.');
    return result;
  };
  function message(text, error = false) {
    el('azStatus').textContent = text;
    el('azStatus').classList.toggle('az-error', error);
  }
  function amount(row) {
    const fx = row.currency === 'PKR' ? 1 : number(data.source.rates[row.currency]);
    let result = number(row.amount);
    if (row.type === 'GOLD') {
      const grams = number(row.grams), rate = number(row.rate);
      result = grams > 0 && rate > 0 ? grams * rate / (row.unit === 'TOLA' ? config.gramsPerTola : 1) : null;
    }
    if (result === null || result < 0 || !(fx > 0)) return null;
    return round(result * fx * (row.sign === '-' ? -1 : 1));
  }
  function nameField(label, field, value, attributes = '') {
    return '<label><span>'+esc(label)+'</span><input data-field="'+field+'" value="'+esc(value)+'" '+attributes+'></label>';
  }
  function rowInputs(row) {
    const asset = data.source.assets.find(entry => entry.id === row.id);
    const property = row.type === 'PROPERTY' || row.type === 'FIXED_ASSET';
    const currency = '<label><span>Currency</span><select data-field="currency">'+options({PKR:'PKR',AED:'AED',USD:'USD'},row.currency)+'</select></label>';
    const valuation = row.type === 'GOLD' ?
      '<div class="az-gold">'+nameField('Weight (grams)','grams',row.grams,'type="number" min="0.000001" step="any" required')+
      nameField('Purity','purity',row.purity,'maxlength="80" required')+
      nameField('Market rate','rate',row.rate,'type="number" min="0.000001" step="any" required')+
      '<label><span>Rate per</span><select data-field="unit">'+options({GRAM:'Gram',TOLA:'Tola'},row.unit||'GRAM')+'</select></label>'+currency+'</div>' :
      '<div class="az-value">'+nameField(property?'Market value':'Amount','amount',row.amount,'type="number" min="0" step="0.01" required')+currency+'</div>';
    const hint = asset ? '<small>Register '+esc(asset.source)+(asset.purchaseCost===null?'':' · Purchase cost '+esc(asset.currency)+' '+money(asset.purchaseCost))+'</small>' : '';
    return '<td data-label="+ / −"><select class="az-sign" data-field="sign" aria-label="Add or deduct">'+options({'+':'+ Add','-':'− Deduct'},row.sign)+'</select></td>'+
      '<td data-label="Type">'+(asset?esc(types[asset.type]):'<select data-field="type" aria-label="Line type">'+options(types,row.type)+'</select>')+'</td>'+
      '<td data-label="Description / owner">'+nameField('Description','label',row.label,'maxlength="300" required')+
      nameField('Owner','owner',row.owner,'maxlength="180" '+(row.type==='GOLD'?'required':''))+hint+'</td>'+
      '<td data-label="Value">'+valuation+'</td>';
  }
  function textCells(row) {
    let value = row.type === 'GOLD' ?
      esc(row.grams)+' g · '+esc(row.purity)+' · '+esc(row.currency)+' '+money(row.rate)+' / '+(row.unit==='TOLA'?'tola':'gram') :
      esc(row.currency)+' '+money(row.amount);
    return '<td data-label="+ / −">'+(row.sign==='-'?'−':'+')+'</td><td data-label="Type">'+esc(types[row.type])+'</td>'+
      '<td data-label="Description / owner">'+esc(row.label)+(row.owner?'<small>'+esc(row.owner)+'</small>':'')+'</td><td data-label="Value">'+value+'</td>';
  }
  function cashRow() {
    const cash = data.source.cash;
    const value = cash.amountPKR;
    return '<tr class="az-cash"><td data-label="+ / −">'+(value<0?'−':'+')+'</td><td data-label="Type">Cash Flow</td>'+
      '<td data-label="Description">Net company cash position<small>'+ (cash.saved?'Saved Cash Flow':'Company Cash Flow')+' · '+displayDate(cash.date)+'</small></td>'+
      '<td data-label="Value">PKR</td><td data-label="PKR" class="az-number">'+money(value)+'</td><td class="az-empty"></td></tr>';
  }
  function tableRows(isEditing) {
    return cashRow()+rows.map(row => '<tr data-id="'+esc(row.id)+'">'+(isEditing?rowInputs(row):textCells(row))+
      '<td data-label="PKR" class="az-number" data-row-total>'+money(amount(row))+'</td>'+
      (isEditing?'<td class="az-remove-cell"><button class="az-remove" type="button" data-remove aria-label="Remove line">×</button></td>':'<td class="az-empty"></td>')+'</tr>').join('');
  }
  function ledger() {
    const dest = el('azLedger'), summary = data.summary;
    const control = summary?.controlLedger;
    dest.hidden = !control?.assessmentRecorded && !data.summaryError;
    dest.innerHTML = data.summaryError ? '<p>'+esc(data.summaryError)+'</p>' : !control?.assessmentRecorded ? '' :
      '<h2>TTI Zakat Ledger</h2><div class="tableWrap"><table><thead><tr><th>Date</th><th>Reference</th><th>Description</th><th>Debit PKR</th><th>Credit PKR</th><th>Balance PKR</th></tr></thead><tbody>'+
      control.rows.map(row=>'<tr><td>'+esc(displayDate(row.date))+'</td><td>'+esc(row.reference)+'</td><td>'+esc(row.description)+
        '</td><td class="az-number">'+money(row.debitPKR)+'</td><td class="az-number">'+money(row.creditPKR)+'</td><td class="az-number">'+money(row.balancePKR)+'</td></tr>').join('')+
      '</tbody></table></div>'+(summary.paymentWarnings||[]).map(w=>'<p>'+esc(w)+'</p>').join('');
  }
  function totals() {
    let net = data.source.cash.amountPKR;
    for (const row of rows) {
      const calculated = amount(row);
      if (net===null || calculated===null) net = null;
      else net = round(net+calculated);
    }
    for (const cell of lines.querySelectorAll('[data-row-total]')) {
      cell.textContent = money(amount(rows.find(row => row.id===cell.closest('tr').dataset.id)));
    }
    el('azNet').textContent = net===null ? 'Value required' : 'PKR '+money(net);
    el('azDue').textContent = net===null ? '—' : 'PKR '+money(round(Math.max(0,net)*.025));
    el('azPost').disabled = busy || net===null;
  }
  function draw() {
    form.hidden = Boolean(data.legacy);
    el('azLegacy').hidden = !data.legacy;
    el('azLegacyLink').href = '?'+query(data.date)+'&view=sections';
    el('azCashLink').href = 'cash-flow.php?origin='+encodeURIComponent(config.origin)+'&date='+encodeURIComponent(data.date);
    el('azSaved').innerHTML = '<option value="">Choose an assessment</option>'+
      [...data.records].sort().reverse().map(date => '<option value="'+esc(date)+'"'+(date===data.date?' selected':'')+'>'+esc(displayDate(date))+'</option>').join('');
    el('azPrint').hidden = Boolean(data.legacy);
    el('azPrintDate').textContent = 'TTI · BRM · TG  |  '+displayDate(data.date);
    document.title = window.TT_DOCUMENT_NAME?.name({company:'TTI',title:'Annual Zakat',date:data.date}) || 'Annual Zakat · '+displayDate(data.date);
    if (data.legacy) { ledger(); return; }
    el('azYear').disabled = !editing || Boolean(data.sheet);
    el('azRamadan').disabled = !editing;
    el('azPost').hidden = !editing;
    el('azAmend').hidden = editing || !data.sheet || !data.canEdit;
    el('azAdd').hidden = !editing;
    el('azRefresh').hidden = !editing || Boolean(data.sheet);
    el('azReasonLabel').hidden = !editing || !data.sheet;
    el('azReason').required = editing && Boolean(data.sheet);
    const missing = data.source.cash.missing;
    el('azSourceNotice').hidden = !missing.length;
    el('azSourceNotice').textContent = missing.length ? 'Cash Flow needs review · '+missing.join(', ') : '';
    lines.innerHTML = tableRows(editing);
    totals();
    ledger();
  }
  async function open(date) {
    if (busy || !date || (dirty && !window.confirm('Leave the changes on this worksheet?'))) return;
    busy = true;
    message('Opening assessment…');
    try {
      const result = await read(date);
      data = result;
      rows = (result.sheet?.rows ?? result.source?.assets ?? []).map(row=>({...row}));
      el('azDate').value = result.date;
      el('azYear').value = result.header.hijriYear || '';
      el('azRamadan').checked = Boolean(result.header.ramadanDateConfirmed);
      el('azReason').value = '';
      editing = !result.legacy && !result.sheet && result.canCreate;
      dirty = false;
      pendingBody = undefined;
      busy = false;
      draw();
      message(result.sheet ? 'Posted '+displayDate(result.sheet.savedAt.slice(0,10))+' · '+result.sheet.savedBy : '');
    } catch (error) { message(error.message, true); }
    finally { busy = false; }
  }
  lines.addEventListener('input', event => {
    const input = event.target;
    const row = rows.find(entry=>entry.id===input.closest('tr')?.dataset.id);
    if (!editing || !row || !input.dataset.field) return;
    row[input.dataset.field] = input.value;
    dirty = true;
    pendingBody = undefined;
    if (input.dataset.field==='type') {
      const tr = input.closest('tr');
      tr.innerHTML = rowInputs(row)+'<td data-label="PKR" class="az-number" data-row-total></td>'+
        '<td class="az-remove-cell"><button class="az-remove" type="button" data-remove aria-label="Remove line">×</button></td>';
      tr.querySelector('[data-field="type"]')?.focus({preventScroll:true});
    }
    totals();
  });
  lines.addEventListener('click', event => {
    if (!editing || !event.target.closest('[data-remove]')) return;
    const tr = event.target.closest('tr');
    rows = rows.filter(row=>row.id!==tr.dataset.id);
    const next = tr.nextElementSibling || tr.previousElementSibling;
    tr.remove();
    (next?.querySelector('[data-remove]') || el('azAdd')).focus({preventScroll:true});
    dirty = true;
    pendingBody = undefined;
    totals();
  });
  form.addEventListener('input', event => {
    if (editing && !lines.contains(event.target)) {
      dirty = true;
      pendingBody = undefined;
    }
  });
  el('azOpen').addEventListener('click',()=>open(el('azDate').value));
  el('azSaved').addEventListener('change',()=>open(el('azSaved').value));
  el('azRefresh').addEventListener('click', async ()=>{
    if (busy || !editing || data.sheet) return;
    busy = true;
    totals();
    message('Refreshing Cash Flow and assets…');
    try {
      const result = await read(data.date);
      if (result.sheet || result.legacy) throw new Error('An assessment was saved for this date. Open the saved assessment to compare.');
      const known = new Set(data.source.assets.map(row=>row.id));
      const eligible = new Set(result.source.assets.map(row=>row.id));
      const oldCount = rows.length;
      rows = rows.filter(row=>!known.has(row.id)||eligible.has(row.id));
      const newAssets = result.source.assets.filter(row=>!known.has(row.id));
      const removed = oldCount-rows.length;
      rows.push(...newAssets);
      data = result;
      pendingBody = undefined;
      draw();
      message('Sources refreshed.'+(removed?' '+removed+' asset line(s) are no longer eligible.':'')+
        (newAssets.length?' Review '+newAssets.length+' new asset line(s).':''));
    } catch (error) { message(error.message,true); }
    finally { busy = false; totals(); }
  });
  el('azAmend').addEventListener('click',()=>{
    editing = true;
    draw();
    el('azReason').focus();
  });
  el('azAdd').addEventListener('click',()=>{
    const row = {id:'MANUAL-'+key(), type:'OTHER', sign:'+', currency:'PKR', label:'', owner:'', amount:null};
    rows.push(row);
    lines.insertAdjacentHTML('beforeend','<tr data-id="'+esc(row.id)+'">'+rowInputs(row)+
      '<td data-label="PKR" class="az-number" data-row-total>—</td><td class="az-remove-cell"><button class="az-remove" type="button" data-remove aria-label="Remove line">×</button></td></tr>');
    lines.lastElementChild.querySelector('[data-field="type"]').focus();
    pendingBody = undefined;
    dirty = true;
    totals();
  });
  form.addEventListener('submit', async event=>{
    event.preventDefault();
    if (!editing || busy || !form.reportValidity()) return;
    pendingBody ??= {kind:'ZAKAT',action:'post-zakat-sheet',date:data.date,csrf:config.csrf,
      requestKey:key(),version:data.sheet?.version??0,sourceStamp:data.source.stamp,
      hijriYear:el('azYear').value,ramadanDateConfirmed:el('azRamadan').checked,reason:el('azReason').value,
      rows:rows.map(row=>({...row}))};
    busy = true;
    totals();
    message('Posting assessment…');
    try {
      data = await read(data.date,pendingBody);
      rows = data.sheet.rows.map(row=>({...row}));
      editing = false;
      dirty = false;
      pendingBody = undefined;
      draw();
      message('Posted to the TTI Zakat Ledger.');
    } catch (error) { message(error.message,true); }
    finally { busy = false; totals(); }
  });
  window.addEventListener('beforeprint',()=>{
    if (!data || data.legacy) return;
    const printable = el('azPrintBody');
    printable.innerHTML = '<h2>'+esc(el('azYear').value?el('azYear').value+' AH':'Assessment worksheet')+
      (editing?' · Working':'')+'</h2><table class="az-lines"><thead><tr><th>+/−</th><th>Type</th><th>Description / owner</th><th>Value</th><th>PKR</th><th></th></tr></thead><tbody>'+
      tableRows(false)+'</tbody></table><p>Net assessable value <strong>'+esc(el('azNet').textContent)+'</strong></p><p>Zakat at 2.5% <strong>'+esc(el('azDue').textContent)+'</strong></p>';
  });
  el('azPrint').addEventListener('click',()=>window.print());
  open(config.today);
})();
