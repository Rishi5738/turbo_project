<?php
/** Production module helpers: job cards, plastic batches, scrap, rework, dispatch. */
require_once __DIR__ . '/sales.php'; // managed_select_attrs() for the editable dropdowns
require_once __DIR__ . '/purchasing.php'; // purchasing_customer()/purchasing_vendor() for production_ms_party_name()

const PRODUCTION_SCRAP_TYPES = ['Off-cut', 'Flash/Burr', 'Metal Chips', 'Rejected Pcs', 'Runner Waste', 'Trim Waste'];
const PRODUCTION_LOGGED_MACHINES = ['Machine 1', 'Machine 2', 'Machine 1 & Machine 2'];
const PRODUCTION_FG_HOURS = ['8-9', '9-10', '10-11', '11-12', '12-1', '1-2', '2-3', '3-4', '4-5', '5-6', '6-7', '7-8'];

/** Scrap Type options for the Log Scrap form - user-editable (add/rename/delete) via the dropdown's own
 *  "+ Add" control, same pattern as production_logged_machines(). */
function production_scrap_type_options(): array {
    $o = setting_get('scrapTypeOptions', null);
    return is_array($o) && $o ? array_values($o) : PRODUCTION_SCRAP_TYPES;
}

/** Job card that exists and belongs to the active company, else null. */
function production_jobcard(?string $id): ?array {
    $j = db_find('jobCards', $id);
    if (!$j || ($j['companyId'] ?? '') !== current_company()['id']) return null;
    return $j;
}

/** Deletes a job card (releasing its linked Material Supply entry and cleaning up linked rework/scrap
 *  entries), scoped to the active company. Returns false (no-op) if the id doesn't exist or belongs to
 *  another company. Shared by pages/jobcards.php, pages/jobcardorder.php and api/jobcards.php so the
 *  cleanup logic can't drift between them. */
function production_delete_jobcard(string $id): bool {
    $j = production_jobcard($id);
    if (!$j) return false;
    if (!empty($j['materialSupplyId'])) {
        $m = db_find('materialSupplies', $j['materialSupplyId']);
        if ($m && ($m['jobCardId'] ?? '') === $id) {
            $m['jobCardId'] = '';
            db_save('materialSupplies', $m);
        }
    }
    foreach (db_where('reworkEntries', 'jobCardId', $id) as $rw) db_delete('reworkEntries', $rw['id']);
    foreach (db_where('scrapEntries', 'jobCardId', $id) as $sc) db_delete('scrapEntries', $sc['id']);
    db_delete('jobCards', $id);
    return true;
}

/** Every job card for the active company that belongs to customer order $so (a Sale Order - every job
 *  card whose soId matches it directly, plus any sourced from a Material Supply entry that was synced
 *  from it), or, when $so is null, to standalone Material Supply entry $ms. Used by pages/jobcardorder.php
 *  to list a single customer order's job cards, and shares the stage/done computation with jobcards.php.
 *  Each item: ['j'=>array, 'stageName'=>string, 'isDone'=>bool]. */
function production_jobcards_for_order(?array $so, ?array $ms): array {
    $out = [];
    foreach (db_scoped('jobCards') as $j) {
        $match = false;
        if ($so && ($j['soId'] ?? '') === $so['id']) $match = true;
        if (!$match && !$so && $ms && ($j['materialSupplyId'] ?? '') === $ms['id']) $match = true;
        if (!$match && $so && !empty($j['materialSupplyId'])) {
            $jms = db_find('materialSupplies', $j['materialSupplyId']);
            if ($jms && ($jms['soId'] ?? '') === $so['id']) $match = true;
        }
        if (!$match) continue;
        $stageName = production_jc_display_stage_name($j);
        $out[] = ['j' => $j, 'stageName' => $stageName, 'isDone' => production_jc_is_done($j)];
    }
    return $out;
}

/** Supplying party's display name for a materialSupplies row (mirrors pages/materialsupply.php's ms_party_name()). */
function production_ms_party_name(array $m): string {
    if (!empty($m['soId'])) {
        $so = db_find('saleOrders', $m['soId']);
        if ($so) { $c = purchasing_customer($so['customerId'] ?? ''); if ($c) return $c['name'] ?? '-'; }
    }
    $party = ($m['source'] ?? '') === 'Customer' ? purchasing_customer($m['partyId'] ?? '') : purchasing_vendor($m['partyId'] ?? '');
    return $party['name'] ?? '-';
}

/** The Sale Order LINE or Material Supply row a Job Card's "jcSO" field refers to. The raw value is either
 *  "<soId>|<lineIndex>" (a specific line item of a sale order) or "ms:<materialSupplyId>", scoped to the
 *  given list of sale orders and material supplies (so both server-render and API agree on company scoping).
 *  Returns ['type'=>'so','row'=>array,'lineIndex'=>int,'line'=>array] or ['type'=>'ms','row'=>array] or null. */
function production_resolve_job_source(string $raw, array $sos, array $materialSupplies): ?array {
    if ($raw === '') return null;
    if (strpos($raw, 'ms:') === 0) {
        $id = substr($raw, 3);
        foreach ($materialSupplies as $m) if ($m['id'] === $id) return ['type' => 'ms', 'row' => $m];
        return null;
    }
    $parts = explode('|', $raw, 2);
    $soId = $parts[0];
    $lineIndex = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : 0;
    foreach ($sos as $s) {
        if ($s['id'] !== $soId) continue;
        $lines = sales_line_items($s);
        if (!isset($lines[$lineIndex])) return null;
        return ['type' => 'so', 'row' => $s, 'lineIndex' => $lineIndex, 'line' => $lines[$lineIndex]];
    }
    return null;
}

/**
 * Creates a Job Card for one Sale Order line (a "company"-type line - the customer's own raw-material
 * lines go to Material Supply instead, never a Job Card). Throws RuntimeException if a job card already
 * exists for this exact soId+lineIndex. Always a manual step (pages/jobcardform.php / api/jobcards.php) -
 * a Sale Order never gets its job card(s) created for it just by being saved.
 */
function production_create_jobcard_for_so_line(array $co, array $so, int $lineIndex, array $line, string $assignedTo = ''): array {
    foreach (db_scoped('jobCards') as $existingJc) {
        if (($existingJc['soId'] ?? '') === $so['id'] && (int)($existingJc['soLineIndex'] ?? 0) === $lineIndex) {
            throw new RuntimeException('A job card has already been created for ' . $so['id'] . ' (Line ' . ($lineIndex + 1) . ')');
        }
    }
    $ckey = ($co['code'] ?? '') === 'STF' ? 'jcSTF' : 'jc';
    do {
        $id = 'JC-' . $co['code'] . '-' . counter_next($ckey);
    } while (db_find('jobCards', $id));
    $st = [];
    foreach (stages() as $i => $s) $st[$s] = ['status' => $i === 0 ? 'in-progress' : 'pending', 'entries' => []];
    $row = [
        'id' => $id, 'companyId' => $co['id'], 'currentStage' => 0, 'stageStatus' => 'in-progress', 'createdDate' => today(), 'stages' => $st,
        'soId' => $so['id'], 'soLineIndex' => $lineIndex, 'item' => $line['item'] ?? '', 'qty' => $line['qty'] ?? 0, 'assignedTo' => $assignedTo,
    ];
    return db_save('jobCards', $row);
}

/** "<soId>|<lineIndex>" keys of sale order lines already linked to an existing job card in the active
 *  company. A job card is only ever created per "company"-type SO line (one finished item in, one job
 *  card out) - a customer-supplied raw-material line never gets its own job card, it's tracked purely
 *  through Material Supply/GRN instead. */
function production_used_job_sources(): array {
    $usedSo = [];
    foreach (db_scoped('jobCards') as $j) {
        if (!empty($j['soId'])) $usedSo[(string)$j['soId'] . '|' . (int)($j['soLineIndex'] ?? 0)] = true;
    }
    return ['so' => $usedSo];
}

/** Whether Sale Order $so still has at least one "company"-type line with no job card yet. Drives
 *  pages/jobcardform.php's Sale Order dropdown without actually creating anything
 *  (production_create_jobcards_for_so_order() does the real work, below). */
function production_so_has_unused_jobcard_lines(array $so, ?array $usedSources = null): bool {
    $usedSources = $usedSources ?? production_used_job_sources();
    foreach (sales_line_items($so) as $li => $line) {
        if (($line['type'] ?? 'company') !== 'company') continue;
        if (!isset($usedSources['so'][$so['id'] . '|' . $li])) return true;
    }
    return false;
}

/**
 * Creates every Job Card a Sale Order still needs, in one step: exactly one per not-yet-used
 * "company"-type line (never a separate job card per customer-supplied raw-material line, even when
 * one's been logged via Material Supply for this same order - that material is tracked through
 * Material Supply/GRN instead, not its own job card) - so the user never has to pick one line, submit,
 * then come back and repeat for the order's other lines. Throws RuntimeException if the order has
 * nothing left to create a job card for. Returns the created ids.
 */
function production_create_jobcards_for_so_order(array $co, array $so, string $assignedTo = ''): array {
    $usedSources = production_used_job_sources();
    $ids = [];
    foreach (sales_line_items($so) as $li => $line) {
        if (($line['type'] ?? 'company') !== 'company') continue;
        if (isset($usedSources['so'][$so['id'] . '|' . $li])) continue;
        $row = production_create_jobcard_for_so_line($co, $so, $li, $line, $assignedTo);
        $ids[] = $row['id'];
    }
    if (!$ids) throw new RuntimeException('A job card has already been created for every line of ' . $so['id']);
    return $ids;
}

/** "<soId>|<lineIndex>" keys of sale order lines that already have a Customer-sourced Material Supply
 *  entry logged against them - so the New Material Supply Entry form can stop offering a line again once
 *  it's been used. $excludeMsId skips one entry's own link (so editing it still shows its current line). */
function production_used_ms_so_lines(?string $excludeMsId = null): array {
    $used = [];
    foreach (db_scoped('materialSupplies') as $m) {
        if ($excludeMsId !== null && (string)($m['id'] ?? '') === $excludeMsId) continue;
        if (($m['source'] ?? '') !== 'Customer' || empty($m['soId'])) continue;
        $used[(string)$m['soId'] . '|' . (int)($m['soLineIndex'] ?? 0)] = true;
    }
    return $used;
}

/**
 * True when editing $so down to $newLines would truncate away a line index that already has a Job Card
 * or Plastic Production Batch linked to it (jobCards.soLineIndex / plasticBatches.soLineIndex) — i.e. a
 * line with production already started against it is about to disappear from the sale order.
 */
function production_used_job_sources_has_removed_so_lines(array $so, array $newLines): bool {
    $newCount = count($newLines);
    $usedIndexes = [];
    foreach (db_scoped('jobCards') as $j) {
        if (($j['soId'] ?? '') === $so['id']) $usedIndexes[(int)($j['soLineIndex'] ?? 0)] = true;
    }
    foreach (db_scoped('plasticBatches') as $p) {
        if (($p['soId'] ?? '') === $so['id']) $usedIndexes[(int)($p['soLineIndex'] ?? 0)] = true;
    }
    foreach (array_keys($usedIndexes) as $idx) {
        if ($idx >= $newCount) return true;
    }
    return false;
}

/** Finished-goods inventory row matched by name for the active company, created (0 stock) if missing. */
function production_find_or_create_finished(string $name, string $unit = 'pcs'): array {
    $name = trim($name);
    foreach (db_scoped('finishedInventory') as $f) {
        if (strcasecmp((string)($f['name'] ?? ''), $name) === 0) return $f;
    }
    $f = ['id' => uid('FI'), 'companyId' => current_company()['id'], 'name' => $name, 'unit' => $unit, 'currentStock' => 0, 'lowStockLevel' => 0, 'highStockLevel' => 0];
    return db_save('finishedInventory', $f);
}

/** Adds $qty to a finishedInventory row's on-hand stock (found/created by name). No-op for blank name or qty <= 0. */
function production_add_finished_stock(string $name, float $qty): void {
    if ($qty <= 0 || trim($name) === '') return;
    $f = production_find_or_create_finished($name);
    $f['currentStock'] = round((float)($f['currentStock'] ?? 0) + $qty, 2);
    db_save('finishedInventory', $f);
}

/** Deducts $qty from a finishedInventory row's on-hand stock (found/created by name). No-op for blank name or qty <= 0. */
function production_deduct_finished_stock(string $name, float $qty): void {
    if ($qty <= 0 || trim($name) === '') return;
    $f = production_find_or_create_finished($name);
    $f['currentStock'] = round((float)($f['currentStock'] ?? 0) - $qty, 2);
    db_save('finishedInventory', $f);
}

/** Adds $qty to a tools row's on-hand stock, by tool id. No-op for a blank/unknown id or qty <= 0. */
function production_add_tool_stock(string $toolId, float $qty): void {
    if ($qty <= 0 || trim($toolId) === '') return;
    $t = db_find('tools', $toolId);
    if (!$t) return;
    $t['currentStock'] = round((float)($t['currentStock'] ?? 0) + $qty, 2);
    db_save('tools', $t);
}

/** Deducts $qty from a tools row's on-hand stock, by tool id. No-op for a blank/unknown id or qty <= 0. */
function production_deduct_tool_stock(string $toolId, float $qty): void {
    if ($qty <= 0 || trim($toolId) === '') return;
    $t = db_find('tools', $toolId);
    if (!$t) return;
    $t['currentStock'] = round((float)($t['currentStock'] ?? 0) - $qty, 2);
    db_save('tools', $t);
}

/** Applies a Dispatch-qty delta (positive = more dispatched, negative = less / entry removed) to every
 *  tool a job card's component lists as "required" (Component Master's Tools Required list: tool id +
 *  qty-per-piece). A positive delta deducts qtyPerPiece * delta from each tool's stock (consumed on
 *  dispatch); a negative delta gives that same amount back (an edited-down or deleted Dispatch entry). */
function production_apply_tool_consumption(array $jc, ?array $so, float $delta): void {
    if (abs($delta) < 0.0001) return;
    $comp = production_component_for($jc, $so);
    foreach ($comp['toolsRequired'] ?? [] as $req) {
        $toolId = (string)($req['toolId'] ?? '');
        $perPiece = (float)($req['qtyPerPiece'] ?? 0);
        if ($toolId === '' || $perPiece <= 0) continue;
        $qty = round(abs($delta) * $perPiece, 3);
        if ($delta > 0) production_deduct_tool_stock($toolId, $qty);
        else production_add_tool_stock($toolId, $qty);
    }
}

function production_machine_name($id): string {
    // an entry may hold several machines: ids joined by commas
    $names = [];
    foreach (array_filter(array_map('trim', explode(',', (string)$id))) as $one) {
        $m = db_find('machines', $one);
        if ($m) $names[] = $m['name'] ?? '';
    }
    return implode(', ', array_filter($names));
}

/** Multi-select machine field (chips + add / edit / delete in the list) for the Cutting and Forging entry forms. */
/** Machine ids posted by the multi-select (ent_machine[]), comma-joined; a plain single value also works (Machining). */
function production_machine_ids(): string {
    $v = $_POST['ent_machine'] ?? '';
    $v = is_array($v) ? $v : [$v];
    return implode(',', array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $v), fn($x) => $x !== ''))));
}

function production_machine_multi(string $label, string $stage, array $machines, ?string $selectedIds): string {
    $sel = array_filter(array_map('trim', explode(',', (string)$selectedIds)));
    $o = '';
    foreach ($machines as $m) $o .= '<option value="' . h($m['id']) . '"' . (in_array($m['id'], $sel, true) ? ' selected' : '') . '>' . h($m['name']) . '</option>';
    return '<div class="col-4"><label class="form-label">' . $label . '</label>'
        . '<div class="pp-select po-multi" data-multi data-multi-url="' . h(url('pooptions')) . '" data-multi-key="machine" data-multi-type="' . h($stage) . '" data-csrf="' . h(csrf_token()) . '" data-add-placeholder="Add new machine">'
        . '<button type="button" class="pp-select-btn" aria-haspopup="listbox" aria-expanded="false"><span class="pp-select-value"></span><i class="fa-solid fa-chevron-down pp-select-caret"></i></button>'
        . '<select name="ent_machine[]" multiple class="pp-select-native" tabindex="-1">' . $o . '</select></div></div>';
}

function production_customer_name(?array $so): string {
    $c = $so ? db_find('customers', $so['customerId'] ?? '') : null;
    return $c['name'] ?? '';
}

function production_component_for(array $jc, ?array $so): ?array {
    $name = $jc['item'] ?? ($so['item'] ?? '');
    if ($name === '') return null;
    foreach (db_all('components') as $cp) {
        if (($cp['companyId'] ?? null) === ($jc['companyId'] ?? '') && ($cp['name'] ?? null) === $name) return $cp;
    }
    return null;
}

/** Customer/product/drawing/part identity for a job card (same lookup the Final Inspection and Dispatch
 *  entry forms use), so Scrap and Rework entries can be auto-tagged with it instead of asking again.
 *  Part Name falls back to the matched component/item, but a part name typed on the job card itself
 *  (jc['partName'], set by production_set_jc_part_name()) always wins so an edit on one entry form
 *  carries through to every other page for this job card. */
