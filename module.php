<?php
declare(strict_types=1);
require __DIR__ . '/auth_store.php';
require_once __DIR__ . '/runtime_html.php';
$user = tt_require_login();
$modules = [
    'milling' => __DIR__ . '/milling/Transtrade_Master_Milling_V3_3_2_AUDITED.html',
    'exports' => __DIR__ . '/exports/index.html',
];
$id = strtolower((string)($_GET['id'] ?? ''));
if (!isset($modules[$id]) || !is_file($modules[$id])) { http_response_code(404); exit('Module not found.'); }
$permissionName = $id === 'milling' ? 'Mill' : 'Exports';
if (!tt_user_can_open_module($user, $permissionName)) { http_response_code(403); exit('You do not have permission to open this module.'); }
$localSalesView=$id==='milling'&&($_GET['view']??'')==='local-sales';
if($localSalesView&&(!tt_user_can_module_action($user,'Mill','local','View')||!tt_user_can_module_action($user,'Accounts','customer','View'))){http_response_code(403);exit('Local Sales permission for Mill and Accounts is required.');}
$exportsReport=$id==='exports'&&($_GET['report']??'')==='bl'?'bl':null;
if($exportsReport!==null&&!tt_user_can_module_action($user,'Exports','reports','View')){http_response_code(403);exit('Exports Reports View permission required.');}
tt_release_read_session();
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Vary: Cookie');
header('X-LiteSpeed-Cache-Control: no-cache');
$html = (string)file_get_contents($modules[$id]);
$millingTaskScripts = '';
if ($id === 'milling') {
    $productionLayoutFile=__DIR__.'/milling/production-layout.css';
    if(!is_file($productionLayoutFile)||($productionLayout=file_get_contents($productionLayoutFile))===false){http_response_code(503);exit('Production layout assets are unavailable.');}
    $sessionGateFile=__DIR__.'/accounts/mill-session-gate.js';
    if(!is_file($sessionGateFile)||($millingSessionGate=file_get_contents($sessionGateFile))===false){http_response_code(503);exit('Milling session protection is unavailable. Reload before making entries.');}
    $gatePassFile = __DIR__.'/milling/gate-pass.js';
    if (!is_file($gatePassFile) || ($gatePass = file_get_contents($gatePassFile)) === false) { http_response_code(503); exit('Gate pass assets are unavailable.'); }
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\']/milling/gate-pass\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="milling-gate-pass">' . str_replace('</script', '<\\/script', $gatePass) . '</script>',
        $html
    );
    foreach (['safe-network','live-status','shared-recovery','maize-labour', 'lifting-review', 'directors-exporter-links', 'other-exporter-bags', 'sales-loading-report'] as $task) {
        $taskFile = __DIR__.'/milling/'.$task.'.js';
        if (!is_file($taskFile) || ($taskScript = file_get_contents($taskFile)) === false) { http_response_code(503); exit('Milling task assets are unavailable.'); }
        if($task==='safe-network'){$millingNetworkScript=$taskScript;continue;}
        $millingTaskScripts .= '<script id="milling-'.$task.'">'.str_replace('</script', '<\\/script', $taskScript).'</script>';
    }
    // Milling sources stay protected by .htaccess; deliver this dependency through the authenticated module.
    $recoveryEntryFile = __DIR__.'/milling/production-recovery-entry.js';
    if (!is_file($recoveryEntryFile) || ($recoveryEntry = file_get_contents($recoveryEntryFile)) === false) { http_response_code(503); exit('Production entry assets are unavailable.'); }
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\']/milling/production-recovery-entry\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="milling-production-recovery-entry">' . str_replace('</script', '<\\/script', $recoveryEntry) . '</script>',
        $html
    );
}
if ($id === 'milling') {
    // This folder is intentionally denied by Apache; deliver the ledger only after module authentication.
    $riceLedgerFile = __DIR__.'/milling/rice-ledger.js';
    if (!is_file($riceLedgerFile) || ($riceLedger = file_get_contents($riceLedgerFile)) === false) { http_response_code(503); exit('Rice Ledger assets are unavailable.'); }
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\']/milling/rice-ledger\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="milling-rice-ledger">' . str_replace('</script', '<\\/script', $riceLedger) . '</script>',
        $html
    );
}
if ($id === 'exports') {
    $officeHookFile = __DIR__.'/exports/office-agent-shipment-hooks.js';
    if (!is_file($officeHookFile) || ($officeHook = file_get_contents($officeHookFile)) === false) { http_response_code(503); exit('Export office hook assets are unavailable.'); }
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\'](?:/?exports/)?office-agent-shipment-hooks\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="exports-office-agent-hooks">'.str_replace('</script', '<\\/script', $officeHook).'</script>',
        $html
    );
    $cssFile = __DIR__ . '/exports/app.css';
    $jsFile = __DIR__ . '/exports/app.js';
    if (!is_file($cssFile) || !is_file($jsFile)) { http_response_code(503); exit('Export module assets are unavailable.'); }
    $html = tt_replace_html_once(
        '~<link\b[^>]*href=["\'](?:exports/)?app\.css[^"\']*["\'][^>]*>~i',
        static fn(): string => '<link rel="stylesheet" href="/export-assets.php?name=app.css">',
        $html
    );
    $receiptBridgeFile = __DIR__ . '/exports/tg-accounts-receipts.js';
    $receiptBridge = is_file($receiptBridgeFile) ? (string)file_get_contents($receiptBridgeFile) : '';
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\'](?:exports/)?tg-accounts-receipts\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => $receiptBridge === '' ? '' : '<script id="exports-tg-accounts-receipts">' . str_replace('</script', '<\/script', $receiptBridge) . '</script>',
        $html
    );
    $shipmentFiles = (string)file_get_contents(__DIR__ . '/exports/shipment-files.js');
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\'](?:/exports/)?shipment-files\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="exports-shipment-files">' . str_replace('</script', '<\/script', $shipmentFiles) . '</script>',
        $html
    );
    $html = tt_replace_html_once(
        '~<script\b[^>]*src=["\'](?:exports/)?app\.js[^"\']*["\'][^>]*>\s*</script>~i',
        static fn(): string => '<script id="exports-app-js" src="/export-assets.php?name=app.js"></script>',
        $html
    );
}
require_once __DIR__.'/api/operations_read_policy.php';
$modulePermissions = $user['permissions'][$permissionName] ?? [];
$masterOptions=tt_default_master_options();
if(tt_user_can_master($user,'reference_lists','Use')||tt_user_can_master($user,'reference_lists','View')){
    $masterOptions=tt_master_options();
}elseif(os_workflow_selector_allowed($user,$permissionName,'contractMasters')){
    $masterOptions=array_replace($masterOptions,array_intersect_key(tt_master_options(),array_flip([
        'currencies','currency_names','packing_types','inspection_companies','product_finishes',
    ])));
}
$access = [
    'module'=>$permissionName, 'moduleId'=>$id, 'initialReport'=>$exportsReport, 'userId'=>(int)$user['id'], 'user'=>(string)$user['full_name'],
    'clientBuild'=>is_file(__DIR__.'/.transtrade-release')?trim((string)file_get_contents(__DIR__.'/.transtrade-release')):hash_file('sha256',__FILE__),
    'role'=>(string)$user['role'], 'permissions'=>$modulePermissions,
    'workspaces'=>tt_user_workspaces($user),
    'super'=>(($user['role'] ?? '')==='Super Admin'), 'csrf'=>tt_csrf(),
    'masterAccess'=>tt_user_can_access_masters($user), 'masterPermissions'=>$user['master_permissions'] ?? [],
    'workflowSelectors'=>os_workflow_selectors($user,$permissionName),
    'masters'=>os_bootstrap_masters($user), 'masterOptions'=>$masterOptions,
];
// Realization taxes/charges belong to Accounts setup, not the operational
// Exports/Milling bootstrap. Keep the full master available through its desk.
unset($access['masters']['export_realization_charges']);
$bootstrap = '<script>'.str_replace('</script','<\\/script',(string)file_get_contents(__DIR__.'/commodity-flow.js')).'</script><script>window.TT_MODULE_ACCESS='.json_encode($access, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';
if($id==='milling')$bootstrap.='<script id="milling-safe-network">'.str_replace('</script','<\\/script',$millingNetworkScript).'</script>';
if($id==='milling')$bootstrap.='<script id="milling-session-gate">'.str_replace('</script','<\\/script',$millingSessionGate).'</script>';
$sharedBootstrap = <<<'HTML'
<style>html.tt-save-waiting body::after{content:'Saving…';position:fixed;inset:0;display:grid;place-items:center;z-index:2147482999;background:rgba(12,32,22,.45);color:#fff;font:700 20px Arial}</style>
<script id="tt-shared-operations-bootstrap">
(()=>{
  const access=window.TT_MODULE_ACCESS||{}, endpoint='api/operations.mysql.php';
  const cornContract=c=>/\b(?:CORN|MAIZE|MAKAI)\b/i.test([c?.commodity,c?.product,c?.variety,c?.baseVariety].filter(Boolean).join(' '));
  const EXPORT_STORE='transtrade_export_v3_operational';
  const BAG_ORDER_SOURCES=['tt30bags','tt33bagreceipts',EXPORT_STORE];
  const LOCAL_ONLY_STORES=new Set(['tt39accountsoutbox']);
  const PRIVATE_STORES=new Set(['tt34ghati','tt34nilqueue','tt32processingrecon','tt41bagtransfers']);
  const allowed=k=>!LOCAL_ONLY_STORES.has(k)&&!PRIVATE_STORES.has(k)&&(k===EXPORT_STORE||/^tt[0-9]{2}[a-z0-9_]{2,60}$/.test(k));
  const originalSet=Storage.prototype.setItem, originalRemove=Storage.prototype.removeItem, originalGet=Storage.prototype.getItem, originalClear=Storage.prototype.clear;
  const cacheFallback=new Map(), committedValues=new Map(), receipts=new Map(), failedKeys=new Set(), bagBridgeValues=new Map();let saveHolds=0;
  const waiting=()=>document.documentElement.classList.toggle('tt-save-waiting',saveHolds>0||commitWaiters.length>0);
  let applying=false, revision=0, remoteKeys=new Set(), pending=new Map(), inFlight=new Set(), keyVersions=new Map(), queuedBase=new Map(), inboundRetry=0, lastRemoteBy='', lastInboundCheck=0, commitWaiters=[];
  // Cache capacity must not decide whether a server write is staged. All readers,
  // including the Milling bridge, see the same fallback until a native write fits.
  const directSet=(k,v)=>{k=String(k);v=String(v);try{originalSet.call(localStorage,k,v);cacheFallback.delete(k)}catch(error){if(error?.name!=='QuotaExceededError'&&error?.name!=='NS_ERROR_DOM_QUOTA_REACHED'&&error?.code!==22)throw error;cacheFallback.set(k,v)}};
  const markSaveState=()=>{};
  const parse=(k,d)=>{try{const v=JSON.parse(localStorage.getItem(k));return v??d}catch{return d}};
  const stableId=s=>{let h=2166136261;for(const c of String(s)){h^=c.charCodeAt(0);h=Math.imul(h,16777619)}return 600000000+(h>>>0)%300000000};
  const put=(key,value)=>{
    const staged=JSON.stringify(value);
    if(localStorage.getItem(key)===staged)return;
    const fromBagBridge=access.moduleId==='milling'&&BAG_ORDER_SOURCES.includes(key);
    if(fromBagBridge&&(failedKeys.has(key)||inFlight.has(key)||(pending.has(key)&&bagBridgeValues.get(key)!==pending.get(key))))return;
    // Exports owns issued PO lines. Milling renders them locally, and saves
    // actual receipts independently through the scoped receipt endpoint.
    if(fromBagBridge&&key==='tt30bags'){directSet(key,staged);return;}
    localStorage.setItem(key,staged);
    if(fromBagBridge&&pending.get(key)===staged)bagBridgeValues.set(key,staged);
  };
  let inboundRequest=null,inboundTag='',inboundRetryAfter=0;
  function getRemote(sync=true){
    if(!sync&&(inboundRequest||Date.now()<inboundRetryAfter))return;
    try{
      const x=new XMLHttpRequest();x.open('GET',endpoint+'?asset_refs=1&r='+Date.now(),!sync);x.withCredentials=true;
      if(sync){x.send();return x.status===200?JSON.parse(x.responseText):null}
      inboundRequest=x;x.timeout=15000;
      if(inboundTag)x.setRequestHeader('If-None-Match',inboundTag);
      x.onload=()=>{if(inboundRequest===x)inboundRequest=null;
        if(x.status===429||x.status===503){
          const retrySeconds=Number(x.getResponseHeader('Retry-After'))||0;
          inboundRetryAfter=Date.now()+Math.max(10,retrySeconds)*1000;
          return;
        }
        if(x.status===200){try{const data=JSON.parse(x.responseText);if(exportWorkspaceBusy()||pending.size||inFlight.size){inboundTag='';deferInbound();return;}applyRemote(data,false);inboundTag=pending.size||inFlight.size?'':(x.getResponseHeader('ETag')||'');}catch{inboundTag='';}}};
      x.onloadend=()=>{if(inboundRequest===x)inboundRequest=null;};x.send();
    }catch(e){if(!sync)inboundRequest=null;return null}
  }
  function exportWorkspaceBusy(){return access.moduleId==='exports'&&window.TT_EXPORT_WORKSPACE_BUSY?.()===true}
  function deferInbound(){clearTimeout(inboundRetry);inboundRetry=setTimeout(checkInbound,1000)}
  function applyRemote(data,initial,explicitOutsideRefresh=false){
    if(!data?.ok)return;
    for(const key of data.restrictedKeys||[]){if(LOCAL_ONLY_STORES.has(key))continue;localStorage.removeItem(key);pending.delete(key);remoteKeys.delete(key);keyVersions.delete(key);committedValues.delete(key);receipts.delete(key);}
    // An in-flight response can arrive after an editor opens. Do not replace its
    // data or advance its version: a later save must still detect real conflicts.
    if(!initial&&!explicitOutsideRefresh&&exportWorkspaceBusy()){deferInbound();return}
    const incoming=Number(data.revision||0), changed=[];applying=true;
    Object.entries(data.values||{}).forEach(([k,v])=>{remoteKeys.add(k);if(allowed(k)&&typeof v==='string'&&!pending.has(k)&&!inFlight.has(k)){committedValues.set(k,v);receipts.set(k,v);if(localStorage.getItem(k)!==v){directSet(k,v);changed.push(k);lastRemoteBy=data.meta?.[k]?.updatedBy||lastRemoteBy}}});
    Object.entries(data.meta||{}).forEach(([k,m])=>{if(!pending.has(k)&&!inFlight.has(k))keyVersions.set(k,Number(m?.version||0))});
    applying=false;revision=Math.max(revision,incoming);window.TRANSTRADE_SERVER_NOW_ISO=data.serverNow||window.TRANSTRADE_SERVER_NOW_ISO;
    if(changed.length&&!initial&&!explicitOutsideRefresh){if(changed.some(key=>!['tt30queue','tt30slips','tt30directoralerts','tt37arrivalaudit'].includes(key)))bridge();notifyRemote(changed)}
  }
  function settleCommits(error='',failedKey=''){
    for(const w of [...commitWaiters]){
      if(error&&w.keys&&failedKey&&!w.keys.has(failedKey))continue;
      const outstanding=w.keys?[...w.keys].some(key=>inFlight.has(key)||pending.has(key)):inFlight.size||pending.size;
      if(!error&&outstanding)continue;
      commitWaiters.splice(commitWaiters.indexOf(w),1);
      clearTimeout(w.timer);
      const confirmed=!w.intent||receipts.get(w.intent.key)===w.intent.value;
      const failure=error||(!confirmed?'The intended change was not confirmed. Reload and review before retrying.':'');
      if(failure)w.reject(Object.assign(new Error(failure),{sourceConfirmed:!!w.keys&&!!w.intent&&confirmed}));
      else w.resolve({ok:true,revision});
    }
    waiting();
  }
  function saveNow(){return saveSelected(arguments[0],null)}
  function saveSelected(intent,keys){
    if(intent){if(!allowed(intent.key)||typeof intent.value!=='string'||localStorage.getItem(intent.key)!==intent.value)return Promise.reject(new Error('The staged change no longer matches this action. Review before saving.'));if(receipts.get(intent.key)!==intent.value&&!pending.has(intent.key)&&!inFlight.has(intent.key))queue(intent.key,intent.value)}
    const outstanding=keys?[...keys].some(key=>pending.has(key)||inFlight.has(key)):pending.size||inFlight.size;
    if(!outstanding)return Promise.resolve({ok:true,revision});
    return new Promise((resolve,reject)=>{
      const waiter={resolve,reject,intent,keys,timer:0};
      waiter.timer=setTimeout(()=>{
        const i=commitWaiters.indexOf(waiter);
        if(i<0)return;
        commitWaiters.splice(i,1);waiting();
        reject(Object.assign(new Error('Save was not confirmed before the connection timed out. Reload and review the server state before retrying.'),{sourceConfirmed:!!keys&&receipts.get(intent.key)===intent.value}));
      },120000);
      commitWaiters.push(waiter);waiting();flush(true,keys);
    })
  }
  async function saveContainerLoading(shipmentId){
    if(access.moduleId!=='milling')throw new Error('Open Milling before saving a container.');
    const key='tt30ship',value=localStorage.getItem(key);
    if(!shipmentId)return saveSelected({key,value},new Set([key,EXPORT_STORE]));
    const result=await saveSelected({key,value},new Set([key]));
    try{await syncSavedContainerLoading(shipmentId);}
    catch(error){throw Object.assign(error,{sourceConfirmed:true});}
    return result;
  }
  async function syncSavedContainerLoading(shipmentId){
    if(access.moduleId!=='milling')throw new Error('Open Milling to sync the saved containers.');
    saveHolds++;waiting();
    try{
      const response=await fetch(endpoint,{
        method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({csrf:access.csrf,key:EXPORT_STORE,sourceModule:'Milling',nativeLoadingId:String(shipmentId)})
      }).catch(()=>{throw new Error('Exports sync could not be confirmed. Select Sync saved containers to Exports to retry.');});
      const result=await response.json().catch(()=>{throw new Error('Exports sync could not be confirmed. Select Sync saved containers to Exports to retry.');});
      if(!response.ok||!result.ok)throw new Error(result.error||'Exports did not confirm the saved loading.');
      if(String(result.nativeLoading?.shipmentId)!==String(shipmentId)||!result.nativeLoading?.containers)throw new Error('Exports did not confirm the selected loading.');
    }finally{saveHolds--;waiting();}
  }
  let exportWorkspaceProjection;
  function projectExportWorkspace(value){
    const prior=pending.get(EXPORT_STORE);
    localStorage.setItem(EXPORT_STORE,value);
    if(!inFlight.has(EXPORT_STORE)&&!failedKeys.has(EXPORT_STORE)&&(prior===undefined||prior===exportWorkspaceProjection))exportWorkspaceProjection=value;
  }
  function refreshNow(options){
    inboundTag='';
    const outsideLot=access.moduleId==='exports'&&typeof options?.outsideLoadingLot==='string'&&typeof options.stillOpen==='function'?options.outsideLoadingLot:'';
    const requested=outsideLot?[EXPORT_STORE]:options?.keys;
    if(requested!==undefined&&(!Array.isArray(requested)||!requested.length||requested.some(key=>typeof key!=='string'||!allowed(key))))return Promise.reject(new Error('The requested refresh source is invalid.'));
    const keys=requested===undefined?null:new Set(requested);
    // The Bag Orders screen requests exactly this set and reads the committed
    // sources together. Other callers keep their existing refresh guards.
    if(access.moduleId==='milling'&&keys?.size===BAG_ORDER_SOURCES.length&&BAG_ORDER_SOURCES.every(key=>keys.has(key)))return refreshBagOrders();
    // A read-only report must not discard another icon's staged bridge data.
    // Keep the full-workspace guard for existing callers and reject any save
    // already in flight or staged edits to the requested report sources.
    const hasProjection=()=>!!outsideLot&&exportWorkspaceProjection!==undefined&&!failedKeys.has(EXPORT_STORE)&&pending.get(EXPORT_STORE)===exportWorkspaceProjection;
    const blocked=()=>inFlight.size||(keys?[...keys].some(key=>pending.has(key)&&!(hasProjection()&&key===EXPORT_STORE)):pending.size);
    if(blocked())return Promise.reject(new Error('Finish the current save before refreshing.'));
    return fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin'}).then(r=>r.json()).then(data=>{
      if(!data?.ok)throw new Error(data?.error||'Shared data could not be refreshed.');
      if(blocked())throw new Error('Finish the current save before refreshing.');
      const snapshot=keys?{...data,values:Object.fromEntries(Object.entries(data.values||{}).filter(([key])=>keys.has(key))),meta:Object.fromEntries(Object.entries(data.meta||{}).filter(([key])=>keys.has(key))),restrictedKeys:(data.restrictedKeys||[]).filter(key=>keys.has(key))}:data;
      if(outsideLot){
        const root=JSON.parse(snapshot.values?.[EXPORT_STORE]||'{}');
        if(!options.stillOpen())throw new Error('The B/L Draft was closed before loading could be refreshed.');
        if(!root.shipments?.some(lot=>lot.id===outsideLot&&lot.loadingPlan?.outsideDirect&&lot.millLoadingCompleted))throw new Error('Refresh containers to confirm the saved loading.');
        // The editor reapplies these read-only workspace projections to the new
        // snapshot. A real pending form save is never replaced here.
        if(hasProjection()){pending.delete(EXPORT_STORE);queuedBase.delete(EXPORT_STORE);exportWorkspaceProjection=undefined;}
      }
      applyRemote(snapshot,false,!!outsideLot);return snapshot
    })
  }
  async function refreshBagOrders(){
    const blocked=()=>BAG_ORDER_SOURCES.some(key=>inFlight.has(key)||pending.has(key)&&(
      failedKeys.has(key)||bagBridgeValues.get(key)!==pending.get(key)||localStorage.getItem(key)!==pending.get(key)));
    if(blocked())throw new Error('Finish the current bag order or receipt save before refreshing.');
    const response=await fetch(endpoint+'?asset_refs=1&bag_orders=1&r='+Date.now(),{credentials:'same-origin',cache:'no-store'});
    const data=await response.json();
    if(!response.ok||!data?.ok||!data.values||!data.meta)throw new Error(data?.error||'Bag orders could not be refreshed.');
    if(blocked())throw new Error('Finish the current bag order or receipt save before refreshing.');
    const restrictedKeys=(data.restrictedKeys||[]).filter(key=>BAG_ORDER_SOURCES.includes(key));
    const values={},meta={};
    for(const key of BAG_ORDER_SOURCES){
      if(restrictedKeys.includes(key))continue;
      const value=data.values[key];
      const version=Number(data.meta[key]?.version||0);
      if(!Number.isInteger(version)||version<0||(value!==undefined&&typeof value!=='string'))throw new Error('Bag order data could not be verified.');
      if(version<(keyVersions.get(key)||0))throw new Error('Bag orders changed while loading. Retry to see the latest records.');
      values[key]=value??(key===EXPORT_STORE?'{}':'[]');
      meta[key]={...data.meta[key],version};
    }
    // Only replace projections made by the bridge. Native receipts use the
    // committed orders and receipt versions, and a read must never resend them.
    for(const key of BAG_ORDER_SOURCES){
      if(pending.has(key)){pending.delete(key);queuedBase.delete(key);}
      bagBridgeValues.delete(key);
    }
    const snapshot={...data,values,meta,restrictedKeys};
    applyRemote(snapshot,true);
    return snapshot;
  }
  const legacyToken=key=>'tt_ui_mill_shared_pending_'+access.userId+'_'+key;
  const legacySame=(a,b,key='')=>{try{
    const found=JSON.parse(a),wanted=JSON.parse(b),strip=(row,want,fields)=>{for(const field of fields)if(!Object.prototype.hasOwnProperty.call(want,field))delete row[field];};
    if(Array.isArray(found)&&Array.isArray(wanted))for(const row of found){const want=wanted.find(x=>String(x?.id)===String(row?.id));if(!want)continue;
      if(key==='tt30ship')for(const c of row.containers||[]){const original=(want.containers||[]).find(x=>String(x.id)===String(c.id));if(original)strip(c,original,['loadingAt','productionShiftDate','productionShift']);}
      if(key==='tt39physicalconfirmations')strip(row,want,['date','shiftDate','shift','snapshotKg','isRaw','createdAt','createdBy','status','sourceShipments','baseline','resolvedAt','reviewRequired']);
    }
    const sort=v=>Array.isArray(v)?v.map(sort):v&&typeof v==='object'?Object.fromEntries(Object.keys(v).sort().map(k=>[k,sort(v[k])])):v;return JSON.stringify(sort(found))===JSON.stringify(sort(wanted));
  }catch{return false;}};
  const legacyRowId=row=>{const id=row?.id??row?.ref??row?.soda;return typeof id==='number'||typeof id==='string'?String(id):'';};
  function legacyRowMap(value){
    try{
      const rows=JSON.parse(value);if(!Array.isArray(rows))return null;
      const map=new Map();for(const row of rows){const id=legacyRowId(row);if(!id||map.has(id))return null;map.set(id,row);}
      return map;
    }catch{return null;}
  }
  function legacyChanges(before,after,key){
    const old=legacyRowMap(before),next=legacyRowMap(after);if(!old||!next)return null;
    const changes=[];
    for(const [id,row] of next){
      const prior=old.get(id);
      if(!prior){changes.push({id,action:'add'});continue;}
      if(legacySame(JSON.stringify([prior]),JSON.stringify([row]),key))continue;
      const fields=[...new Set([...Object.keys(prior),...Object.keys(row)])].filter(field=>!legacySame(JSON.stringify(prior[field]??null),JSON.stringify(row[field]??null)));
      if(fields.length)changes.push({id,action:'edit',fields});
    }
    for(const [id,row] of old)if(!next.has(id))changes.push({id,action:'remove',label:legacySummary(key,row)});
    return changes;
  }
  function legacySummary(key,row){
    const text=(...parts)=>parts.filter(x=>typeof x==='string'||typeof x==='number').map(x=>String(x).trim()).filter(Boolean).join(' · ');
    if(key==='tt30bags')return text(row.poNo,row.poLineKey,row.brand,row.supplier,row.mill,row.size,Number.isFinite(Number(row.received))&&row.received!==''&&row.received!=null?Number(row.received).toLocaleString('en-PK')+' received':null);
    if(key==='tt33bagreceipts')return text(row.receiptNo,row.poNo,row.brand,row.supplier,row.millName,row.date,row.qty!=null?row.qty+' bags':null);
    if(key==='tt30ship')return text(row.contractRef,row.ref??row._ttLotId,row.brand,row.millName??row.mill);
    return text(row.billNo??row.slip??row.soda??row.ref,row.vehicle??row.truck,row.party??row.contractor,row.brand??row.product,row.millName??row.mill,row.date);
  }
  function legacyDetails(key,changes,wanted,current){
    const next=legacyRowMap(wanted),old=legacyRowMap(current);
    return (changes||[]).slice(0,50).map(change=>{
      const row=next?.get(change.id),prior=old?.get(change.id),label=change.label||legacySummary(key,row||prior||{})||'Record '+change.id;
      const meaningful=key==='tt30bags'?{ordered:'ordered',received:'received',issued:'issued',balance:'balance'}:{};
      const quantities=Object.keys(meaningful).flatMap(field=>{
        if(!change.fields?.includes(field)||row?.[field]==null)return [];
        const saved=prior?.[field],wanted=row[field];if(!Number.isFinite(Number(wanted))||legacySame(JSON.stringify(saved??null),JSON.stringify(wanted)))return [];
        return [meaningful[field]+': '+(saved==null?'':Number(saved).toLocaleString('en-PK')+' on server, ')+Number(wanted).toLocaleString('en-PK')+' on this device'];
      });
      return {label,action:change.action,quantities};
    });
  }
  function legacyMatchesChanges(intent,value){
    const wanted=legacyRowMap(intent.value),found=legacyRowMap(value);
    if(!wanted||!found||!Array.isArray(intent.changes)||!intent.changes.length)return false;
    return intent.changes.every(change=>{
      const row=wanted.get(change.id),saved=found.get(change.id);
      if(!row||!saved)return false;
      if(change.action==='add')return legacySame(JSON.stringify([saved]),JSON.stringify([row]),intent.key);
      return change.action==='edit'&&Array.isArray(change.fields)&&change.fields.length&&change.fields.every(field=>legacySame(JSON.stringify(saved[field]??null),JSON.stringify(row[field]??null)));
    });
  }
  function legacyBagProjection(intent,value,changes,exportValue){
    if(intent.key!=='tt30bags'||!changes?.length||typeof exportValue!=='string')return false;
    let lines;
    try{lines=JSON.parse(exportValue)?.millSync?.newExportBags;}catch{return false;}
    if(!Array.isArray(lines))return false;
    const pendingRows=legacyRowMap(intent.value),savedRows=legacyRowMap(value);
    if(!pendingRows||!savedRows)return false;
    const identity=(contract,po,line)=>JSON.stringify([contract,po,line].map(part=>String(part??'').trim().toUpperCase()));
    const issued=new Set();
    lines.forEach((row,index)=>{
      if(!row?.contractRef||!row.poNo)return;
      const key='L'+(Number(row.line??row.lineId??index+1)||index+1);
      issued.add(identity(row.contractRef,row.poNo,key));
      if(row.masterBag?.enabled&&Number(row.masterBag.qty)>0)issued.add(identity(row.contractRef,row.poNo,key+'-MASTER'));
    });
    const orderFields=new Set('id _ttBridge _ttBridgeId contractRef poNo supplier mill artworkName artworkData status poLineKey isMasterBag brand size tare ordered'.split(' '));
    const emptyReceipt=row=>row?.received==null||row.received===''||Number(row.received)===0;
    return changes.every(change=>{
      const row=pendingRows.get(change.id),saved=savedRows.get(change.id);
      if(row?._ttBridge!=='exports'||!issued.has(identity(row.contractRef,row.poNo,row.poLineKey)))return false;
      if(change.action==='add')return emptyReceipt(row)&&Object.keys(row).every(field=>orderFields.has(field)||field==='received');
      return change.action==='edit'&&saved?._ttBridge==='exports'&&Array.isArray(change.fields)&&change.fields.every(field=>orderFields.has(field)||field==='received'&&emptyReceipt(row)&&emptyReceipt(saved));
    });
  }
  async function sharedUpload(key,value,baseVersion,retry){
    if(access.moduleId==='milling'&&access.userId){
      const token=legacyToken(key),prior=originalGet.call(localStorage,token);
      try{
        if(!prior||JSON.parse(prior).value!==value){
          if(prior)originalSet.call(localStorage,token+'_history_'+Date.now(),prior);
          const baseline=keyVersions.get(key)===baseVersion?committedValues.get(key):undefined;
          const changes=typeof baseline==='string'?legacyChanges(baseline,value,key):null;
          originalSet.call(localStorage,token,JSON.stringify({key,value,baseVersion,savedAt:new Date().toISOString(),changes,bagProjection:bagBridgeValues.get(key)===value}));
        }
      }catch{throw Object.assign(new Error('The device recovery copy could not be retained. No request was sent. Keep this page open before retrying.'),{recoveryUnavailable:true});}
      if(retry){const response=await fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin'}),snapshot=await response.json();
        if(!response.ok||!snapshot.ok||(snapshot.restrictedKeys||[]).includes(key))throw new Error('The previous save could not be checked.');
        if(typeof snapshot.values?.[key]==='string'&&legacySame(snapshot.values[key],value,key)&&Number.isInteger(snapshot.meta?.[key]?.version)&&snapshot.meta[key].version>=baseVersion)return {ok:true,json:async()=>({ok:true,value:snapshot.values[key],keyVersion:snapshot.meta[key].version,revision:snapshot.revision})};
      }
    }
    const body={csrf:access.csrf,key,value,baseVersion,sourceModule:access.module||'Super Admin'};
    if(key===EXPORT_STORE&&access.moduleId==='exports'&&window.TT_EXPORT_WORKSPACE_CHANGES){
      body.contractChanges=JSON.stringify(window.TT_EXPORT_WORKSPACE_CHANGES(JSON.parse(committedValues.get(key)||'{}'),JSON.parse(value)));
      delete body.value;
    }
    return fetch(endpoint+'?asset_refs=1',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
  }
  async function readLegacyStatus(intent){
    if(access.moduleId!=='milling'||!access.userId||!allowed(intent.key)||typeof intent.value!=='string'||!Number.isInteger(intent.baseVersion))throw new Error('Invalid original save.');
    const key=intent.key;
    const read=await fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin',cache:'no-store'}),snapshot=await read.json();
    if(!read.ok||!snapshot.ok||(snapshot.restrictedKeys||[]).includes(key))throw new Error('The saved source could not be checked.');
    const absent=snapshot.values&&snapshot.meta&&!Object.prototype.hasOwnProperty.call(snapshot.values,key)&&!Object.prototype.hasOwnProperty.call(snapshot.meta,key);
    const version=absent?0:snapshot.meta?.[key]?.version,value=absent?'[]':snapshot.values?.[key];if(!Number.isInteger(version)||typeof value!=='string')throw new Error('The source/version was not confirmed.');
    const same=legacySame(value,intent.value,key),known=Array.isArray(intent.changes);
    const changes=known?intent.changes:legacyChanges(value,intent.value,key);
    const projection=legacyBagProjection(intent,value,changes,snapshot.values?.[EXPORT_STORE]);
    const status=projection?'projection':same||(version>intent.baseVersion&&known&&legacyMatchesChanges(intent,value))?'saved':version===intent.baseVersion&&!intent.bagProjection?'retry':'review';
    return {status,value,version,records:legacyDetails(key,changes,intent.value,value),count:changes?.length??null,originalIdentified:known||version===intent.baseVersion};
  }
  function clearLegacyCopy(intent){
    const token=legacyToken(intent.key),stored=originalGet.call(localStorage,token);
    if(stored&&JSON.parse(stored).value===intent.value)originalRemove.call(localStorage,token);
  }
  async function inspectLegacy(intent){
    const {status,records,count,originalIdentified}=await readLegacyStatus(intent);
    if((status==='saved'||status==='projection')&&!pending.has(intent.key)&&!inFlight.has(intent.key))clearLegacyCopy(intent);
    return {status,records,count,originalIdentified};
  }
  async function recoverLegacy(intent){
    const key=intent.key;if(inFlight.has(key)||(pending.has(key)&&pending.get(key)!==intent.value))throw new Error('This screen contains a different unfinished change. Your original copy is retained.');
    const {status,value,version}=await readLegacyStatus(intent);
    if(inFlight.has(key)||(pending.has(key)&&pending.get(key)!==intent.value))throw new Error('A different save began while checking. Check the original again.');
    if(status==='projection'){clearLegacyCopy(intent);return {ok:true};}
    if(status==='review')throw new Error('The source changed after this original save. The device copy is retained for review.');
    if(status==='retry'){
      directSet(key,intent.value);pending.set(key,intent.value);queuedBase.set(key,version);await saveSelected({key,value:intent.value},new Set([key]));
    }else{
      directSet(key,value);committedValues.set(key,value);receipts.set(key,value);keyVersions.set(key,version);pending.delete(key);queuedBase.delete(key);failedKeys.delete(key);
    }
    clearLegacyCopy(intent);notifyRemote([key]);return {ok:true};
  }
  function flush(retry=true,keys=null){
    const retryKeys=new Set([...failedKeys].filter(key=>!keys||keys.has(key)));
    if(retry)retryKeys.forEach(key=>failedKeys.delete(key));
    for(const [key,value] of [...pending]){
      if(keys&&!keys.has(key))continue;
      // Commit the Export request first; linked deletion writes must be checked
      // against its acknowledged tombstone, never a browser-only deletion.
      if(access.moduleId==='exports'&&key!==EXPORT_STORE&&(pending.has(EXPORT_STORE)||inFlight.has(EXPORT_STORE)||failedKeys.has(EXPORT_STORE)))continue;
      // Linked Mill cash rows are validated against their committed source.
      const cashSource=access.moduleId==='milling'?({'tt30petty':'tt37usedbags','tt33pettyexp':'tt37processingexpenses'}[key]):null;
      if(cashSource&&(pending.has(cashSource)||inFlight.has(cashSource)||failedKeys.has(cashSource)))continue;
      if(access.moduleId==='milling'&&key===EXPORT_STORE&&['tt30ship','tt35exload','tt30prod','tt35exportersale','tt30bags','tt33bagreceipts','tt35exmill','tt40exinstructions'].some(source=>(!keys||keys.has(source))&&(pending.has(source)||inFlight.has(source)||failedKeys.has(source))))continue;
      if(inFlight.has(key)||failedKeys.has(key))continue;
      pending.delete(key);
      const sentBase=Number(queuedBase.get(key)??keyVersions.get(key)??0);
      inFlight.add(key);
      sharedUpload(key,value,sentBase,retryKeys.has(key))
        .then(async response=>{const result=await response.json();if(response.ok===false&&result.ok)throw new Error('Invalid save response');return result}).then(r=>{inFlight.delete(key);if(r.ok){if(typeof r.value!=='string'||!Number.isInteger(r.keyVersion)||(r.keyVersion<sentBase||(r.keyVersion===sentBase&&!legacySame(r.value,value,key))))throw new Error('Incomplete acknowledgement');if(access.moduleId==='milling'&&['tt30ship','tt35exload','tt40exinstructions','tt39physicalconfirmations'].includes(key)&&!legacySame(r.value,value,key))throw new Error('The physical source facts were not confirmed');revision=Math.max(revision,Number(r.revision||0));keyVersions.set(key,r.keyVersion);receipts.set(key,value);committedValues.set(key,typeof r.value==='string'?r.value:value);if(access.moduleId==='milling'&&access.userId){const token=legacyToken(key),stored=originalGet.call(localStorage,token);if(stored&&JSON.parse(stored).value===value)originalRemove.call(localStorage,token);}if(pending.has(key))queuedBase.set(key,Number(keyVersions.get(key)||0));else queuedBase.delete(key);markSaveState('Saved');if(typeof dispatchEvent==='function'&&typeof CustomEvent==='function')dispatchEvent(new CustomEvent('tt:shared-saved',{detail:{key}}));if(pending.size)flush(false,keys);settleCommits();return}if(!pending.has(key))pending.set(key,value);failedKeys.add(key);const message=r.conflict?'This record changed elsewhere. Reload and review it before retrying.':(r.error||'The change was not saved.');showSyncError(message,!!r.conflict);settleCommits(message,key)})
        .catch(error=>{inFlight.delete(key);if(!pending.has(key))pending.set(key,value);failedKeys.add(key);const message=error?.recoveryUnavailable?error.message:'The save was not confirmed. Use Check server to verify the original entry before retrying.';showSyncError(message);window.TT_MILL_SHARED_RECOVERY?.show();settleCommits(message,key)});
    }
  }
  // Local form changes stay local. Only an explicit final workflow action
  // calls saveNow(), which creates the durable recovery entry before upload.
  function queue(key,value){
    if(!allowed(key)||key==='tt40exportreceipts'||applying)return;
    bagBridgeValues.delete(key);
    value=String(value);
    // Rendering an empty or unchanged collection is not a workflow edit.
// The Exports root still posts on explicit save for fresh closure validation.
    // Keep prototype/derived display initialization out of another icon's save.
    if(!pending.has(key)&&!inFlight.has(key)&&((key!=='transtrade_export_v3_operational'&&receipts.get(key)===value)||(!committedValues.has(key)&&value==='[]')))return;
    if(!pending.has(key))queuedBase.set(key,Number(keyVersions.get(key)||0));pending.set(key,value)
  }
  Storage.prototype.getItem=function(k){return this===localStorage&&cacheFallback.has(String(k))?cacheFallback.get(String(k)):originalGet.call(this,k)};
  Storage.prototype.setItem=function(k,v){if(this===localStorage){directSet(k,v);queue(String(k),String(v))}else originalSet.call(this,k,v)};
  Storage.prototype.removeItem=function(k){originalRemove.call(this,k);if(this===localStorage)cacheFallback.delete(String(k))};
  Storage.prototype.clear=function(){originalClear.call(this);if(this===localStorage)cacheFallback.clear()};
  // Final actions lock the workspace until the server answers. Form data stays
  // available after an error so the same action can be retried.
  const blockWhileSaving=event=>{if(!document.documentElement.classList.contains('tt-save-waiting'))return;event.preventDefault();event.stopImmediatePropagation()};
  document.addEventListener('click',blockWhileSaving,true);
  document.addEventListener('submit',blockWhileSaving,true);
  document.addEventListener('keydown',event=>{if(event.key==='Enter'&&document.documentElement.classList.contains('tt-save-waiting'))blockWhileSaving(event)},true);

  // Preserve this device's arrival cache before the authoritative download replaces it.
  // This is a local recovery copy, never a stock posting or an automatic replay.
  if(access.moduleId==='milling'&&access.userId){try{const raw=originalGet.call(localStorage,'tt30queue');if(raw&&raw!=='[]'){const entries=JSON.parse(raw);if(Array.isArray(entries)&&entries.length){const key='tt_ui_arrival_device_'+access.userId,prior=JSON.parse(originalGet.call(localStorage,key)||'[]');for(const row of entries)if(!prior.some(x=>JSON.stringify(x)===JSON.stringify(row)))prior.push(row);originalSet.call(localStorage,key,JSON.stringify(prior));}}}catch{window.TT_ARRIVAL_RECOVERY_COPY_ERROR=true;}}
  const initial=getRemote(true),initialValid=initial?.ok&&initial.values&&typeof initial.values==='object'&&initial.meta&&typeof initial.meta==='object';
  if(['exports','milling'].includes(access.moduleId)&&!initialValid){
    // A failed read must never look like an empty shipment book or create a fresh one.
    Storage.prototype.setItem=originalSet;Storage.prototype.removeItem=originalRemove;Storage.prototype.getItem=originalGet;Storage.prototype.clear=originalClear;
    window.TT_EXPORTS_LOAD_ERROR=true;window.TT_MILLING_LOAD_ERROR=access.moduleId==='milling';
    window.TT_SHARED_SYNC={saveNow:()=>Promise.reject(new Error('Saved records have not loaded. Reload before saving.'))};
    const showLoadError=()=>{
      const app=document.getElementById('app')||(access.moduleId==='milling'?document.querySelector('main'):null);if(app)app.hidden=true;
      const panel=document.createElement('section');panel.id='ttExportsLoadError';panel.setAttribute('role','alert');
      panel.style.cssText='max-width:760px;margin:40px auto;padding:24px;background:white;border:1px solid #b42318;border-radius:12px;font:16px Arial;color:#222';
      const title=document.createElement('h2');title.textContent=(access.moduleId==='milling'?'Milling':'Exports')+' data could not be loaded';
      const message=document.createElement('p');message.textContent='The server did not return your saved records. Entries on this device are retained. Reload to try again; do not re-enter trucks.';
      const retry=document.createElement('button');retry.type='button';retry.textContent='Reload '+(access.moduleId==='milling'?'Milling':'Exports');retry.onclick=()=>location.reload();
      const back=document.createElement('a');back.href='/index.php';back.textContent='Return to Control Centre';back.style.marginLeft='16px';
      panel.append(title,message,retry,back);document.body.appendChild(panel);
    };
    if(document.readyState==='loading')addEventListener('DOMContentLoaded',showLoadError);else showLoadError();
    return;
  }
  if(initial?.ok&&!Object.prototype.hasOwnProperty.call(initial.values||{},EXPORT_STORE)&&!pending.has(EXPORT_STORE)){applying=true;originalRemove.call(localStorage,EXPORT_STORE);applying=false}if(initial)applyRemote(initial,true);

  function exportsToMill(){
    const root=parse(EXPORT_STORE,null);if(!root?.millSync)return;
    const contracts=root.contracts||[], contract=ref=>contracts.find(c=>c.ref===ref)||{}, commercialBase=value=>String(value||'').replace(/\s+(?:RAW|READY|FINISHED)\s+RICE$/i,'').replace(/^READY\s+RICE\s*[—-]\s*/i,'').replace(/\s+(?:WHITE|PARBOIL(?:ED)?|STEAM|SELLA)\s+RICE$/i,'').trim(), commercialRiceType=value=>/PARBOIL|SELLA/i.test(String(value||''))?'Parboiled / Sella':/STEAM/i.test(String(value||''))?'Steam':/WHITE/i.test(String(value||''))?'White':'', readyDisplay=value=>{const base=commercialBase(value);return base?base+' READY RICE':'READY RICE'};
    if(Array.isArray(root.millSync.newExportBags)){
    let bags=parse('tt30bags',[]), oldBags=new Map(bags.filter(x=>x._ttBridge==='exports').map(x=>[x._ttBridgeId,x]));bags=bags.filter(x=>x._ttBridge!=='exports');
    (root.millSync.newExportBags||[]).forEach((x,index)=>{const line=Number(x.line??x.lineId??index+1)||index+1,lineKey='L'+line,bid=[x.poNo||x.contractRef||'NO-PO',line,x.contractRef||'',x.brand||'',x.size||'',x.orderedTare||''].join('|'),legacy=oldBags.get(bid)||[...oldBags.values()].find(o=>o.poNo===x.poNo&&String(o.poLineKey||'L'+(String(o._ttBridgeId||'').split('|')[1]||'1'))===lineKey&&!o.isMasterBag)||{},common={contractRef:x.contractRef,poNo:x.poNo,supplier:x.supplier||'',mill:x.deliverTo||'TTI Rice Mills',artworkName:x.artworkName||x.artworkDocument?.name||'',artworkData:x.artworkData||x.artworkDocument?.downloadUrl||x.artworkDocument?.dataUrl||'',status:x.status||'Order from Export — Awaiting Receipt'};bags.push({...legacy,...common,id:legacy.id||stableId('bag|'+bid),_ttBridge:'exports',_ttBridgeId:bid,poLineKey:lineKey,isMasterBag:false,brand:x.brand||'UNNAMED BRAND',size:String(x.size||'')+' '+(String(x.unit||'KG').toUpperCase().startsWith('LB')?'lb':'kg'),tare:String(x.orderedTare||0)+' g',ordered:Number(x.totalOrdered||x.requiredBags||0),received:Number(legacy.received||0)});if(x.masterBag?.enabled&&Number(x.masterBag.qty||0)>0){const masterKey=lineKey+'-MASTER',masterBid=bid+'|MASTER',oldMaster=oldBags.get(masterBid)||[...oldBags.values()].find(o=>o.poNo===x.poNo&&o.poLineKey===masterKey)||{};bags.push({...oldMaster,...common,id:oldMaster.id||stableId('bag|'+masterBid),_ttBridge:'exports',_ttBridgeId:masterBid,poLineKey:masterKey,isMasterBag:true,brand:(x.brand||'UNNAMED BRAND')+' — MASTER',size:String(x.masterBag.size||'Master Bag'),tare:String(x.masterBag.tare||0)+' g',ordered:Number(x.masterBag.qty||0),received:Number(oldMaster.received||0)})}});put('tt30bags',bags);
    }

    if(Array.isArray(root.millSync.productionInstructions)){
    let pis=parse('tt30prodinst',[]),oldPis=new Map(pis.filter(x=>x._ttBridge==='exports').map(x=>[x._ttBridgeId,x]));pis=pis.filter(x=>x._ttBridge!=='exports');
    (root.millSync.productionInstructions||[]).forEach(x=>{const c=contract(x.contractRef),prod=x.production||{};(x.packings||[]).forEach((pk,i)=>{const bid=x.contractRef+'|'+i,old=oldPis.get(bid)||{},specs=x.specifications||[],spec=n=>String(specs.find(v=>String(v.name||'').toLowerCase().includes(n))?.value||''),q=x.quality||c.quality||prod.qualityNotes||'As per export contract';pis.push({...old,id:old.id||stableId('pi|'+bid),_ttBridge:'exports',_ttBridgeId:bid,contractRef:x.contractRef,ref:'PI-'+String(x.contractRef||'').replace(/[^A-Za-z0-9]/g,'-')+(x.packings.length>1?'-'+String.fromCharCode(65+i):''),brand:pk.brand||'UNNAMED BRAND',variety:x.product||c.product||'',productIdentityCode:x.productIdentityCode||c.productIdentityCode||'',baseVariety:x.baseVariety||c.variety||commercialBase(x.product||c.product),riceType:x.riceType||c.riceType||'',productStage:'FINISHED',displayName:x.displayName||x.product||c.product||'',quality:q,requiredMT:Number(pk.containers||0)*Number(pk.weightPer||0),producedMT:Number(old.producedMT||0),packing:`${pk.size||''} ${String(c.packingUnit||'KG').toUpperCase().startsWith('LB')?'lb':'kg'} ${pk.type||'export bags'}`,requiredBy:prod.requiredBy||'',broken:spec('broken')||'As per contract',moisture:spec('moisture')||'As per contract',chalky:spec('chalky')||'As per contract',damage:spec('damage')||spec('yellow')||'As per contract',foreign:spec('foreign')||'As per contract',polish:spec('finish')||prod.qualityNotes||'As per approved sample / contract',special:c.quality||prod.qualityNotes||'Follow Export instructions and keep brand separate.',bagSupplier:'As per Export Bag Order',inspection:prod.inspection||c.inspection||'None',dpp:prod.dpp||'Yes',sentAt:x.sentAt||''})})});if(access.moduleId==='exports')put('tt30prodinst',pis);
    }

    if(Array.isArray(root.millSync.exportLoading)){
    let ships=parse('tt30ship',[]),allBridgeShips=ships.filter(x=>x._ttBridge==='exports'),oldShips=new Map(allBridgeShips.map(x=>[x._ttBridgeId,x]));ships=ships.filter(x=>x._ttBridge!=='exports');const legacyIndex=x=>String(x._ttBridgeIndex??String(x._ttBridgeId||'').split('|').pop()),legacyIdentity=x=>{const c=String(x.contractRef||''),l=String(x._ttLotId||x.ref||''),i=legacyIndex(x);return c&&l&&i!==''?`${c}|${l}|${i}`:''},legacyGroups=new Map();allBridgeShips.forEach(x=>{const k=legacyIdentity(x);if(k)legacyGroups.set(k,[...(legacyGroups.get(k)||[]),x])});let quarantine=parse('tt39bridgequarantine',[]),qSeen=new Set(quarantine.map(x=>String(x.key||'')));allBridgeShips.filter(x=>(x.containers||[]).length&&(!legacyIdentity(x)||(legacyGroups.get(legacyIdentity(x))||[]).length!==1)).forEach(x=>{const key=`MILL|${x.id||''}|${x._ttBridgeId||''}|${x.contractRef||''}|${x._ttLotId||x.ref||''}`;if(!qSeen.has(key)){quarantine.push({key,at:new Date().toISOString(),reason:'Legacy loading record cannot be uniquely proven by Contract + Lot + allocation',contractRef:x.contractRef||'',lotRef:x._ttLotId||x.ref||'',containers:x.containers});qSeen.add(key)}});if(quarantine.length)put('tt39bridgequarantine',quarantine);
    let exmills=parse('tt35exmill',[]),allBridgeEx=exmills.filter(x=>x._ttBridge==='exports'),oldEx=new Map(allBridgeEx.map(x=>[x._ttBridgeId,x]));exmills=exmills.filter(x=>x._ttBridge!=='exports');const exLegacyIndex=x=>String(x._ttBridgeIndex??String(x._ttBridgeId||'').split('|').pop()),exLegacyIdentity=x=>{const c=String(x.contractRef||''),l=String(x.shipment||''),i=exLegacyIndex(x);return c&&l&&i!==''?`${c}|${l}|${i}`:''},exLegacyGroups=new Map();allBridgeEx.forEach(x=>{const k=exLegacyIdentity(x);if(k)exLegacyGroups.set(k,[...(exLegacyGroups.get(k)||[]),x])});let exLoads=parse('tt35exload',[]),ambiguousExIds=new Set(allBridgeEx.filter(x=>!exLegacyIdentity(x)||(exLegacyGroups.get(exLegacyIdentity(x))||[]).length!==1).map(x=>String(x.id)));exLoads.filter(x=>ambiguousExIds.has(String(x.sodaId))).forEach(x=>{const key=`EXMILL|${x.id||''}|${x.sodaId||''}|${x.container||''}`;if(!qSeen.has(key)){quarantine.push({key,at:new Date().toISOString(),reason:'Legacy Ex-Mill loading record cannot be uniquely proven by Contract + Lot + allocation',contractRef:x.contractRef||'',lotRef:x.lotRef||x.shipment||'',containers:[x]});qSeen.add(key)}});if(quarantine.length)put('tt39bridgequarantine',quarantine);let exInstructions=parse('tt40exinstructions',[]),oldInstructions=new Map(exInstructions.filter(x=>x._ttBridge==='exports').map(x=>[x._ttBridgeId,x]));exInstructions=exInstructions.filter(x=>x._ttBridge!=='exports');
    (root.millSync.exportLoading||[]).forEach(x=>{if(!x.contractRef||!x.lotId)return;const c=contract(x.contractRef),prod=x.production||{};(x.plan?.allocations||[]).forEach((a,position)=>{const i=Number.isInteger(a._ttAllocationIndex)?a._ttAllocationIndex:position;const lotRecord=(root.shipments||[]).find(s=>String(s.id)===String(x.shipmentId))||{},bid=(x.shipmentId?x.shipmentId+'|':'')+x.contractRef+'|'+x.lotId+'|'+i,pk=(c.packings||[])[Number(a.packIndex||0)]||(c.packings||[])[0]||{},unitKg=cornContract(c)&&(pk.looseBulk===true||/\b(?:loose|bulk)\b/i.test(String(pk.type||'')))?0:String(c.packingUnit||'KG').toUpperCase().startsWith('LB')?Number(pk.size||0)*.45359237:Number(pk.size||0),bpc=unitKg?Math.round(Number(a.weightPer||0)*1000/unitKg):0,isExternal=/external|ex-mill/i.test(String(a.type||''))&&!/transtrade|tti rice/i.test(String(a.name||''));if(isExternal){const exLegacyKey=`${x.contractRef}|${x.lotId}|${i}`,exLegacyMatches=exLegacyGroups.get(exLegacyKey)||[],legacy=oldEx.get(bid)||(exLegacyMatches.length===1?exLegacyMatches[0]:{}),old=oldInstructions.get(bid)||{},baseVariety=commercialBase(c.product),displayName=readyDisplay(baseVariety),seller=String(lotRecord.seller||c.seller||'TTI').toUpperCase(),entity=seller==='BRM'||(seller==='TG'&&String(lotRecord.customs?.exporter||'TTI').toUpperCase()==='BRM')?'BRM':'TTI';exInstructions.push({...old,id:old.id||stableId('xmi|'+bid),_ttBridge:'exports',_ttBridgeId:bid,_ttBridgeIndex:i,_ttShipmentId:x.shipmentId||'',legacySodaId:legacy.id||old.legacySodaId||'',entity,mill:a.name||'External Mill',commercialProduct:c.product||'',productIdentityCode:c.productIdentityCode||'',commodity:cornContract(c)?'CORN':'RICE',looseBulk:cornContract(c)&&(pk.looseBulk===true||/\b(?:loose|bulk)\b/i.test(String(pk.type||''))),packingType:pk.type||'',baseVariety:cornContract(c)?(c.variety||commercialBase(c.product)):baseVariety,riceType:c.riceType||'',productStage:cornContract(c)?'RAW':'READY',displayName:cornContract(c)?c.product:displayName,brand:pk.brand||'UNNAMED BRAND',instructionQtyKg:Number(a.containers||0)*Number(a.weightPer||0)*1000,quality:c.quality||'As per export contract',packing:`${pk.size||''} ${c.packingUnit||'KG'} ${pk.type||'bags'}`,special:prod.qualityNotes||c.quality||'',bagTare:String(pk.tare||0)+' g',dryon:a.dryOn||prod.dryOn||'No',craft:a.craftPaper||prod.craftPaper||'No',inspection:a.inspection||prod.inspection||c.inspection||'None',dpp:a.dpp||prod.dpp||'Yes',lotRef:x.lotId,shipmentId:x.shipmentId||'',contractContainers:Number(lotRecord.containers||0),totalContainers:Math.max(1,Math.ceil(Number(a.containers||0))),contractRef:x.contractRef,sentAt:x.sentAt||'',sourceSodaId:old.sourceSodaId||'',loadingComplete:!!old.loadingComplete,shipmentClosed:!!lotRecord.completed||!!lotRecord.cancelled,completedAt:old.completedAt||''});return}const legacyKey=`${x.contractRef}|${x.lotId}|${i}`,legacyMatches=legacyGroups.get(legacyKey)||[],old=oldShips.get(bid)||(legacyMatches.length===1?legacyMatches[0]:{}),preservedContainers=oldShips.has(bid)||legacyMatches.length===1?(old.containers||[]):[];ships.push({...old,id:old.id||stableId('ship|'+bid),_ttBridge:'exports',_ttBridgeId:bid,_ttBridgeIndex:i,_ttShipmentId:x.shipmentId||'',_ttLotId:x.lotId,contractRef:x.contractRef,ref:x.lotId,entity:String(lotRecord.customs?.exporter||c.seller||'TTI').toUpperCase()==='BRM'?'BRM':'TTI',commodity:cornContract(c)?'MAIZE':'RICE',looseBulk:cornContract(c)&&(pk.looseBulk===true||/\b(?:loose|bulk)\b/i.test(String(pk.type||''))),packingType:pk.type||'',productIdentityCode:c.productIdentityCode||'',baseVariety:c.variety||commercialBase(c.product),riceType:c.riceType||'',productStage:'FINISHED',displayName:c.product||'',contractContainers:Number(lotRecord.containers||0),brand:pk.brand||'UNNAMED BRAND',shipping:c.shippingLine||'As advised by Export',mill:a.name||'TTI Rice Mills',totalContainers:Math.max(1,Math.ceil(Number(a.containers||0))),bagsPerContainer:bpc,bagSize:Number(pk.size||0),dryon:a.dryOn||prod.dryOn||'No',craft:a.craftPaper||prod.craftPaper||'No',inspection:a.inspection||prod.inspection||c.inspection||'None',dpp:a.dpp||prod.dpp||'Yes',emptyRequired:Number(a.emptyBags||0),status:old.status||'Open',sentAt:x.sentAt||'',containers:preservedContainers,audit:old.audit||[],reportedBrandKg:Number(a.containers||0)*Number(a.weightPer||0)*1000,recovery:Number(old.recovery||.60),byProducts:old.byProducts||{'B2':.32,'CSR':.03,'Powder':.03,'Other':.02}})})});put('tt30ship',ships);put('tt35exmill',exmills);put('tt40exinstructions',exInstructions);
    exInstructions.forEach(row=>{const c=contract(row.contractRef),variety=c.variety||row.baseVariety||row.commercialProduct;if(variety)row.baseVariety=commercialBase(variety);row.riceType=c.riceType||commercialRiceType(variety)||row.riceType||'';row.brokenGrade=c.brokenText||c.brokenGrade||row.brokenGrade||'';row.displayName=c.product||[row.baseVariety,row.riceType,row.brokenGrade,'Ready Rice'].filter(Boolean).join(' ');row.quality=c.quality||row.quality||''});put('tt40exinstructions',exInstructions);// Legacy bridge cleanup remains staged until the user's explicit Save.
    }
  }

  function millToExports(includeOwn=true){
    const root=parse('transtrade_export_v3_operational',null);if(!root?.shipments)return;const priorAlerts=Array.isArray(root.alerts)?root.alerts:[],seenAlerts=new Set();root.alerts=priorAlerts.filter(a=>{const key=[a.area||'',a.contractRef||'',a.kind||'',a.message||''].join('|');if(seenAlerts.has(key))return false;seenAlerts.add(key);return true});let changed=root.alerts.length!==priorAlerts.length;const alertOnce=(bridgeKey,data)=>{const duplicate=root.alerts.some(a=>a.bridgeKey===bridgeKey||(a.area===data.area&&a.contractRef===data.contractRef&&a.kind===data.kind&&a.message===data.message));if(duplicate)return false;root.alerts.unshift({...data,bridgeKey});changed=true;return true};for(const target of root.shipments.filter(s=>s.kind==='lot')){const legacy=(target.millActuals||[]).filter(a=>a?.source==='Milling'&&!a.shipmentId);if(!legacy.length)continue;const exact=legacy.filter(a=>String(a.contractRef||'')===String(target.contractRef||'')&&String(a.lotRef||'')===String(target.lotId||'')),ambiguous=legacy.filter(a=>!exact.includes(a));exact.forEach(a=>{a.shipmentId=target.id;a.contractRef=target.contractRef;a.lotRef=target.lotId;changed=true});if(!ambiguous.length)continue;const prior=target.millActualsQuarantine||[],qNumbers=new Set(prior.map(a=>String(a.number||a.container||'')));target.millActualsQuarantine=[...prior,...ambiguous.filter(a=>!qNumbers.has(String(a.number||a.container||''))).map(a=>({...a,quarantinedAt:new Date().toISOString(),quarantineReason:'Legacy Milling identity lacks a provable Contract + Lot match'}))];target.millActuals=(target.millActuals||[]).filter(a=>!ambiguous.includes(a));alertOnce('migration|'+target.id,{id:'AL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7),area:'MILL ACTUALS',contractRef:target.contractRef,kind:'Migration Review',message:`Unproven legacy Milling container data for ${target.contractRef} / ${target.lotId} was quarantined. Valid Contract + Lot records were preserved.`,createdAt:new Date().toISOString(),seen:false});changed=true}
    const add=(shipment,row,location)=>{const ref=String(shipment||''),contractRef=String(row?.contractRef||''),lotRef=String(row?.lotRef||row?.shipment||''),target=root.shipments.find(s=>String(s.id)===ref)||(contractRef&&lotRef?root.shipments.find(s=>s.kind==='lot'&&String(s.contractRef||'')===contractRef&&String(s.lotId||'')===lotRef):null);if(!target||!row?.container)return;target.millActuals=target.millActuals||[];const clean=String(row.container).replace(/[^A-Za-z0-9]/g,'').toUpperCase(),number=/^[A-Z]{4}\d{7}$/.test(clean)?clean.slice(0,10)+'-'+clean.slice(10):String(row.container).toUpperCase(),contributionId=String(row._contributionId||[location,row.brand,row.gate,row.date,row.bags,row.weight??row.kg].join('|'));const c=(root.contracts||[]).find(c=>c.ref===target.contractRef)||{},pk=(c.packings||[]).find(p=>String(p.brand||'').toUpperCase()===String(row.brand||'').toUpperCase())||(c.packings||[])[0]||{},bags=Number(row.bags||0),tare=bags*Number(pk.tare||0)/1000+(pk.masterBag?.enabled?Number(pk.masterBag.qty||0)*Number(pk.masterBag.tare||0)/1000:0),net=Number(row.weight??row.kg??0),docAlloc=(target.loadingPlan?.allocations||[]).find(a=>{const ap=(c.packings||[])[Number(a.packIndex||0)]||{};return String(ap.brand||'').toUpperCase()===String(row.brand||'').toUpperCase()&&(!location||String(a.name||'')===String(location))})||(target.loadingPlan?.allocations||[]).find(a=>{const ap=(c.packings||[])[Number(a.packIndex||0)]||{};return String(ap.brand||'').toUpperCase()===String(row.brand||'').toUpperCase()}),docNet=cornContract(c)?net:Number(docAlloc?.weightPer||0)>0?Number(docAlloc.weightPer)*1000:(target.kind==='lot'&&Number(target.containers||0)>0?Number(target.plannedQty||0)*1000/Number(target.containers):net),contribution={id:contributionId,location,brand:row.brand||pk.brand||'',packing:`${pk.size||''} ${c.packingUnit||'KG'}`,bags,netKg:net,millNetKg:net,tareKg:cornContract(c)?Number(row.packingKg||0):tare,grossKg:cornContract(c)?Number(row.cargoGrossKg||net):net+tare,weightBasis:row.weightBasis||'',weighbridgeKg:row.weighbridgeKg??null,silicaKg:Number(row.silicaKg||0),kraftKg:Number(row.kraftKg||0),truck:row.truck||'',gatePass:row.gate||'',loadedDate:row.date||''};let actual=target.millActuals.find(a=>String(a.number||a.container||a.containerNo||'').replace(/[^A-Za-z0-9]/g,'').toUpperCase()===clean);const expected=Number(target.containers||0);if(!actual&&expected>0&&target.millActuals.length>=expected){alertOnce('limit|'+target.id+'|'+clean,{id:'AL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7),area:'MILL ACTUALS',contractRef:target.contractRef,kind:'Container Limit',message:`Rejected extra container ${number}. ${target.contractRef} / ${target.lotId} is instructed for ${expected} physical container(s).`,createdAt:new Date().toISOString(),seen:false});return}if(actual){actual.number=actual.number||number;actual.seal=actual.seal||(row.seal?String(row.seal||'').toUpperCase():'');actual.contributions=Array.isArray(actual.contributions)&&actual.contributions.length?actual.contributions:actual._ttPartialActual?[]:[{id:'legacy',location:actual.location,brand:actual.brand,packing:actual.packing,bags:Number(actual.bags||0),netKg:Number(actual.millNetKg??actual.netKg??0),millNetKg:Number(actual.millNetKg??actual.netKg??0),tareKg:Number(actual.tareKg||0),grossKg:Number(actual.grossKg||0)}];const existingContributionIndex=actual.contributions.findIndex(x=>String(x.id)===contributionId);if(existingContributionIndex>=0){actual.contributions[existingContributionIndex]=cornContract(c)&&row.weightBasis?{...actual.contributions[existingContributionIndex],...contribution}:{...actual.contributions[existingContributionIndex],...Object.fromEntries(Object.entries(contribution).filter(([_,v])=>v!==''&&v!==0&&v!==null&&v!==undefined))}}else{if(actual.seal&&row.seal&&String(actual.seal).toUpperCase()!==String(row.seal).toUpperCase()){alertOnce('conflict|'+target.id+'|'+clean+'|'+String(actual.seal)+'|'+String(row.seal),{id:'AL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7),area:'MILL ACTUALS',contractRef:target.contractRef,kind:'Mill Conflict',message:`Container ${number} returned with conflicting seals ${actual.seal} / ${row.seal}. Export review required.`,createdAt:new Date().toISOString(),seen:false});return}actual.contributions.push(contribution)}actual.bags=actual.contributions.reduce((n,x)=>n+Number(x.bags||0),0);actual.millNetKg=actual.contributions.reduce((n,x)=>n+Number(x.millNetKg??x.netKg??0),0);actual.netKg=cornContract(c)?actual.millNetKg:docNet;actual.documentNetKg=actual.netKg;actual.tareKg=actual.contributions.reduce((n,x)=>n+Number(x.tareKg||0),0);actual.grossKg=actual.netKg+actual.tareKg;actual.shipmentId=target.id;actual.contractRef=target.contractRef;actual.lotRef=target.lotId||ref;actual.location=[...new Set(actual.contributions.map(x=>x.location).filter(Boolean))].join(' + ');actual.brand=[...new Set(actual.contributions.map(x=>x.brand).filter(Boolean))].join(' + ');actual.packing=[...new Set(actual.contributions.map(x=>x.packing).filter(Boolean))].join(' + ');actual.truck=[...new Set(actual.contributions.map(x=>x.truck).filter(Boolean))].join(' + ');actual.gatePass=[...new Set(actual.contributions.map(x=>x.gatePass).filter(Boolean))].join(' + ');actual.loadedDate=[...new Set(actual.contributions.map(x=>x.loadedDate).filter(Boolean))].join(' + ')}else{actual={number,seal:String(row.seal||'').toUpperCase(),packing:contribution.packing,packSize:Number(pk.size||0),unit:c.packingUnit||'KG',bags,netKg:docNet,documentNetKg:docNet,millNetKg:net,tareKg:contribution.tareKg,grossKg:docNet+contribution.tareKg,brand:contribution.brand,location,truck:contribution.truck,gatePass:contribution.gatePass,loadedDate:contribution.loadedDate,shipmentId:target.id,contractRef:target.contractRef,lotRef:target.lotId||ref,source:'Milling',contributions:[contribution]};target.millActuals.push(actual)}alertOnce('update|'+target.id+'|'+clean+'|'+contributionId,{id:'AL-'+Date.now()+'-'+Math.random().toString(36).slice(2,7),area:'MILL ACTUALS',contractRef:target.contractRef,kind:'Mill Update',message:`Container ${number} / seal ${row.seal||''} contribution received from ${location}`,createdAt:new Date().toISOString(),seen:false});changed=true};
    const ships=parse('tt30ship',[]);if(includeOwn)ships.filter(s=>s&&s._ttBridge==='exports').forEach(s=>(s.containers||[]).forEach(c=>add(s._ttShipmentId||s.shipmentId,{...c,shipmentId:s._ttShipmentId||s.shipmentId||'',contractRef:s.contractRef||'',lotRef:s._ttLotId||s.ref||'',brand:s.brand||'',_contributionId:`TTI|${s._ttShipmentId||s.shipmentId||''}|${c.container}|${s.brand||''}|${c.gate||''}`},s.millName||s.mill||'TTI Rice Mills')));if(includeOwn)(parse('tt32exportsync',[])||[]).forEach(f=>{const s=ships.find(x=>f.shipmentId&&String(x._ttShipmentId||'')===String(f.shipmentId))||ships.find(x=>f.contractRef&&String(x.contractRef||'')===String(f.contractRef)&&String(x._ttLotId||x.ref||'')===String(f.lotRef||f.shipment||''));if(!s)return;const c=s?.containers?.find(x=>String(x.container)===String(f.container));add(f.shipmentId||s._ttShipmentId,{...f,...c,shipmentId:f.shipmentId||s._ttShipmentId,contractRef:f.contractRef||s.contractRef,lotRef:f.lotRef||s._ttLotId||s.ref,brand:f.brand||s?.brand,_contributionId:`TTI|${f.shipmentId||s._ttShipmentId}|${f.container}|${f.brand||s?.brand||''}|${f.gate||c?.gate||''}`},'TTI Rice Mills')});


    const sodas=parse('tt35exmill',[]),exInstructions=parse('tt40exinstructions',[]);(parse('tt35exload',[])||[]).forEach(x=>{const s=sodas.find(z=>String(z.id)===String(x.sodaId)),instruction=exInstructions.find(z=>String(z.id)===String(x.instructionId));if(!s||!instruction)return;add(x.shipmentId||instruction.shipmentId,{...x,weight:x.netKg??x.kg,shipmentId:x.shipmentId||instruction.shipmentId,contractRef:x.contractRef||instruction.contractRef,lotRef:x.lotRef||instruction.lotRef,brand:x.brand||instruction.brand||'',_contributionId:`EX|${x.instructionId||''}|${x.shipmentId||instruction.shipmentId}|${x.container}|${x.gate||''}`},instruction.mill||s.mill||'Ex-Mill')});
    for(const target of root.shipments.filter(row=>row.kind==='lot')){const contract=(root.contracts||[]).find(c=>c.ref===target.contractRef)||{};if(!cornContract(contract))continue;const own=ships.filter(row=>String(row._ttShipmentId||'')===String(target.id)),external=parse('tt40exinstructions',[]).filter(row=>String(row.shipmentId||'')===String(target.id)),expected=(target.loadingPlan?.allocations||[]).length,complete=expected>0&&own.length+external.length===expected&&own.every(row=>row.status==='Completed')&&external.every(row=>row.loadingComplete===true);if(complete&&!target.millLoadingCompleted){target.millLoadingCompleted=true;target.millLoadingCompletedAt=new Date().toISOString();target.customsWeightVersions=[...(target.customsWeightVersions||[]),{at:target.millLoadingCompletedAt,basis:'Preliminary loading plan',plannedQty:target.plannedQty,allocations:JSON.parse(JSON.stringify(target.loadingPlan?.allocations||[])),customs:JSON.parse(JSON.stringify(target.customs||{}))}];changed=true}if(complete){const actualKg=(target.millActuals||[]).reduce((sum,row)=>sum+Number(row.millNetKg||row.netKg||0),0);if(target.customsActualWeightKg!==actualKg){target.customsActualWeightKg=actualKg;changed=true}}else if(target.millLoadingCompleted){target.millLoadingCompleted=false;changed=true}}
    if(changed)put(EXPORT_STORE,root);
  }
  function bridge(){try{exportsToMill();millToExports(access.moduleId!=='milling')}catch(e){console.error('Transtrade inter-module bridge',e)}}
  function notifyRemote(keys=[]){dispatchEvent(new CustomEvent('tt:shared-updated',{detail:{by:lastRemoteBy,keys}}))}
  function showSyncError(msg,conflict){console.error(msg);if(conflict)dispatchEvent(new CustomEvent('tt:shared-conflict',{detail:{message:msg}}))}
  function checkInbound(){if(document.hidden)return;if(exportWorkspaceBusy()){deferInbound();return}const now=Date.now();if(pending.size||inFlight.size){clearTimeout(inboundRetry);if(access.moduleId!=='milling')inboundRetry=setTimeout(checkInbound,300);return}if(now-lastInboundCheck<800)return;lastInboundCheck=now;getRemote(false)}
  // A bill Save appends only its reviewed record. It never flushes another form.
  async function deleteMillRecord(intent){
    if(access.moduleId!=='milling')throw new Error('Open Milling before deleting a Mill entry.');
    // A saved-row action must not flush or wait for another form's staged data.
    // Lock only collections this deletion can replace in its acknowledgement.
    const related={tt30prod:['tt36bagissues','tt30prodaudit','tt32labourfeed'],tt33bagreceipts:['tt30bags']};
    const keys=[intent.collection,...(related[intent.collection]||[])];
    for(const key of keys){
      const confirmed=committedValues.get(key);
      if(pending.has(key)&&!inFlight.has(key)&&typeof confirmed==='string'&&legacySame(pending.get(key),confirmed,key)&&legacySame(localStorage.getItem(key),confirmed,key)){
        pending.delete(key);queuedBase.delete(key);failedKeys.delete(key);
      }
    }
    if(keys.some(key=>pending.has(key)||inFlight.has(key)))throw new Error('This entry has an unfinished change. Finish its save before deleting it.');
    const originals=new Map(keys.map(key=>[key,localStorage.getItem(key)]));
    keys.forEach(key=>inFlight.add(key));saveHolds++;waiting();
    try{
      const response=await fetch('/api/mill_record_delete.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({...intent,csrf:access.csrf})});
      const saved=await response.json();
      if(!response.ok||!saved.ok)throw new Error(saved.error||'Deletion could not be confirmed. Retry the same deletion.');
      if(saved.receipt?.requestKey!==intent.requestKey||saved.receipt?.collection!==intent.collection||saved.receipt?.sourceId!==String(intent.sourceId)||(intent.loadId&&saved.receipt?.loadId!==String(intent.loadId))||typeof saved.values?.[intent.collection]!=='string')throw new Error('Deletion acknowledgement is incomplete. Retry the same deletion.');
      for(const [key,value] of Object.entries(saved.values)){
        if(!keys.includes(key)||typeof value!=='string'||!Number.isInteger(saved.meta?.[key]?.version))throw new Error('Deletion returned incomplete saved entries. Retry the same deletion.');
        if(pending.has(key)||localStorage.getItem(key)!==originals.get(key))throw new Error('The entry was deleted. Reopen saved entries to view the confirmed result.');
      }
      for(const [key,value] of Object.entries(saved.values)){
        directSet(key,value);committedValues.set(key,value);receipts.set(key,value);keyVersions.set(key,saved.meta[key].version);remoteKeys.add(key);
      }
      return saved.receipt;
    }finally{keys.forEach(key=>inFlight.delete(key));saveHolds--;waiting();}
  }
  async function commitProduction(record,before=null){
    if(access.moduleId!=='milling')throw new Error('Open the Milling workspace before saving production.');
    const keys=['tt30prod','tt36bagissues','tt30prodaudit'];
    if(keys.some(key=>pending.has(key)||inFlight.has(key)))throw new Error('Production has an unfinished local change. Review it before saving.');
    const originals=new Map(keys.map(key=>[key,localStorage.getItem(key)]));keys.forEach(key=>inFlight.add(key));saveHolds++;waiting();
    try{
      const result=await window.TT_PRODUCTION_SOURCE_SAVE.commit({endpoint,access,record,before});
      const values={tt30prod:{value:result.value,version:result.version},...result.related};
      for(const key of keys){const row=values[key];if(!row||typeof row.value!=='string'||pending.has(key)||localStorage.getItem(key)!==originals.get(key))continue;
        directSet(key,row.value);committedValues.set(key,row.value);receipts.set(key,row.value);if(Number.isInteger(row.version))keyVersions.set(key,row.version);remoteKeys.add(key);
      }
      return result.record;
    }finally{keys.forEach(key=>inFlight.delete(key));saveHolds--;waiting()}
  }
  async function commitBagReceipt(intent){
    if(access.moduleId!=='milling')throw new Error('Supplier receipt saving belongs to Milling.');
    const keys=['tt30bags','tt33bagreceipts'];if(keys.some(key=>pending.has(key)||inFlight.has(key)))throw new Error('A bag order or receipt has an unfinished local change. Review it before saving.');
    const originals=new Map(keys.map(key=>[key,localStorage.getItem(key)]));keys.forEach(key=>inFlight.add(key));saveHolds++;waiting();
    try{const saved=await window.TT_BAG_RECEIPTS.commit(intent);for(const key of keys){const row=saved.sourceValues?.[key];if(!row||typeof row.value!=='string'||pending.has(key)||localStorage.getItem(key)!==originals.get(key))continue;directSet(key,row.value);committedValues.set(key,row.value);receipts.set(key,row.value);keyVersions.set(key,Number(row.version||0));remoteKeys.add(key);}return saved;}
    finally{keys.forEach(key=>inFlight.delete(key));saveHolds--;waiting();}
  }
  async function commitOtherBagReceipt(body){
    if(access.moduleId!=='milling'||body.action!=='receive')throw new Error('Open Milling to receive other exporter bags.');
    const keys=['tt30bags','tt33bagreceipts'];if(keys.some(k=>pending.has(k)||inFlight.has(k)))throw new Error('Finish the current bag action before receiving.');
    const originals=new Map(keys.map(k=>[k,localStorage.getItem(k)]));keys.forEach(k=>inFlight.add(k));saveHolds++;waiting();
    try{
      const response=await fetch('/api/other_exporter_bags.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({...body,csrf:access.csrf})}),saved=await response.json();
      if(!response.ok||!saved.ok)throw Object.assign(new Error(saved.error||'Receipt could not be confirmed.'),{definitive:response.status>=400&&response.status<500});
      if(saved.order?.exporterDealId!==body.sodaId||saved.scope?.entity!==body.entity||saved.scope?.locationId!==body.locationId||saved.receipt?.qty!==body.qty||saved.receipt?.date!==body.date)throw new Error('The receipt acknowledgement does not match this SODA and physical receipt.');
      if(body.recordActual&&(saved.receipt.brand!==body.brand||Number(saved.receipt.actualTareGrams)!==Number(body.actualTareGrams)||saved.receipt.acceptedQty!==body.qty||saved.receipt.quarantinedQty!==0||Number.parseFloat(saved.receipt.sourceSnapshot?.packingSize)!==Number(body.packingKg)||saved.receipt.sourceSnapshot?.bagType!==body.bagType))throw new Error('The server did not confirm the actual packing, marking, material and tare. Confirm the same action.');
      for(const k of keys){const row=saved.sourceValues?.[k];if(!row||typeof row.value!=='string'||!Number.isInteger(row.version))throw new Error('Receipt source acknowledgement is incomplete. Confirm the same action.');}
      for(const k of keys){const row=saved.sourceValues[k];if(!pending.has(k)&&localStorage.getItem(k)===originals.get(k)){directSet(k,row.value);committedValues.set(k,row.value);receipts.set(k,row.value);keyVersions.set(k,row.version);remoteKeys.add(k);}}
      return saved;
    }finally{keys.forEach(k=>inFlight.delete(k));saveHolds--;waiting();}
  }
  async function commitMillAction(key,record,before=null,prefix='',arrivalBefore=null,checkOnly=false){
    if(access.moduleId!=='milling'||!['tt30queue','tt30slips','tt30directoralerts','tt37usedbags','tt33pettyexp','tt32stockadj','tt35localsales','tt35exportersale','tt39physicalconfirmations'].includes(key))throw new Error('Unsupported Milling action.');
    const keys=key==='tt32stockadj'?[key,'tt32labourfeed']:key==='tt39physicalconfirmations'?[key,'tt32stockadj']:key==='tt30slips'&&arrivalBefore?[key,'tt30queue']:[key];
    if(keys.some(k=>pending.has(k)||inFlight.has(k)))throw new Error('This collection has an unfinished change. Reload and review it before saving.');
    keys.forEach(k=>inFlight.add(k));saveHolds++;waiting();
    try{const result=await window.TT_MILL_ACTION_SAVE.commit({endpoint,access,key,record,before,prefix,arrivalBefore,checkOnly});
      if(!result)return null;
      for(const [k,row] of Object.entries({[key]:{value:result.value,version:result.version},...result.related})){
        if(!keys.includes(k)||pending.has(k))continue;directSet(k,row.value);committedValues.set(k,row.value);receipts.set(k,row.value);keyVersions.set(k,Number(row.version||0));remoteKeys.add(k);
      }
      if(key==='tt35localsales')Object.defineProperty(result.record,'localSalesPostings',{value:result.localSalesPostings});
      dispatchEvent(new CustomEvent('tt:shared-saved',{detail:{key}}));return result.record;
    }catch(error){settleCommits(error.message||'The Milling action was not confirmed.');throw error;}
    finally{keys.forEach(k=>inFlight.delete(k));saveHolds--;settleCommits();waiting()}
  }
  async function appendMillBill(key,record,prefix=''){
    if(access.moduleId!=='milling'||!['tt38labourbills','tt38kebills','tt38reprocessbills','tt37processingexpenses','tt39rentpayments','tt39salaryadvances'].includes(key))throw new Error('Unsupported Mill bill.');
    if(pending.has(key)||inFlight.has(key))throw new Error('This bill collection has an unfinished local change. Review it before saving.');
    const before=localStorage.getItem(key);inFlight.add(key);saveHolds++;waiting();
    try{
      const result=await window.TT_MILL_SOURCE_SAVE.append({endpoint,access,key,record,prefix});
      // A confirmed server save updates this collection only, without rebuilding forms.
      if(!pending.has(key)&&localStorage.getItem(key)===before){directSet(key,result.value);committedValues.set(key,result.value);receipts.set(key,result.value);keyVersions.set(key,result.version);remoteKeys.add(key)}
      return result.posting?{...result.record,labourPosting:result.posting}:result.record;
    }finally{inFlight.delete(key);saveHolds--;waiting()}
  }
  async function amendMillBill(key,body){
    if(access.moduleId!=='milling'||!['tt38labourbills','tt38kebills','tt38reprocessbills','tt37processingexpenses'].includes(key)||body.collection!==key)throw new Error('Unsupported Mill amendment.');
    if(pending.has(key)||inFlight.has(key))throw new Error('This collection has an unfinished local change. Review it before amending.');
    const before=localStorage.getItem(key);inFlight.add(key);saveHolds++;waiting();
    try{
      const response=await fetch('api/mill_source_amend.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({...body,csrf:access.csrf})}),data=await response.json();
      if(!response.ok||!data.ok)throw Object.assign(new Error(data.error||'The amendment was not confirmed.'),{definitive:response.status===422});
      if(data.collection!==key||data.entity!==body.entity||String(data.result?.record?.id)!==String(body.sourceId)||typeof data.result?.value!=='string')throw new Error('The amendment acknowledgement did not match this source.');
      const result=data.result;
      if(!pending.has(key)&&localStorage.getItem(key)===before){directSet(key,result.value);committedValues.set(key,result.value);receipts.set(key,result.value);keyVersions.set(key,Number(result.version));remoteKeys.add(key)}
      return result;
    }finally{inFlight.delete(key);saveHolds--;waiting()}
  }
  async function commitMillSettings(entries){
    const keys=entries.map(e=>e.key);if(access.moduleId!=='milling'||keys.some(k=>pending.has(k)||inFlight.has(k)))throw new Error('Finish the current setup save before retrying.');
    keys.forEach(k=>inFlight.add(k));saveHolds++;waiting();
    try{return await window.TT_MILL_SETTINGS_SAVE.commit({endpoint,access,entries,onConfirmed:row=>{directSet(row.key,row.value);committedValues.set(row.key,row.value);receipts.set(row.key,row.value);keyVersions.set(row.key,row.version);remoteKeys.add(row.key);}});}finally{keys.forEach(k=>inFlight.delete(k));saveHolds--;waiting();}
  }
  async function readExportSaveSnapshot(){
    if(access.moduleId!=='exports'||!allowed(EXPORT_STORE))throw new Error('The saved Exports records are unavailable.');
    const response=await fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin',cache:'no-store'});
    const snapshot=await response.json(),value=snapshot.values?.[EXPORT_STORE],version=snapshot.meta?.[EXPORT_STORE]?.version;
    if(!response.ok||!snapshot.ok||typeof value!=='string'||!Number.isInteger(version))throw new Error(snapshot.error||'The saved Exports records could not be checked.');
    return {value,version};
  }
  async function commitContractChanges(changes,matches,identity,description,expectedVersion){
    const key=EXPORT_STORE,localVersion=keyVersions.get(key)??0,baseVersion=expectedVersion??localVersion,label=description||(identity?.kind==='bagOrder'?'Bag Order':'sales contract');
    if(access.moduleId!=='exports'||!allowed(key)||inFlight.has(key))throw new Error(`Finish the existing Exports save before saving this ${label}.`);
    const queued=pending.get(key);
    if(queued!==undefined&&(queuedBase.get(key)!==localVersion||(expectedVersion!==undefined&&queued!==exportWorkspaceProjection)))throw new Error(`Reload Exports before saving this ${label}.`);
    if(identity&&identity.baseVersion===undefined){
      const baseline=JSON.parse(committedValues.get(key)||'{}'),guards={};
      if(identity.kind==='bagOrder'){
        const process=baseline.shipments?.find(row=>row.id===identity.processId),contract=baseline.contracts?.find(row=>row.id===identity.id);
        if(!process||!contract||process.contractRef!==contract.ref)throw new Error('The saved shipment for this Bag Order is unavailable. Reopen Exports before issuing the PO.');
        guards.bagOrders=process.bagOrders||[];
        guards.contract=Object.fromEntries(['ref','seller','qty','containers','packingUnit','packings'].map(field=>[field,contract[field]??null]));
      }
      for(const {path} of changes){
        if(identity.kind==='bagOrder')continue;
        const [collection,selector]=path;
        if(typeof selector?.id!=='string'||!Array.isArray(baseline[collection]))continue;
        const row=baseline[collection].find(row=>row.id===selector.id);
        if(row)(guards[collection]??=Object.create(null))[selector.id]=row;
      }
      identity.baseVersion=baseVersion;
      identity.guards=guards;
    }
    inFlight.add(key);saveHolds++;waiting();
    try{
      let value,version;
      try{
        const response=await fetch(endpoint+'?asset_refs=1',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({key,sourceModule:'Exports',csrf:access.csrf,baseVersion:identity?.baseVersion??baseVersion,contractChanges:JSON.stringify(changes),...(identity?{contractSave:identity}:{})})});
        const saved=await response.json();
        if(!response.ok||!saved.ok)throw Error(saved.error||`The ${label} could not be saved.`);
        if(typeof saved.value!=='string'||!Number.isInteger(saved.keyVersion)||saved.keyVersion<baseVersion||!matches(saved.value)||(identity&&(saved.contractReceipt?.id!==identity.id||saved.contractReceipt?.auditId!==identity.auditId)))throw Error(`The server did not confirm this ${label}.`);
        value=saved.value;version=saved.keyVersion;
      }catch(error){
        // A lost acknowledgement is a read-only check of the exact intended record.
        const snapshot=await readExportSaveSnapshot().catch(()=>null);
        value=snapshot?.value;version=snapshot?.version;
        if(typeof value!=='string'||!Number.isInteger(version)||version<baseVersion||!matches(value))throw error;
      }
      if(pending.get(key)!==queued)throw new Error(`The ${label} was saved. Reload Exports to see the confirmed version.`);
      pending.delete(key);queuedBase.delete(key);failedKeys.delete(key);
      directSet(key,value);committedValues.set(key,value);receipts.set(key,value);keyVersions.set(key,version);remoteKeys.add(key);
      return identity?value:true;
    }finally{inFlight.delete(key);saveHolds--;waiting();}
  }
  window.TT_SHARED_SYNC={deleteMillRecord,inspectLegacy,recoverLegacy,commitContractChanges,readExportSaveSnapshot,commitMillSettings,readVersion:key=>keyVersions.get(key)??null,commitOtherBagReceipt,commitMillAction,commitProduction,commitBagReceipt,appendMillBill,amendMillBill,flush,saveNow,saveContainerLoading,syncSavedContainerLoading,bridgeContainerLoading:millToExports,refresh:refreshNow,projectExportWorkspace,bridge,poll:checkInbound,hold:()=>{saveHolds++;waiting();let released=false;return()=>{if(!released){released=true;saveHolds--;waiting()}}},readCommitted:key=>committedValues.get(key)??null,confirmExportSave:async(attempted,matches)=>{
    if(access.moduleId!=='exports'||!allowed(EXPORT_STORE)||typeof matches!=='function')return false;
    const response=await fetch(endpoint+'?asset_refs=1&r='+Date.now(),{credentials:'same-origin',cache:'no-store'}),snapshot=await response.json();
    const value=snapshot.values?.[EXPORT_STORE],version=snapshot.meta?.[EXPORT_STORE]?.version;
    if(!response.ok||!snapshot.ok||(snapshot.restrictedKeys||[]).includes(EXPORT_STORE)||typeof value!=='string'||!Number.isInteger(version)||!matches(value))return false;
    // Reconcile only the exact failed attempt, and leave other queued writes alone.
    if(!inFlight.has(EXPORT_STORE)&&localStorage.getItem(EXPORT_STORE)===attempted
       &&(!pending.has(EXPORT_STORE)||pending.get(EXPORT_STORE)===attempted)
       &&version>=(keyVersions.get(EXPORT_STORE)??0)){
      pending.delete(EXPORT_STORE);queuedBase.delete(EXPORT_STORE);failedKeys.delete(EXPORT_STORE);
      revision=Math.max(revision,Number(snapshot.revision||0));keyVersions.set(EXPORT_STORE,version);
      receipts.set(EXPORT_STORE,attempted);committedValues.set(EXPORT_STORE,value);
      if(!pending.size&&!inFlight.size)markSaveState('Saved');
    }
    return true;
  },restoreStaged:(key,before,attempted)=>{if(localStorage.getItem(key)!==attempted)return false;if(pending.get(key)===attempted){pending.delete(key);queuedBase.delete(key)}directSet(key,before);return true}};
  // Permanent rule: only explicit application actions save. Inbound checks are read-only and run when staff return to a tab.
  // Remote changes are staged locally and announced through an internal event without persistent interface notices.
  // Exports must reconcile Mill actuals before app.js reads state. Milling must finish its legacy startup first,
  // otherwise that startup can overwrite newly delivered Loading Instructions.
  if(access.moduleId==='exports')bridge();else addEventListener('DOMContentLoaded',()=>{bridge()});
  addEventListener('focus',checkInbound);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)checkInbound()});
})();
</script>
HTML;

