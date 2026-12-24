<?php
declare(strict_types=1);

function elq_active_contracts(array $root): array {
    $contracts = [];
    foreach ($root['contracts'] ?? [] as $contract) {
        $ref = $contract['ref'] ?? '';
        if ($ref !== '' && empty($contract['cancelled']) && ($contract['status'] ?? '') !== 'Cancelled') {
            $contracts[$ref] = $contract;
        }
    }
    return $contracts;
}

function elq_sync_processes(array &$root, ?string $onlyContract = null): int {
    $contracts = elq_active_contracts($root);
    $updated = 0;
    foreach ($root['shipments'] ?? [] as $index => $process) {
        $ref = $process['contractRef'] ?? '';
        if (($onlyContract !== null && $ref !== $onlyContract) ||
            ($process['kind'] ?? 'process') !== 'process' || !empty($process['lotId']) ||
            !empty($process['cancelled']) || !empty($process['completed'])) continue;
        $contract = $contracts[$ref] ?? [];
        $quantity = $contract['qty'] ?? null;
        if (($contract['status'] ?? '') === 'Draft' || ($contract['issued'] ?? null) === false ||
            !is_numeric($quantity) || (float)$quantity <= 0) continue;
        $fields = ['plannedQty' => $quantity];
        if (($contract['shipmentMode'] ?? '') === 'BREAK_BULK') $fields['containers'] = 0;
        elseif (is_numeric($contract['containers'] ?? null)) $fields['containers'] = $contract['containers'];
        if ($process === array_replace($process, $fields)) continue;
        $root['shipments'][$index] = array_replace($process, $fields);
        $updated++;
    }
    return $updated;
}

function elq_validate_new_shipments(array $current, array $next): void {
    $contracts = elq_active_contracts($next);
    $existing = array_fill_keys(array_column($current['shipments'] ?? [], 'id'), true);
    $allocated = $newLots = [];
    foreach ($next['shipments'] ?? [] as $shipment) {
        if (!empty($shipment['cancelled'])) continue;
        $ref = $shipment['contractRef'] ?? '';
        $contract = $contracts[$ref] ?? [];
        $new = !isset($existing[$shipment['id'] ?? '']);
        if ($new && (($contract['status'] ?? '') === 'Draft' || ($contract['issued'] ?? null) === false)) {
            throw new DomainException('Issue the sales contract before starting its shipment.');
        }
        if (($shipment['kind'] ?? '') !== 'lot') continue;
        $allocated[$ref] = ($allocated[$ref] ?? 0) + (float)($shipment['plannedQty'] ?? 0);
        if ($new) $newLots[$ref] = $contract;
    }
    foreach ($newLots as $ref => $contract) {
        // Legacy records may lack a contract quantity. The loading form requires it.
        if (!is_numeric($contract['qty'] ?? null)) continue;
        $maximum = (float)$contract['qty'] * (1 + (float)($contract['tolerance'] ?? 0) / 100);
        $roundingAllowance = ($contract['shipmentMode'] ?? '') === 'BREAK_BULK' ? .01 : .001;
        if ((float)$contract['qty'] <= 0 || $allocated[$ref] > $maximum + $roundingAllowance) {
            throw new DomainException('The new lot and existing lots exceed the saved sales contract quantity including tolerance.');
        }
    }
}
