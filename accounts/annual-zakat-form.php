<?php
declare(strict_types=1);

if(!isset($config,$origin,$user)){http_response_code(404);exit;}
require_once dirname(__DIR__).'/api/annual_zakat_core.php';
$azEsc=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$back=$origin==='Directors'?'/directors/index.php':'/accounts/?area=reports';
$config['gramsPerTola']=AZ_GRAMS_PER_TOLA;
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Annual Zakat · Transtrade</title>
    <link rel="stylesheet" href="/brand-theme.css">
    <link rel="stylesheet" href="group-management.css">
    <link rel="stylesheet" href="/directors/workspace.css">
    <link rel="stylesheet" href="annual-zakat.css">
</head>
<body class="az-page<?= $origin==='Directors'?' director-surface':'' ?>">
<header>
    <b>TRANSTRADE</b><span>Annual Zakat</span>
    <nav><span><?=$azEsc($user['full_name']??'')?></span><a class="power" href="/logout.php" aria-label="Log out">⏻</a></nav>
</header>
<main>
    <a class="az-back" href="<?=$azEsc($back)?>">← <?=$azEsc($origin)?></a>
    <div class="az-heading">
        <div><h1>Annual Zakat</h1><p id="azPrintDate"></p></div>
        <button type="button" id="azPrint" hidden>Print</button>
    </div>
    <div class="az-toolbar">
        <label>Assessment date<input id="azDate" type="date" value="<?=$azEsc($config['today'])?>"></label>
        <button type="button" id="azOpen">Open date</button>
        <label>Saved assessments<select id="azSaved"><option value="">Choose an assessment</option></select></label>
    </div>
    <p id="azStatus" role="status" aria-live="polite"></p>
    <section id="azLegacy" hidden><a id="azLegacyLink">Open original assessment</a></section>
    <form id="azForm" hidden>
        <div class="az-year">
            <label>Hijri year<input id="azYear" type="text" inputmode="numeric" maxlength="4" pattern="1[34][0-9]{2}" required></label>
            <label class="az-confirm"><input id="azRamadan" type="checkbox" required> Assessment date is 1 Ramadan</label>
        </div>
        <div id="azSourceNotice" hidden></div>
        <table class="az-lines">
            <thead><tr><th>+/−</th><th>Type</th><th>Description / owner</th><th>Value</th><th>PKR</th><th><span class="az-sr">Actions</span></th></tr></thead>
            <tbody id="azLines"></tbody>
        </table>
        <div class="az-actions">
            <button type="button" id="azAdd">+ Add line</button>
            <a id="azCashLink" target="_blank" rel="noopener">Open Cash Flow</a>
            <button type="button" id="azRefresh">Refresh sources</button>
        </div>
        <div class="az-total">
            <div><span>Net assessable value</span><strong id="azNet">—</strong></div>
            <div><span>Zakat at 2.5%</span><strong id="azDue">—</strong></div>
        </div>
        <label id="azReasonLabel" hidden>Reason for amendment<textarea id="azReason" rows="2" maxlength="1000"></textarea></label>
        <div class="az-actions">
            <button type="submit" id="azPost">Post to Zakat Ledger</button>
            <button type="button" id="azAmend" hidden>Amend assessment</button>
        </div>
    </form>
    <section id="azPrintBody" aria-hidden="true"></section>
    <section id="azLedger" hidden></section>
</main>
<script>window.TT_ANNUAL_ZAKAT=<?=json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>
<script src="/session-activity.js?v=20261207-idle-2h"></script><script src="/brand-theme.js"></script><script src="/document-filenames.js"></script>
<script src="annual-zakat.js"></script>
</body>
</html>