$guard = <<<'HTML'
<style>#ttUserBar{position:fixed;right:12px;top:12px;z-index:99999;display:flex;align-items:center;gap:9px;background:#102a46;color:#fff;padding:6px 7px 6px 11px;border-radius:10px;box-shadow:0 5px 18px #0004;font:12px Arial}#ttUserBar.ttHeaderUser{position:static;z-index:auto;flex:0 0 auto;background:rgba(255,255,255,.09);padding:5px 6px 5px 11px;border:1px solid rgba(255,255,255,.16);border-radius:12px;box-shadow:none;font:700 12px Arial;white-space:nowrap}.topbar.ttHasHeaderControls{padding-right:18px}#ttUserBar .ttPower{width:31px;height:31px;display:grid;place-items:center;border-radius:8px;background:#fff;color:#b42318;text-decoration:none;font-size:18px;font-weight:900;line-height:1}#ttUserBar .ttPower:hover{background:#fff0ee}#ttMasterTop{position:static;flex:0 0 auto;width:34px;height:34px;padding:0;border:1px solid rgba(255,255,255,.5);border-radius:8px;background:rgba(255,255,255,.12);color:#fff;display:grid;place-items:center;font:900 18px/1 Arial;cursor:pointer}#ttMasterTop:hover,#ttMasterTop:focus{background:#fff;color:#102a46;outline:none}.ttHeaderDate{color:#fff;font:700 12px Arial;white-space:nowrap}.tt-no-access{display:none!important}@media(max-width:1000px){#ttUserBar.ttHeaderUser{font-size:11px}}@media(max-width:900px){.topbar.ttHasHeaderControls{flex-wrap:wrap}.topbar.ttHasHeaderControls .spacer{display:none}}</style>
<style>
@media screen and (max-width:700px){
  header.ttHasHeaderControls{height:auto;min-height:66px;padding:10px 13px;gap:8px;flex-wrap:wrap}
  header.ttHasHeaderControls>.brand{flex:1 0 100%;min-width:0;overflow-wrap:anywhere}
  header.ttHasHeaderControls>#ttUserBar{margin-left:auto;max-width:100%;min-width:0}
  header.ttHasHeaderControls #ttUserName{white-space:normal;overflow-wrap:anywhere}
}
</style>
<div id="ttUserBar"><span id="ttUserName"></span><a class="ttPower" href="logout.php" title="Log out" aria-label="Log out"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 3v8m5.7-5.7a8 8 0 1 1-11.4 0"/></svg></a></div>
<style>#ttConsoleTop{height:34px;padding:0 11px;border:1px solid rgba(255,255,255,.5);border-radius:8px;background:rgba(255,255,255,.12);color:#fff;display:inline-flex;align-items:center;text-decoration:none;font:800 12px/1 Arial}#ttConsoleTop:hover,#ttConsoleTop:focus{background:#fff;color:#102a46;outline:none}</style>
<script>
(()=>{const addConsole=()=>{const c=window.TT_MODULE_ACCESS||{};if((!c.super&&(c.workspaces||[]).length<2)||document.getElementById('ttConsoleTop'))return;const top=c.moduleId==='exports'?document.querySelector('.topbar'):c.moduleId==='milling'?document.querySelector('header'):null;if(!top)return;const link=document.createElement('a');link.id='ttConsoleTop';link.href=c.super?'/index.php':'/staff-home.php';link.textContent=c.super?'Console':'Home';link.title=c.super?'Return to Control Centre':'Your authorised workspaces';const anchor=document.getElementById('ttUserBar');top.insertBefore(link,anchor?.parentNode===top?anchor:null)};if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',addConsole);else addConsole()})();
</script>
<script>
(()=>{const c=window.TT_MODULE_ACCESS||{},p=c.permissions||{},superUser=!!c.super,bar=document.getElementById('ttUserBar');document.getElementById('ttUserName').textContent=c.user+' · '+c.role;const placeHeaderUser=()=>{if(!bar)return;const top=c.moduleId==='exports'?document.querySelector('.topbar'):c.moduleId==='milling'?document.querySelector('header'):null;if(!top)return;top.classList.add('ttHasHeaderControls');document.getElementById('logoutTop')?.remove();if(c.moduleId==='milling')top.querySelectorAll(':scope > div:not(.brand):not(#ttUserBar)').forEach(x=>x.remove());bar.classList.add('ttHeaderUser');top.appendChild(bar);let date=top.querySelector('.topDate');if(!date){date=document.createElement('span');date.className='topDate ttHeaderDate';date.textContent=new Date().toLocaleDateString(undefined,{weekday:'short',day:'2-digit',month:'short',year:'numeric'});top.insertBefore(date,bar)}let master=document.getElementById('ttMasterTop')||document.getElementById('masterTop');if(!master){master=document.createElement('button')}master.id='ttMasterTop';master.type='button';master.textContent='M';master.title='Master Records';master.setAttribute('aria-label','Master Records');master.onclick=()=>window.location.href='/index.php?view=masters&from='+encodeURIComponent(c.moduleId);top.insertBefore(master,date)};if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',placeHeaderUser);else placeHeaderUser();if(superUser)return;
const norm=s=>String(s||'').toLowerCase().replace(/&/g,'and').replace(/[^a-z0-9]+/g,' ').trim();
const names={'m':'masters','master data':'masters','settings masters':'masters','stock':'stock','arrival list':'queue','arrival pohanch':'arrival','new export bags':'newbags','exports specifications':'instructions','production':'production','export loading':'export','local sales':'local','petty cash':'petty','processing expense':'labour','reprocessing bill':'reprocessbill','used bags in and out':'oldbags','reports':'reports','active shipments':'active','sales contracts':'contracts','completed shipments':'completed','cancelled':'cancelled','fi register':'fi','reports and registers':'reports','sales contract':'contract','bag order':'bags','bag artwork and bag order':'bags','production instructions':'production','loading instructions':'loading','customs documents':'customs','b l documents':'bl','commercial documents':'commercial','certificate of origin':'coo','certificates':'certs','bank covering and dispatch':'cover','tg documents':'tg','l c exchange draft':'lcdraft','document output':'print','history and versions':'history'};
let current='';const actions=i=>p==='all'?['View','Create','Edit']:(Array.isArray(p)?p:(p[i]||[]));const can=(i,a)=>p==='all'||actions(i).includes(a);
function idFor(el){if(c.moduleId==='exports'&&el?.dataset?.workspace){const workspace=el.dataset.workspace;return workspace==='uploads'?'print':workspace==='contract'?'contracts':workspace}let oc=el?.getAttribute?.('onclick')||'',m=oc.match(/(?:openPanel|showTab|openTile)\(['"]([^'"]+)/);if(m)return c.moduleId==='milling'?({outsideLoadingPanel:'export'}[m[1]]||m[1]):m[1];let t=norm(el?.querySelector?.('.label,b')?.textContent||el?.textContent);return names[t]||''}
function apply(){document.querySelectorAll('.tile,.tab,#homeGrid .tile,.stock-prominent').forEach(el=>{let i=idFor(el);if(i&&!can(i,'View'))el.classList.add('tt-no-access')});document.querySelectorAll('[data-home-role="admin-only"]').forEach(el=>el.classList.add('tt-no-access'))}
// Only committed completed-document reprints declare a read intent. Active Print / Save still needs a write grant.
document.addEventListener('click',e=>{let target=e.target.closest('button,.tile,.tab,[onclick]');if(!target)return;if(target.id==='ttMasterTop'){current='masters';return}const completedReprint=c.moduleId==='exports'&&target.dataset.ttCompletedReprint==='true';let i=idFor(target)||current;if(idFor(target))current=idFor(target);if((i&&!can(i,'View'))||(completedReprint&&!can('print','View'))){e.preventDefault();e.stopImmediatePropagation();alert('This icon is not allowed for your login.');return}let text=norm(target.textContent);const bagViewNavigation=c.moduleId==='milling'&&i==='newbags'&&target.dataset.ttViewNavigation==='true'&&target.getAttribute('onclick')==="openPanel('newbags')";let required=completedReprint||bagViewNavigation?'':/edit|amend|correct|update/.test(text)?'Edit':/(^| )add|(^| )new|create|save|issue|upload|send|confirm|receive|dispatch/.test(text)?'Create':'';if(required&&i&&!can(i,required)&&!(required==='Create'&&can(i,'Edit'))){e.preventDefault();e.stopImmediatePropagation();alert(required+' permission is not allowed for this icon.')}},true);
new MutationObserver(apply).observe(document.body,{childList:true,subtree:true});apply();})();
</script>
HTML;

$brandHead = $id === 'exports' ? '<link rel="stylesheet" href="/export-assets.php?name=release-theme.css">' : '';
// Layout polish loads first; the owner-approved palette remains authoritative.
$brandHead .= '<link rel="stylesheet" href="/brand-theme.css?v=20261006-number-entry-1">';
if($id==='milling')$brandHead.='<style id="milling-production-layout">'.$productionLayout.'</style><script src="/accounts/mill-record-delete-ui.js"></script>';
if($localSalesView)$brandHead.='<style>.panel,#localSalesViews{display:none!important}#local.active,#millLanding.active{display:block!important}</style>';
$headPos = stripos($html, '</head>');
if ($headPos !== false) $html = substr_replace($html, $brandHead.'<script src="/shared-reads.js"></script>'.$bootstrap.$sharedBootstrap, $headPos, 0);
$accountsSourceBridge = '<script src="mill-duplicate-approvals.js"></script><script src="accounts/source-bridge.js?v=20261211-handoff-confirmation"></script><script src="accounts/loading-programme-sync.js?v=20260924-explicit-actions-1"></script><script src="accounts/bag-control-bridge.js?v=20260924-explicit-actions-1"></script>';
$brandBody = '<script src="/session-activity.js?v=20261207-idle-2h"></script><script src="/brand-theme.js?v=20261006-number-entry-1"></script>';
$brandBody .= '<script src="/global-validation.js?v=20260909-1"></script>';
if ($id === 'exports') $brandBody .= '<script src="/customer-contract-options.js?v=20260911-reports-1&fix=20261003-no-legacy-completion-1"></script>';
if ($id === 'milling') $brandBody .= '<script src="/milling-quality-identity.js?v=20261203-1"></script><script src="/accounts/mill-liability-status.js?v=20261017-1"></script><script src="/accounts/mill-source-save.js?v=20261017-1"></script><script src="/accounts/mill-action-save.js"></script><script src="/accounts/arrival-recovery-ui.js"></script><script src="/accounts/arrival-visibility.js"></script><script src="/accounts/arrival-device-guard.js"></script><script>window.TT_POST_CONFIRMATION_REVIEW_ONLY=true;</script><script src="/accounts/post-confirmation-ui.js"></script><script src="/accounts/mill-petty-cash-ui.js"></script><script src="/accounts/mill-settings-save.js"></script><script src="/accounts/production-source-save.js?v=20261017-1"></script><script src="/accounts/production-bag-allocation.js?v=20261105-1"></script><script src="/accounts/bag-transfers-ui.js?v=20261120-2"></script><script src="/accounts/outside-export-loading.js"></script><script src="/accounts/bag-receipts-ui.js?v=20261117-1"></script><script src="/accounts/mill-source-amend-ui.js?v=20261017-1"></script>' . $millingTaskScripts;
$localSalesEntry='';
if($localSalesView){
    $entry=file_get_contents(__DIR__.'/milling/local-sales-entry.js');
    $localSalesEntry='<script>'.str_replace('</script','<\\/script',(string)$entry).'</script>';
}
$bodyPos = strripos($html, '</body>');
if ($bodyPos !== false) $html = substr_replace($html, $accountsSourceBridge.$guard.$brandBody.$localSalesEntry, $bodyPos, 0); else $html .= $accountsSourceBridge.$guard.$brandBody.$localSalesEntry;
echo tt_version_local_assets($html);