function production_jc_identity(array $jc): array {
    $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
    $ms = (!$so && !empty($jc['materialSupplyId'])) ? db_find('materialSupplies', $jc['materialSupplyId']) : null;
    $comp = production_component_for($jc, $so);

    $customerName = '';
    if ($so) {
        $customerName = production_customer_name($so);
    } elseif ($ms) {
        $customerName = production_ms_party_name($ms);
    }
    if (!$customerName && !empty($jc['customerId'])) {
        $c = db_find('customers', $jc['customerId']);
        if ($c) $customerName = $c['name'] ?? '';
    }
    if (!$customerName && !empty($jc['customerName'])) {
        $customerName = $jc['customerName'];
    }

    $soLine = $so ? (sales_line_items($so)[$jc['soLineIndex'] ?? 0] ?? null) : null;
    $drawingNumber = ($soLine['drawingNo'] ?? '') ?: ($so['drawingNo'] ?? '') ?: ($ms['drawingNo'] ?? '') ?: ($comp['drawingNo'] ?? '') ?: ($jc['drawingNo'] ?? '') ?: ($jc['drawingNumber'] ?? '');
    if (!$drawingNumber) {
        foreach (['Final Inspection', 'Dispatch', 'Machining', 'Forging', 'Cutting', 'Allocation'] as $stName) {
            foreach ($jc['stages'][$stName]['entries'] ?? [] as $ent) {
                if (!empty($ent['drawingNumber'])) {
                    $drawingNumber = $ent['drawingNumber'];
                    break 2;
                }
                if (!empty($ent['drawingNo'])) {
                    $drawingNumber = $ent['drawingNo'];
                    break 2;
                }
            }
        }
    }

    $productName = ($jc['item'] ?? '') ?: ($ms['material'] ?? ($ms['item'] ?? ($so['item'] ?? ($jc['productName'] ?? ''))));
    $partName = trim((string)($jc['partName'] ?? ''));
    if ($partName === '') $partName = $comp['name'] ?? ($jc['item'] ?? ($so['item'] ?? ($jc['productName'] ?? '')));

    return [
        'customerName' => (string)$customerName,
        'productName' => (string)$productName,
        'drawingNumber' => (string)$drawingNumber,
        'partName' => (string)$partName,
    ];
}

/** Customer/product/drawing/part identity for a plastic batch (PB-...). */
function production_batch_identity(array $pb): array {
    $customerName = $pb['customer'] ?? ($pb['customerName'] ?? '');
    if (!$customerName && !empty($pb['customerId'])) {
        $c = db_find('customers', $pb['customerId']);
        if ($c) $customerName = $c['name'] ?? '';
    }
    if (!$customerName && !empty($pb['soId'])) {
        $so = db_find('saleOrders', $pb['soId']);
        if ($so) $customerName = production_customer_name($so);
    }

    $productName = $pb['product'] ?? ($pb['productName'] ?? ($pb['item'] ?? ''));
    $drawingNumber = $pb['drawingNo'] ?? ($pb['drawingNumber'] ?? '');
    $partName = $pb['partName'] ?? ($pb['product'] ?? ($pb['productName'] ?? ''));

    return [
        'customerName' => (string)$customerName,
        'productName' => (string)$productName,
        'drawingNumber' => (string)$drawingNumber,
        'partName' => (string)$partName,
    ];
}

/** Universal identity resolution for any production reference (Job Card JC-..., Plastic Batch PB-..., etc.). */
function production_record_identity(?string $refId): array {
    $refId = trim((string)$refId);
    if ($refId === '') {
        return ['customerName' => '', 'productName' => '', 'drawingNumber' => '', 'partName' => ''];
    }

    if (strpos($refId, 'JC-') === 0 || strpos($refId, 'jc-') === 0) {
        $jc = db_find('jobCards', $refId);
        if ($jc) return production_jc_identity($jc);
    } elseif (strpos($refId, 'PB-') === 0 || strpos($refId, 'pb-') === 0) {
        $pb = db_find('plasticBatches', $refId);
        if ($pb) return production_batch_identity($pb);
    }

    // Try finding in jobCards then plasticBatches if prefix is custom
    $jc = db_find('jobCards', $refId);
    if ($jc) return production_jc_identity($jc);

    $pb = db_find('plasticBatches', $refId);
    if ($pb) return production_batch_identity($pb);

    return ['customerName' => '', 'productName' => '', 'drawingNumber' => '', 'partName' => ''];
}

/** Determine unit piece weight (in Kg) for a job card by inspecting root fields, stages, component, or material supply. */
function production_jc_unit_weight(?array $jc): float {
    if (!$jc) return 0.0;

    // 1. Explicit root weight
    $w = (float)($jc['weight'] ?? ($jc['unitWeight'] ?? 0));
    if ($w > 0) return $w;

    // 2. Check stages (Cutting, Forging, etc.)
    foreach (['Cutting', 'Forging', 'Allocation'] as $st) {
        foreach ($jc['stages'][$st]['entries'] ?? [] as $e) {
            $ew = (float)($e['weight'] ?? 0);
            if ($ew > 0) return $ew;
        }
    }

    // 3. Check linked component
    $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
    $comp = production_component_for($jc, $so);
    if ($comp && !empty($comp['weight']) && (float)$comp['weight'] > 0) {
        return (float)$comp['weight'];
    }

    // 4. Check linked material supply
    if (!empty($jc['materialSupplyId'])) {
        $ms = db_find('materialSupplies', $jc['materialSupplyId']);
        if ($ms) {
            $sup = (float)($ms['suppliedQty'] ?? 0);
            $pQty = (float)($ms['productQty'] ?? 0);
            if ($pQty <= 0) $pQty = (float)($jc['qty'] ?? 0);
            if ($sup > 0 && $pQty > 0) {
                return round($sup / $pQty, 2);
            }
        }
    }

    return 0.0;
}

/** Hydrate missing customer, product, drawing number, part name, weight, and value on a rework or scrap row. */
function production_hydrate_record_identity(array $row, bool $saveToDb = false, string $collection = ''): array {
    $refId = $row['jobCardId'] ?? '';
    $ident = $refId !== '' ? production_record_identity($refId) : [];
    $changed = false;

    foreach (['customerName', 'productName', 'drawingNumber', 'partName'] as $k) {
        if (empty($row[$k]) && !empty($ident[$k])) {
            $row[$k] = $ident[$k];
            $changed = true;
        }
    }

    // For scrap entries: auto-calculate weightKg if zero from job card unit weight, and calculate value at standard scrap rate (₹40/Kg)
    $isScrap = $collection === 'scrapEntries' || isset($row['disposedStatus']) || strpos((string)($row['id'] ?? ''), 'SC-') === 0;
    if ($isScrap) {
        $curW = (float)($row['weightKg'] ?? 0);
        $qty = (float)($row['qtyPcs'] ?? 0);
        if ($curW <= 0 && $qty > 0 && $refId !== '') {
            $jc = db_find('jobCards', $refId);
            $uw = production_jc_unit_weight($jc);
            if ($uw > 0) {
                $row['weightKg'] = round($qty * $uw, 2);
                $changed = true;
            }
        }
        $val = !empty($row['amount']) ? (float)$row['amount'] : round((float)($row['weightKg'] ?? 0) * 40.0, 2);
        $row['value'] = $val;
    }

    if ($changed && $saveToDb && $collection !== '' && !empty($row['id'])) {
        db_save($collection, $row);
    }

    return $row;
}

/** Keeps a Final Inspection hourly entry's own REJECTED and REWORK quantities automatically mirrored
 *  into Scrap Management / Rework History - no separate "Send Rejected Qty to Scrap" / "Log Rework"
 *  step needed. Links each generated record back to this one FI entry (fiScrapId / fiReworkId, stamped
 *  onto $entry) so a later edit of the same entry updates that same scrap/rework row in place instead
 *  of creating a duplicate, and zeroing a quantity back out removes the linked row entirely. Mutates
 *  $entry in place (adds/clears fiScrapId and fiReworkId). */
function production_fi_sync_scrap_rework(array $jc, array &$entry): void {
    $ident = production_jc_identity($jc);
    $unitWeight = production_jc_unit_weight($jc);
    $date = (string)($entry['date'] ?? today());

    $qtyRejected = (float)($entry['qtyRejected'] ?? 0);
    $existingScrapId = (string)($entry['fiScrapId'] ?? '');
    if ($qtyRejected > 0.0001) {
        $existingScrap = $existingScrapId !== '' ? db_find('scrapEntries', $existingScrapId) : null;
        $scrapId = $existingScrap['id'] ?? uid('SC');
        db_save('scrapEntries', array_merge($ident, [
            'id' => $scrapId,
            'companyId' => $jc['companyId'] ?? (current_company()['id'] ?? ''),
            'jobCardId' => $jc['id'],
            'fiEntryId' => $entry['id'] ?? '',
            'stage' => 'Final Inspection',
            'date' => $date,
            'type' => 'Rejected Pcs',
            'qtyPcs' => $qtyRejected,
            'weightKg' => $unitWeight > 0 ? round($unitWeight * $qtyRejected, 2) : (float)($existingScrap['weightKg'] ?? 0),
            'disposedStatus' => $existingScrap['disposedStatus'] ?? 'in-store',
        ]));
        $entry['fiScrapId'] = $scrapId;
    } elseif ($existingScrapId !== '') {
        db_delete('scrapEntries', $existingScrapId);
        $entry['fiScrapId'] = '';
    }

    $qtyRework = (float)($entry['qtyRework'] ?? 0);
    $existingReworkId = (string)($entry['fiReworkId'] ?? '');
    if ($qtyRework > 0.0001) {
        $existingRework = $existingReworkId !== '' ? db_find('reworkEntries', $existingReworkId) : null;
        $reworkRow = array_merge($ident, [
            'id' => $existingRework['id'] ?? uid('RW'),
            'companyId' => $jc['companyId'] ?? (current_company()['id'] ?? ''),
            'jobCardId' => $jc['id'],
            'fiEntryId' => $entry['id'] ?? '',
            'stage' => 'Final Inspection',
            'date' => $date,
            'qty' => $qtyRework,
            'reason' => ($entry['remarks'] ?? '') ?: 'Rejected at Final Inspection',
            'action' => $existingRework['action'] ?? '',
            'reworkedBy' => ($entry['inspector'] ?? '') ?: ($existingRework['reworkedBy'] ?? ''),
            'status' => $existingRework['status'] ?? 'in-progress',
            'addedToProduction' => $existingRework['addedToProduction'] ?? false,
            'recoveredQty' => $existingRework['recoveredQty'] ?? 0,
            'scrappedQty' => $existingRework['scrappedQty'] ?? 0,
            // Partial-completion batches (see completereworkform.php) - never dropped by a later edit
            // to the Final Inspection entry that originally raised this rework row.
            'completions' => $existingRework['completions'] ?? [],
            'completionDate' => $existingRework['completionDate'] ?? '',
            'completionNotes' => $existingRework['completionNotes'] ?? '',
        ]);
        db_save('reworkEntries', $reworkRow);
        production_sync_rework_scrap($reworkRow);
        $entry['fiReworkId'] = $reworkRow['id'];
    } elseif ($existingReworkId !== '') {
        production_delete_rework($existingReworkId);
        $entry['fiReworkId'] = '';
    }
}

/**
 * A rework entry can now be completed in multiple partial batches instead of one all-at-once action
 * (e.g. 20 of 40 pcs now, the other 20 later) - each batch logged in $r['completions']. For a
 * completed entry that predates this feature (no 'completions' array, just the old flat
 * recoveredQty/scrappedQty/completionDate/completionNotes fields), synthesizes a single legacy batch
 * from those so every caller can treat old and new rows identically.
 * Returns ['completions' => array, 'doneQty' => float, 'remainingQty' => float].
 */
function production_rework_progress(array $r): array {
    $qty = (float)($r['qty'] ?? 0);
    $completions = $r['completions'] ?? [];
    // A row predating the completions array (or otherwise carrying a recoveredQty/scrappedQty total with
    // no matching batch) is synthesized into one legacy batch here so doneQty/remainingQty still account
    // for it - gated on the totals actually being nonzero, NOT on addedToProduction, since a row can have
    // real recovered/scrapped pieces already recorded without that flag having been (correctly) set yet;
    // trusting the flag instead of the totals let remainingQty under-count what was already done and
    // silently allow logging past the job's own qty (recoveredQty+scrappedQty ending up > qty).
    if (!$completions && ((float)($r['recoveredQty'] ?? 0) > 0 || (float)($r['scrappedQty'] ?? 0) > 0)) {
        $completions = [[
            'id' => 'legacy', 'date' => $r['completionDate'] ?? ($r['date'] ?? today()),
            'recoveredQty' => (float)($r['recoveredQty'] ?? 0), 'scrappedQty' => (float)($r['scrappedQty'] ?? 0),
            'notes' => $r['completionNotes'] ?? '', 'fiEntryId' => '',
        ]];
    }
    $doneQty = 0.0;
    foreach ($completions as $c) $doneQty += (float)($c['recoveredQty'] ?? 0) + (float)($c['scrappedQty'] ?? 0);
    return ['completions' => $completions, 'doneQty' => round($doneQty, 3), 'remainingQty' => max(0.0, round($qty - $doneQty, 3))];
}

/** Synchronizes a rework entry with scrapEntries when items are scrapped.
 *  Avoids duplicate records by linking via 'reworkId'. Updates or removes scrap accordingly. */
function production_sync_rework_scrap(array $reworkRow): ?array {
    $reworkId = $reworkRow['id'] ?? '';
    if ($reworkId === '') return null;

    $isCompleted = ($reworkRow['status'] ?? '') === 'completed' || !empty($reworkRow['addedToProduction']);
    $scrappedQty = (float)($reworkRow['scrappedQty'] ?? 0);

    // Look for existing scrap entry linked to this rework entry
    $existingScrap = null;
    foreach (db_all('scrapEntries') as $s) {
        if (($s['reworkId'] ?? '') === $reworkId) {
            $existingScrap = $s;
            break;
        }
    }

    if ($isCompleted && $scrappedQty > 0) {
        $ident = production_record_identity($reworkRow['jobCardId'] ?? '');

        // Calculate unit weight from job card / component / stages if possible
        $weight = 0.0;
        $refId = (string)($reworkRow['jobCardId'] ?? '');
        if (strpos($refId, 'JC-') === 0 || strpos($refId, 'jc-') === 0) {
            $jc = db_find('jobCards', $refId);
            if ($jc) {
                $unitWeight = production_jc_unit_weight($jc);
                if ($unitWeight > 0) $weight = round($unitWeight * $scrappedQty, 2);
            }
        }
        if ($weight <= 0 && $existingScrap && !empty($existingScrap['weightKg'])) {
            $weight = (float)$existingScrap['weightKg'];
        }

        $notes = trim((string)($reworkRow['completionNotes'] ?? ''));
        $remarks = 'Scrapped from rework ' . $reworkId . ($notes !== '' ? ' (' . $notes . ')' : '');

        $scrapRow = [
            'id' => $existingScrap['id'] ?? uid('SC'),
            'companyId' => $reworkRow['companyId'] ?? (current_company()['id'] ?? 'C1'),
            'jobCardId' => $reworkRow['jobCardId'] ?? '',
            'reworkId' => $reworkId,
            'stage' => $reworkRow['stage'] ?? 'Rework',
            'date' => $reworkRow['completionDate'] ?? ($reworkRow['date'] ?? today()),
            'type' => 'Rejected Pcs',
            'qtyPcs' => $scrappedQty,
            'weightKg' => $weight,
            'disposedStatus' => $existingScrap['disposedStatus'] ?? 'in-store',
            'customerName' => !empty($reworkRow['customerName']) ? $reworkRow['customerName'] : ($ident['customerName'] ?? ''),
            'productName' => !empty($reworkRow['productName']) ? $reworkRow['productName'] : ($ident['productName'] ?? ''),
            'drawingNumber' => !empty($reworkRow['drawingNumber']) ? $reworkRow['drawingNumber'] : ($ident['drawingNumber'] ?? ''),
            'partName' => !empty($reworkRow['partName']) ? $reworkRow['partName'] : ($ident['partName'] ?? ''),
            'remarks' => $remarks,
        ];

        if (!empty($existingScrap['soldTo'])) $scrapRow['soldTo'] = $existingScrap['soldTo'];
        if (!empty($existingScrap['amount'])) $scrapRow['amount'] = $existingScrap['amount'];

        db_save('scrapEntries', $scrapRow);
        return $scrapRow;
    } else {
        // If rework is not completed or scrappedQty is 0, remove any previously generated scrap entry
        if ($existingScrap && !empty($existingScrap['id'])) {
            db_delete('scrapEntries', $existingScrap['id']);
        }
        return null;
    }
}

/** Safely deletes a rework entry and cleans up any linked scrap entry. */
function production_delete_rework(string $reworkId): void {
    if ($reworkId === '') return;
    foreach (db_all('scrapEntries') as $s) {
        if (($s['reworkId'] ?? '') === $reworkId) {
            db_delete('scrapEntries', $s['id']);
        }
    }
    db_delete('reworkEntries', $reworkId);
}

