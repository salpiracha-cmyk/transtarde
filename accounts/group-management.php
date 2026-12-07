<?php
declare(strict_types=1);
require dirname(__DIR__).'/auth_store.php';
require_once dirname(__DIR__).'/api/group_management_core.php';
require_once dirname(__DIR__).'/runtime_html.php';
$user=tt_require_login();$origin=($_GET['origin']??'accounts')==='directors'?'Directors':'Accounts';$kind=strtoupper((string)($_GET['kind']??'DAILY'));
if(!in_array($kind,['CASHFLOW','ZAKAT','COSTING','DAILY'],true))$kind='DAILY';
if($kind==='COSTING'){require_once dirname(__DIR__).'/api/directors_trading_core.php';if(dt_cost_permission($user)){header('Location: /directors/costing.php');exit;}}
$allowed=array_values(array_filter(['CASHFLOW','ZAKAT','COSTING','DAILY'],static fn($k)=>gm_permission($user,$k,'View',$origin)));
// Released Daily and Annual Zakat navigation each opens its own permitted workspace.
if(in_array($kind,['DAILY','ZAKAT'],true))$allowed=array_values(array_intersect($allowed,[$kind]));
if(!in_array($kind,$allowed,true)){http_response_code(403);exit('Shared group report access is required.');}
$config=['prepareSheet'=>$kind==='DAILY','csrf'=>tt_csrf(),'kind'=>$kind,'allowed'=>$allowed,'origin'=>strtolower($origin),'today'=>gm_date($_GET['date']??(new DateTimeImmutable('now',new DateTimeZone('Asia/Karachi')))->format('Y-m-d'))];tt_release_read_session();
header('Cache-Control: private, no-store');ob_start();
if($kind==='ZAKAT'&&($_GET['view']??'')!=='sections'){
    require __DIR__.'/annual-zakat-form.php';
    echo tt_version_local_assets((string)ob_get_clean(),'/accounts/');
    exit;
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=$kind==='DAILY'?'Group Daily Position':'Group Management'?> — Transtrade</title><link rel="stylesheet" href="/brand-theme.css"><link rel="stylesheet" href="group-management.css"><link rel="stylesheet" href="/directors/workspace.css"></head><body<?= $origin==='Directors' ? ' class="director-surface"' : '' ?>><header><b>TRANSTRADE</b><span>Group Management</span><nav><span><?=htmlspecialchars((string)($user['full_name']??''),ENT_QUOTES,'UTF-8')?></span><a class="power" href="/logout.php" aria-label="Log out">⏻</a></nav></header><main><a href="<?=$origin==='Directors'?'/directors/index.php':'/accounts/?area=reports'?>">← <?=htmlspecialchars($origin)?></a><h1><?=$kind==='DAILY'?'Group Daily Position':'Group Management'?></h1><div class="toolbar"><label>Report<select id="gmKind"></select></label><label>Assessment / report date<input id="gmDate" type="date" value="<?=htmlspecialchars($config['today'])?>"></label><button id="gmOpen">Open / Refresh</button><label>Saved dates<select id="gmSaved"><option value="">Choose a saved report</option></select></label><button id="gmPrint">Print</button><button id="gmCSV">Export CSV</button></div><div id="gmMessage" role="status" aria-live="polite"></div><div id="gmSummary"></div><nav id="gmSections" class="sections" aria-label="Report sections"></nav><section id="gmEditor"></section><section id="gmSources"></section></main><dialog id="gmPostDetail"><button id="gmCloseDetail" aria-label="Close" class="close">×</button><div id="gmDetailBody"></div></dialog><script>window.TT_GROUP_CONFIG=<?=json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script><script src="/session-activity.js?v=20261207-idle-2h"></script><script src="/brand-theme.js"></script><script src="cash-flow-presentation.js"></script><script src="group-management.js"></script></body></html>
<?php echo tt_version_local_assets((string)ob_get_clean(),'/accounts/'); ?>
