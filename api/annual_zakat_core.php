<?php
declare(strict_types=1);

require_once __DIR__.'/group_management_core.php';
require_once __DIR__.'/directors_cost_defaults_core.php';

const AZ_GRAMS_PER_TOLA = 11.6638;

function az_cash_total(array $rows, array $rates): array
{
    $selected = [];
    foreach ($rows as $row) {
        if (!empty($row['excluded'])) continue;
        $account = $row['account'] ?? '';
        $section = $row['cashflowSection'] ?? '';
        if (!in_array($account, ['1110', '1120'], true)
            && !in_array($section, ['customers', 'advances', 'suppliers', 'estimates'], true)
            && ($row['type'] ?? '') !== 'ADJUSTMENT') continue;
        $row['amount'] ??= null;
        $bankId = $row['bankAccountId'] ?? '';
        if ($account === '1110' && $bankId !== '') {
            $key = implode('|', [$row['entity'], $row['currency'], $bankId]);
            if (isset($selected[$key])) {
                $prior = $selected[$key]['amount'];
                $selected[$key]['amount'] = $prior === null || $row['amount'] === null
                    ? null : round($prior + $row['amount'], 2);
                continue;
            }
            $row['amount'] = $row['amount'] === null ? null : round((float)$row['amount'], 2);
            $selected[$key] = $row;
        } else {
            $selected[] = $row;
        }
    }
    $total = 0.0;
    $missing = [];
    foreach ($selected as $row) {
        $currency = $row['currency'];
        try {
            $rate = gm_fx($rates, $currency);
        } catch (DomainException) {
            $missing[$currency.' to PKR rate'] = true;
            continue;
        }
        if ($row['amount'] === null || $row['amount'] === '') {
            $missing[$row['label'].' amount'] = true;
            continue;
        }
        $total += round((float)$row['amount'] * $rate, 2);
    }
    return ['amountPKR'=>$missing ? null : round($total, 2), 'missing'=>array_keys($missing)];
}

function az_eligible_assets(array $assets, string $date): array
{
    $rows = [];
    foreach ($assets as $asset) {
        $type = $asset['type'] ?? '';
        $assetDate = (string)($asset['purchaseDate'] ?? '');
        $removedDate = (string)($asset['disposedDate'] ?? $asset['soldDate'] ?? '');
        $name = (string)($asset['name'] ?? '');
        if (($asset['purpose'] ?? '') !== 'RESALE'
            || !in_array($asset['entity'] ?? '', ['TTI','BRM','TG'], true)
            || !in_array($type, ['PROPERTY','MACHINERY','FURNITURE','COMPUTER'], true)
            || !mr_valid_date($assetDate) || $assetDate > $date
            || ($removedDate !== '' && $removedDate <= $date)
            || ($removedDate === '' && in_array(strtoupper((string)($asset['status'] ?? '')), ['SOLD','DISPOSED','RETIRED'], true))
            || ($type === 'PROPERTY' && (($asset['propertyType'] ?? '') === 'HOUSE'
                || preg_match('/\b(?:house|home|office|mill)\b/i', $name)))) continue;
        $id = (string)($asset['id'] ?? '');
        if ($id === '' || $name === '') continue;
        $currency = (string)($asset['currency'] ?? 'PKR');
        $reference = trim((string)($asset['assetTag'] ?? ''));
        $rows[$id] = [
            'id'=>'ASSET-'.$id, 'assetId'=>$id, 'type'=>$type === 'PROPERTY' ? 'PROPERTY' : 'FIXED_ASSET',
            'sign'=>'+', 'label'=>$name, 'owner'=>(string)($asset['ownerName'] ?? ''),
            'entity'=>$asset['entity'], 'currency'=>in_array($currency, ['PKR','AED','USD'], true) ? $currency : 'PKR',
            'source'=>$reference !== '' ? $reference : $id,
            'purchaseCost'=>isset($asset['costCents']) ? (float)$asset['costCents']/100 : null,
            'amount'=>null
        ];
    }
    ksort($rows);
    return array_values($rows);
}

function az_source(array $state, string $date): array
{
    $daily = $state['groupManagementRecords']['DAILY|'.$date] ?? [];
    $section = $daily['sections']['daily'] ?? [];
    $financials = $section['data']['source']['financials'] ?? [];
    $saved = !empty($section['complete']) && !empty($section['data']['cashOnly'])
        && ($financials['cashflowBasis'] ?? '') === 'PARTY_V2';
    $rates = ['PKR'=>1.] + array_replace(dcd_group_rates($state, $date), (array)($daily['sections']['header']['data']['rates'] ?? []));
    $rows = $saved ? array_merge($financials['rows'], $daily['sections']['adjustments']['rows'] ?? [])
        : gm_cashflow_source($state, $date)['rows'];
    $cash = az_cash_total($rows, $rates) + ['date'=>$date, 'saved'=>$saved, 'version'=>$saved ? ($section['version'] ?? 0) : null];
    $assets = az_eligible_assets((array)($state['managedAssets'] ?? []), $date);
    $stamp = hash('sha256', json_encode([$cash, $rates, $assets], JSON_THROW_ON_ERROR));
    return ['cash'=>$cash, 'rates'=>$rates, 'assets'=>$assets, 'stamp'=>$stamp];
}

function az_sheet_source(array $state, array $record): array
{
    return $record['zakatSheet']['source'] ?? az_source($state, $record['date']);
}