/** Reconciles all rework and scrap records across the database: hydrates identities and syncs scrapped items. */
function production_reconcile_rework_and_scrap(): void {
    foreach (db_all('reworkEntries') as $r) {
        $hydrated = production_hydrate_record_identity($r, true, 'reworkEntries');
        if (!empty($hydrated['addedToProduction']) || ($hydrated['status'] ?? '') === 'completed') {
            if ((float)($hydrated['scrappedQty'] ?? 0) > 0) {
                production_sync_rework_scrap($hydrated);
            }
        }
    }
    foreach (db_all('scrapEntries') as $s) {
        production_hydrate_record_identity($s, true, 'scrapEntries');
    }
}

/** Records a part name typed on an entry form (Final Inspection / Dispatch) as the job card's canonical
 *  part name, mutating $jc in place. No-op for a blank name so the component default keeps showing. */
function production_set_jc_part_name(array &$jc, string $partName): void {
    $partName = trim($partName);
    if ($partName !== '') $jc['partName'] = $partName;
}


/** Outstanding Final-Inspection-rejected quantity for a job card still to be sent to scrap: total
 *  qtyRejected logged at Final Inspection minus "Rejected Pcs" scrap already logged for this job card
 *  (at any stage, since Log Scrap is reachable from every stage tab). */
function production_fi_rejected_suggested_scrap(array $jc): int {
    $rej = 0;
    foreach ($jc['stages']['Final Inspection']['entries'] ?? [] as $e) $rej += (float)($e['qtyRejected'] ?? 0);
    $done = 0;
    foreach (db_all('scrapEntries') as $sc) {
        if (($sc['jobCardId'] ?? '') === $jc['id'] && ($sc['type'] ?? '') === 'Rejected Pcs') $done += (float)($sc['qtyPcs'] ?? 0);
    }
    return (int)max(0, $rej - $done);
}

/** Raw material (for the Inspection Sheet report) whose name matches this job card's item, so the
 *  Job Card page can deep-link into that report with the right material already picked. Null if none matches. */
function production_inspection_material_id_for(array $jc): ?string {
    $item = trim((string)($jc['item'] ?? ''));
    if ($item === '') return null;
    foreach (db_scoped('rawMaterials') as $m) {
        if (strcasecmp(trim((string)($m['name'] ?? '')), $item) === 0) return $m['id'];
    }
    return null;
}

/** Total cost (qty x cost) of every Material Supply entry linked to the given Sale Order — either directly
 *  (materialSupplies.soId, set when the entry is logged against the SO) or via a Job Card that belongs to
 *  it (materialSupplies.jobCardId -> jobCards.soId, the older indirect link) — scoped to the active company.
 *  Used to carry raw-material cost through to that SO's invoice. */
function production_so_material_cost(string $soId): float {
    if ($soId === '') return 0.0;
    $jcIds = array_column(array_filter(db_scoped('jobCards'), fn($jc) => ($jc['soId'] ?? '') === $soId), 'id');
    $total = 0.0;
    foreach (db_scoped('materialSupplies') as $m) {
        $linkedDirect = ($m['soId'] ?? '') === $soId;
        $linkedViaJc = $jcIds && in_array($m['jobCardId'] ?? '', $jcIds, true);
        if ($linkedDirect || $linkedViaJc) $total += ms_total_cost($m);
    }
    return round($total, 2);
}

/** Identifies one material line within a Material Supply entry (an entry can log several materials). */
function production_ms_line_key(string $msId, int $lineIndex): string {
    return $msId . '#' . $lineIndex;
}

/** Material Supply lines a Job Card can issue raw material from: every material line of every Material
 *  Supply entry linked to the card's Sale Order directly (materialSupplies.soId), or linked straight to
 *  the card itself (materialSupplies.jobCardId, the older direct-from-supply job card source) — scoped to
 *  the active company. Each line carries a `key` used to track how much of it has already been issued. */
function production_jc_material_supplies(array $jc): array {
    $soId = $jc['soId'] ?? '';
    $jcId = $jc['id'] ?? '';
    $out = [];
    if ($soId === '' && $jcId === '') return $out;
    foreach (db_scoped('materialSupplies') as $m) {
        $linked = ($soId !== '' && ($m['soId'] ?? '') === $soId) || ($jcId !== '' && ($m['jobCardId'] ?? '') === $jcId);
        if (!$linked) continue;
        foreach (ms_line_items($m) as $i => $l) {
            $out[] = [
                'key' => production_ms_line_key($m['id'], $i), 'msId' => $m['id'], 'lineIndex' => $i,
                'material' => (string)($l['material'] ?? ''), 'unit' => (string)($l['unit'] ?? 'Kg'),
                'suppliedQty' => (float)($l['qty'] ?? 0), 'partyName' => production_ms_party_name($m),
                'date' => $m['date'] ?? '',
            ];
        }
    }
    return $out;
}

/** Total qty already issued (to any job card) against a Material Supply line identified by `key`, so the
 *  remaining balance can be computed live instead of maintaining a separate running-stock field. Pass the
 *  row currently being edited ($excludeJcId/$excludeRowId) to leave its own old qty out of the total. */
function production_ms_line_issued(string $key, string $excludeJcId = '', string $excludeRowId = ''): float {
    $total = 0.0;
    foreach (db_scoped('jobCards') as $j) {
        foreach ($j['materialIssues'] ?? [] as $mi) {
            if (($mi['msLineKey'] ?? '') !== $key) continue;
            if ($excludeRowId !== '' && ($j['id'] ?? '') === $excludeJcId && ($mi['id'] ?? '') === $excludeRowId) continue;
            $total += (float)($mi['qty'] ?? 0);
        }
    }
    return round($total, 2);
}

/** Allocates $qty of $materialId against stocked GRNs, oldest-first (by received date), so a job-card
 *  issue picked from the simple pooled "Inventory / Stock" total can still be traced back to the
 *  specific GRN batch(es) it actually came from on the GRN module's Stock Movements (IN/OUT) tab. Each
 *  GRN's own remaining-for-issue balance is computed live, starting from its received qty (minus
 *  vendor returns, already reflected in $g['returnedQty']) and netting only its job-card-tagged
 *  stockTransactions history (OUT = issued to a job card, IN = a reversed/edited issue) - the GRN's own
 *  original stocking transaction and any vendor-return transaction are deliberately excluded from this
 *  net, since both are already baked into $g['qty']/$g['returnedQty'] and counting them again here
 *  would double up. Any shortfall not covered by a tracked GRN (e.g. stock that entered some other way)
 *  comes back as a final entry with an empty grnId, so the returned entries' qty always sums to $qty.
 *  Returns [['grnId'=>string,'poId'=>string,'qty'=>float], ...]. */
function production_grn_fifo_allocate(string $materialId, float $qty): array {
    // A return against a GRN (purchasing_grn_deduct()) creates its own separate kind=return row rather
    // than mutating the original's returnedQty - exclude those here (they're not a receive batch to
    // allocate from) and net the original's own returns via purchasing_grn_total_returned() instead of
    // the no-longer-updated returnedQty field.
    $grns = array_values(array_filter(db_scoped('grn'), fn($g) => ($g['status'] ?? '') === 'stocked' && ($g['materialId'] ?? '') === $materialId && ($g['kind'] ?? '') !== 'return'));
    usort($grns, fn($a, $b) => strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? '')) ?: strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
    $out = [];
    $need = round($qty, 3);
    foreach ($grns as $g) {
        if ($need <= 0.0001) break;
        $net = 0.0;
        foreach (db_where('stockTransactions', 'grnId', $g['id']) as $t) {
            if (empty($t['jobCardId'])) continue; // exclude the GRN's own stocking/return transactions
            $net += ($t['type'] ?? '') === 'out' ? (float)($t['qty'] ?? 0) : -(float)($t['qty'] ?? 0);
        }
        $avail = round((float)($g['qty'] ?? 0) - purchasing_grn_total_returned((string)$g['id']) - $net, 3);
        if ($avail <= 0.0001) continue;
        $take = min($avail, $need);
        $out[] = ['grnId' => $g['id'], 'poId' => $g['poId'] ?? '', 'qty' => $take];
        $need = round($need - $take, 3);
    }
    if ($need > 0.0001) $out[] = ['grnId' => '', 'poId' => '', 'qty' => $need];
    return $out;
}

/** Outstanding Final-Inspection-rework quantity for a job card still to be logged as rework: total
 *  qtyRework logged at Final Inspection minus rework already logged for this job card. */
function production_fi_rework_suggested(array $jc): int {
    $rw = 0;
    foreach ($jc['stages']['Final Inspection']['entries'] ?? [] as $e) $rw += (float)($e['qtyRework'] ?? 0);
    $done = 0;
    foreach (db_all('reworkEntries') as $r) {
        if (($r['jobCardId'] ?? '') === $jc['id']) $done += (float)($r['qty'] ?? 0);
    }
    return (int)max(0, $rw - $done);
}

/** Read-only "Sale Order & Material Supply Details" card: every field entered on the linked Sale Order
 *  form and on any Material Supply entries linked to this job card, shown once so nothing needs retyping
 *  anywhere on the job card. Returns '' when the job card has neither link. */
function production_jc_source_card(array $jc): string {
    $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
    $msRows = [];
    if (!empty($jc['materialSupplyId'])) { $m = db_find('materialSupplies', $jc['materialSupplyId']); if ($m) $msRows[] = $m; }
    $msIds = array_column($msRows, 'id');
    foreach (db_scoped('materialSupplies') as $m) {
        if (($m['jobCardId'] ?? '') === $jc['id'] && !in_array($m['id'], $msIds, true)) { $msRows[] = $m; $msIds[] = $m['id']; }
    }
    // A job card isn't always linked to a Sale Order directly — when its Material Supply entry is
    // (e.g. customer-supplied job-work material tied to a SO), surface that Sale Order too instead
    // of silently leaving out the "Sale Order Detail" section.
    if (!$so) {
        foreach ($msRows as $m) {
            if (!empty($m['soId']) && ($cand = db_find('saleOrders', $m['soId']))) { $so = $cand; break; }
        }
    }
    if (!$so && !$msRows) return '';

    $mono = fn($v) => '<div class="mono" style="font-weight:700">' . h($v) . '</div>';
    $plain = fn($v) => '<div style="font-weight:600">' . h($v) . '</div>';
    $title = $so && $msRows ? 'Sale Order & Material Supply Details' : ($so ? 'Sale Order Details' : 'Material Supply Details');
    $h = '<div class="card-pp mb-3"><h6 style="font-weight:800;margin-bottom:16px"><i class="fa-solid fa-link" style="color:var(--pp-blue)"></i> ' . h($title) . '</h6>';

    if ($so) {
        $cust = db_find('customers', $so['customerId'] ?? '');
        $soLines = sales_line_items($so);
        $soLineIdx = (int)($jc['soLineIndex'] ?? 0);
        $soLine = $soLines[$soLineIdx] ?? $soLines[0] ?? [];
        $lineLabel = count($soLines) > 1 ? ' (Line ' . ($soLineIdx + 1) . ')' : '';
        $h .= '<div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;margin-bottom:8px">Sale Order Detail &middot; ' . h($so['id']) . h($lineLabel) . '</div><div class="row g-3 mb-3" style="font-size:13.5px">'
            . purchasing_field('Customer', $plain($cust['name'] ?? '-'))
            . purchasing_field('Item', $plain(($jc['item'] ?? '') ?: ($soLine['item'] ?? '-')))
            . purchasing_field('Qty', $mono(($jc['qty'] ?? $soLine['qty'] ?? 0) . ' Pcs'))
            . purchasing_field('HSN Code', $mono(($soLine['hsn'] ?? '') ?: '-'))
            . purchasing_field('Drawing No.', $mono(($soLine['drawingNo'] ?? '') ?: '-'))
            . purchasing_field('Client PO Number', $mono(($soLine['clientPO'] ?? '') ?: ($so['clientPO'] ?? '-')))
            . purchasing_field('Order Date', $plain(fmt_date($so['orderDate'] ?? '')))
            . purchasing_field('Delivery Due Date', $plain(fmt_date($so['dueDate'] ?? '')))
            . purchasing_field('Payment Terms', $plain(($so['paymentTerms'] ?? '') ?: '-'))
            . purchasing_field('Delivery Terms', $plain(($so['deliveryTerms'] ?? '') ?: '-'))
            . purchasing_field('Special Instructions', $plain(($so['instructions'] ?? '') ?: '-'), 'col-sm-12')
            . '</div>';
    }
    foreach ($msRows as $i => $m) {
        $src = $m['source'] ?? 'Vendor';
        $party = $src === 'Customer' ? purchasing_customer($m['partyId'] ?? '') : purchasing_vendor($m['partyId'] ?? '');
        $msLines = ms_line_items($m);
        $materialsHtml = implode('', array_map(
            fn($l) => '<div>' . h($l['material'] ?? '') . ' <span style="color:var(--pp-stone-400)">&middot; ' . h($l['qty'] ?? 0) . ' ' . h($l['unit'] ?? '') . ' @ ' . h(inr($l['cost'] ?? 0)) . '</span></div>',
            $msLines
        ));
        $h .= '<div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;margin-bottom:8px' . ($i > 0 ? ';margin-top:12px' : '') . '">Material Supply Detail &middot; ' . h($m['id']) . '</div><div class="row g-3" style="font-size:13.5px">'
            . purchasing_field('Source', $plain($src))
            . purchasing_field(($src === 'Customer' ? 'Customer' : 'Vendor'), $plain($party['name'] ?? '-'))
            . purchasing_field('Materials', $materialsHtml ?: $plain('-'), 'col-sm-12')
            . purchasing_field('Total Material Cost', $mono(inr(ms_total_cost($m))))
            . '</div>';
    }
    return $h . '</div>';
}

/** This job card's own finished-goods item's current stock in Inventory/Stock (by name match). 0 when
 *  the item isn't tracked there, or the job card has no item name to match against. */
function production_jc_item_finished_stock(array $jc): float {
    $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
    $soLine = [];
    if ($so) {
        $soLines = sales_line_items($so);
        $soLine = $soLines[(int)($jc['soLineIndex'] ?? 0)] ?? $soLines[0] ?? [];
    }
    $itemName = trim((string)(($jc['item'] ?? '') ?: ($soLine['item'] ?? '')));
    if ($itemName === '') return 0.0;
    foreach (db_scoped('finishedInventory') as $fRow) {
        if (strcasecmp(trim((string)($fRow['name'] ?? '')), $itemName) === 0) return (float)($fRow['currentStock'] ?? 0);
    }
    return 0.0;
}

/** Small badge shown next to the stage track - this job card's own finished-goods item's live stock in
 *  Inventory/Stock, linking straight to this SAME job card's own Dispatch tab rather than out to the
 *  separate Inventory page. Only a real, clickable link once Dispatch is actually reachable for this job
 *  card (normally unlocked via production_unlocked_tabs(), or early via the stock shortcut,
 *  production_dispatch_stock_reachable()) - otherwise shown as plain, muted, non-clickable text, since
 *  clicking it would just bounce back with the "Complete the previous stage first" error the locked
 *  Dispatch tab itself already shows. Hidden entirely once Dispatch is already marked done for this job
 *  card - there's nothing left to jump to or draw stock for at that point. Returns '' when the item
 *  isn't tracked in Inventory, or Dispatch is already complete. */
function production_jc_finished_stock_badge(array $jc): string {
    if (($jc['stages']['Dispatch']['status'] ?? '') === 'done') return '';
    $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
    $jcItemName = trim((string)(($jc['item'] ?? '') ?: ($so ? (sales_line_items($so)[(int)($jc['soLineIndex'] ?? 0)]['item'] ?? '') : '')));
    if ($jcItemName === '') return '';
    $tracked = false;
    foreach (db_scoped('finishedInventory') as $fRow) {
        if (strcasecmp(trim((string)($fRow['name'] ?? '')), $jcItemName) === 0) { $tracked = true; break; }
    }
    if (!$tracked) return '';
    // Show what's still actually available to dispatch (stock minus what Logged Entries — Dispatch
    // already claims), not the raw Finished Goods stock figure, so the badge doesn't double-count
    // quantity that's already been logged against this same job card's Dispatch stage.
    $remaining = production_dispatch_remaining($jc);
    $label = 'Finished Goods Stock - Dispatch (' . purchasing_num($remaining) . ' pcs)';
    $alreadyUnlocked = in_array('Dispatch', production_unlocked_tabs($jc), true) || production_dispatch_stock_reachable($jc);
    if ($alreadyUnlocked) {
        // Dispatch is genuinely unlocked already (reached in order, or the stock-skip shortcut was
        // explicitly confirmed) - a plain link straight there, no "unlock?" popup needed any more.
        $dispatchTabUrl = url('jobcarddetail', ['id' => $jc['id'], 'tab' => 'Dispatch']);
        return '<a href="' . h($dispatchTabUrl) . '" title="Go to Dispatch" style="display:inline-block;white-space:nowrap;font-size:12.5px;font-weight:700;color:#1C1917;border:1px solid var(--pp-stone-200);border-radius:8px;padding:8px 14px;text-decoration:none">' . $label . '</a>';
    }
    if (!production_dispatch_stock_available($jc)) {
        return '<span title="Unlocks once Final Inspection is complete, or once stock is available" style="display:inline-block;white-space:nowrap;font-size:12.5px;font-weight:700;color:var(--pp-stone-400);border:1px solid var(--pp-stone-200);border-radius:8px;padding:8px 14px"><i class="fa-solid fa-lock" style="font-size:10px"></i> ' . $label . '</span>';
    }
    // Stock already covers the whole order, but the user hasn't deliberately unlocked Dispatch yet -
    // data-jc-dispatch-confirm marks this link for the delegated "Unlock Dispatch?" popup handler in
    // pages/jobcarddetail.php, whose own confirm button POSTs the 'unlock_dispatch_stock' action
    // (production_dispatch_stock_reachable()'s jc['dispatchStockUnlocked'] flag) rather than navigating.
    return '<a href="#" data-jc-dispatch-confirm="1" data-jc-dispatch-qty="' . h(purchasing_num($remaining)) . '" data-jc-dispatch-item="' . h($jcItemName) . '" title="Click to unlock Dispatch" style="display:inline-block;white-space:nowrap;font-size:12.5px;font-weight:700;color:#1C1917;border:1px solid var(--pp-stone-200);border-radius:8px;padding:8px 14px;text-decoration:none">' . $label . ' <i class="fa-solid fa-lock-open" style="font-size:10.5px;opacity:.6;margin-left:2px" title="Not yet unlocked - click to unlock"></i></a>';
}

