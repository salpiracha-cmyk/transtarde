(() => {
  'use strict';
  if (window.TT_SHARED_READS) return;
  const pending = new Map(), nativeFetch = window.fetch.bind(window);
  const routes = new Set(['accounts_dashboard.php','journal_vouchers.php','accounts_ledger_browser.php','business_reports.php','export_receipts.php','tg_export_accounts_receipts.php','masters.php','mill_versions.php','operations.mysql.php','rice_ledger.php','directors_trading.php','group_management.php','local_sales_payments.php']);
  const invalidate = () => pending.clear();
  window.TT_SHARED_READS = {invalidate};

  function waitForRetry(delay, signal) {
    return new Promise((resolve, reject) => {
      signal?.throwIfAborted();
      const timer = setTimeout(() => {
        signal?.removeEventListener('abort', abort);
        resolve();
      }, delay);
      function abort() {
        clearTimeout(timer);
        reject(signal.reason);
      }
      signal?.addEventListener('abort', abort, {once:true});
    });
  }

  async function fetchReport(input, options, isCurrent = () => true) {
    const response = await nativeFetch(input, options);
    if (response.status !== 429 || response.headers.get('X-TT-Report-Busy') !== '1') return response;
    const seconds = Number(response.headers.get('Retry-After'));
    if (!Number.isInteger(seconds) || seconds < 1 || seconds > 5 || !isCurrent()) return response;
    // Retry the blocked read once. Spread retries from different tabs and keep writes single-shot.
    await waitForRetry(seconds * 1000 + Math.random() * 750, options.signal);
    return isCurrent() ? nativeFetch(input, options) : response;
  }
  window.fetch = (input, options = {}) => {
    const isRequest = typeof Request !== 'undefined' && input instanceof Request;
    if (!isRequest && typeof input !== 'string' && !(input instanceof URL)) return nativeFetch(input, options);
    const url = new URL(isRequest ? input.url : input, location.href), method = String(options.method || (isRequest ? input.method : 'GET')).toUpperCase();
    if (url.origin !== location.origin) return nativeFetch(input, options);
    if (!['GET','HEAD'].includes(method)) {
      invalidate();
      return nativeFetch(input, options).finally(invalidate);
    }
    if (isRequest || method !== 'GET' || !url.pathname.startsWith('/api/') || !routes.has(url.pathname.split('/').pop())) return nativeFetch(input, options);
    if (options.signal) return fetchReport(input, options);
    const headers = [...new Headers(options.headers).entries()].sort();
    const key = JSON.stringify([url.href, headers, options.credentials, options.cache, options.mode, options.redirect, options.integrity]);
    let request = pending.get(key);
    if (!request) {
      request = fetchReport(input, options, () => pending.get(key) === request).finally(() => { if (pending.get(key) === request) pending.delete(key); });
      pending.set(key, request);
    }
    // Every consumer owns its response body; completed responses are never cached.
    return request.then(response => response.clone());
  };
})();
