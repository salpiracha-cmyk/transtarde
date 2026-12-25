<?php
declare(strict_types=1);

require_once __DIR__.'/fi_credit_advice_link.php';

function tt_export_fi_delete(array $root, array $books, array $confirmedLinks, array $user, array $intent): array {
    $id = $intent['id'] ?? null;
    $reason = is_string($intent['reason'] ?? null) ? trim($intent['reason']) : '';
    if (!is_string($id) || $id === '' || strlen($id) > 160 || $reason === '' || strlen($reason) > 1000) {
        throw new DomainException('Enter a deletion reason of up to 1,000 bytes.');
    }

    $archived = $root['deletedFi'][$id] ?? null;
    $active = array_column($root['fi'] ?? [], null, 'id');
    $fi = $archived['original'] ?? $active[$id] ?? null;
    if (!$fi || !tt_user_business_entity($user, (string)($fi['exporter'] ?? ''), 'Delete')) {
        throw new DomainException('This FI is unavailable. Refresh the register.');
    }
    $expected = $intent['expected'] ?? [];
    foreach (['number', 'date', 'currency', 'exporter', 'updatedAt'] as $field) {
        if (($expected[$field] ?? '') !== ($fi[$field] ?? '')) {
            throw new DomainException('This FI changed. Refresh the register and review it again.');
        }
    }
    if (!is_numeric($expected['value'] ?? null) || (float)$expected['value'] !== (float)($fi['value'] ?? 0)) {
        throw new DomainException('This FI changed. Refresh the register and review it again.');
    }
    // A response can be lost after the server commits. Retrying the same FI is safe.
    if ($archived) return $root;

    if (!empty($fi['allocations']) || !empty($fi['transfers'])) {
        throw new DomainException('This FI has allocation or transfer history and cannot be deleted.');
    }

    $numbers = [(string)$fi['number']];
    foreach (($fi['versions'] ?? []) as $version) {
        $prior = $version['snapshot'] ?? [];
        if (!empty($prior['allocations']) || !empty($prior['transfers'])) {
            throw new DomainException('This FI has allocation or transfer history and cannot be deleted.');
        }
        if (!empty($prior['number'])) $numbers[] = (string)$prior['number'];
    }
    $numbers = array_map(static fn($number) => strtoupper(trim($number)), $numbers);
    $entity = (string)$fi['exporter'];

    foreach (($root['audits'] ?? []) as $event) {
        if (($event['area'] ?? '') !== 'FI Allocation') continue;
        $number = strtoupper(trim(explode(' · ', (string)($event['detail'] ?? ''), 2)[0]));
        if (($event['fiId'] ?? '') === $id || (in_array($number, $numbers, true) && ($event['at'] ?? '') >= ($fi['createdAt'] ?? ''))) {
            throw new DomainException('This FI has allocation history and cannot be deleted.');
        }
    }
    foreach (($root['shipments'] ?? []) as $shipment) {
        foreach (($shipment['customs']['fiAllocations'] ?? []) as $reference) {
            if (($reference['fiId'] ?? '') === $id) {
                throw new DomainException('This FI is linked to a shipment and cannot be deleted.');
            }
        }
    }
    foreach ($confirmedLinks as $reference) {
        if (($reference['entity'] ?? '') === $entity && in_array(strtoupper(trim((string)($reference['fiNumber'] ?? ''))), $numbers, true)) {
            throw new DomainException('This FI has a confirmed credit advice link and cannot be deleted.');
        }
    }
    foreach (($books['carryForwardShipments'] ?? []) as $shipment) {
        if (($shipment['entity'] ?? '') !== $entity) continue;
        foreach (($shipment['fiRefs'] ?? []) as $reference) {
            if (in_array(strtoupper(trim((string)($reference['number'] ?? ''))), $numbers, true)) {
                throw new DomainException('This FI is referenced by a historical shipment and cannot be deleted.');
            }
        }
    }
    foreach (($books['exportCandidates'] ?? []) as $candidate) {
        $meta = $candidate['meta'] ?? [];
        if ($entity !== ($candidate['entity'] ?? '') && $entity !== ($meta['pakistanExporter'] ?? '')) continue;
        foreach (($meta['fiRefs'] ?? []) as $reference) {
            if (in_array(strtoupper(trim((string)$reference)), $numbers, true)) {
                throw new DomainException('This FI is referenced in Accounts and cannot be deleted.');
            }
        }
    }
    foreach (($root['fi'] ?? []) as $other) {
        foreach (($other['transfers'] ?? []) as $transfer) {
            if (in_array($id, [$transfer['fromId'] ?? null, $transfer['toId'] ?? null], true)) {
                throw new DomainException('This FI has transfer history and cannot be deleted.');
            }
        }
    }
    $links = tt_fi_advice_matches($root, $books);
    if (($links[$id]['status'] ?? 'Unmatched') !== 'Unmatched') {
        throw new DomainException('This FI has a linked or possible credit advice match. Review the advice before deleting.');
    }

    $at = gmdate('c');
    $by = (string)($user['full_name'] ?? $user['username'] ?? 'User');
    $root['fi'] = array_values(array_filter($root['fi'], static fn($row) => ($row['id'] ?? '') !== $id));
    $root['deletedFi'][$id] = ['original'=>$fi, 'reason'=>$reason, 'at'=>$at, 'by'=>$by, 'userId'=>(int)($user['id'] ?? 0)];
    $root['audits'] = (array)($root['audits'] ?? []);
    array_unshift($root['audits'], [
        'id'=>'AUD-FI-DELETE-'.bin2hex(random_bytes(12)), 'at'=>$at, 'user'=>$by,
        'area'=>'FI Register', 'action'=>'FI deleted', 'detail'=>$fi['number'].' · '.$reason,
        'entity'=>$entity, 'fiId'=>$id, 'source'=>'Server',
    ]);
    return $root;
}