/** Whether a job card is genuinely, fully finished: its own last stage (Dispatch) is marked done -
 *  checked directly rather than via "is the job card's current stage done", since Dispatch can now be
 *  completed ahead of its normal turn (see production_unlocked_tabs()) without currentStage itself ever
 *  advancing past an earlier stage - a job card dispatched that way would otherwise still look like it's
 *  sitting at Allocation everywhere that only checked the current stage's own status. */
function production_jc_is_done(array $jc): bool {
    return ($jc['stages']['Dispatch']['status'] ?? '') === 'done';
}

/** Whether this job card has genuinely dispatched real quantity via the Finished Goods Stock skip
 *  shortcut (production_dispatch_stock_reachable()) while its own currentStage pointer never actually
 *  advanced through Allocation..Final Inspection to get there. True only once an actual Dispatch entry
 *  exists on THIS job card - never merely because the item has some unrelated stock sitting around
 *  (that alone is shown only as a one-off preview on the Dispatch tab itself, not as settled fact
 *  everywhere). Delegates to the dependency-free canonical definition in includes/data.php
 *  (jc_dispatched_via_skip()) so every module's own stage display stays consistent with this one. */
function production_jc_dispatched_via_skip(array $jc): bool {
    return jc_dispatched_via_skip($jc);
}

/** The stage name to actually display for a job card - delegates to includes/data.php's
 *  jc_display_stage_name(), kept here too as the production module's own familiar name for it. */
function production_jc_display_stage_name(array $jc): string {
    return jc_display_stage_name($jc);
}

/** Stage progress dots (stageTrackHtml). Reflects this job card's own actually-stored stage
 *  statuses/currentStage - never inferred from the item's general Finished Goods Stock sitting around
 *  (that alone can come from any job card for that item, not necessarily this one, so it isn't proof
 *  this job card's own earlier stages are done). Two things can still mark Allocation..Final Inspection
 *  complete here: (1) this job card has ALREADY genuinely dispatched via the stock-skip shortcut
 *  (production_jc_dispatched_via_skip()) - shown everywhere, on every tab/view of this job card, since
 *  that's real recorded progress; or (2) $previewStockSkip, passed true only by the one view reached
 *  via the shortcut before anything's been dispatched yet (production_dispatch_stock_reachable(), for
 *  an explicit ?tab=Dispatch request - see pages/jobcarddetail.php), as a one-off preview of what
 *  dispatching now would skip, shown only on that one Dispatch-tab render. */
function production_stage_track(array $jc, bool $previewStockSkip = false): string {
    $stages = stages();
    $lastIdx = count($stages) - 1;
    $showSkipped = production_jc_dispatched_via_skip($jc) || ($previewStockSkip && (int)($jc['currentStage'] ?? 0) < $lastIdx);
    $doneFlags = [];
    foreach ($stages as $i => $s) {
        $doneFlags[$i] = (($jc['stages'][$s]['status'] ?? '') === 'done') || ($showSkipped && $i < $lastIdx);
    }
    $html = '<div class="stage-track">';
    foreach ($stages as $i => $s) {
        $done = $doneFlags[$i];
        $dotCls = $done ? 'done' : ($i === (int)($jc['currentStage'] ?? 0) ? 'active' : '');
        $leftDone = $i > 0 && $doneFlags[$i - 1];
        $rowCls = ($leftDone ? ' line-l-done' : '') . ($done ? ' line-r-done' : '');
        $content = $done ? '<i class="fa-solid fa-check"></i>' : (string)($i + 1);
        $html .= '<div class="stage-col">
      <div class="stage-dot-row' . $rowCls . '">
        <div class="stage-dot ' . $dotCls . '" title="' . h($s) . '">' . $content . '</div>
      </div>
      <div class="stage-label">' . h(explode(' ', $s)[0]) . '</div>
    </div>';
    }
    return $html . '</div>';
}

/** Tab keys unlocked so far for a job card: every stage up to and including currentStage (so a
 *  completed stage stays viewable/editable), plus 'ReadyForDispatch' once the final stage (Dispatch)
 *  is marked done. currentStage only ever advances via production_complete_stage(), so this reflects
 *  actual stored progress, not just what tab the user happens to be looking at. Deliberately does NOT
 *  include Dispatch just because the item has Finished Goods Stock sitting there - that would make the
 *  Dispatch tab (and its padlock) look unlocked everywhere, even to someone who never asked for the
 *  stock-skip shortcut. That shortcut is offered only via the "Finished Goods Stock - Dispatch" badge
 *  link, honored on a per-request basis in pages/jobcarddetail.php (production_dispatch_stock_reachable())
 *  rather than baked into this general-purpose list. */
function production_unlocked_tabs(array $jc): array {
    $allStages = stages();
    $idx = max(0, min((int)($jc['currentStage'] ?? 0), count($allStages) - 1));
    $unlocked = array_slice($allStages, 0, $idx + 1);
    $lastStage = end($allStages);
    if (($jc['stages'][$lastStage]['status'] ?? '') === 'done') $unlocked[] = 'ReadyForDispatch';
    return $unlocked;
}

/** Whether the "Finished Goods Stock - Dispatch" shortcut is even on the table for this job card right
 *  now - the item's Finished Goods Stock on hand is enough to cover the WHOLE remaining order
 *  (production_dispatch_order_remaining()), not merely some of it. A partial stock figure (e.g. 10 pcs
 *  on hand against a 15-pcs order) is deliberately NOT enough - dispatching only part of the order still
 *  needs the rest actually produced and inspected in the normal order, so this only turns true when
 *  stock alone can fully satisfy the order with nothing left over to still walk through Allocation..
 *  Final Inspection for. This alone does NOT unlock Dispatch - it only makes the badge clickable, to
 *  open the "Unlock Dispatch?" popup; see production_dispatch_stock_reachable() for the actual unlock. */
function production_dispatch_stock_available(array $jc): bool {
    $allStages = stages();
    $lastIdx = count($allStages) - 1;
    if ((int)($jc['currentStage'] ?? 0) >= $lastIdx) return false;
    $orderRemaining = production_dispatch_order_remaining($jc);
    return $orderRemaining > 0 && production_jc_item_finished_stock($jc) >= $orderRemaining;
}

/** Whether Dispatch can actually be reached early, ahead of its normal turn, via the "Finished Goods
 *  Stock - Dispatch" shortcut - true once this job card has already dispatched some of it that way
 *  (continues to stay reachable once genuinely under way), OR the user has explicitly confirmed the
 *  "Unlock Dispatch?" popup for it (the jc['dispatchStockUnlocked'] flag, set only by that one explicit
 *  action - see pages/jobcarddetail.php's 'unlock_dispatch_stock' POST action). Stock being merely
 *  available (production_dispatch_stock_available()) is NOT enough on its own - Dispatch stays locked in
 *  the tab strip/stage track until the user deliberately unlocks it, even though the badge is already
 *  clickable to let them do that. Kept separate from production_unlocked_tabs() (see its docblock) so
 *  this never shows as a standing "unlocked" state there either, until actually confirmed. */
function production_dispatch_stock_reachable(array $jc): bool {
    $allStages = stages();
    $lastIdx = count($allStages) - 1;
    if ((int)($jc['currentStage'] ?? 0) >= $lastIdx) return false;
    return production_dispatched_qty($jc) > 0 || !empty($jc['dispatchStockUnlocked']);
}

/** Job card stage tab strip (same markup/classes as the shared tabs_html(), so it looks identical) -
 *  but a stage beyond production_unlocked_tabs() renders as a disabled, non-clickable span instead of
 *  a link, since the shared tabs_html() has no concept of locked tabs and is used by unrelated pages. */
function production_stage_tabs_html(array $tabs, array $unlockedTabs, string $active): string {
    $html = '<div class="tab-pp">';
    foreach ($tabs as $key => $label) {
        if (!in_array($key, $unlockedTabs, true)) {
            $html .= '<span class="t disabled" title="Complete the previous stage to unlock">' . h($label) . ' <i class="fa-solid fa-lock" style="font-size:9px"></i></span>';
            continue;
        }
        $html .= '<a class="t' . ($key === $active ? ' active' : '') . '" href="' . h(self_url(['tab' => $key], ['page'])) . '" style="text-decoration:none">' . h($label) . '</a>';
    }
    return $html . '</div>';
}

/** Mark a stage done and open the next one (jcCompleteStage). Mutates $jc; returns the stage to show next. */
function production_complete_stage(array &$jc, string $stage): string {
    $stages = stages();
    $idx = array_search($stage, $stages, true);
    if ($idx === false) return $stage;
    $jc['stages'][$stage]['status'] = 'done';
    if ($idx < count($stages) - 1) {
        // never move the pointer backwards or re-open a stage that is already done
        if ((int)($jc['currentStage'] ?? 0) < $idx + 1) $jc['currentStage'] = $idx + 1;
        $next = $stages[$idx + 1];
        if (($jc['stages'][$next]['status'] ?? 'pending') === 'pending') $jc['stages'][$next]['status'] = 'in-progress';
        return $next;
    }
    $jc['stageStatus'] = 'completed';
    if (!empty($jc['soId'])) {
        $so = db_find('saleOrders', $jc['soId']);
        if ($so && ($so['status'] ?? '') !== 'completed') {
            $so['status'] = 'completed';
            db_save('saleOrders', $so);
        }
    } elseif (!empty($jc['materialSupplyId'])) {
        $ms = db_find('materialSupplies', $jc['materialSupplyId']);
        if ($ms && ($ms['status'] ?? '') !== 'completed') {
            $ms['status'] = 'completed';
            db_save('materialSupplies', $ms);
        }
    }
    return $stage;
}
/** Comma separated text -> list of trimmed non-empty values (replaces the tag inputs). */
function production_tags(string $key): array {
    return array_values(array_filter(array_map('trim', explode(',', post($key))), fn($x) => $x !== ''));
}

function production_ordinal(int $n): string {
    $m100 = $n % 100;
    if ($m100 >= 11 && $m100 <= 13) return $n . 'th';
    return $n . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
}

function production_op_label($n): string {
    if (!$n) return '-';
    if (is_numeric($n) && (int)$n == $n && $n >= 1) return production_ordinal((int)$n);
    return (string)$n;
}

/** Operation numbers offered on the Machining entry form (editable list; defaults to 1-6). */
function production_op_numbers(): array {
    $o = setting_get('operationNos', null);
    $o = is_array($o) && $o ? array_map('intval', $o) : [1, 2, 3, 4, 5, 6];
    $o = array_values(array_unique(array_filter($o, fn($n) => $n >= 1)));
    sort($o);
    return $o;
}

function production_ops_text(array $e): string {
    if (isset($e['operators']) && is_array($e['operators'])) return implode(', ', $e['operators']);
    return ($e['operator'] ?? '') !== '' ? (string)$e['operator'] : '-';
}

/** Machines offered on the entry form of a stage. */
function production_stage_machines(string $stage): array {
    $map = ['Cutting' => 'Cutting', 'Forging' => 'Forging', 'Machining' => 'Machining'];
    $all = db_scoped('machines');
    if (!isset($map[$stage])) return $all;
    return array_values(array_filter($all, fn($m) => ($m['type'] ?? '') === $map[$stage]));
}

/** Machine choices for Final Inspection / Dispatch entries (editable list, defaults to the built-in three). */
function production_logged_machines(): array {
    $o = setting_get('loggedMachines', null);
    return is_array($o) && $o ? array_values($o) : PRODUCTION_LOGGED_MACHINES;
}

function production_logged_machine_select(string $name, ?string $selected): string {
    $list = production_logged_machines();
    // keep a machine that was saved earlier but has since been removed from the list
    if ($selected !== null && $selected !== '' && !in_array($selected, $list, true)) $list[] = $selected;
    $h = '<select class="form-select" name="' . h($name) . '" ' . managed_select_attrs('loggedMachines') . '><option value="">Select Machine</option>';
    foreach ($list as $m) $h .= '<option' . ($selected === $m ? ' selected' : '') . '>' . h($m) . '</option>';
    return $h . '</select>';
}

function production_machine_options(array $machines, ?string $selectedId): string {
    $o = '';
    foreach ($machines as $m) $o .= '<option value="' . h($m['id']) . '"' . ($selectedId === $m['id'] ? ' selected' : '') . '>' . h($m['name']) . '</option>';
    return $o;
}

function production_machine_group(string $name): string {
    return preg_match('/^CNC/i', $name) ? 'CNC' : (preg_match('/^VMC/i', $name) ? 'VMC' : 'Other');
}

/** [{v,t,n,g}] machine options for the picker: value, label (with default op), plain name, group.
 *  De-duplicated by name (case-insensitive) - keeps only the first machine record for a given name, so
 *  an accidental duplicate (e.g. two "CNC-1" rows, from a double-submitted "Add new machine") never
 *  shows twice in this picker; the extra underlying record is left alone, just not offered here. */
function production_machine_pick_options(array $machines): array {
    $out = array_map(fn($m) => [
        'v' => (string)$m['id'], 'n' => (string)($m['name'] ?? ''), 'g' => production_machine_group((string)($m['name'] ?? '')),
        't' => (string)($m['name'] ?? '') . (!empty($m['defaultOperationNo']) ? ' (Op ' . $m['defaultOperationNo'] . ')' : ''),
    ], $machines);
    $seen = [];
    $out = array_values(array_filter($out, function ($o) use (&$seen) {
        $key = mb_strtolower($o['n']);
        if (isset($seen[$key])) return false;
        $seen[$key] = true;
        return true;
    }));
    return $out;
}

/** Two/three-column (CNC | VMC | Other) machine picker with add / edit / delete. Posts the machine id as
 *  ent_machine. $scope 'machining' (default) covers only Machining-type equipment, matching the original
 *  Machining-stage picker; 'all' is for contexts like Final Inspection/Dispatch that pick from every
 *  machine type, and enables adding new "Other" (non-CNC/VMC) equipment directly from that column. */
function production_machine_picker(array $machines, ?string $selectedId, string $scope = 'machining'): string {
    return '<div class="pp-select mp" data-mpick data-mp-scope="' . h($scope) . '" data-mp-url="' . h(url('pooptions')) . '" data-csrf="' . h(csrf_token()) . '"'
        . ' data-options="' . h(json_encode(production_machine_pick_options($machines), JSON_UNESCAPED_UNICODE)) . '" data-value="' . h((string)$selectedId) . '">'
        . '<button type="button" class="pp-select-btn" aria-haspopup="listbox" aria-expanded="false"><span class="pp-select-value"></span><i class="fa-solid fa-chevron-down pp-select-caret"></i></button>'
        . '<input type="hidden" name="ent_machine" value="' . h((string)$selectedId) . '"></div>';
}

function production_process_type_group(string $name): string {
    return preg_match('/^CNC/i', $name) ? 'CNC' : (preg_match('/^VMC/i', $name) ? 'VMC' : 'Other');
}

/** [{v,t,n,g}] process type options for the multi-column picker. */
function production_process_type_pick_options(array $procTypes): array {
    $out = array_map(fn($m) => [
        'v' => (string)($m['name'] ?? ''),
        'n' => (string)($m['name'] ?? ''),
        'g' => production_process_type_group((string)($m['name'] ?? '')),
        't' => (string)($m['name'] ?? ''),
    ], $procTypes);
    return array_values($out);
}

