(() => {
  'use strict';

  const saleTypes = {
    'by-products': 'By-products',
    local: 'Local Sales',
    exporter: 'Fellow Exporter Sales'
  };
  const formatWeight = new Intl.NumberFormat('en-PK', { maximumFractionDigits: 3 });
  const text = (...values) => values.map(value => String(value ?? '').trim()).find(Boolean) || '';
  const historicalByProduct = /^(?:B2(?:\s*[—-].*)?|B2 \/ BROKEN|BROKEN(?:\s*[—-].*)?|B3|CSR|B2 CSR|PADDY|POWDER|SWEEPING|STONE \/ SUTLI \/ DUST)$/iu;

  function savedBrand(sale, load) {
    const explicit = text(load.brand, sale.brand);
    if (explicit) return explicit;
    // Historical stock names stored the brand after the product or variety.
    const product = text(sale.product, sale.displayName, sale.stockSourceName);
    if (!/^(?:B2\b|Ready Rice\b)/i.test(product)) return '';
    for (const name of [sale.stockSourceName, sale.displayName, sale.product]) {
      const parts = text(name).split(/\s+[—–]\s+/);
      if (parts.length < 2) continue;
      const last = parts.at(-1);
      if (!/^(?:Ready Rice|B2(?: Sortex Broken)?|Finished Rice)$/i.test(last)) return last;
    }
    return '';
  }

  function collectRows(sales, exporterSales) {
    const rows = [];
    for (const [source, records] of [['local', sales], ['exporter', exporterSales]]) {
      for (const sale of records) {
        if (!sale || sale.cancelled || /^cancelled$/i.test(sale.status || '')) continue;
        if (!stockScopeMatches({ ...sale, entity: text(sale.entity, sale.accountEntity) })) continue;
        const byProduct = sale.byProductSale ?? historicalByProduct.test(text(sale.product));
        const type = source === 'exporter' ? 'exporter' : byProduct ? 'by-products' : 'local';
        const loads = (source === 'exporter' ? sale.containers : sale.loads) || [];
        for (const load of loads) {
          if (!load || load.cancelled || /^cancelled$/i.test(load.status || '')) continue;
          const date = text(load.date, text(load.gateTime).slice(0, 10));
          const kg = stockCargoKg(load, source);
          rows.push({
            type, date, kg: Number.isFinite(kg) && kg > 0 ? kg : null,
            reference: text(sale.soda, sale.ref, sale.exporterDealId),
            buyer: text(sale.party, sale.buyer), product: text(sale.displayName, sale.product),
            brand: savedBrand(sale, load), truck: text(load.truck, load.t),
            container: text(load.container, load.c), gatePass: text(load.gatePassRef),
            bags: text(load.bags, load.b), issue: text(load.issue)
          });
        }
      }
    }
    return rows.sort((a, b) => b.date.localeCompare(a.date) || a.reference.localeCompare(b.reference));
  }

  function mount() {
    const tiles = document.querySelector('#reports .report-icons');
    const reportArea = document.getElementById('reportArea');
    if (!tiles || !reportArea) return;

    const tile = document.createElement('button');
    tile.type = 'button';
    tile.className = 'tile';
    tile.innerHTML = '<div class="ico" aria-hidden="true">🚚</div><div class="label">Sales Loading Reports</div>';
    tiles.append(tile);

    const panel = document.createElement('div');
    panel.className = 'reportbox card hidden';
    panel.innerHTML = `<h3>Sales Loading Report</h3>
      <div class="r5">
        <div><label for="salesLoadingType">Sale Type</label><select id="salesLoadingType"><option value="">All</option>${Object.entries(saleTypes).map(([key, label]) => `<option value="${key}">${label}</option>`).join('')}</select></div>
        <div><label for="salesLoadingFrom">From</label><input id="salesLoadingFrom" data-optional-date type="date"></div>
        <div><label for="salesLoadingTo">To</label><input id="salesLoadingTo" data-optional-date type="date"></div>
        <div><label for="salesLoadingBrand">Brand</label><select id="salesLoadingBrand"></select></div>
        <div><button type="button" class="sec" id="salesLoadingRefresh">Refresh</button></div>
      </div>
      <p role="status"></p>
      <div style="overflow:auto"><table>
        <thead><tr><th>Date</th><th>Sale Type</th><th>Sale / Agreement</th><th>Buyer</th><th>Product</th><th>Brand</th><th>Truck</th><th>Container</th><th>Loaded kg</th><th>Bags</th><th>Gate Pass</th></tr></thead>
        <tbody></tbody>
      </table></div>`;
    reportArea.append(panel);

    const query = selector => panel.querySelector(selector);
    const from = query('#salesLoadingFrom');
    const to = query('#salesLoadingTo');
    const type = query('#salesLoadingType');
    const brand = query('#salesLoadingBrand');
    const status = query('[role="status"]');
    const body = query('tbody');
    const refresh = query('#salesLoadingRefresh');
    let rows = [];
    let available = false;

    function draw() {
      if (!available) return;
      const matchingType = rows.filter(row => !type.value || row.type === type.value);
      const previousBrand = brand.value;
      const brands = new Map();
      for (const row of matchingType) if (row.brand) brands.set(row.brand.toUpperCase(), row.brand);
      brand.replaceChildren(new Option('All Brands', ''), new Option('Brand not recorded', 'missing'));
      for (const [key, label] of [...brands].sort((a, b) => a[1].localeCompare(b[1]))) brand.add(new Option(label, 'brand:' + key));
      brand.value = [...brand.options].some(option => option.value === previousBrand) ? previousBrand : '';
      if (from.value && to.value && from.value > to.value) {
        body.replaceChildren();
        status.textContent = 'Choose a valid date range.';
        return;
      }
      const shown = matchingType.filter(row =>
        (!from.value || row.date >= from.value) && (!to.value || row.date && row.date <= to.value) &&
        (!brand.value || (row.brand ? 'brand:' + row.brand.toUpperCase() : 'missing') === brand.value)
      );
      const tableRows = shown.map(row => {
        const tr = document.createElement('tr');
        const ref = [row.reference, row.issue].filter(Boolean).join(' · ');
        for (const value of [row.date, saleTypes[row.type], ref, row.buyer, row.product, row.brand || 'Brand not recorded', row.truck, row.container, row.kg === null ? '' : formatWeight.format(row.kg), row.bags, row.gatePass]) {
          tr.insertCell().textContent = value || '—';
        }
        return tr;
      });
      body.replaceChildren(...tableRows);
      const total = shown.reduce((sum, row) => sum + (row.kg || 0), 0);
      status.textContent = shown.length ? `${shown.length} load${shown.length === 1 ? '' : 's'} · ${formatWeight.format(total)} kg recorded` : 'No saved loads match these filters.';
    }

    async function load() {
      refresh.disabled = true;
      available = false;
      body.replaceChildren();
      status.textContent = 'Loading saved dispatches…';
      try {
        await window.TT_SHARED_SYNC.refresh({ keys: [STORE_LOCALSALES, STORE_EXPORTERSALE] });
        rows = collectRows(get(STORE_LOCALSALES, []), get(STORE_EXPORTERSALE, []));
        available = true;
        draw();
      } catch (error) {
        status.textContent = error.message || 'Could not load saved dispatches. Try Refresh.';
      } finally {
        refresh.disabled = false;
      }
    }

    for (const field of [from, to, type, brand]) field.addEventListener('change', draw);
    refresh.addEventListener('click', load);
    const showReport = window.showReport;
    window.showReport = function (id) {
      panel.classList.add('hidden');
      return showReport.call(this, id);
    };
    tile.addEventListener('click', () => {
      for (const report of reportArea.querySelectorAll('.reportbox')) report.classList.toggle('hidden', report !== panel);
      if (!from.value && !to.value) {
        to.value = today();
        from.value = to.value.slice(0, 7) + '-01';
      }
      if (!refresh.disabled) void load();
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
  else mount();
})();
