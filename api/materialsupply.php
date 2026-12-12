<?php
/**
 * Material Supply JSON API.
 * GET    ?id=<id>  -> single material supply entry
 * GET    (no id)   -> list (scoped to active company, newest date first - mirrors pages/materialsupply.php)
 * POST             -> create, mirrors pages/materialsupplyform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/materialsupplyform.php exactly
 * DELETE ?id=<id>  -> delete (also removes linked records via ms_delete_linked_records(), mirroring
 *                      pages/materialsupply.php's own delete_confirmed handler exactly)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/production.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function materialsupply_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function materialsupply_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped material supply lookup (mirrors purchasing_require() but returns null instead of redirecting). */
function materialsupply_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('materialSupplies', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Party display name (mirrors pages/materialsupply.php's ms_party_name()), attached for the list/detail view. */
function materialsupply_api_party_name(array $m): string {
    if (!empty($m['soId'])) {
        $so = db_find('saleOrders', $m['soId']);
        if ($so) { $c = purchasing_customer($so['customerId'] ?? ''); if ($c) return $c['name'] ?? '-'; }
    }
    $party = ($m['source'] ?? '') === 'Customer' ? purchasing_customer($m['partyId'] ?? '') : purchasing_vendor($m['partyId'] ?? '');
    return $party['name'] ?? '-';
}

/** Customer id this entry's party resolves to (via its linked Sale Order, else its own partyId for a
 *  direct Customer-sourced entry) - mirrors pages/materialsupply.php's ms_party_id(), drives the list's
 *  Customer filter. */
function materialsupply_api_party_id(array $m): string {
    if (!empty($m['soId'])) {
        $so = db_find('saleOrders', $m['soId']);
        if ($so) return (string)($so['customerId'] ?? '');
    }
    return ($m['source'] ?? '') === 'Customer' ? (string)($m['partyId'] ?? '') : '';
}

function materialsupply_api_with_party(array $m): array {
    $m['partyName'] = materialsupply_api_party_name($m);
    $m['partyIdResolved'] = materialsupply_api_party_id($m);
    $m['status'] = ms_entry_status($m);
    $m['badge'] = ms_badge($m['status']);
    $m['lineData'] = ms_line_data($m);
    if (!empty($m['jobCardId'])) {
        $jc = production_jobcard($m['jobCardId']);
        $m['jobCardLabel'] = $jc ? $jc['id'] . ' - ' . ($jc['item'] ?? '') : $m['jobCardId'];
    }
    return $m;
}

/**
 * Parse+validate the posted `lineItems` array (one per material). Returns [cleanLines, error];
 * cleanLines is [] on error. Each clean line: ['material'=>string,'unit'=>string,'qty'=>float,'cost'=>float].
 */
function materialsupply_api_validate_lines(array $in): array {
    $raw = is_array($in['lineItems'] ?? null) ? $in['lineItems'] : [];
    $lines = [];
    $seenMaterials = [];
    $error = null;
    foreach ($raw as $l) {
        if (!is_array($l)) continue;
        $n = count($lines) + 1;
        $material = trim((string)($l['material'] ?? ''));
        $unit = trim((string)($l['unit'] ?? '')) ?: 'Kg';
        $qtyRaw = trim((string)($l['qty'] ?? ''));
        $costRaw = trim((string)($l['cost'] ?? ''));
        if ($material === '' && $qtyRaw === '' && $costRaw === '') continue; // skip a fully-blank trailing row
        if ($material === '') { $error = "Line $n: material is required"; break; }
        if (mb_strlen($material) > 150) { $error = "Line $n: material description must be at most 150 characters"; break; }
        if (mb_strlen($unit) > 20) { $error = "Line $n: unit must be at most 20 characters"; break; }
        if ($qtyRaw === '' || !is_numeric($qtyRaw) || (float)$qtyRaw <= 0) { $error = "Line $n: quantity must be greater than 0"; break; }
        if ($costRaw !== '' && (!is_numeric($costRaw) || (float)$costRaw < 0)) { $error = "Line $n: cost must be a valid non-negative number"; break; }
        $materialKey = mb_strtolower($material);
        if (isset($seenMaterials[$materialKey])) { $error = '"' . $material . '" is added on more than one line - each material can only appear once'; break; }
        $seenMaterials[$materialKey] = true;
        $lines[] = ['material' => $material, 'unit' => $unit, 'qty' => (float)$qtyRaw, 'cost' => $costRaw !== '' ? (float)$costRaw : 0.0];
    }
    if (!$error && !$lines) $error = 'Please add at least one material';
    return [$error ? [] : $lines, $error];
}

/**
 * Validate + build the data array for create/update, mirroring pages/materialsupplyform.php exactly.
 * Returns [data, error].
 */
function materialsupply_api_validate(array $in): array {
    $g = fn($k, $d = '') => trim((string)($in[$k] ?? $d));
    $sourceIn = $g('msSource');
    $source = $sourceIn === 'Customer' ? 'Customer' : 'Vendor';
    if (!in_array($sourceIn, ['Vendor', 'Customer'], true) && in_array($sourceIn, ms_custom_sources(), true)) $source = $sourceIn;
    $customSource = !in_array($source, ['Vendor', 'Customer'], true);
    // Customer-sourced (job-work) material is now linked to a Sale Order; the party (customer) is derived
    // from that SO rather than picked directly. Vendor/custom sources are unaffected (legacy rows only —
    // new entries are always Customer-sourced, see materialsupplyform.php).
    // The Sale Order picker's value is "<soId>|<lineIndex>" (one option per sellable line, so a
    // used-up line can be excluded from future entries - see production_used_ms_so_lines()).
    $soRaw = $source === 'Customer' ? $g('msSaleOrder') : '';
    $soParts = explode('|', $soRaw, 2);
    $soId = $soParts[0];
    $soLineIndex = isset($soParts[1]) && is_numeric($soParts[1]) ? (int)$soParts[1] : 0;
    $so = $soId !== '' ? purchasing_company_sale_order($soId) : null;
    $partyId = $customSource ? '' : ($source === 'Customer' ? ($so['customerId'] ?? '') : $g('msPartyVendor'));
    $jobCardId = $g('msJobCard');
    [$lines, $lineError] = materialsupply_api_validate_lines($in);

    $materialNames = array_column($lines, 'material');
    $aggQty = array_sum(array_column($lines, 'qty'));
    $materialCost = 0.0;
    foreach ($lines as $l) $materialCost += $l['qty'] * $l['cost'];

    $data = [
        'source' => $source, 'partyId' => $partyId, 'soId' => $so ? $so['id'] : '',
        'soLineIndex' => $so ? $soLineIndex : 0,
        'lineItems' => $lines,
        'material' => implode(', ', $materialNames),
        'unit' => $lines[0]['unit'] ?? 'Kg',
        'suppliedQty' => $aggQty,
        'cost' => count($lines) === 1 ? $lines[0]['cost'] : 0.0,
        'materialCost' => round($materialCost, 2),
        'date' => $g('msDate') ?: today(),
        'remarks' => $g('msRemarks'),
        'jobCardId' => $jobCardId,
    ];

    $err = null;
    if ($lineError) $err = $lineError;
    elseif ($source === 'Customer' && $soId === '') $err = 'Please select a Sale Order';
    elseif ($source === 'Customer' && $soId !== '' && !$so) $err = 'The selected sale order was not found in this company';
    elseif ($source === 'Vendor' && $partyId !== '' && !$customSource && !purchasing_company_vendor($partyId))
        $err = 'The selected vendor was not found in this company';
    elseif ($jobCardId !== '' && !production_jobcard($jobCardId)) $err = 'The selected job card was not found in this company';
    else $err = purchasing_first_error([
        purchasing_len_error($data['remarks'], 'Remarks', 2000),
        !purchasing_date_ok($g('msDate')) ? 'Date is not a valid date' : null,
    ]);

    return [$data, $err];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $m = materialsupply_api_find($id);
        if (!$m) json_error('Material supply entry not found.', 404);
        json_response(['materialSupply' => materialsupply_api_with_party($m)]);
    }
    $all = db_scoped('materialSupplies');
    usort($all, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? '') ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    json_response(['materialSupplies' => array_map('materialsupply_api_with_party', $all)]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = materialsupply_api_input();
    [$data, $error] = materialsupply_api_validate($in);
    if ($error) json_error($error, 400);

    try {
        $rec = array_merge(['id' => uid('MS'), 'companyId' => $co['id'], 'productQty' => 0.0, 'finishedQty' => 0.0], $data);
        db_save('materialSupplies', $rec);
        json_response(['materialSupply' => $rec], 201);
    } catch (Throwable $ex) {
        json_error('Could not save the material supply entry. Please check the values and try again.', 500);
    }
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = materialsupply_api_input();
    $id = materialsupply_api_id($in);
    $m = materialsupply_api_find($id);
    if (!$m) json_error('Material supply entry not found.', 404);

    [$data, $error] = materialsupply_api_validate($in);
    if ($error) json_error($error, 400);

    try {
        $rec = array_merge($m, $data);
        db_save('materialSupplies', $rec);
        json_response(['materialSupply' => $rec]);
    } catch (Throwable $ex) {
        json_error('Could not save the material supply entry. Please check the values and try again.', 500);
    }
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = materialsupply_api_id($in);
    $m = materialsupply_api_find($id);
    if (!$m) json_error('Material supply entry not found.', 404);
    ms_delete_linked_records($m['id']);
    db_delete('materialSupplies', $m['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