/** Three-column (CNC | VMC | Other) process type picker with add / edit / delete. */
function production_process_type_picker(array $procTypes, ?string $selectedVal): string {
    return '<div class="pp-select mp" data-mpick data-mp-key="processtype" data-mp-item-label="process type" data-mp-show-other="1" data-placeholder="Select" data-mp-url="' . h(url('pooptions')) . '" data-csrf="' . h(csrf_token()) . '"'
        . ' data-options="' . h(json_encode(production_process_type_pick_options($procTypes), JSON_UNESCAPED_UNICODE)) . '" data-value="' . h((string)$selectedVal) . '">'
        . '<button type="button" class="pp-select-btn" aria-haspopup="listbox" aria-expanded="false"><span class="pp-select-value"></span><i class="fa-solid fa-chevron-down pp-select-caret"></i></button>'
        . '<input type="hidden" name="ent_process" value="' . h((string)$selectedVal) . '"></div>';
}

/** Machining machine select grouped CNC / VMC / others. */
function production_machining_options(array $machines, ?string $selectedId): string {
    $opt = fn($m) => '<option value="' . h($m['id']) . '"' . ($selectedId === $m['id'] ? ' selected' : '') . '>' . h($m['name']) . (!empty($m['defaultOperationNo']) ? ' (Op ' . h($m['defaultOperationNo']) . ')' : '') . '</option>';
    $cnc = array_filter($machines, fn($m) => preg_match('/^CNC/i', $m['name']));
    $vmc = array_filter($machines, fn($m) => preg_match('/^VMC/i', $m['name']));
    $other = array_filter($machines, fn($m) => !preg_match('/^CNC/i', $m['name']) && !preg_match('/^VMC/i', $m['name']));
    $h = '';
    if ($cnc) $h .= '<optgroup label="CNC">' . implode('', array_map($opt, $cnc)) . '</optgroup>';
    if ($vmc) $h .= '<optgroup label="VMC">' . implode('', array_map($opt, $vmc)) . '</optgroup>';
    if ($other) $h .= implode('', array_map($opt, $other));
    return $h;
}

/** The input fields for one stage entry (entryFieldsHtml). $e = entry being edited (or []). */
function production_entry_fields(string $stage, array $machines, array $e, array $jc): string {
    $v = fn($k, $d) => $e[$k] ?? $d;
    $in = fn($col, $label, $name, $type, $val, $extra = '') =>
        '<div class="col-' . $col . '"><label class="form-label">' . $label . '</label><input ' . ($type ? 'type="' . $type . '" ' : '') . 'class="form-control" name="' . $name . '" value="' . h($val) . '" ' . $extra . '></div>';
    // Same as $in(), but for a brand-new entry (nothing yet in $e for $key) the sample figure is only
    // ever shown as a placeholder hint - never pre-filled as if it were the real reading - while editing
    // an existing entry still shows its own actually-logged value.
    $inPh = fn($col, $label, $name, $key, $sample, $extra = '') =>
        '<div class="col-' . $col . '"><label class="form-label">' . $label . '</label><input type="number" class="form-control" name="' . $name . '" value="' . h($e[$key] ?? '') . '" placeholder="' . h($sample) . '" ' . $extra . '></div>';
    $mSel = fn($label) => production_machine_multi($label, $stage, $machines, $e['machineId'] ?? null);

    if ($stage === 'Allocation') {
        $allocRemaining = production_allocation_remaining($jc, $e['id'] ?? '');
        $emps = db_scoped('employees');
        $curAlloc = $v('allocatedTo', $jc['assignedTo'] ?? ($jc['assignedEmployee'] ?? ''));
        if ($curAlloc === '' && !empty($emps)) {
            $curAlloc = $emps[0]['name'] ?? '';
        }
        $empOpts = '<option value="">-- Select Employee --</option>';
        $matched = false;
        foreach ($emps as $emp) {
            $eName = $emp['name'] ?? '';
            $sel = ($eName === $curAlloc) ? ' selected' : '';
            if ($sel) $matched = true;
            $empOpts .= '<option value="' . h($eName) . '"' . $sel . '>' . h($eName) . (!empty($emp['designation']) ? ' (' . h($emp['designation']) . ')' : '') . '</option>';
        }
        if ($curAlloc !== '' && !$matched) {
            $empOpts .= '<option value="' . h($curAlloc) . '" selected>' . h($curAlloc) . '</option>';
        }
        $allocSelect = '<div class="col-4"><label class="form-label">ALLOCATED TO (EMPLOYEE)</label>'
            . '<select class="form-select" name="ent_allocatedto">' . $empOpts . '</select></div>';

        return $in(4, 'DATE', 'ent_date', 'date', $v('date', today()))
            . $inPh(4, 'QTY ALLOCATED (Pcs)', 'ent_qty', 'qtyProduced', $allocRemaining, 'step="any" min="0" max="' . h($allocRemaining) . '" title="Cannot exceed the remaining unallocated quantity (' . h($allocRemaining) . ' Pcs)"')
            . $allocSelect
            . $in(12, 'REMARKS', 'ent_remarks', '', $v('remarks', ''), 'placeholder="Notes before cutting starts"');
    }
    if ($stage === 'Cutting') {
        return $mSel('MACHINE')
            . $in(4, 'HOUR SLOT', 'ent_hour', '', $v('hour', ''), 'placeholder="08:00-09:00"')
            . $inPh(4, 'QTY CUT (Pcs)', 'ent_qty', 'qtyProduced', 40, 'step="any" min="0"')
            . $inPh(4, 'OUTER DIA (mm)', 'ent_dia', 'outerDia', 40.0, 'step="0.01"')
            . $inPh(4, 'TOTAL LENGTH (mm)', 'ent_len', 'totalLength', 120.0, 'step="0.01"')
            . $inPh(4, 'PRODUCT WEIGHT (Kg)', 'ent_weight', 'weight', 3.1, 'step="0.01"')
            . $in(4, 'OPERATOR', 'ent_operator', 'text', $v('operator', ''), 'placeholder="Operator name (comma separated)" autocomplete="off"');
    }
    if ($stage === 'Forging') {
        $ops = isset($e['operators']) && is_array($e['operators']) ? $e['operators'] : (!empty($e['operator']) ? [$e['operator']] : []);
        return $mSel('MACHINE (FURNACE)')
            . $in(4, 'HOUR SLOT', 'ent_hour', '', $v('hour', ''), 'placeholder="08:00-09:00"')
            . $inPh(4, 'QTY FORGED (Pcs)', 'ent_qty', 'qtyProduced', 38, 'step="any" min="0"')
            . $inPh(4, 'OUTER DIA 1 (mm)', 'ent_dia1', 'outerDia1', 65.0, 'step="0.01"')
            . $inPh(4, 'OUTER DIA 2 (mm)', 'ent_dia2', 'outerDia2', 42.0, 'step="0.01"')
            . $inPh(4, 'TOTAL LENGTH (mm)', 'ent_len', 'totalLength', 118.0, 'step="0.01"')
            . $inPh(4, 'STEP LENGTH (mm)', 'ent_steplen', 'stepLength', 22.0, 'step="0.01"')
            . $inPh(4, 'BORE DIA (mm)', 'ent_boredia', 'boreDia', 18.0, 'step="0.01"')
            . $inPh(4, 'PRODUCT WEIGHT (Kg)', 'ent_weight', 'weight', 3.4, 'step="0.01"')
            . $in(8, 'OPERATOR(S)', 'ent_operators', 'text', implode(', ', $ops), 'placeholder="Add names, comma separated" autocomplete="off"');
    }
    if ($stage === 'Machining') {
        $procTypes = db_scoped('processTypes');
        $opNos = production_op_numbers();
        $selMachine = null;
        foreach ($machines as $m) if (isset($e['machineId']) ? $m['id'] === $e['machineId'] : true) { $selMachine = $m; break; }
        if (!isset($e['machineId'])) {
            $cnc = array_values(array_filter($machines, fn($m) => preg_match('/^CNC/i', $m['name'])));
            $vmc = array_values(array_filter($machines, fn($m) => preg_match('/^VMC/i', $m['name'])));
            $selMachine = $cnc[0] ?? $vmc[0] ?? $machines[0] ?? null;
        }
        $opNo = $e['operationNo'] ?? null;
        $selectedOpNo = $opNo !== null && is_numeric($opNo) ? (int)$opNo : (int)(($selMachine['defaultOperationNo'] ?? 0) ?: 1);
        if (!in_array($selectedOpNo, $opNos, true)) { $opNos[] = $selectedOpNo; sort($opNos); }
        $pt = (string)($e['processType'] ?? '');
        $names = array_column($procTypes, 'name');
        if ($pt !== '' && !in_array($pt, $names, true)) {
            $procTypes[] = ['id' => '', 'name' => $pt];
        }
        $crud = 'data-crud="' . h(url('pooptions')) . '" data-csrf="' . h(csrf_token()) . '"';
        $h = '<div class="col-4"><label class="form-label">MACHINE (CNC/VMC)</label>' . production_machine_picker($machines, $selMachine['id'] ?? ($e['machineId'] ?? null)) . '</div>';
        $h .= '<div class="col-4"><label class="form-label">OPERATION NO.</label><select class="form-select" name="ent_opno" ' . $crud . ' data-crud-key="opno" data-crud-numeric="1" data-quick-placeholder="Enter operation number, e.g. 7">';
        foreach ($opNos as $n) $h .= '<option value="' . $n . '"' . ($selectedOpNo === $n ? ' selected' : '') . '>' . production_ordinal($n) . ' Operation</option>';
        $h .= '</select></div>';
        $h .= '<div class="col-4"><label class="form-label">PROCESS TYPE</label>' . production_process_type_picker($procTypes, $pt) . '</div>';
        // Unlike Allocation/Dispatch, Machining has no upper ceiling - a worker may machine more pieces
        // than the job card's ordered Qty (the surplus is simply extra stock), so only a sensible default
        // is suggested here; production_machining_remaining() still gates *completing* the stage (every
        // ordered piece must be accounted for before moving on), it just no longer caps a single entry.
        $machiningRemaining = production_machining_remaining($jc, $e['id'] ?? '');
        $qtyDoneDefault = $v('qtyProduced', $machiningRemaining > 0 ? min(35, $machiningRemaining) : 0);
        return $h
            . $in(4, 'HOUR SLOT', 'ent_hour', '', $v('hour', ''), 'placeholder="08:00-09:00"')
            . $in(4, 'QTY DONE (Pcs)', 'ent_qty', 'number', $qtyDoneDefault, 'step="any" min="0" title="Pieces machined and ready for Final Inspection - only PASSED pieces there are added to Finished Goods stock"')
            . $in(4, 'OPERATOR', 'ent_operator', 'text', $v('operator', ''), 'placeholder="Operator name (comma separated)" autocomplete="off"');
    }
    if ($stage === 'Final Inspection' || $stage === 'Dispatch') {
        $id = production_jc_identity($jc);
        $h = $in(4, 'CUSTOMER NAME', 'ent_customername', '', $v('customerName', $id['customerName']), 'readonly')
           . $in(4, 'PRODUCT NAME', 'ent_productname', '', $v('productName', $id['productName']), 'readonly')
           . $in(4, 'DRAWING NUMBER', 'ent_drawingno', '', $v('drawingNumber', $id['drawingNumber']), 'readonly')
           . $in(4, 'PART NAME', 'ent_partname', '', $v('partName', $id['partName']), 'placeholder="Part name"')
           . $in(4, 'DATE', 'ent_date', 'date', $v('date', today()))
           . '<div class="col-4"><label class="form-label">MACHINE</label>' . production_machine_picker($machines, $e['machineSelect'] ?? null, 'all') . '</div>';
        if ($stage === 'Final Inspection') {
            $blocked = ($v('qtyChecked', '') === '' || (float)$v('qtyChecked', 0) <= 0) ? ' disabled' : '';
            // Job card's own ordered Qty, how many pieces Machining has actually finished so far, and
            // how many still haven't been confirmed Passed - shown right under Qty Checked so the
            // inspector can see at a glance how many pieces there are to get through, without having to
            // scroll up to the job card's own header or switch to the Machining tab.
            $fiTotalQty = (float)($jc['qty'] ?? 0);
            $fiMachiningDone = production_machining_done($jc);
            $fiCheckRemaining = production_fi_check_remaining($jc, $e['id'] ?? '');
            $fiPassRemaining = production_fi_pass_remaining($jc);
            $fiHint = '<div class="col-12" style="margin-top:4px"><div style="font-size:11.5px;color:var(--pp-stone-500)">Job Card Qty: <b>' . h(purchasing_num($fiTotalQty)) . ' Pcs</b>'
                . ' (' . ($fiPassRemaining > 0.0001 ? h(purchasing_num($fiPassRemaining)) . ' Pcs remaining to pass' : 'all pieces passed') . ')'
                . ' &middot; Machining Qty Done: <b>' . h(purchasing_num($fiMachiningDone)) . ' Pcs</b>'
                . ' (' . ($fiCheckRemaining > 0.0001 ? h(purchasing_num($fiCheckRemaining)) . ' Pcs remaining to check' : 'all pieces checked') . ')'
                . '</div><div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:2px">Rejected automatically goes to Scrap Management, Rework automatically goes to Rework History - saving or editing this entry keeps both in sync, no separate step needed.</div></div>';
            return $h . $in(4, 'QTY CHECKED', 'ent_qtychecked', 'number', $v('qtyChecked', ''), 'step="any" min="0" max="' . h($fiCheckRemaining) . '" placeholder="Enter qty checked first" title="Cannot exceed Machining Qty Done still available to inspect (' . h(purchasing_num($fiCheckRemaining)) . ' Pcs)"')
                . $in(4, 'PASSED', 'ent_qtypassed', 'number', $v('qtyPassed', ''), 'step="any" min="0" data-fi-lock' . $blocked)
                . $in(4, 'REJ.', 'ent_qtyrejected', 'number', $v('qtyRejected', ''), 'step="any" min="0" data-fi-lock' . $blocked)
                . $in(4, 'REWORK', 'ent_qtyrework', 'number', $v('qtyRework', $blocked ? '' : 0), 'step="any" min="0" data-fi-lock' . $blocked)
                . $in(4, 'INSPECTOR', 'ent_inspector', '', $v('inspector', ''), 'placeholder="Name"')
                . $in(8, 'REMARKS', 'ent_remarks', '', $v('remarks', ''), 'placeholder="Rejection reason if any"')
                . $fiHint
                . '<script>(function(){var f=function(n){return document.querySelector("[name="+n+"]");},c=f("ent_qtychecked"),p=f("ent_qtypassed"),r=f("ent_qtyrejected"),w=f("ent_qtyrework");
if(!c||!p)return;var locked=[p,r,w],num=function(x){return parseFloat(x.value)||0;},manualRej=false;
function lock(){var on=!(num(c)>0);locked.forEach(function(x){x.disabled=on;if(on)x.value="";});if(!on&&w.value==="")w.value=0;}
function autoRej(){if(manualRej)return;var v=num(c)-num(p)-num(w);r.value=p.value===""?"":(v>0?v:0);}
c.addEventListener("input",function(){lock();autoRej();});p.addEventListener("input",autoRej);w.addEventListener("input",autoRej);
r.addEventListener("input",function(){manualRej=true;});lock();})();</script>';
        }
        // production_dispatch_remaining() is already capped at whichever is smaller: Final-Inspection-
        // passed qty, or the job card's own ordered Qty - so this can never default to, or be raised past,
        // more than the customer actually ordered, even when surplus stock exists from overproduction.
        $dispatchRemaining = production_dispatch_remaining($jc, $e['id'] ?? '');
        // Auto-fetched from the linked Sale Order the first time this entry is filled (never overrides
        // an already-logged entry's own saved value) - Job Order Purchase is the customer's own PO
        // reference against that SO, Job Order Sales is the SO's own id.
        $so = !empty($jc['soId']) ? db_find('saleOrders', $jc['soId']) : null;
        return $h . $in(4, 'QTY DISPATCHED', 'ent_qty', 'number', $v('qtyProduced', $dispatchRemaining), 'step="any" min="0" max="' . h($dispatchRemaining) . '" title="Up to ' . h($dispatchRemaining) . ' Pcs - cannot exceed the Finished Goods Stock still available to dispatch"')
            . $in(4, 'VEHICLE NO', 'ent_vehicle', '', $v('vehicleNo', ''), 'placeholder="TN-38-AB-1234"')
            . $in(4, 'DRIVER NAME', 'ent_driver', '', $v('driverName', ''), 'placeholder="Driver name"')
            . $in(4, 'JOB ORDER PURCHASE', 'ent_joOrderPurchase', '', $v('jobOrderPurchase', (string)($so['clientPO'] ?? '')), 'placeholder="Job Order Purchase No."')
            . $in(4, 'JOB ORDER SALES', 'ent_jobOrderSales', '', $v('jobOrderSales', (string)($jc['soId'] ?? '')), 'placeholder="Job Order Sales No."');
    }
    return '';
}