function az_rows(array $rows, array $source): array
{
    if (!array_is_list($rows) || count($rows)>500) throw new DomainException('Enter up to 500 worksheet lines.');
    $assets = array_column($source['assets'], null, 'id');
    $clean = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new DomainException('Invalid worksheet line.');
        $id = gm_text($row['id'] ?? '',160);
        if (!preg_match('/^(?:ASSET|MANUAL)-[A-Za-z0-9_-]+$/D', $id) || isset($clean[$id])) throw new DomainException('Each worksheet line needs a distinct source.');
        $asset = $assets[$id] ?? null;
        if (str_starts_with($id, 'ASSET-') && !$asset) throw new DomainException('Refresh to review the currently eligible assets.');
        $type = $asset['type'] ?? gm_text($row['type'] ?? '', 30);
        if (!in_array($type, ['PROPERTY','FIXED_ASSET','TRADING_STOCK','GOLD','SHARES','SALES_TAX','LOAN','OTHER'], true)) throw new DomainException('Select a line type.');
        $label = gm_text($row['label'] ?? '',300);
        $owner = gm_text($row['owner'] ?? '',180);
        $sign = gm_text($row['sign'] ?? '',1);
        $currency = gm_text($row['currency'] ?? 'PKR',3);
        if ($label === '' || !in_array($sign, ['+','-'], true)) throw new DomainException('Enter a description and choose Add or Deduct on each line.');
        if (!in_array($currency, ['PKR','AED','USD'], true)) throw new DomainException('Select an available currency.');
        $details = [];
        if ($type === 'GOLD') {
            $purity = gm_text($row['purity'] ?? '',80);
            $unit = gm_text($row['unit'] ?? '',10);
            $grams = gm_number($row['grams'] ?? null, 'gold weight in grams');
            $rate = gm_number($row['rate'] ?? null, 'gold market rate');
            if ($owner === '' || $purity === '' || $grams<=0 || $rate<=0 || !in_array($unit,['GRAM','TOLA'],true)) throw new DomainException('Enter the gold owner, purity, positive weight and matching market rate per gram or tola.');
            $amount = $grams * $rate / ($unit === 'TOLA' ? AZ_GRAMS_PER_TOLA : 1.);
            $details = compact('purity','unit','grams','rate');
        } else {
            $amount = gm_number($row['amount'] ?? null, in_array($type,['PROPERTY','FIXED_ASSET'],true) ? 'market value for '.$label : 'amount for '.$label);
        }
        $amountPKR = round(gm_number($amount * gm_fx($source['rates'],$currency), 'calculated PKR value') * ($sign === '-' ? -1 : 1),2);
        $entity = $asset['entity'] ?? 'GROUP';
        $clean[$id] = compact('id','type','label','owner','entity','sign','currency','amount','amountPKR') + $details;
    }
    return array_values($clean);
}

function az_post(array $record, array $body, array $source, array $user, array $records): array
{
    if ($record['sections'] && empty($record['zakatSheet'])) throw new DomainException('Open the original assessment to continue this saved record.');
    $year = gm_text($body['hijriYear'] ?? '',4);
    if (!preg_match('/^1[34][0-9]{2}$/D', $year) || empty($body['ramadanDateConfirmed'])) throw new DomainException('Enter the Hijri year and confirm the assessment date is 1 Ramadan.');
    foreach ($records as $other) {
        if (($other['kind'] ?? '') === 'ZAKAT' && $other['id'] !== $record['id']
            && ($other['sections']['header']['data']['hijriYear'] ?? '') === $year) throw new DomainException('This Hijri year has an assessment on '.$other['date'].'.');
    }
    if ($source['cash']['amountPKR'] === null) throw new DomainException('Complete the company Cash Flow amounts and rates for this assessment date.');
    $before = $record['zakatSheet'] ?? null;
    $reason = gm_text($body['reason'] ?? '',1000);
    if ($before && $reason === '') throw new DomainException('Enter a reason for amending the posted assessment.');
    if ($before && ($record['sections']['header']['data']['hijriYear'] ?? '') !== $year) throw new DomainException('The posted assessment retains its original Hijri year.');
    $rows = az_rows((array)($body['rows'] ?? []),$source);
    $version = (int)($before['version'] ?? 0)+1;
    $savedAt = gmdate('c');
    $savedBy = (string)($user['full_name'] ?? $user['username'] ?? '');
    $stamp = compact('version','savedAt','savedBy','reason') + ['complete'=>true,'userId'=>(int)($user['id'] ?? 0)];
    $partRows = [
        'header'=>[], 'properties'=>[], 'gold'=>[], 'shares'=>[], 'adjustments'=>[],
        'financials'=>[gm_row(['id'=>'ZAKAT-CASH','label'=>'Net company cash position','type'=>'FINANCIAL',
            'amount'=>$source['cash']['amountPKR'],'source'=>'Company Cash Flow','sourceDate'=>$record['date']])]
    ];
    foreach ($rows as $row) {
        $section = match($row['type']) {
            'PROPERTY','FIXED_ASSET'=>'properties', 'GOLD'=>'gold', 'SHARES'=>'shares', default=>'adjustments'
        };
        $partRows[$section][] = gm_row(['id'=>$row['id'],'label'=>$row['label'],'type'=>'ADJUSTMENT',
            'entity'=>$row['entity'],'amount'=>$row['amountPKR'],'source'=>$row['owner'] ?: 'Zakat worksheet']);
    }
    foreach ($partRows as $section=>$lines) {
        $record['sections'][$section] = $stamp + ['rows'=>$lines,
            'data'=>$section === 'header' ? ['hijriYear'=>$year,'ramadanDateConfirmed'=>true,'rates'=>['PKR'=>1.]] : []];
    }
    if ($before) $record['history'][] = ['section'=>'zakatSheet','before'=>$before] + $stamp;
    $record['zakatSheet'] = compact('version','rows','source','savedAt','savedBy');
    return $record;
}