/** Build/update an entry array from POST (jcAddEntry / jcUpdateEntry). $e = existing entry when updating. */
function production_entry_from_post(string $stage, array $e): array {
    $n = fn($k) => post_num($k);
    $p = fn($k) => post($k);
    $has = fn($k) => array_key_exists($k, $_POST);
    if ($stage === 'Allocation') {
        $e['date'] = $p('ent_date'); $e['qtyProduced'] = $n('ent_qty');
        $allocVal = trim((string)$p('ent_allocatedto'));
        $e['allocatedTo'] = $allocVal !== '' ? $allocVal : implode(', ', production_tags('ent_allocatedto'));
        $e['remarks'] = $p('ent_remarks');
    } elseif ($stage === 'Cutting') {
        $e = array_merge($e, ['machineId' => production_machine_ids(), 'hour' => $p('ent_hour'), 'qtyProduced' => $n('ent_qty'), 'outerDia' => $n('ent_dia'),
            'totalLength' => $n('ent_len'), 'weight' => $n('ent_weight'), 'operator' => implode(', ', production_tags('ent_operator'))]);
    } elseif ($stage === 'Forging') {
        $e = array_merge($e, ['machineId' => production_machine_ids(), 'hour' => $p('ent_hour'), 'qtyProduced' => $n('ent_qty'), 'outerDia1' => $n('ent_dia1'),
            'outerDia2' => $n('ent_dia2'), 'totalLength' => $n('ent_len'), 'stepLength' => $n('ent_steplen'), 'boreDia' => $n('ent_boredia'),
            'weight' => $n('ent_weight'), 'operators' => production_tags('ent_operators')]);
        unset($e['operator']);
    } elseif ($stage === 'Machining') {
        $op = (int)$p('ent_opno') ?: null;
        $pt = $p('ent_process');
        $e = array_merge($e, ['machineId' => $p('ent_machine'), 'operationNo' => $op, 'hour' => $p('ent_hour'), 'processType' => $pt,
            'qtyProduced' => $n('ent_qty'), 'operator' => implode(', ', production_tags('ent_operator'))]);
    } elseif ($stage === 'Final Inspection') {
        $e = array_merge($e, ['date' => $p('ent_date'), 'customerName' => $p('ent_customername'), 'productName' => $p('ent_productname'),
            'drawingNumber' => $p('ent_drawingno'), 'partName' => $p('ent_partname'), 'machineSelect' => $p('ent_machine'),
            'qtyChecked' => $n('ent_qtychecked'), 'qtyPassed' => $n('ent_qtypassed'), 'qtyRejected' => $n('ent_qtyrejected'),
            'qtyRework' => $n('ent_qtyrework'), 'inspector' => $p('ent_inspector'), 'remarks' => $p('ent_remarks')]);
    } elseif ($stage === 'Dispatch') {
        $e = array_merge($e, ['date' => $p('ent_date'), 'customerName' => $p('ent_customername'), 'productName' => $p('ent_productname'),
            'drawingNumber' => $p('ent_drawingno'), 'partName' => $p('ent_partname'), 'machineSelect' => $p('ent_machine'),
            'qtyProduced' => $n('ent_qty'), 'vehicleNo' => $p('ent_vehicle'), 'driverName' => $p('ent_driver'),
            'jobOrderPurchase' => $p('ent_joOrderPurchase'), 'jobOrderSales' => $p('ent_jobOrderSales')]);
    }
    return $e;
}

/** The read-only detail card that replaces the "Entry Details" modal. */
function production_entry_view(array $e, string $stage, string $closeUrl): string {
    $r = [['Date', fmt_date($e['date'] ?? '')]];
    $pcs = fn($k) => ($e[$k] ?? 0) . ' pcs';
    $m = production_machine_name($e['machineId'] ?? '') ?: '-';
    $d = fn($k) => ($e[$k] ?? '') !== '' ? (string)$e[$k] : '-';
    if ($stage === 'Allocation') {
        array_push($r, ['Quantity Allocated', ($e['qtyProduced'] ?? '') . ' pcs'], ['Allocated To', $d('allocatedTo')], ['Remarks', $d('remarks')]);
    } elseif ($stage === 'Cutting') {
        array_push($r, ['Hour Slot', $d('hour')], ['Machine', $m], ['Quantity Produced', ($e['qtyProduced'] ?? '') . ' pcs'], ['Outer Diameter', ($e['outerDia'] ?? 0) . ' mm'],
            ['Total Length', ($e['totalLength'] ?? 0) . ' mm'], ['Product Weight', ($e['weight'] ?? 0) . ' Kg'], ['Operator', $d('operator')]);
    } elseif ($stage === 'Forging') {
        array_push($r, ['Hour Slot', $d('hour')], ['Machine', $m], ['Quantity Produced', ($e['qtyProduced'] ?? '') . ' pcs'],
            ['Outer Diameter (OD1/OD2)', ($e['outerDia1'] ?? 0) . ' / ' . ($e['outerDia2'] ?? 0) . ' mm'], ['Total Length', ($e['totalLength'] ?? 0) . ' mm'],
            ['Step Length', ($e['stepLength'] ?? 0) . ' mm'], ['Bore Diameter', ($e['boreDia'] ?? 0) . ' mm'], ['Product Weight', ($e['weight'] ?? 0) . ' Kg'],
            ['Operator(s)', production_ops_text($e)]);
    } elseif ($stage === 'Machining') {
        array_push($r, ['Hour Slot', $d('hour')], ['Machine', $m], ['Operation No.', production_op_label($e['operationNo'] ?? null)], ['Process Type', $d('processType')],
            ['Quantity Produced', ($e['qtyProduced'] ?? '') . ' pcs'], ['Operator', $d('operator')]);
    } elseif ($stage === 'Final Inspection') {
        array_push($r, ['Customer Name', $d('customerName')], ['Product Name', $d('productName')], ['Drawing No.', $d('drawingNumber')], ['Part Name', $d('partName')],
            ['Machine', production_machine_name($e['machineSelect'] ?? '') ?: '-'], ['Quantity Checked', $pcs('qtyChecked')], ['Quantity Passed', $pcs('qtyPassed')], ['Quantity Rejected', $pcs('qtyRejected')],
            ['Quantity Rework', $pcs('qtyRework')], ['Inspector', $d('inspector')], ['Remarks', $d('remarks')]);
    } elseif ($stage === 'Dispatch') {
        array_push($r, ['Customer Name', $d('customerName')], ['Product Name', $d('productName')], ['Drawing No.', $d('drawingNumber')], ['Part Name', $d('partName')],
            ['Machine', production_machine_name($e['machineSelect'] ?? '') ?: '-'], ['Quantity Dispatched', $pcs('qtyProduced')], ['Vehicle No.', $d('vehicleNo')], ['Driver Name', $d('driverName')],
            ['Job Order Purchase', $d('jobOrderPurchase')], ['Job Order Sales', $d('jobOrderSales')]);
    }
    $h = '<div class="card-pp mb-3"><div class="d-flex justify-content-between align-items-center mb-3"><h6 class="mb-0"><i class="fa-solid fa-eye"></i> Entry Details — ' . h($stage) . '</h6>'
       . '<a class="btn-soft" href="' . h($closeUrl) . '" style="text-decoration:none">Close</a></div><div class="row g-3" style="font-size:13.5px">';
    foreach ($r as $row) {
        $h .= '<div class="col-sm-6"><div style="font-size:11.5px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:2px">' . h($row[0])
            . '</div><div style="font-weight:600;color:#1C1917">' . h($row[1]) . '</div></div>';
    }
    return $h . '</div></div>';
}

/** Table of logged entries of a stage with view/edit/delete icon links. */
function production_stage_entries(array $jc, string $stage, array $entries, string $tab): string {
    if (!$entries) return '<div class="empty-state" style="padding:24px"><i class="fa-solid fa-clock"></i>No entries logged yet for this stage</div>';
    $mono = '<td class="mono" style="color:var(--pp-stone-400)">';
    $icons = function ($e) use ($jc, $stage, $tab) {
        $base = ['id' => $jc['id'], 'tab' => $tab, 'stage' => $stage];
        $lnk = fn($k, $ico, $title, $cls = '') => '<a class="icon-btn ' . $cls . '" style="text-decoration:none" title="' . $title . '" href="' . h(url('jobcarddetail', $base + [$k => $e['id']])) . '"><i class="fa-solid ' . $ico . '"></i></a>';
        $delBtn = '<form method="post" action="' . h(url('jobcarddetail')) . '" style="display:inline-block">' . csrf_field()
            . '<input type="hidden" name="action" value="delete_entry_confirmed">'
            . '<input type="hidden" name="id" value="' . h($jc['id']) . '">'
            . '<input type="hidden" name="tab" value="' . h($tab) . '">'
            . '<input type="hidden" name="stage" value="' . h($stage) . '">'
            . '<input type="hidden" name="entryId" value="' . h($e['id']) . '">'
            . '<button type="submit" class="icon-btn text-danger" style="border:0;background:none" title="Delete Entry"'
            . ' data-confirm="Are you sure you want to delete this logged entry for ' . h($stage) . '? This cannot be undone." data-confirm-title="Delete Entry?" data-confirm-label="Delete">'
            . '<i class="fa-solid fa-trash-can"></i></button></form>';
        return '<td style="white-space:nowrap; text-align:right"><div class="d-inline-flex gap-1">'
            . $lnk('viewEntry', 'fa-eye', 'View Entry') . $lnk('editEntry', 'fa-pen', 'Edit Entry')
            . $delBtn . '</div></td>';
    };
    $th = fn(array $cols) => '<table class="pp-table"><thead><tr><th style="width:4%">S.NO</th>' . implode('', array_map(fn($c) => '<th>' . $c . '</th>', $cols)) . '<th style="text-align:right">ACTIONS</th></tr></thead><tbody>';
    $g = fn($e, $k, $d = '') => $e[$k] ?? $d;
    $html = '';
    if ($stage === 'Allocation') {
        $html = $th(['DATE', 'QTY ALLOCATED', 'ALLOCATED TO', 'REMARKS']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td class="mono">' . h($g($e, 'qtyProduced')) . '</td><td>' . h(($g($e, 'allocatedTo') ?: '-')) . '</td><td>' . h(($g($e, 'remarks') ?: '-')) . '</td>' . $icons($e) . '</tr>';
    } elseif ($stage === 'Cutting') {
        $html = $th(['DATE', 'HOUR', 'MACHINE', 'QTY', 'OUTER DIA', 'TOTAL LENGTH', 'PRODUCT WEIGHT', 'OPERATOR']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td class="mono">' . h($g($e, 'hour') ?: '-') . '</td><td>' . h(production_machine_name($g($e, 'machineId')) ?: '-') . '</td><td class="mono">' . h($g($e, 'qtyProduced')) . '</td><td class="mono">' . h($g($e, 'outerDia')) . ' mm</td><td class="mono">' . h($g($e, 'totalLength')) . ' mm</td><td class="mono">' . h($g($e, 'weight')) . ' Kg</td><td>' . h($g($e, 'operator') ?: '-') . '</td>' . $icons($e) . '</tr>';
    } elseif ($stage === 'Forging') {
        $html = $th(['DATE', 'HOUR', 'MACHINE', 'QTY', 'OD1/OD2', 'LENGTH', 'STEP LEN', 'BORE DIA', 'PRODUCT WEIGHT', 'OPERATOR(S)']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td class="mono">' . h($g($e, 'hour') ?: '-') . '</td><td>' . h(production_machine_name($g($e, 'machineId')) ?: '-') . '</td><td class="mono">' . h($g($e, 'qtyProduced')) . '</td><td class="mono">' . h($g($e, 'outerDia1')) . '/' . h($g($e, 'outerDia2')) . '</td><td class="mono">' . h($g($e, 'totalLength')) . '</td><td class="mono">' . h($g($e, 'stepLength')) . '</td><td class="mono">' . h($g($e, 'boreDia')) . '</td><td class="mono">' . h($g($e, 'weight')) . ' Kg</td><td>' . h(production_ops_text($e)) . '</td>' . $icons($e) . '</tr>';
    } elseif ($stage === 'Machining') {
        $html = $th(['DATE', 'HOUR', 'MACHINE', 'OPERATION', 'PROCESS', 'QTY', 'OPERATOR']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td class="mono">' . h($g($e, 'hour') ?: '-') . '</td><td>' . h(production_machine_name($g($e, 'machineId')) ?: '-') . '</td><td>' . h(production_op_label($g($e, 'operationNo', null))) . '</td><td>' . h($g($e, 'processType') ?: '-') . '</td><td class="mono">' . h($g($e, 'qtyProduced')) . '</td><td>' . h($g($e, 'operator') ?: '-') . '</td>' . $icons($e) . '</tr>';
    } elseif ($stage === 'Final Inspection') {
        $html = $th(['DATE', 'PART NAME', 'MACHINE', 'CHECKED', 'PASSED', 'REJECTED', 'REWORK', 'INSPECTOR', 'REMARKS']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td>' . h($g($e, 'partName') ?: '-') . '</td><td>' . h(production_machine_name($g($e, 'machineSelect')) ?: '-') . '</td><td class="mono">' . h($g($e, 'qtyChecked')) . '</td><td class="mono" style="color:var(--pp-green);font-weight:700">' . h($g($e, 'qtyPassed')) . '</td><td class="mono" style="color:var(--pp-red);font-weight:700">' . h($g($e, 'qtyRejected')) . '</td><td class="mono" style="color:var(--pp-amber);font-weight:700">' . h($g($e, 'qtyRework', 0) ?: 0) . '</td><td>' . h($g($e, 'inspector') ?: '-') . '</td><td>' . h($g($e, 'remarks') ?: '-') . '</td>' . $icons($e) . '</tr>';
    } elseif ($stage === 'Dispatch') {
        $html = $th(['DATE', 'CUSTOMER NAME', 'PRODUCT NAME', 'DRAWING NO.', 'PART NAME', 'MACHINE', 'QTY DISPATCHED', 'VEHICLE NO', 'DRIVER', 'JOB ORDER PURCHASE', 'JOB ORDER SALES']);
        foreach ($entries as $i => $e) $html .= '<tr>' . $mono . ($i + 1) . '</td><td>' . h(fmt_date($g($e, 'date'))) . '</td><td>' . h($g($e, 'customerName') ?: '-') . '</td><td>' . h($g($e, 'productName') ?: '-') . '</td><td class="mono">' . h($g($e, 'drawingNumber') ?: '-') . '</td><td>' . h($g($e, 'partName') ?: '-') . '</td><td>' . h(production_machine_name($g($e, 'machineSelect')) ?: '-') . '</td><td class="mono">' . h($g($e, 'qtyProduced')) . '</td><td class="mono">' . h($g($e, 'vehicleNo') ?: '-') . '</td><td>' . h($g($e, 'driverName') ?: '-') . '</td><td>' . h($g($e, 'jobOrderPurchase') ?: '-') . '</td><td>' . h($g($e, 'jobOrderSales') ?: '-') . '</td>' . $icons($e) . '</tr>';
    }
    return $html . '</tbody></table>';
}

/** [headers, rows] of the per-stage CSV report. */
function production_stage_report(array $jc, string $stage): array {
    $entries = $jc['stages'][$stage]['entries'] ?? [];
    $g = fn($e, $k) => $e[$k] ?? '';
    $mn = fn($e) => production_machine_name($e['machineId'] ?? '');
    $rows = [];
    switch ($stage) {
        case 'Allocation':
            $h = ['Date', 'Qty Allocated', 'Allocated To', 'Remarks'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'qtyProduced'), $g($e, 'allocatedTo'), $g($e, 'remarks')];
            break;
        case 'Cutting':
            $h = ['Date', 'Hour', 'Machine', 'Qty Produced', 'Outer Dia (mm)', 'Total Length (mm)', 'Product Weight (Kg)', 'Operator'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'hour'), $mn($e), $g($e, 'qtyProduced'), $g($e, 'outerDia'), $g($e, 'totalLength'), $g($e, 'weight'), $g($e, 'operator')];
            break;
        case 'Forging':
            $h = ['Date', 'Hour', 'Machine', 'Qty Produced', 'Outer Dia 1 (mm)', 'Outer Dia 2 (mm)', 'Total Length (mm)', 'Step Length (mm)', 'Bore Dia (mm)', 'Product Weight (Kg)', 'Operator(s)'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'hour'), $mn($e), $g($e, 'qtyProduced'), $g($e, 'outerDia1'), $g($e, 'outerDia2'), $g($e, 'totalLength'), $g($e, 'stepLength'), $g($e, 'boreDia'), $g($e, 'weight'), is_array($e['operators'] ?? null) ? implode('; ', $e['operators']) : $g($e, 'operator')];
            break;
        case 'Machining':
            $h = ['Date', 'Hour', 'Machine', 'Operation No', 'Process Type', 'Qty Produced', 'Operator'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'hour'), $mn($e), $g($e, 'operationNo'), $g($e, 'processType'), $g($e, 'qtyProduced'), $g($e, 'operator')];
            break;
        case 'Final Inspection':
            $h = ['Date', 'Customer Name', 'Product Name', 'Drawing Number', 'Part Name', 'Machine', 'Qty Checked', 'Qty Passed', 'Qty Rejected', 'Qty Rework', 'Inspector', 'Remarks'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'customerName'), $g($e, 'productName'), $g($e, 'drawingNumber'), $g($e, 'partName'), production_machine_name($g($e, 'machineSelect')), $g($e, 'qtyChecked'), $g($e, 'qtyPassed'), $g($e, 'qtyRejected'), $e['qtyRework'] ?? 0, $g($e, 'inspector'), $g($e, 'remarks')];
            break;
        default:
            $h = ['Date', 'Customer Name', 'Product Name', 'Drawing Number', 'Part Name', 'Machine', 'Qty Dispatched', 'Vehicle No', 'Driver', 'Job Order Purchase', 'Job Order Sales'];
            foreach ($entries as $e) $rows[] = [$g($e, 'date'), $g($e, 'customerName'), $g($e, 'productName'), $g($e, 'drawingNumber'), $g($e, 'partName'), production_machine_name($g($e, 'machineSelect')), $g($e, 'qtyProduced'), $g($e, 'vehicleNo'), $g($e, 'driverName'), $g($e, 'jobOrderPurchase'), $g($e, 'jobOrderSales')];
    }
    return [$h, $rows];
}

/** Printable "First Off & Stage Inspection Log" — the Machining-tab Finished Goods hourly inspection
 *  table (parameters/spec/min/max/first-off + hourly observed values), laid out as an A4 landscape
 *  log sheet with company header and sign-off row, mirroring the paper QA log book. Downloaded as a
 *  real PDF (A4 landscape via Dompdf's own page orientation, not a CSS rotate-the-page hack - that
 *  trick only exists to work around printer drivers defaulting their paper tray to portrait when
 *  printing live from the browser; Dompdf sets the PDF's own page box directly). Exits. */
function production_fg_log_print(array $jc): void {
    $co = company($jc['companyId'] ?? null) ?: current_company();
    $so = db_find('saleOrders', $jc['soId'] ?? '');
    $cust = db_find('customers', ($jc['customerId'] ?? '') ?: ($so['customerId'] ?? ''));
    $rows = $jc['finishedGoodsChecks'] ?? [];
    $hours = PRODUCTION_FG_HOURS;
    $machEntries = $jc['stages']['Machining']['entries'] ?? [];
    $lastOperator = $machEntries ? (end($machEntries)['operator'] ?? '') : '';
    $toolCols = range(1, 12);
    $inserts = $jc['insertLifeChecks'] ?? [];

    $fiEntries = $jc['stages']['Final Inspection']['entries'] ?? [];
    $production = 0; $accepted = 0; $reworked = 0; $rejected = 0;
    foreach ($fiEntries as $e) {
        $production += (float)($e['qtyChecked'] ?? 0);
        $accepted += (float)($e['qtyPassed'] ?? 0);
        $reworked += (float)($e['qtyRework'] ?? 0);
        $rejected += (float)($e['qtyRejected'] ?? 0);
    }
    $efficiency = $production > 0 ? round($accepted / $production * 100, 1) : null;
    $num = fn($n) => $n == (int)$n ? (string)(int)$n : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

    ob_start();
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>First Off & Stage Inspection Log <?= h($jc['id']) ?></title>
<style>
  *{box-sizing:border-box;}
  body{font-family:"DejaVu Sans",Arial,Helvetica,sans-serif;color:#000;background:#fff;margin:0;font-size:8.5px;line-height:1.15;}
  .sheet{width:100%;margin:0;background:#fff;}
  .doc-title{text-align:center;font-weight:700;font-size:12px;letter-spacing:.3px;padding:6px 8px;}
  .jc-title{padding:0 0 6px;}
  .jc-title-h{font-weight:800;font-size:15px;}
  .jc-title-sub{font-size:10px;color:#555;margin-top:2px;}
  .box{border:1px solid #000;}
  .t{width:100%;border-collapse:collapse;table-layout:fixed;}
  .t td,.t th{border:0.5px solid #000;padding:1.5px 3px;font-size:8px;vertical-align:middle;line-height:1.1;overflow-wrap:break-word;word-break:break-word;}
  .t th{font-weight:700;text-align:center;background:#f0f0f0;}
  .data-row td{padding:2px 3px;}
  .center{text-align:center;} .right{text-align:right;} .mono{font-variant-numeric:tabular-nums;}
  .company-name{font-weight:800;font-size:13px;}
  .lbl{font-size:9px;font-weight:400;color:#555;}
  .hdr-table{border-bottom:none;}
  .meta-fld{padding:1px 6px;font-size:9px;}
  .meta-fld b{font-weight:700;}
  .sign-row td{padding:20px 6px 4px;font-size:8px;vertical-align:bottom;border-top:none;}
  .footer-note{text-align:center;font-size:7px;color:#555;padding:6px 0 0;}
  @page{size:A4 landscape;margin:4mm;}
</style>
</head>
<body>
  <div class="sheet">
    <div class="jc-title">
      <div class="jc-title-h">Job Card</div>
      <div class="jc-title-sub"><?= h($jc['id']) ?> &middot; <?= h($jc['item'] ?? '') ?> (<?= h($jc['qty'] ?? 0) ?> pcs) <?= $cust ? '&middot; Customer: ' . h($cust['name']) : '' ?></div>
    </div>
    <div class="box">
      <table class="t hdr-table" style="table-layout:fixed">
        <tr>
          <td rowspan="6" style="width:34%;vertical-align:middle;padding:4px 10px">
            <div style="display:flex;align-items:center;gap:10px">
              <?php if (!empty($co['logo'])): ?><img src="<?= h($co['logo']) ?>" style="height:46px;width:46px;object-fit:contain;flex:none"><?php endif; ?>
              <div style="text-align:center;flex:1">
                <div class="company-name" style="font-size:14px"><?= h($co['name'] ?? '') ?></div>
                <?php if (!empty($co['address'])): ?><div style="font-size:9px"><?= h($co['address']) ?></div><?php endif; ?>
                <?php if (!empty($co['email'])): ?><div style="font-size:9px">E-mail: <?= h($co['email']) ?></div><?php endif; ?>
              </div>
            </div>
          </td>
          <td rowspan="6" style="width:22%;text-align:center;vertical-align:middle">
            <div class="doc-title" style="padding:0">First Off And Stage Inspection Cum Tool<br>Life Monitoring Log Book</div>
          </td>
          <td class="meta-fld" style="width:10%">Date</td><td class="meta-fld" style="width:12%"><b><?= h(fmt_date(today())) ?></b></td>
          <td class="meta-fld" style="width:10%">Shift</td><td class="meta-fld" style="width:12%"></td>
        </tr>
        <tr>
          <td class="meta-fld">Operator Name</td><td class="meta-fld"><b><?= h($lastOperator ?: '') ?></b></td>
          <td class="meta-fld">Production</td><td class="meta-fld"><b><?= $production > 0 ? h($num($production)) : '' ?></b></td>
        </tr>
        <tr>
          <td class="meta-fld">Part Name</td><td class="meta-fld"><b><?= h($jc['item'] ?? '') ?></b></td>
          <td class="meta-fld">Accepted</td><td class="meta-fld"><b><?= $production > 0 ? h($num($accepted)) : '' ?></b></td>
        </tr>
        <tr>
          <td class="meta-fld">Target Qty</td><td class="meta-fld"><b><?= h($jc['qty'] ?? '') ?></b></td>
          <td class="meta-fld">Reworked</td><td class="meta-fld"><b><?= $production > 0 ? h($num($reworked)) : '' ?></b></td>
        </tr>
        <tr>
          <td class="meta-fld">Cycle Time</td><td class="meta-fld"></td>
          <td class="meta-fld">Rejection</td><td class="meta-fld"><b><?= $production > 0 ? h($num($rejected)) : '' ?></b></td>
        </tr>
        <tr>
          <td class="meta-fld">Program No</td><td class="meta-fld"></td>
          <td class="meta-fld" colspan="2">Efficiency : Output&divide;Input&times;100<?= $efficiency !== null ? ' = <b>' . h($efficiency) . '%</b>' : '' ?></td>
        </tr>
      </table>
    </div>
    <table class="t" style="table-layout:fixed;border-top:none">
      <thead>
        <tr><th colspan="<?= (3 + count($toolCols) + 1) * 2 ?>" style="font-size:12px">Insert Life Monitoring</th></tr>
        <tr>
          <th style="width:6%">Tool No</th>
          <th style="width:10%">Insert<br>Name</th>
          <th style="width:6%">Operation</th>
          <?php foreach ($toolCols as $n): ?><th style="width:3%"><?= $n ?></th><?php endforeach; ?>
          <th style="width:6%">Average</th>
          <th style="width:6%">Tool No</th>
          <th style="width:10%">Insert<br>Name</th>
          <th style="width:6%">Operation</th>
          <?php foreach ($toolCols as $n): ?><th style="width:3%"><?= $n ?></th><?php endforeach; ?>
          <th style="width:6%">Average</th>
        </tr>
      </thead>
      <tbody>
        <?php for ($r = 0; $r < 4; $r++): $a = $inserts[$r] ?? null; $b = $inserts[$r + 4] ?? null; ?>
        <tr class="data-row">
          <td class="center">TOOL <?= $r + 1 ?></td>
          <td><?= $a ? h($a['insertName'] ?? '') : '' ?></td>
          <td><?= $a ? h($a['operation'] ?? '') : '' ?></td>
          <?php foreach ($toolCols as $n): ?><td class="center mono"><?= $a && isset($a['readings'][$n - 1]) && $a['readings'][$n - 1] !== null && $a['readings'][$n - 1] !== '' ? h($a['readings'][$n - 1]) : '' ?></td><?php endforeach; ?>
          <td class="center mono"><?= $a && isset($a['average']) && $a['average'] !== null ? h($a['average']) : '' ?></td>
          <td class="center">TOOL <?= $r + 5 ?></td>
          <td><?= $b ? h($b['insertName'] ?? '') : '' ?></td>
          <td><?= $b ? h($b['operation'] ?? '') : '' ?></td>
          <?php foreach ($toolCols as $n): ?><td class="center mono"><?= $b && isset($b['readings'][$n - 1]) && $b['readings'][$n - 1] !== null && $b['readings'][$n - 1] !== '' ? h($b['readings'][$n - 1]) : '' ?></td><?php endforeach; ?>
          <td class="center mono"><?= $b && isset($b['average']) && $b['average'] !== null ? h($b['average']) : '' ?></td>
        </tr>
        <?php endfor; ?>
      </tbody>
    </table>
    <table class="t" style="table-layout:fixed;border-top:none">
      <thead>
        <tr>
          <th rowspan="3" style="width:3%">Sl<br>No</th>
          <th rowspan="3" style="width:13%">Parameters</th>
          <th rowspan="3" style="width:13%">Specification<br>with Tolerance</th>
          <th rowspan="3" style="width:11%">Inspection<br>Method</th>
          <th rowspan="3" style="width:4%">Min</th>
          <th rowspan="3" style="width:4%">Max</th>
          <th rowspan="3" style="width:5%">First<br>Off</th>
          <th colspan="<?= count($hours) ?>">INPROCESS INSPECTION</th>
        </tr>
        <tr><th colspan="<?= count($hours) ?>">Observed Values</th></tr>
        <tr><?php foreach ($hours as $slot): ?><th><?= h($slot) ?></th><?php endforeach; ?></tr>
      </thead>
      <tbody>
        <?php for ($i = 0; $i < max(12, count($rows)); $i++): $r = $rows[$i] ?? null; ?>
        <tr class="data-row">
          <td class="center"><?= $i + 1 ?></td>
          <td style="font-weight:700;text-align:left"><?= $r ? h($r['parameter'] ?? '') : '' ?></td>
          <td style="text-align:left"><?= $r ? h(($r['specTolerance'] ?? '') ?: '') : '' ?></td>
          <td style="text-align:left"><?= $r ? h(($r['inspectionMethod'] ?? '') ?: '') : '' ?></td>
          <td class="center mono"><?= $r && isset($r['min']) ? h($r['min']) : '' ?></td>
          <td class="center mono"><?= $r && isset($r['max']) ? h($r['max']) : '' ?></td>
          <td class="center mono"><?= $r && isset($r['firstOff']) ? h($r['firstOff']) : '' ?></td>
          <?php foreach ($hours as $hi => $slot): ?><td class="center mono"><?= $r && isset($r['hourlyValues'][$hi]) && $r['hourlyValues'][$hi] !== null && $r['hourlyValues'][$hi] !== '' ? h($r['hourlyValues'][$hi]) : '' ?></td><?php endforeach; ?>
        </tr>
        <?php endfor; ?>
        <tr>
          <td colspan="7" style="font-weight:700;text-align:center;background:#f0f0f0">Hourly Production Monitoring Data</td>
          <?php foreach ($hours as $slot): ?><td></td><?php endforeach; ?>
        </tr>
        <tr><td colspan="<?= 7 + count($hours) ?>" style="text-align:left;vertical-align:top;padding:3px 6px 10px">REMARKS :</td></tr>
      </tbody>
    </table>
    <table class="t sign-row" style="border-top:none;table-layout:fixed">
      <tr>
        <td style="width:22%">Operator sign</td>
        <td style="width:25%" class="center">Supervisor sign</td>
        <td style="width:25%" class="center">Quality Incharge</td>
        <td style="width:28%" class="center">Production Incharge</td>
      </tr>
    </table>
    <div class="footer-note">This is a Computer Generated Inspection Log</div>
  </div>
</body></html>
    <?php
    pdf_stream('First Off & Stage Inspection Log ' . $jc['id'], ob_get_clean(), '', 'a4', 'landscape');
}

/** Scrap log form fields (scrapLogForm). $id = production_jc_identity($jc), shown read-only so the operator
 *  doesn't retype what was already captured earlier on the job card (e.g. at Final Inspection). */
function production_scrap_form_fields(string $stage, $suggestedQty, array $v = [], array $id = []): string {
    $defType = $stage === 'Final Inspection' ? 'Rejected Pcs' : 'Off-cut';
    $type = $v['scrapType'] ?? $defType;
    $typeOptions = production_scrap_type_options();
    if ($type !== '' && !in_array($type, $typeOptions, true)) $typeOptions[] = $type;
    $types = '';
    foreach ($typeOptions as $t) $types .= '<option' . ($t === $type ? ' selected' : '') . '>' . h($t) . '</option>';
    $st = $v['scrapStatus'] ?? 'in-store';
    $sopts = '';
    foreach (['in-store' => 'Kept in Store', 'sold' => 'Sold to Scrap Dealer', 'sent-recycle' => 'Sent for Recycle'] as $k => $l) $sopts .= '<option value="' . $k . '"' . ($st === $k ? ' selected' : '') . '>' . $l . '</option>';
    $ro = fn($label, $val) => '<div class="col-6"><label class="form-label">' . $label . '</label><input class="form-control" value="' . h($val) . '" readonly></div>';
    return '<div class="row g-3">'
      . $ro('CUSTOMER NAME', $id['customerName'] ?? '') . $ro('DRAWING NUMBER', $id['drawingNumber'] ?? '')
      . '<div class="col-6"><label class="form-label">STAGE</label><input class="form-control" value="' . h($stage) . '" disabled></div>
      <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="scrapDate" value="' . h($v['scrapDate'] ?? today()) . '"></div>
      <div class="col-6"><label class="form-label">SCRAP TYPE</label><select class="form-select" name="scrapType" ' . managed_select_attrs('scrapTypes') . '>' . $types . '</select></div>
      <div class="col-6"><label class="form-label">QTY (Pcs)</label><input type="number" step="any" min="0" class="form-control" name="scrapQty" value="' . h($v['scrapQty'] ?? ($suggestedQty ?: 0)) . '"></div>
      <div class="col-6"><label class="form-label">WEIGHT (Kg)</label><input type="number" step="0.1" class="form-control" name="scrapWeight" value="' . h($v['scrapWeight'] ?? 5) . '"></div>
      <div class="col-12"><label class="form-label">STATUS</label><select class="form-select" name="scrapStatus">' . $sopts . '</select></div>
    </div>';
}

/** Ready-for-dispatch rows for the active company. */
function production_rfd_rows(): array {
    $out = [];
    foreach (db_scoped('jobCards') as $j) {
        $fi = $j['stages']['Final Inspection'] ?? null;
        if (!$fi || ($fi['status'] ?? '') !== 'done') continue;
        $so = db_find('saleOrders', $j['soId'] ?? '');
        $lastFi = $fi['entries'] ? end($fi['entries']) : null;
        $dsp = $j['stages']['Dispatch'] ?? null;
        $lastD = $dsp && !empty($dsp['entries']) ? end($dsp['entries']) : null;
        $out[] = [
            'jc' => $j,
            'customerName' => ($lastD['customerName'] ?? '') ?: (production_customer_name($so) ?: '-'),
            'productName' => ($lastD['productName'] ?? '') ?: ($j['item'] ?? ''),
            'drawingNumber' => ($lastD['drawingNumber'] ?? '') ?: (($so['drawingNo'] ?? '') ?: (($lastFi['drawingNumber'] ?? '') ?: '-')),
            'partName' => ($lastD['partName'] ?? '') ?: (($lastFi['partName'] ?? '') ?: '-'),
            'vehicleNo' => ($lastD['vehicleNo'] ?? '') ?: '-',
            'dispatched' => $dsp && ($dsp['status'] ?? '') === 'done',
        ];
    }
    return $out;
}

function production_sorted_by_date(array $rows): array {
    usort($rows, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    return $rows;
}

/** Item/meta strip used by job card and batch cards. */
function production_meta_strip(array $meta): string {
    $h = '<div style="font-size:12.5px;color:var(--pp-stone-600);background:var(--pp-stone-50);border:1px solid var(--pp-stone-100);border-radius:var(--radius-sm);padding:8px 12px;margin-top:6px;display:flex;flex-wrap:wrap;align-items:center;gap:10px">';
    foreach ($meta as $i => $m) $h .= $i === 0 ? '<span>' . $m . '</span>' : '<span style="padding-left:10px;border-left:1px solid var(--pp-stone-200)">' . $m . '</span>';
    return $h . '</div>';
}

/* ------------------------------ validation helpers ------------------------------ */

function production_valid_date(string $d): bool {
    $t = \DateTime::createFromFormat('Y-m-d', $d);
    return $t && $t->format('Y-m-d') === $d && $d >= '2000-01-01' && $d <= '2100-12-31';
}

/**
 * Validate posted numeric fields. $spec = [postKey => [label, wholeNumber(bool)]].
 * Empty is allowed (legacy treats it as 0); text, negative and absurdly large numbers are errors.
 */
function production_check_numbers(array $spec): array {
    $errs = [];
    foreach ($spec as $key => $row) {
        [$label, $whole] = $row;
        // A third spec element marks a required whole-number field that's still allowed to be 0
        // (e.g. Rejected/Rework at Final Inspection - most entries have none, which is a valid count,
        // not a missing one) - as opposed to $whole's default of "must be required AND > 0", used for
        // an entry's main Quantity field, which must never silently save as blank/0.
        $allowZero = $row[2] ?? false;
        $raw = post($key);
        if ($raw === '') { if ($whole) $errs[] = $label . ' is required'; continue; }
        if (!is_numeric($raw)) { $errs[] = $label . ' must be a number'; continue; }
        $v = (float)$raw;
        if ($whole && $v < 0) $errs[] = $label . ' cannot be negative';
        elseif ($whole && $v <= 0 && !$allowZero) $errs[] = $label . ' must be greater than 0';
        elseif ($v < 0) $errs[] = $label . ' cannot be negative';
        elseif ($v > 100000000) $errs[] = $label . ' is too large';
    }
    return $errs;
}

function production_check_text(array $spec, int $max = 200): array {
    $errs = [];
    foreach ($spec as $key => $label) if (mb_strlen(post($key)) > $max) $errs[] = $label . ' is too long (max ' . $max . ' characters)';
    return $errs;
}

/** Validation of a stage entry form POST. Returns a list of error messages (empty = ok). */
function production_entry_errors(string $stage, array $machines, array $jc = [], string $excludeEntryId = ''): array {
    $e = [];
    $dateKeys = ['Allocation', 'Final Inspection', 'Dispatch'];
    if (in_array($stage, $dateKeys, true) && !production_valid_date(post('ent_date'))) $e[] = 'Please enter a valid date';
    if ($stage === 'Allocation') {
        $e = array_merge($e, production_check_numbers(['ent_qty' => ['Quantity allocated', true]]),
            production_check_text(['ent_allocatedto' => 'Allocated to', 'ent_remarks' => 'Remarks']));
        // A single entry can be edited down, but can never push the stage's running total past the
        // job card's qty - that remaining balance (across all other Allocation entries) is the ceiling.
        $allocRemaining = production_allocation_remaining($jc, $excludeEntryId);
        $qtyRaw = post('ent_qty');
        if (!$e && $qtyRaw !== '' && is_numeric($qtyRaw) && (float)$qtyRaw > $allocRemaining) {
            $e[] = 'Quantity allocated cannot exceed the remaining unallocated quantity (' . purchasing_num($allocRemaining) . ' Pcs)';
        }
    } elseif ($stage === 'Cutting') {
        $e = array_merge($e, production_check_numbers(['ent_qty' => ['Quantity cut', true], 'ent_dia' => ['Outer dia', false], 'ent_len' => ['Total length', false], 'ent_weight' => ['Product weight', false]]),
            production_check_text(['ent_hour' => 'Hour slot', 'ent_operator' => 'Operator']));
    } elseif ($stage === 'Forging') {
        $e = array_merge($e, production_check_numbers(['ent_qty' => ['Quantity forged', true], 'ent_dia1' => ['Outer dia 1', false], 'ent_dia2' => ['Outer dia 2', false],
            'ent_len' => ['Total length', false], 'ent_steplen' => ['Step length', false], 'ent_boredia' => ['Bore dia', false], 'ent_weight' => ['Product weight', false]]),
            production_check_text(['ent_hour' => 'Hour slot', 'ent_operators' => 'Operators']));
    } elseif ($stage === 'Machining') {
        // No upper ceiling here - overproduction beyond the job card's ordered Qty is allowed and simply
        // flows into Finished Goods stock as surplus (see production_entry_fields()).
        $e = array_merge($e, production_check_numbers(['ent_qty' => ['Quantity done', true]]),
            production_check_text(['ent_hour' => 'Hour slot', 'ent_operator' => 'Operator']));
    } elseif ($stage === 'Final Inspection') {
        $e = array_merge($e, production_check_numbers(['ent_qtychecked' => ['Quantity checked', true], 'ent_qtypassed' => ['Passed', true, true],
            'ent_qtyrejected' => ['Rejected', true, true], 'ent_qtyrework' => ['Rework', true, true]]),
            production_check_text(['ent_partname' => 'Part name', 'ent_inspector' => 'Inspector', 'ent_remarks' => 'Remarks']));
        // Can't check more pieces than Machining has actually finished so far - that remaining balance
        // (across every other Final Inspection entry) is the ceiling, never user-inflatable.
        $fiCheckRemaining = production_fi_check_remaining($jc, $excludeEntryId);
        $qtyCheckedRaw = post('ent_qtychecked');
        if (!$e && $qtyCheckedRaw !== '' && is_numeric($qtyCheckedRaw) && (float)$qtyCheckedRaw > $fiCheckRemaining) {
            $e[] = 'Quantity checked cannot exceed the Machining Qty Done still available to inspect (' . purchasing_num($fiCheckRemaining) . ' Pcs)';
        }
        if (!$e && post_num('ent_qtypassed') + post_num('ent_qtyrejected') + post_num('ent_qtyrework') > post_num('ent_qtychecked'))
            $e[] = 'Passed + Rejected + Rework cannot exceed Qty Checked';
    } elseif ($stage === 'Dispatch') {
        $e = array_merge($e, production_check_numbers(['ent_qty' => ['Quantity dispatched', true]]),
            production_check_text(['ent_partname' => 'Part name', 'ent_vehicle' => 'Vehicle no.', 'ent_driver' => 'Driver name']));
        // Can't dispatch more pieces than have actually passed Final Inspection and not already been
        // logged at Dispatch - that remaining balance is the fetched ceiling, never user-inflatable.
        $dispatchRemaining = production_dispatch_remaining($jc, $excludeEntryId);
        $qtyRaw = post('ent_qty');
        if (!$e && $qtyRaw !== '' && is_numeric($qtyRaw) && (float)$qtyRaw > $dispatchRemaining) {
            $e[] = 'Quantity dispatched cannot exceed the customer\'s ordered quantity still to dispatch (' . purchasing_num($dispatchRemaining) . ' Pcs)';
        }
    }
    if (in_array($stage, ['Cutting', 'Forging', 'Machining'], true) && production_machine_ids() !== '') {
        $ids = array_column($machines, 'id');
        foreach (explode(',', production_machine_ids()) as $mid) if (!in_array($mid, $ids, true)) { $e[] = 'Selected machine is not valid for this stage'; break; }
    }
    if ($stage === 'Final Inspection' || $stage === 'Dispatch') {
        $ms = post('ent_machine');
        if ($ms !== '' && !in_array($ms, array_column($machines, 'id'), true)) $e[] = 'Selected machine is not valid';
    }
    return $e;
}

/** Piece quantities already dispatched / passed at Final Inspection of a job card. */
function production_fi_passed(array $jc): float {
    $n = 0.0;
    foreach ($jc['stages']['Final Inspection']['entries'] ?? [] as $e) $n += (float)($e['qtyPassed'] ?? 0);
    return $n;
}

function production_dispatched_qty(array $jc): float {
    $n = 0.0;
    foreach ($jc['stages']['Dispatch']['entries'] ?? [] as $e) $n += (float)($e['qtyProduced'] ?? 0);
    return $n;
}

/** Total Qty Done logged across every Machining-stage hourly entry so far. */
function production_machining_done(array $jc): float {
    $done = 0.0;
    foreach ($jc['stages']['Machining']['entries'] ?? [] as $e) $done += (float)($e['qtyProduced'] ?? 0);
    return round($done, 3);
}

/** The item's current Finished Goods stock, minus whatever THIS job card has itself already
 *  contributed to it (its own Final-Inspection-passed qty still sitting there, net of anything it's
 *  dispatched) - i.e. stock that genuinely comes from elsewhere (an earlier run, another job card). Used
 *  as a stable baseline for production_jc_effective_target(): using the raw, ever-changing total directly
 *  would create a feedback loop where logging this job card's own passed qty shrinks its own remaining
 *  target out from under it, since that same qty just raised the stock figure being subtracted. */
function production_jc_other_finished_stock(array $jc): float {
    $ownInStock = max(0.0, production_fi_passed($jc) - production_dispatched_qty($jc));
    return max(0.0, round(production_jc_item_finished_stock($jc) - $ownInStock, 3));
}

/** How much of this job card's own ordered Qty still genuinely needs to be produced, after crediting
 *  whatever's already sitting in Finished Goods Inventory from elsewhere (production_jc_other_finished_
 *  stock()) - e.g. ordered 50, 35 already in stock from an earlier run of the same item, only 15
 *  actually need to go through Allocation/Machining/Final Inspection here. Drives
 *  production_allocation_remaining() / production_machining_remaining() / production_fi_pass_remaining()
 *  so all three stages' own "still to do" figures shrink together, at the user's own explicit request. */
function production_jc_effective_target(array $jc): float {
    return max(0.0, round((float)($jc['qty'] ?? 0) - production_jc_other_finished_stock($jc), 3));
}

/** Pieces of the job card's own ordered Qty not yet confirmed Passed at Final Inspection. Inspecting/
 *  passing more than the ordered qty is fine (overage), but the stage can't be marked complete - and
 *  Dispatch can't draw from Finished Goods for this order - while fewer than the ordered qty have
 *  actually passed QC. */
function production_fi_pass_remaining(array $jc): float {
    return max(0.0, round(production_jc_effective_target($jc) - production_fi_passed($jc), 3));
}

/** Quantity still available to dispatch: the smaller of (a) the job card's own ordered Qty and (b)
 *  whichever is larger of Final-Inspection-passed qty or the item's own current stock already sitting in
 *  Finished Goods Inventory - minus what's already been logged at Dispatch. Normally a dispatch entry
 *  can't claim more than actually passed this job card's own QC step; stock already sitting in Finished
 *  Goods (e.g. from an earlier run of the same item) is allowed to cover the gap too, at the user's own
 *  explicit request, so goods that are physically on hand aren't blocked from shipping just because this
 *  particular job card's own Final Inspection entry hasn't been logged yet. Either way, it can never
 *  exceed what the customer actually ordered on this job card.
 *  Allocation is NOT subtracted here - it's the same physical pieces at an earlier stage of this same
 *  pipeline (Allocation -> ... -> Final Inspection -> Dispatch), not a separate claim on stock, so
 *  reserving the full ordered Qty at Allocation (the normal case) must not then zero out Dispatch once
 *  those same pieces have actually passed QC.
 *  Pass the entry's own id via $excludeEntryId when editing it, so its own previous qty isn't counted
 *  against itself. */
function production_dispatch_remaining(array $jc, string $excludeEntryId = ''): float {
    $dispatched = 0.0;
    foreach ($jc['stages']['Dispatch']['entries'] ?? [] as $e) {
        if ($excludeEntryId !== '' && ($e['id'] ?? '') === $excludeEntryId) continue;
        $dispatched += (float)($e['qtyProduced'] ?? 0);
    }
    $cap = min((float)($jc['qty'] ?? 0), max(production_fi_passed($jc), production_jc_item_finished_stock($jc)));
    return max(0.0, round($cap - $dispatched, 3));
}

/** Pieces of the job card's own ordered Qty not yet dispatched - the full order total, never capped at
 *  what's currently available to ship (unlike production_dispatch_remaining(), which IS capped that way
 *  and exists only to size the entry form's own input ceiling - "how much can I enter right now"). Used
 *  to gate "Mark Stage Complete" on Dispatch: that must require the WHOLE order shipped, not just that
 *  nothing more happens to be ready yet - otherwise a partial dispatch (e.g. 25 of 50 Pcs, the rest still
 *  awaiting Final Inspection) would wrongly read as "stage complete" the moment Final Inspection just
 *  happens to not be ahead of it. */
function production_dispatch_order_remaining(array $jc): float {
    $dispatched = 0.0;
    foreach ($jc['stages']['Dispatch']['entries'] ?? [] as $e) $dispatched += (float)($e['qtyProduced'] ?? 0);
    return max(0.0, round((float)($jc['qty'] ?? 0) - $dispatched, 3));
}

/** Pieces still available to allocate at the Allocation stage: the larger of (a) the job card's own
 *  effective target (production_jc_effective_target() - ordered Qty, credited for stock already on hand
 *  from elsewhere) or (b) the item's own Finished Goods Stock figure (so stock that's already sitting
 *  there can still be deliberately allocated/reserved against this job card, at the user's own explicit
 *  request, instead of being blocked just because nothing new needs producing) - never more than the job
 *  card's own ordered Qty, since allocating past what the customer actually ordered makes no sense - and
 *  with whatever's already been Dispatched off that same ordered Qty taken out too, since pieces already
 *  shipped neither need producing nor are still sitting in stock to allocate against - minus what other
 *  entries already allocated. */
function production_allocation_remaining(array $jc, string $excludeEntryId = ''): float {
    $allocated = 0.0;
    foreach ($jc['stages']['Allocation']['entries'] ?? [] as $e) {
        if ($excludeEntryId !== '' && ($e['id'] ?? '') === $excludeEntryId) continue;
        $allocated += (float)($e['qtyProduced'] ?? 0);
    }
    $ceiling = min((float)($jc['qty'] ?? 0), max(production_jc_effective_target($jc), production_jc_item_finished_stock($jc)));
    $ceiling = max(0.0, $ceiling - production_dispatched_qty($jc));
    return max(0.0, round($ceiling - $allocated, 3));
}

/** Pieces that genuinely still MUST be allocated before the Allocation stage can be marked complete -
 *  unlike production_allocation_remaining() (which also lets you optionally log entries against stock
 *  that's merely sitting there or already dispatched), this is only the job card's own effective target
 *  (production_jc_effective_target() - truly unproduced pieces, after crediting stock already on hand)
 *  minus whatever's already been Dispatched off this same order and whatever's already been allocated.
 *  Pieces already covered by existing Finished Goods Stock, or already shipped, don't need a manual
 *  Allocation entry logged for them just to let the stage move on. */
function production_allocation_required_remaining(array $jc): float {
    $allocated = 0.0;
    foreach ($jc['stages']['Allocation']['entries'] ?? [] as $e) $allocated += (float)($e['qtyProduced'] ?? 0);
    $required = max(0.0, production_jc_effective_target($jc) - production_dispatched_qty($jc));
    return max(0.0, round($required - $allocated, 3));
}

/** Pieces still available to log as Qty Checked at Final Inspection: what Machining has actually
 *  finished so far minus what other Final Inspection entries already logged as Qty Checked - can't
 *  inspect more pieces than have actually been machined yet. A "Rework recovery" entry (auto-created by
 *  pages/completereworkform.php when a rework completes) is skipped here - it's a re-check of pieces
 *  that were already machined and already checked once (by the original entry that sent them to rework
 *  in the first place), not fresh Machining output, so counting its own Qty Checked again here would
 *  subtract the same pieces from Machining Qty Done twice. */
function production_fi_check_remaining(array $jc, string $excludeEntryId = ''): float {
    $checked = 0.0;
    foreach ($jc['stages']['Final Inspection']['entries'] ?? [] as $e) {
        if ($excludeEntryId !== '' && ($e['id'] ?? '') === $excludeEntryId) continue;
        if (!empty($e['isReworkRecovery'])) continue;
        $checked += (float)($e['qtyChecked'] ?? 0);
    }
    return max(0.0, round(production_machining_done($jc) - $checked, 3));
}

/** Pieces still available to log at the Machining stage: job card's own Qty minus what other Machining
 *  entries already logged as Qty Done - same ceiling rule as Allocation/Dispatch, so the running total
 *  across every hourly entry can never exceed the job card's target quantity. */
function production_machining_remaining(array $jc, string $excludeEntryId = ''): float {
    $done = 0.0;
    foreach ($jc['stages']['Machining']['entries'] ?? [] as $e) {
        if ($excludeEntryId !== '' && ($e['id'] ?? '') === $excludeEntryId) continue;
        $done += (float)($e['qtyProduced'] ?? 0);
    }
    return max(0.0, round(production_jc_effective_target($jc) - $done, 3));
}

/** Role check that must run BEFORE any POST handling (layout_start() only runs after it). */
function production_guard(string $view): void {
    if (!can_access_view($view)) {
        flash_error('You do not have access to that page.');
        redirect(url('dashboard'));
    }
}
