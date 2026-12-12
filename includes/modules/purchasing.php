<?php
/**
 * Purchasing module helpers (vendors, purchase orders, returns / debit notes,
 * material supply, outsource recycle POs, components).
 */
require_once __DIR__ . '/billing.php'; // GSTIN state-code/PAN helpers, amount-in-words, EWB_STATES (reused by the PO receipt)
require_once __DIR__ . '/accounts.php'; // accounts_sync_entries/accounts_remove_entries/accounts_find_or_create_head (ledger postings)

function purchasing_vendor(?string $id): ?array {
    return $id ? db_find('vendors', $id) : null;
}

function purchasing_vendor_name(?string $id): string {
    $v = purchasing_vendor($id);
    return $v['name'] ?? '-';
}

function purchasing_customer(?string $id): ?array {
    return $id ? db_find('customers', $id) : null;
}

/** Find a record that must exist and belong to the active company, else flash + redirect. */
function purchasing_require(string $coll, string $id, string $listView, string $label): array {
    $rec = $id !== '' ? db_find($coll, $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) {
        flash_error($label . ' not found');
        redirect(url($listView));
    }
    return $rec;
}

/** Record id from ?id= or the legacy STATE property name. */
function purchasing_id(string $legacyName): string {
    $id = get('id');
    return $id !== '' ? $id : get($legacyName);
}

/** Back-link target for detail pages (legacy STATE.detailBackView), defaulting to $default view. */
function purchasing_back_url(string $default): string {
    $b = get('detailBackView');
    if ($b !== '' && preg_match('/^[a-z]+$/', $b) && is_file(__DIR__ . '/../../pages/' . $b . '.php')) return url($b);
    return url($default);
}

function purchasing_po_badge(string $status): string {
    return ['received' => 'badge-green', 'partial' => 'badge-amber', 'sent' => 'badge-blue'][$status] ?? 'badge-stone';
}

/** "Download"-style header button linking to an export of the current list. */
function purchasing_export_buttons(): string {
    return '<a class="btn-soft" href="' . h(self_url(['export' => 'csv'], ['page'])) . '" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>'
         . '<a class="btn-soft" href="' . h(self_url(['export' => 'print'], ['page'])) . '" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>';
}

/** Small "back" arrow used on detail page headers. */
function purchasing_back_arrow(string $href): string {
    return '<a class="icon-btn" title="Back" style="margin-top:2px;text-decoration:none" href="' . h($href) . '" data-back><i class="fa-solid fa-arrow-left"></i></a>';
}

/** One label/value cell of the detail "row g-3" grids. */
function purchasing_field(string $label, string $valueHtml, string $col = 'col-sm-6'): string {
    return '<div class="' . h($col) . '"><div style="font-size:11.5px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:2px">'
         . h($label) . '</div>' . $valueHtml . '</div>';
}

function purchasing_pad(int $n, int $len = 2): string {
    return str_pad((string)$n, $len, '0', STR_PAD_LEFT);
}

/** Reads every file from a <input type="file" name="$field[]" multiple> upload into
 *  [{name,type,size,dataUrl,uploadDate}, ...], validating each against $maxBytes and
 *  $allowedExtToMime (extension => MIME) - same base64-dataUrl storage as every other upload in this
 *  app. Stops at the first bad file (one error message, like every other upload check here). Returns
 *  [files, error|null]; files is [] (no error) when the field was left empty. */
function purchasing_read_uploaded_files(string $field, int $maxBytes, array $allowedExtToMime, string $label = 'File'): array {
    $raw = $_FILES[$field] ?? null;
    if (!$raw || !isset($raw['name'])) return [[], null];
    $out = [];
    foreach ((array)$raw['name'] as $i => $name) {
        $error = (int)($raw['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error !== UPLOAD_ERR_OK) return [[], $label . ' "' . $name . '" could not be uploaded. Please try again.'];
        $size = (int)($raw['size'][$i] ?? 0);
        if ($size > $maxBytes) return [[], $label . ' "' . $name . '" must be at most ' . round($maxBytes / 1024 / 1024, 1) . ' MB.'];
        $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
        if (!isset($allowedExtToMime[$ext])) return [[], $label . ' "' . $name . '" must be a ' . implode('/', array_map('strtoupper', array_keys($allowedExtToMime))) . ' file.'];
        $content = @file_get_contents($raw['tmp_name'][$i] ?? '');
        if ($content === false) return [[], $label . ' "' . $name . '" could not be read. Please try again.'];
        $out[] = ['name' => (string)$name, 'type' => $allowedExtToMime[$ext], 'size' => $size,
            'dataUrl' => 'data:' . $allowedExtToMime[$ext] . ';base64,' . base64_encode($content), 'uploadDate' => today()];
    }
    return [$out, null];
}

/** Raw materials of a company in original (insertion) order, i.e. RM1, RM2 ... RM10. */
function purchasing_raw_materials(string $companyId): array {
    $rows = array_values(array_filter(db_all('rawMaterials'), fn($r) => ($r['companyId'] ?? null) === $companyId));
    usort($rows, fn($a, $b) => strnatcmp((string)$a['id'], (string)$b['id']));
    return $rows;
}

/** Number of purchase orders raised to a vendor (all companies, like legacy). */
function purchasing_po_count(string $vendorId): int {
    return count(db_where('purchaseOrders', 'vendorId', $vendorId));
}

/** Material supply yield percentage or null. */
function purchasing_yield(array $m): ?int {
    $s = (float)($m['suppliedQty'] ?? 0);
    return $s ? (int)round(((float)($m['finishedQty'] ?? 0)) / $s * 100) : null;
}

/**
 * A materialSupplies record's line items (multi-material shape): the stored `lineItems` array if present,
 * else a synthesized single-line array from the legacy flat material/unit/suppliedQty/cost fields, so any
 * entry saved before multi-material support existed behaves as an implicit 1-material entry everywhere.
 */
function ms_line_items(array $m): array {
    if (!empty($m['lineItems']) && is_array($m['lineItems'])) return array_values($m['lineItems']);
    if (($m['material'] ?? '') === '' && (float)($m['suppliedQty'] ?? 0) == 0) return [];
    return [[
        'material' => (string)($m['material'] ?? ''),
        'unit' => (string)($m['unit'] ?? 'Kg'),
        'qty' => (float)($m['suppliedQty'] ?? 0),
        'cost' => (float)($m['cost'] ?? 0),
    ]];
}

/** Sum of qty*cost across a materialSupplies record's line items; uses the stored `materialCost` when present. */
function ms_total_cost(array $m): float {
    if (isset($m['materialCost']) && is_numeric($m['materialCost'])) return round((float)$m['materialCost'], 2);
    $sum = 0.0;
    foreach (ms_line_items($m) as $l) $sum += (float)($l['qty'] ?? 0) * (float)($l['cost'] ?? 0);
    return round($sum, 2);
}

/**
 * Material Supply's own GRN flow (Receive Goods / Store Inventory / Raise Return), mirroring the
 * Purchase Order GRN flow's shape, but scoped to what it actually represents: a customer physically
 * handing over their own raw material for job-work, not a purchase from a vendor. Three deliberate
 * differences from the PO flow:
 *  - No GST/vendor-payable accounting is posted (there is no purchase here).
 *  - "Store Inventory" never touches rawMaterials' own stock balance or stockTransactions - this
 *    material is the customer's, not the company's, so it's tracked only within this GRN bookkeeping
 *    (receipt.stockAdded / grn.status), never mixed into the company's own stock numbers or reports.
 *  - "Raise Return" (material handed back to the customer) is a plain log, not a vendor debit note -
 *    there is no money owed to a customer the way there is to a vendor.
 */

/** Quantity already received (logged via Receive Goods) against one line of a Material Supply entry. */
function ms_line_received_qty(array $m, int $lineIndex): float {
    $sum = 0.0;
    foreach (($m['receipts'] ?? []) as $rc) {
        if ((int)($rc['lineIndex'] ?? -1) === $lineIndex) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/** Total received across every line of a Material Supply entry. */
function ms_received_qty(array $m): float {
    $sum = 0.0;
    foreach (($m['receipts'] ?? []) as $rc) $sum += (float)($rc['qty'] ?? 0);
    return round($sum, 3);
}

/** One line's own received receipts not yet marked "stocked" (moved into the stores area). */
function ms_line_unstocked_qty(array $m, int $lineIndex): float {
    $sum = 0.0;
    foreach (($m['receipts'] ?? []) as $rc) {
        if ((int)($rc['lineIndex'] ?? -1) === $lineIndex && empty($rc['stockAdded'])) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/** Sum of every line's own receipts not yet marked "stocked". */
function ms_unstocked_qty(array $m): float {
    $sum = 0.0;
    foreach (($m['receipts'] ?? []) as $rc) {
        if (empty($rc['stockAdded'])) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/** Quantity of one line already returned to the customer (sum of msReturns rows for it). */
function ms_line_returned_qty(string $msId, int $lineIndex): float {
    $sum = 0.0;
    foreach (db_where('msReturns', 'materialSupplyId', $msId) as $r) {
        if ((int)($r['lineIndex'] ?? -1) === $lineIndex) $sum += (float)($r['qty'] ?? 0);
    }
    return round($sum, 3);
}

/** This entry's aggregate status across all its lines - drives its status badge wherever it's shown. */
function ms_entry_status(array $m): string {
    $ordered = 0.0; $received = 0.0;
    foreach (ms_line_items($m) as $li => $l) {
        $ordered += (float)($l['qty'] ?? 0);
        $received += ms_line_received_qty($m, $li);
    }
    if ($ordered > 0 && $received >= $ordered) {
        // COMPLETED once every supplied Kg has both been received AND moved into stores (Store
        // Inventory) - RECEIVED while it's all been received but some is still sitting unstocked -
        // mirrors purchasing_po_live_status() (Purchase Orders' own Completed/Received split).
        return ms_unstocked_qty($m) <= 0.0001 ? 'completed' : 'received';
    }
    return $received > 0 ? 'partial' : 'pending';
}

/** This entry's badge class for its status (mirrors purchasing_po_badge() for Purchase Orders). */
function ms_badge(string $status): string {
    return ['completed' => 'badge-green', 'received' => 'badge-blue', 'partial' => 'badge-amber'][$status] ?? 'badge-stone';
}

/** Per-line Receive/Return/Store data for a Material Supply entry - shared by its list row and detail
 *  page, so the figures (and the "lines" JSON fed to the Receive Goods / Store Inventory / Raise Return
 *  modals) are never computed differently in two places. */
function ms_line_data(array $m): array {
    $data = [];
    foreach (ms_line_items($m) as $li => $l) {
        $lineQty = (float)($l['qty'] ?? 0);
        $received = ms_line_received_qty($m, $li);
        $lineUnstocked = ms_line_unstocked_qty($m, $li);
        $data[] = [
            'lineIndex' => $li, 'item' => (string)($l['material'] ?? ''), 'unit' => (string)($l['unit'] ?? 'Kg'),
            'qty' => $lineQty, 'received' => $received, 'pending' => max(0, round($lineQty - $received, 3)),
            'returnable' => $lineUnstocked, 'unstocked' => $lineUnstocked,
        ];
    }
    return $data;
}

/**
 * Records Receive Goods for a Material Supply entry, one line at a time. $quantities is
 * [lineIndex => qtyReceived] - lines not present, <= 0, or over that line's own remaining pending
 * (its supplied qty minus what's already been received against it) are capped/skipped, same rule as
 * the Purchase Order flow. Creates one GRN row per line actually received (source 'ms'), and appends
 * each receipt onto the Material Supply entry's own `receipts` history.
 */
function ms_receive_goods(string $msId, array $quantities, string $date = '', string $invoiceNo = '', string $remarks = '', string $receivedBy = ''): array {
    if ($date !== '' && ($e = validate_date($date, true, 'Receipt date'))) throw new InvalidArgumentException($e);
    $m = db_find('materialSupplies', $msId);
    if (!$m) throw new InvalidArgumentException("Material supply entry {$msId} not found.");
    $companyId = (string)($m['companyId'] ?? (current_company()['id'] ?? ''));
    $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
    $lines = ms_line_items($m);
    $newLines = [];
    $totalThisCall = 0.0;

    foreach ($lines as $idx => $line) {
        $qtyReceived = isset($quantities[$idx]) ? (float)$quantities[$idx] : 0.0;
        if ($qtyReceived <= 0) continue;
        $lineQty = (float)($line['qty'] ?? 0);
        $lineAlreadyReceived = ms_line_received_qty($m, $idx);
        $lineRemaining = max(0.0, round($lineQty - $lineAlreadyReceived, 3));
        $actualQty = min($qtyReceived, $lineRemaining);
        if ($actualQty <= 0) continue;

        $seq = count($receipts) + count($newLines) + 1;
        $newLines[] = [
            'id' => 'MSGRN-' . $m['id'] . '-' . $seq,
            'materialSupplyId' => $m['id'],
            'lineIndex' => $idx,
            'date' => $date ?: today(),
            'qty' => $actualQty,
            'item' => (string)($line['material'] ?? ''),
            'unit' => (string)($line['unit'] ?? 'Kg'),
            'invoiceNo' => trim($invoiceNo),
            'remarks' => trim($remarks),
            'receivedBy' => trim($receivedBy) ?: 'Stores',
            'createdAt' => date('Y-m-d H:i:s'),
            'stockAdded' => false,
        ];
        $totalThisCall = round($totalThisCall + $actualQty, 3);
    }

    if (!$newLines) {
        throw new InvalidArgumentException('Nothing to receive - enter a quantity for at least one item, within its own remaining pending amount.');
    }

    db_tx(function () use (&$m, $newLines, $receipts, $companyId) {
        foreach ($newLines as $nl) $receipts[] = $nl;
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);
        foreach ($newLines as $nl) {
            db_save('msGrn', [
                'id' => $nl['id'], 'companyId' => $companyId,
                'materialSupplyId' => $m['id'], 'soId' => $m['soId'] ?? '', 'lineIndex' => $nl['lineIndex'],
                'date' => $nl['date'], 'qty' => $nl['qty'], 'returnedQty' => 0, 'status' => 'pending_stock',
                'item' => $nl['item'], 'unit' => $nl['unit'], 'invoiceNo' => $nl['invoiceNo'], 'remarks' => $nl['remarks'],
                'receivedBy' => $nl['receivedBy'], 'createdAt' => $nl['createdAt'],
            ]);
        }
    });

    return ['ok' => true, 'receivedQty' => $totalThisCall];
}

/** "Store Inventory" for exactly one Material Supply GRN row (the GRN module's per-row action),
 *  instead of every unstocked receipt on the entry at once. Idempotent - throws if already stocked. */
function ms_grn_apply_received(string $grnId): array {
    $grn = db_find('msGrn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    if (($grn['status'] ?? '') === 'stocked') throw new RuntimeException('This GRN has already been stored to inventory.');
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new RuntimeException('Material supply entry not found for this GRN.');
    $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
    $idx = null;
    foreach ($receipts as $i => $rc) if (($rc['id'] ?? '') === $grnId) { $idx = $i; break; }
    if ($idx === null) throw new RuntimeException('Receipt line not found on the material supply entry for this GRN.');
    if (!empty($receipts[$idx]['stockAdded'])) throw new RuntimeException('This GRN has already been stored to inventory.');
    $qty = (float)($receipts[$idx]['qty'] ?? 0);
    if ($qty <= 0.0001) throw new RuntimeException('Nothing left to store for this GRN.');

    db_tx(function () use (&$m, $receipts, $idx, $grn, $qty) {
        $receipts[$idx]['stockAdded'] = true;
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);
        $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + $qty, 3);
        $grn['status'] = 'stocked';
        db_save('msGrn', $grn);
    });
    return ['ok' => true, 'qty' => $qty];
}

/** Stores exactly $qty of this Material Supply GRN row's own remaining qty into the stores area -
 *  unlike ms_grn_apply_received() (all-or-nothing, the full remaining qty at once), this allows a
 *  smaller amount so an inspection can split what it accepted into Returned / Stored without covering
 *  this GRN's entire remaining qty in one shot (mirrors purchasing_grn_store_partial() on the Purchase
 *  Order side). When $qty already covers everything left, behaves exactly like ms_grn_apply_received().
 *  Otherwise splits the stored portion into its own brand-new msGrn row (status 'stocked') - needed
 *  because inventory.php's own "Material Supply stock on hand" sums every msGrn row with status
 *  'stocked' by its own qty, so the split has to be its own row to be counted there. The original row's
 *  own 'qty' is NEVER touched by this (same as the Purchase Order side's own grn.qty) - its own running
 *  total lives in 'storedQtyTotal' instead, so the Received Qty column stays correct wherever this row
 *  is displayed. */
function ms_grn_store_partial(string $grnId, float $qty): array {
    if ($qty <= 0.0001) throw new InvalidArgumentException('Quantity must be greater than 0.');
    $grn = db_find('msGrn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    if (($grn['status'] ?? '') === 'stocked') throw new RuntimeException('This GRN has already been stored to inventory.');
    $available = round((float)($grn['qty'] ?? 0) - (float)($grn['returnedQty'] ?? 0) - (float)($grn['storedQtyTotal'] ?? 0), 3);
    if ($qty > $available + 0.0001) {
        throw new RuntimeException('Cannot store ' . purchasing_num($qty) . ' - only ' . purchasing_num(max(0.0, $available)) . ' is still available on this GRN.');
    }
    if ($qty >= $available - 0.0001) {
        return ms_grn_apply_received($grnId);
    }
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new RuntimeException('Material supply entry not found for this GRN.');

    db_tx(function () use (&$m, &$grn, $grnId, $qty) {
        $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
        foreach ($receipts as &$rc) {
            if (($rc['id'] ?? '') !== $grnId) continue;
            $rc['qty'] = round((float)($rc['qty'] ?? 0) - $qty, 3);
        }
        unset($rc);
        $storedId = $grnId . '-stored-' . (count($receipts) + 1);
        $receipts[] = [
            'id' => $storedId, 'materialSupplyId' => $m['id'], 'lineIndex' => (int)($grn['lineIndex'] ?? 0),
            'date' => today(), 'qty' => $qty, 'item' => $grn['item'] ?? '', 'unit' => $grn['unit'] ?? 'Kg',
            'invoiceNo' => $grn['invoiceNo'] ?? '', 'remarks' => $grn['remarks'] ?? '',
            'receivedBy' => $grn['receivedBy'] ?? '', 'createdAt' => date('Y-m-d H:i:s'), 'stockAdded' => true,
        ];
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);

        db_save('msGrn', [
            'id' => $storedId, 'companyId' => $grn['companyId'] ?? (current_company()['id'] ?? ''),
            'materialSupplyId' => $m['id'], 'soId' => $grn['soId'] ?? '', 'lineIndex' => (int)($grn['lineIndex'] ?? 0),
            'date' => today(), 'qty' => $qty, 'returnedQty' => 0, 'status' => 'stocked',
            'item' => $grn['item'] ?? '', 'unit' => $grn['unit'] ?? 'Kg', 'invoiceNo' => $grn['invoiceNo'] ?? '',
            'remarks' => $grn['remarks'] ?? '', 'receivedBy' => $grn['receivedBy'] ?? '', 'createdAt' => date('Y-m-d H:i:s'),
        ]);

        $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + $qty, 3);
        db_save('msGrn', $grn);
    });

    return ['ok' => true, 'qty' => $qty];
}

/** Sets exactly ONE Material Supply inspection entry's own contribution to a GRN's stored total - its
 *  own dedicated "$grnId-stored-$inspectionId" split msGrn row (and mirrored materialSupplies.receipts
 *  entry), created/updated/deleted as needed - to $newQty. Used by pages/msgrninspection.php for every
 *  save (new or edit) and for delete (newQty 0), instead of the whole GRN's combined total, so each
 *  saved inspection entry keeps its OWN separate row in the Stock Movements (IN/OUT) listing (one entry
 *  per actual inspection/batch, not merged into a single running total) and editing or deleting one
 *  entry only ever touches that entry's own row - every other inspection's own contribution to this same
 *  GRN is left completely untouched. Throws if $newQty would exceed what's actually still available
 *  (this entry's own prior contribution, if any, counted back in as still "available" to it). */
function ms_grn_store_for_inspection(string $grnId, string $inspectionId, float $newQty): void {
    if ($newQty < 0) throw new InvalidArgumentException('Stored Inventory Qty cannot be negative.');
    $grn = db_find('msGrn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new RuntimeException('Material supply entry not found for this GRN.');

    $splitId = $grnId . '-stored-' . $inspectionId;
    $existingSplit = db_find('msGrn', $splitId);
    $oldQty = $existingSplit ? round((float)($existingSplit['qty'] ?? 0), 3) : 0.0;
    $delta = round($newQty - $oldQty, 3);
    if (abs($delta) < 0.0005) return;

    $pendingAvailable = round((float)($grn['qty'] ?? 0) - (float)($grn['returnedQty'] ?? 0) - (float)($grn['storedQtyTotal'] ?? 0) + $oldQty, 3);
    if ($newQty > $pendingAvailable + 0.0001) {
        throw new RuntimeException('Cannot store ' . purchasing_num($newQty) . ' - only ' . purchasing_num(max(0.0, $pendingAvailable)) . ' is available on this GRN.');
    }

    db_tx(function () use (&$m, $grnId, $splitId, $inspectionId, $newQty, $delta, $grn) {
        $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
        // The original (pending) receipt's own remaining qty moves opposite to this split - storing more
        // shrinks it, storing less (or deleting this split) grows it back.
        foreach ($receipts as &$rc) {
            if (($rc['id'] ?? '') === $grnId) { $rc['qty'] = round((float)($rc['qty'] ?? 0) - $delta, 3); break; }
        }
        unset($rc);
        $receipts = array_values(array_filter($receipts, fn($rc) => (string)($rc['id'] ?? '') !== $splitId));
        if ($newQty > 0.0001) {
            $receipts[] = [
                'id' => $splitId, 'materialSupplyId' => $m['id'], 'lineIndex' => (int)($grn['lineIndex'] ?? 0),
                'date' => $grn['date'] ?? today(), 'qty' => $newQty, 'item' => $grn['item'] ?? '',
                'unit' => $grn['unit'] ?? 'Kg', 'invoiceNo' => $grn['invoiceNo'] ?? '', 'remarks' => $grn['remarks'] ?? '',
                'receivedBy' => $grn['receivedBy'] ?? '', 'createdAt' => date('Y-m-d H:i:s'), 'stockAdded' => true,
                'inspectionId' => $inspectionId,
            ];
        }
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);

        if ($newQty > 0.0001) {
            db_save('msGrn', [
                'id' => $splitId, 'companyId' => $grn['companyId'] ?? (current_company()['id'] ?? ''),
                'materialSupplyId' => $m['id'], 'soId' => $grn['soId'] ?? '', 'lineIndex' => (int)($grn['lineIndex'] ?? 0),
                'date' => today(), 'qty' => $newQty, 'returnedQty' => 0, 'status' => 'stocked',
                'item' => $grn['item'] ?? '', 'unit' => $grn['unit'] ?? 'Kg', 'invoiceNo' => $grn['invoiceNo'] ?? '',
                'remarks' => $grn['remarks'] ?? '', 'receivedBy' => $grn['receivedBy'] ?? '', 'createdAt' => date('Y-m-d H:i:s'),
                'inspectionId' => $inspectionId,
            ]);
        } else {
            db_delete('msGrn', $splitId);
        }

        $grnFresh = db_find('msGrn', $grnId);
        if ($grnFresh) {
            $grnFresh['storedQtyTotal'] = max(0.0, round((float)($grnFresh['storedQtyTotal'] ?? 0) + $delta, 3));
            $stillPending = round((float)($grnFresh['qty'] ?? 0) - (float)($grnFresh['returnedQty'] ?? 0) - $grnFresh['storedQtyTotal'], 3);
            $grnFresh['status'] = ($stillPending <= 0.0001 && $grnFresh['storedQtyTotal'] > 0.0001) ? 'stocked' : 'pending_stock';
            db_save('msGrn', $grnFresh);
        }
    });
}

/** Fully undoes and deletes a Material Supply return (ms_grn_deduct()'s own msReturns row): adds the
 *  returned qty back onto its original receipt entry (recreating it if ms_grn_deduct() had dropped it
 *  entirely for hitting 0) and lowers the GRN's own returnedQty back down to match - mirrors
 *  purchasing_return_delete() on the Purchase Order side, simplified for Material Supply's own return
 *  model (no debit note, no company stock to restore - a customer-supplied material return never touches
 *  rawMaterials). Used both when "Raise Return" is unticked while editing an inspection entry that
 *  previously had one, and when that entry itself is deleted (pages/msgrninspection.php's
 *  delete_inspection action). No-op if $returnId is blank or the return no longer exists. Caller wraps
 *  in db_tx(). */
function ms_return_delete(string $returnId): void {
    if ($returnId === '') return;
    $r = db_find('msReturns', $returnId);
    if (!$r) return;
    $grnId = (string)($r['grnId'] ?? '');
    $qty = round((float)($r['qty'] ?? 0), 3);
    $grn = $grnId !== '' ? db_find('msGrn', $grnId) : null;
    if ($grn && $qty > 0.0001) {
        $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
        if ($m) {
            $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
            $found = false;
            foreach ($receipts as &$rc) {
                if (($rc['id'] ?? '') === $grnId) { $rc['qty'] = round((float)($rc['qty'] ?? 0) + $qty, 3); $found = true; break; }
            }
            unset($rc);
            if (!$found) {
                // ms_grn_deduct() dropped this receipt entirely when it hit 0 - recreate it from the
                // GRN row's own fields, same shape ms_grn_store_partial()'s own split rows use.
                $receipts[] = [
                    'id' => $grnId, 'materialSupplyId' => $m['id'], 'lineIndex' => (int)($grn['lineIndex'] ?? 0),
                    'date' => $grn['date'] ?? today(), 'qty' => $qty, 'item' => $grn['item'] ?? '',
                    'unit' => $grn['unit'] ?? 'Kg', 'invoiceNo' => $grn['invoiceNo'] ?? '', 'remarks' => $grn['remarks'] ?? '',
                    'receivedBy' => $grn['receivedBy'] ?? '', 'createdAt' => $grn['createdAt'] ?? date('Y-m-d H:i:s'),
                ];
            }
            $m['receipts'] = $receipts;
            db_save('materialSupplies', $m);
        }
        $grn['returnedQty'] = max(0.0, round((float)($grn['returnedQty'] ?? 0) - $qty, 3));
        db_save('msGrn', $grn);
    }
    db_delete('msReturns', $returnId);
}

/** Edits an existing Material Supply return IN PLACE (same `msReturns` row id) - used only by the
 *  Inspection page's "Edit" flow, where changing the Returned Qty/Reason is meant to update the SAME
 *  return it originally raised rather than leave the old one standing and raise a new one. Internally:
 *  fully reverses the return's old effect (ms_return_delete()), then re-applies the new qty exactly as
 *  raising a fresh return would (ms_grn_deduct()), forcing it to keep the SAME id so callers (and the
 *  inspection's own stored returnId) never have to track a changing id across edits. Mirrors
 *  purchasing_grn_return_edit(). Caller wraps in db_tx(). */
function ms_grn_return_edit(string $returnId, float $newQty, string $newReason): void {
    if ($newQty <= 0.0001) throw new InvalidArgumentException('Qty Returned must be greater than 0.');
    $r = db_find('msReturns', $returnId);
    if (!$r) throw new InvalidArgumentException('Return not found.');
    $grnId = (string)($r['grnId'] ?? '');
    $date = (string)($r['date'] ?? '');
    ms_return_delete($returnId);
    ms_grn_deduct($grnId, $newQty, $newReason, $date, $returnId);
}

/** Edits a single Material Supply GRN row - date, qty, invoice no. and remarks only. Qty is capped at
 *  this line's own remaining pending (its supplied qty minus every other receipt already logged
 *  against it), same rule as Receive Goods itself. Never touches stock - Material Supply stock is never
 *  mixed into rawMaterials' own stock balance, see the note above ms_line_received_qty(). */
function ms_grn_edit(string $grnId, string $date, string $qty, string $invoiceNo, string $remarks): array {
    $grn = db_find('msGrn', $grnId);
    if (!$grn || ($grn['companyId'] ?? '') !== (current_company()['id'] ?? '')) {
        throw new InvalidArgumentException('GRN record not found.');
    }
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new InvalidArgumentException('Linked material supply entry not found.');
    $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
    $idx = null;
    foreach ($receipts as $i => $rc) if (($rc['id'] ?? '') === $grnId) { $idx = $i; break; }
    if ($idx === null) throw new InvalidArgumentException('This GRN\'s receipt record could not be found on its material supply entry.');
    if (!is_numeric($qty) || (float)$qty <= 0) throw new InvalidArgumentException('Received quantity must be greater than 0.');
    if ($date !== '' && ($e = validate_date($date, false, 'Received date'))) throw new InvalidArgumentException($e);
    $lineIndex = (int)($grn['lineIndex'] ?? 0);
    $lines = ms_line_items($m);
    $lineQty = (float)($lines[$lineIndex]['qty'] ?? 0);
    $otherReceived = 0.0;
    foreach ($receipts as $i => $rc) {
        if ($i !== $idx && (int)($rc['lineIndex'] ?? -1) === $lineIndex) $otherReceived += (float)($rc['qty'] ?? 0);
    }
    $maxQty = max(0.0, round($lineQty - $otherReceived, 3));
    $newQty = min((float)$qty, $maxQty);
    if ($newQty <= 0) throw new InvalidArgumentException('Nothing left to receive against this item - it is already fully received by other entries.');

    $newDate = $date !== '' ? $date : (string)($grn['date'] ?? today());
    $invoiceNo = trim($invoiceNo);
    $remarks = trim($remarks);

    db_tx(function () use (&$m, $receipts, $idx, $newDate, $newQty, $invoiceNo, $remarks, &$grn) {
        $receipts[$idx]['date'] = $newDate;
        $receipts[$idx]['qty'] = $newQty;
        $receipts[$idx]['invoiceNo'] = $invoiceNo;
        $receipts[$idx]['remarks'] = $remarks;
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);

        $grn['date'] = $newDate;
        $grn['qty'] = $newQty;
        $grn['invoiceNo'] = $invoiceNo;
        $grn['remarks'] = $remarks;
        db_save('msGrn', $grn);
    });

    return ['qty' => $newQty, 'maxQty' => $maxQty];
}

/** Deletes one Material Supply GRN row (and its own materialSupplies.receipts entry) - mirrors
 *  purchasing_grn_delete() on the Purchase Order side, but "Store Inventory" here never touches
 *  rawMaterials' own stock balance (see the note above ms_line_received_qty()), so unlike the PO side
 *  there's no stock/stockTransactions reversal to do even for an already-stocked row - just the receipt
 *  + GRN row themselves, and any inspections raised against it. */
function ms_grn_delete(string $grnId): array {
    $grn = db_find('msGrn', $grnId);
    if (!$grn || ($grn['companyId'] ?? '') !== (current_company()['id'] ?? '')) {
        throw new InvalidArgumentException('GRN record not found.');
    }
    if (db_where('msReturns', 'grnId', $grnId)) {
        throw new RuntimeException('This GRN has a Return raised against it - remove that first.');
    }
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new InvalidArgumentException('Linked material supply entry not found.');
    $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
    $idx = null;
    foreach ($receipts as $i => $rc) if (($rc['id'] ?? '') === $grnId) { $idx = $i; break; }
    if ($idx === null) throw new InvalidArgumentException('This GRN\'s receipt record could not be found on its material supply entry.');
    $qty = (float)($receipts[$idx]['qty'] ?? 0);

    db_tx(function () use (&$m, $receipts, $idx, $grn) {
        array_splice($receipts, $idx, 1);
        $m['receipts'] = $receipts;
        db_save('materialSupplies', $m);
        db_delete('msGrn', $grn['id']);
        // No DB-level FK cascade from inspections.grnId any more (it can point at either `grn` or
        // `msGrn` depending on each row's own `source`) - clean up explicitly instead.
        foreach (db_where('inspections', 'grnId', $grn['id']) as $insp) db_delete('inspections', $insp['id']);
    });

    return ['materialSupplyId' => $m['id'], 'qty' => $qty];
}

/**
 * Logs $qty of one specific Material Supply GRN row being handed back to the customer - a plain audit
 * record (qty, reason, date), not a debit note, since no money is owed to a customer the way it is to
 * a vendor. Capped at that GRN row's own remaining (not-yet-stocked, not-yet-returned) qty: once stored
 * to inventory it's been accepted and is no longer offered here for a return. Unlike the old
 * line-wide ms_raise_return() (oldest-first across every unstocked receipt of a line), this targets
 * exactly the GRN row the Inspection screen (pages/msgrninspection.php) is working against - mirrors
 * purchasing_grn_deduct() for the Purchase Order flow.
 *
 * Shrinks this GRN row's own qty (and its mirrored receipt on the Material Supply entry) in place,
 * same as the line-wide version did - so everything derived from it (ms_line_received_qty(),
 * ms_entry_status(), the GRN row's own "Recv: X" figure) updates automatically. Returns the new
 * msReturns row's id.
 */
function ms_grn_deduct(string $grnId, float $qty, string $reason = '', string $date = '', string $forceId = ''): string {
    if ($qty <= 0.0001) throw new InvalidArgumentException('Quantity must be greater than 0.');
    if ($date !== '' && ($e = validate_date($date, true, 'Return date'))) throw new InvalidArgumentException($e);
    $grn = db_find('msGrn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    if (($grn['status'] ?? '') === 'stocked') throw new RuntimeException('This GRN has already been stored to inventory.');
    // This GRN row's own 'qty' is always its full original received amount, never mutated here or by
    // ms_grn_store_partial() - same as the Purchase Order side's own grn.qty - so every "remaining"
    // figure (here, and wherever this row is displayed) comes from qty minus what's already been
    // returned/stored instead, and the Received Qty column never drifts away from what was truly received.
    $remaining = round((float)($grn['qty'] ?? 0) - (float)($grn['returnedQty'] ?? 0) - (float)($grn['storedQtyTotal'] ?? 0), 3);
    if ($qty > $remaining + 0.0001) {
        throw new RuntimeException('Returned quantity (' . purchasing_num($qty) . ') cannot exceed the available quantity on GRN ' . $grnId . ' (' . purchasing_num(max(0.0, $remaining)) . ').');
    }
    $m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
    if (!$m) throw new RuntimeException('Material supply entry not found for this GRN.');
    $lineIndex = (int)($grn['lineIndex'] ?? 0);
    $lines = ms_line_items($m);
    $co = current_company();
    $id = $forceId !== '' ? $forceId : uid('MSR');

    db_tx(function () use (&$m, &$grn, $grnId, $qty) {
        $receipts = is_array($m['receipts'] ?? null) ? $m['receipts'] : [];
        foreach ($receipts as &$rc) {
            if (($rc['id'] ?? '') !== $grnId) continue;
            $rc['qty'] = round((float)($rc['qty'] ?? 0) - $qty, 3);
        }
        unset($rc);
        // Drop a fully-exhausted receipt, same as the Purchase Order flow, so it doesn't clutter the
        // receipt history as a 0-qty row.
        $m['receipts'] = array_values(array_filter($receipts, fn($r) => !empty($r['stockAdded']) || (float)($r['qty'] ?? 0) > 0.0001));
        db_save('materialSupplies', $m);

        $grn['returnedQty'] = round((float)($grn['returnedQty'] ?? 0) + $qty, 3);
        db_save('msGrn', $grn);
    });

    db_save('msReturns', [
        'id' => $id, 'companyId' => $m['companyId'] ?? ($co['id'] ?? ''),
        'materialSupplyId' => $m['id'], 'soId' => $m['soId'] ?? '', 'lineIndex' => $lineIndex, 'grnId' => $grnId,
        'item' => (string)($lines[$lineIndex]['material'] ?? ''), 'unit' => (string)($lines[$lineIndex]['unit'] ?? 'Kg'),
        'qty' => round($qty, 3), 'reason' => trim($reason), 'date' => $date ?: today(),
    ]);
    return $id;
}

/** Deletes every GRN and Return record linked to a Material Supply entry - called before deleting the
 *  entry itself, since nothing here ever touched real stock/accounting, there's nothing to reverse,
 *  only these mirror records to clean up so they don't become orphaned. */
function ms_delete_linked_records(string $msId): void {
    foreach (db_where('msGrn', 'materialSupplyId', $msId) as $g) {
        foreach (db_where('inspections', 'grnId', $g['id']) as $insp) db_delete('inspections', $insp['id']);
        db_delete('msGrn', $g['id']);
    }
    foreach (db_where('msReturns', 'materialSupplyId', $msId) as $r) db_delete('msReturns', $r['id']);
}

/** Plain number as JS would print it (no trailing .0). */
function purchasing_num($n): string {
    if ($n === null || $n === '') return '';
    return is_numeric($n) ? (string)($n + 0) : (string)$n;
}

/** url() that drops empty parameters (e.g. an unset detailBackView). */
function purchasing_url(string $view, array $params = []): string {
    return url($view, array_filter($params, fn($v) => $v !== '' && $v !== null));
}

/** True when $s is empty or a real YYYY-MM-DD date. */
function purchasing_date_ok(string $s): bool {
    if ($s === '') return true;
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s && (int)$d->format('Y') >= 1900 && (int)$d->format('Y') <= 2100;
}

/**
 * Validate a numeric form value. Returns an error message or null.
 * $raw is the posted string; empty is allowed only when $required is false.
 */
function purchasing_num_error(string $raw, string $label, float $min = 0, float $max = 9999999999, bool $required = true, bool $minExclusive = false): ?string {
    $raw = trim($raw);
    if ($raw === '') return $required ? $label . ' is required' : null;
    if (!is_numeric($raw) || !is_finite((float)$raw)) return $label . ' must be a number';
    $n = (float)$raw;
    if ($n < $min || ($minExclusive && $n <= $min)) return $label . ($minExclusive ? ' must be greater than ' : ' cannot be less than ') . purchasing_num($min);
    if ($n > $max) return $label . ' is too large (max ' . number_format($max, 0, '.', '') . ')';
    return null;
}

/** Error when $s is longer than $max characters. */
function purchasing_len_error(string $s, string $label, int $max): ?string {
    return mb_strlen($s) > $max ? $label . ' is too long (max ' . $max . ' characters)' : null;
}

/** First non-null error of a list, or null. */
function purchasing_first_error(array $errors): ?string {
    foreach ($errors as $e) if ($e !== null) return $e;
    return null;
}

/** Material IDs in a vendor's "Item / Material Supply List", in the order they were added. */
function purchasing_vendor_material_ids(string $vendorId): array {
    if ($vendorId === '') return [];
    $rows = db_where('vendorMaterials', 'vendorId', $vendorId);
    usort($rows, fn($a, $b) => strnatcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
    return array_values(array_unique(array_map(fn($r) => (string)$r['materialId'], $rows)));
}

/** This vendor's supply-list lines in the order they were added: [{materialId, qty, rate, gstPct}]. */
function purchasing_vendor_material_lines(string $vendorId): array {
    if ($vendorId === '') return [];
    $rows = db_where('vendorMaterials', 'vendorId', $vendorId);
    usort($rows, fn($a, $b) => strnatcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
    $seen = [];
    $lines = [];
    foreach ($rows as $r) {
        $mid = (string)$r['materialId'];
        if (isset($seen[$mid])) continue;
        $seen[$mid] = true;
        $lines[] = ['materialId' => $mid, 'qty' => (float)($r['qty'] ?? 0), 'rate' => (float)($r['rate'] ?? 0), 'gstPct' => (float)($r['gstPct'] ?? 0)];
    }
    return $lines;
}

/** Replaces a vendor's entire supply list with exactly $lines (deduplicated by materialId), each
 *  [{materialId, qty, rate, gstPct}]; used by the Vendor form. Qty/rate/GST% here are a per-vendor
 *  reference entered on the vendor's own form (not tied to any purchase order). */
function purchasing_save_vendor_materials(string $companyId, string $vendorId, array $lines): void {
    $seen = [];
    $clean = [];
    foreach ($lines as $l) {
        $mid = (string)($l['materialId'] ?? '');
        if ($mid === '' || isset($seen[$mid])) continue;
        $seen[$mid] = true;
        $clean[$mid] = ['qty' => (float)($l['qty'] ?? 0), 'rate' => (float)($l['rate'] ?? 0), 'gstPct' => (float)($l['gstPct'] ?? 0)];
    }
    $existing = db_where('vendorMaterials', 'vendorId', $vendorId);
    foreach ($existing as $row) {
        $mid = (string)$row['materialId'];
        if (!isset($clean[$mid])) { db_delete('vendorMaterials', $row['id']); continue; }
        $row['qty'] = $clean[$mid]['qty']; $row['rate'] = $clean[$mid]['rate']; $row['gstPct'] = $clean[$mid]['gstPct'];
        db_save('vendorMaterials', $row);
        unset($clean[$mid]);
    }
    foreach ($clean as $mid => $vals) {
        db_save('vendorMaterials', ['id' => uid('VM'), 'companyId' => $companyId, 'vendorId' => $vendorId, 'materialId' => $mid, 'qty' => $vals['qty'], 'rate' => $vals['rate'], 'gstPct' => $vals['gstPct'], 'createdDate' => today()]);
    }
}

/** Auto-fetches one material into a vendor's Item / Material Supply List if it isn't already there
 *  (every material used on a saved Purchase Order is linked back to its vendor this way). If already
 *  linked but still carrying a placeholder (zero) rate/GST%/qty - e.g. a material quick-added straight
 *  from the PO's item dropdown, before any rate was typed - backfills just those still-zero fields from
 *  this call's values; never overwrites a real, non-zero value the vendor's own form or an earlier PO
 *  already set. */
function purchasing_link_vendor_material(string $companyId, string $vendorId, string $materialId, float $qty = 0, float $rate = 0, float $gstPct = 0): void {
    if ($vendorId === '' || $materialId === '') return;
    foreach (db_where('vendorMaterials', 'vendorId', $vendorId) as $row) {
        if ((string)$row['materialId'] !== $materialId) continue;
        $fill = [];
        if ((float)($row['rate'] ?? 0) <= 0 && $rate > 0) $fill['rate'] = $rate;
        if ((float)($row['gstPct'] ?? 0) <= 0 && $gstPct > 0) $fill['gstPct'] = $gstPct;
        if ((float)($row['qty'] ?? 0) <= 0 && $qty > 0) $fill['qty'] = $qty;
        if ($fill) db_save('vendorMaterials', array_merge($row, $fill));
        return;
    }
    db_save('vendorMaterials', ['id' => uid('VM'), 'companyId' => $companyId, 'vendorId' => $vendorId, 'materialId' => $materialId, 'qty' => $qty, 'rate' => $rate, 'gstPct' => $gstPct, 'createdDate' => today()]);
}

/** Vendor that exists and belongs to the active company, else null. */
function purchasing_company_vendor(string $id): ?array {
    $v = $id !== '' ? db_find('vendors', $id) : null;
    return ($v && ($v['companyId'] ?? null) === (current_company()['id'] ?? '')) ? $v : null;
}

/** Customer that exists and belongs to the active company, else null. */
function purchasing_company_customer(string $id): ?array {
    $c = $id !== '' ? db_find('customers', $id) : null;
    return ($c && ($c['companyId'] ?? null) === (current_company()['id'] ?? '')) ? $c : null;
}

function purchasing_company_sale_order(string $id): ?array {
    $s = $id !== '' ? db_find('saleOrders', $id) : null;
    return ($s && ($s['companyId'] ?? null) === (current_company()['id'] ?? '')) ? $s : null;
}

/** Raw material that exists and belongs to the active company, else null. */
function purchasing_company_material(string $id): ?array {
    $m = $id !== '' ? db_find('rawMaterials', $id) : null;
    return ($m && ($m['companyId'] ?? null) === (current_company()['id'] ?? '')) ? $m : null;
}

/** Adjusts a raw material's on-hand stock by $delta (positive or negative). Caller wraps in db_tx(). */
function purchasing_adjust_stock(string $materialId, float $delta): void {
    $m = db_find('rawMaterials', $materialId);
    if (!$m) return;
    $m['currentStock'] = round((float)($m['currentStock'] ?? 0) + $delta, 2);
    db_save('rawMaterials', $m);
}

/**
 * Robust Raw Material matching:
 * 1. Explicit rawMaterialId check
 * 2. Exact name match (case-insensitive)
 * 3. Exact match against any comma-separated token in $item
 * 4. Substring containment match
 * 5. First-word prefix match
 * 6. Optional auto-provisioning if $autoProvision is true and goods are being received
 */
function purchasing_match_raw_material(string $companyId, string $item, ?string $rawMaterialId = null, bool $autoProvision = false): ?array {
    $materials = purchasing_raw_materials($companyId);
    if ($rawMaterialId !== null && $rawMaterialId !== '') {
        foreach ($materials as $rm) {
            if (($rm['id'] ?? '') === $rawMaterialId) return $rm;
        }
        $direct = db_find('rawMaterials', $rawMaterialId);
        if ($direct && ($direct['companyId'] ?? '') === $companyId) return $direct;
    }

    $trimmedItem = trim($item);
    if ($trimmedItem === '') return null;
    $lowerItem = strtolower($trimmedItem);

    // Exact match
    foreach ($materials as $rm) {
        if (strtolower(trim((string)($rm['name'] ?? ''))) === $lowerItem) return $rm;
    }

    // Check comma-separated tokens
    $tokens = array_filter(array_map('trim', explode(',', $trimmedItem)), fn($t) => $t !== '');
    foreach ($tokens as $token) {
        $lt = strtolower($token);
        foreach ($materials as $rm) {
            $rn = strtolower(trim((string)($rm['name'] ?? '')));
            if ($rn === $lt) return $rm;
        }
    }

    // Substring containment
    foreach ($materials as $rm) {
        $rn = strtolower(trim((string)($rm['name'] ?? '')));
        if ($rn !== '' && (str_contains($lowerItem, $rn) || str_contains($rn, $lowerItem))) return $rm;
    }

    // First word match
    $firstWord = strtolower(explode(' ', $trimmedItem)[0] ?? '');
    if ($firstWord !== '' && strlen($firstWord) >= 2) {
        foreach ($materials as $rm) {
            $rn = strtolower(trim((string)($rm['name'] ?? '')));
            if (str_contains($rn, $firstWord)) return $rm;
        }
    }

    // Auto-provision if requested
    if ($autoProvision && $trimmedItem !== '') {
        $primaryName = $tokens[0] ?? $trimmedItem;
        $newRm = [
            'id' => uid('RM'),
            'companyId' => $companyId,
            'name' => $primaryName,
            'unit' => 'Kg',
            'currentStock' => 0.0,
            'reorderLevel' => 0.0,
            'highStockLevel' => null,
            'dailyAvg' => 0.0,
        ];
        db_save('rawMaterials', $newRm);
        return $newRm;
    }

    return null;
}

/** Total quantity received for a purchase order so far. */
function purchasing_po_received_qty(array $po): float {
    if (isset($po['receivedQty']) && is_numeric($po['receivedQty'])) {
        return round((float)$po['receivedQty'], 3);
    }
    // Backward-compatibility: if receipts array exists, sum receipts
    if (!empty($po['receipts']) && is_array($po['receipts'])) {
        $sum = 0.0;
        foreach ($po['receipts'] as $rc) $sum += (float)($rc['qty'] ?? 0);
        return round($sum, 3);
    }
    // If status is received, default to ordered qty
    if (($po['status'] ?? '') === 'received') {
        return round((float)($po['qty'] ?? 0), 3);
    }
    return 0.0;
}

/** Remaining pending quantity for a purchase order. */
function purchasing_po_pending_qty(array $po): float {
    $ordered = (float)($po['qty'] ?? 0);
    $received = purchasing_po_received_qty($po);
    return max(0.0, round($ordered - $received, 3));
}

/**
 * A purchase order's true subtotal/CGST/SGST/grand total, computed from each LINE's own qty, rate and
 * GST% - never by reapplying the PO's stored blended cgstRate/sgstRate (an average across lines,
 * already rounded for display) to the whole subtotal. Re-applying a rounded blended rate to the full
 * subtotal double-rounds and can land a paisa or two off the true total (e.g. a PO with lines at 5%,
 * 12% and 5% GST blends to a rate like 3.6053%, and 19000 * 3.6053% rounds to 685.01 - one paisa over
 * the true 685.00 you get by summing each line's own correctly-rounded GST). Every PO total shown
 * anywhere (detail page, Receipt voucher, downloadable PDF) must go through this function so they can
 * never drift apart from each other or from the Line Items table's own per-line figures.
 */
function purchasing_po_tax_totals(array $po): array {
    $subtotal = 0.0; $cgstAmount = 0.0; $sgstAmount = 0.0;
    foreach (purchasing_po_lines($po) as $line) {
        $lineAmount = round((float)($line['qty'] ?? 0) * (float)($line['rate'] ?? 0), 2);
        $halfGst = (float)($line['gstPct'] ?? 0) / 2;
        $subtotal += $lineAmount;
        $cgstAmount += round($lineAmount * $halfGst / 100, 2);
        $sgstAmount += round($lineAmount * $halfGst / 100, 2);
    }
    $subtotal = round($subtotal, 2);
    $cgstAmount = round($cgstAmount, 2);
    $sgstAmount = round($sgstAmount, 2);
    return [
        'subtotal' => $subtotal,
        'cgstAmount' => $cgstAmount,
        'sgstAmount' => $sgstAmount,
        'gstAmount' => round($cgstAmount + $sgstAmount, 2),
        'grandTotal' => round($subtotal + $cgstAmount + $sgstAmount, 2),
    ];
}

/** A purchase order's [goods amount, GST amount, total] - see purchasing_po_tax_totals(). */
function purchasing_po_amounts(array $po): array {
    $t = purchasing_po_tax_totals($po);
    return [$t['subtotal'], $t['gstAmount'], $t['grandTotal']];
}

/** This PO's own unpaid balance - Grand Total minus whatever Advance Amount was paid at order time.
 *  Feeds directly into the vendor's own `outstanding` balance (see
 *  purchasing_po_sync_vendor_outstanding()) - the same balance Vendor Payments pays down
 *  (api/vendorpayments.php), so a vendor with an unpaid PO balance shows up there to be paid off. */
function purchasing_po_balance(array $po): float {
    $grandTotal = purchasing_po_tax_totals($po)['grandTotal'];
    $advance = (float)($po['advanceAmount'] ?? 0);
    return max(0.0, billing_money($grandTotal - $advance));
}

/** Keeps a vendor's own `outstanding` balance in sync with one Purchase Order's own unpaid balance
 *  (purchasing_po_balance()), called from api/purchaseorders.php on create/edit/delete so the PO's own
 *  contribution to what's owed never drifts out of sync - Vendor Payments then always reflects the true
 *  combined total: Opening Balance + every PO's own unpaid balance.
 *  $oldVendorId/$oldBalance is this same PO as it stood BEFORE this change (empty vendor id + 0 balance
 *  for a brand-new PO); $newVendorId/$newBalance is empty vendor id + 0 balance when the PO is being
 *  deleted outright. A changed vendor (editing a PO onto a different vendor) is handled by moving the
 *  balance off the old vendor and onto the new one, never left double-counted on both. */
function purchasing_po_sync_vendor_outstanding(string $oldVendorId, float $oldBalance, string $newVendorId, float $newBalance): void {
    if ($oldVendorId === $newVendorId) {
        if (abs($newBalance - $oldBalance) < 0.005 || $newVendorId === '') return;
        $vendor = db_find('vendors', $newVendorId);
        if (!$vendor) return;
        $vendor['outstanding'] = max(0.0, billing_money(($vendor['outstanding'] ?? 0) + ($newBalance - $oldBalance)));
        db_save('vendors', $vendor);
        return;
    }
    if ($oldVendorId !== '' && $oldBalance > 0.005) {
        $ov = db_find('vendors', $oldVendorId);
        if ($ov) {
            $ov['outstanding'] = max(0.0, billing_money(($ov['outstanding'] ?? 0) - $oldBalance));
            db_save('vendors', $ov);
        }
    }
    if ($newVendorId !== '' && $newBalance > 0.005) {
        $nv = db_find('vendors', $newVendorId);
        if ($nv) {
            $nv['outstanding'] = billing_money(($nv['outstanding'] ?? 0) + $newBalance);
            db_save('vendors', $nv);
        }
    }
}

/** This PO's line items, normalized - a legacy PO saved before per-line items existed (flat item/qty/
 *  rate/rawMaterialId) is returned as a single-entry list so every caller can treat all POs uniformly. */
function purchasing_po_lines(array $po): array {
    if (!empty($po['lineItems']) && is_array($po['lineItems'])) return array_values($po['lineItems']);
    return [[
        'item' => (string)($po['item'] ?? ''),
        'qty' => (float)($po['qty'] ?? 0),
        'rate' => (float)($po['rate'] ?? 0),
        'materialId' => $po['rawMaterialId'] ?? null,
        'gstPct' => (float)($po['cgstRate'] ?? 0) + (float)($po['sgstRate'] ?? 0),
    ]];
}

/** This PO's own single unit, when every line item on it shares the same one - used to label a summed
 *  total (e.g. "Received Quantity: X Kg") across the whole PO. Returns '' for a mixed-unit PO (e.g. Kg
 *  + Meter together), since a single combined total can't honestly carry just one of those units. */
function purchasing_po_unit(array $po): string {
    $units = [];
    foreach (purchasing_po_lines($po) as $line) {
        $m = purchasing_company_material((string)($line['materialId'] ?? ''));
        $units[(string)($m['unit'] ?? 'Kg')] = true;
    }
    return count($units) === 1 ? array_key_first($units) : '';
}

/** Live-derived status (never trusts the separately-cached $po['status'] field, which various
 *  receive/store/return actions don't always keep perfectly in sync - see purchasing_po_received_qty()):
 *  COMPLETED once every ordered qty has both been received from the vendor AND moved into inventory,
 *  RECEIVED once it's all been received but some is still sitting unstocked, PARTIAL while only some
 *  has been received at all, else whatever's on file (sent, or closed once a Debit closes the PO out).
 *  Shared by pages/purchaseorders.php and api/purchaseorders.php so both compute identically. */
function purchasing_po_live_status(array $po): string {
    if (($po['status'] ?? '') === 'closed') return 'closed';
    $ordered = (float)($po['qty'] ?? 0);
    $received = purchasing_po_received_qty($po);
    $pending = max(0, $ordered - $received);
    $unstocked = purchasing_po_unstocked_qty($po);
    if ($pending <= 0.0001 && $received > 0) return $unstocked <= 0.0001 ? 'completed' : 'received';
    if ($received > 0) return 'partial';
    return (string)($po['status'] ?? 'sent');
}

/** Quantity already received against one specific line item's material on this PO (sum of its own
 *  receipts only) - used to cap/display each line independently instead of one blended PO-wide total. */
function purchasing_po_line_received_qty(array $po, string $materialId): float {
    if ($materialId === '') return 0.0;
    $sum = 0.0;
    foreach (($po['receipts'] ?? []) as $rc) {
        if ((string)($rc['rawMaterialId'] ?? '') === $materialId) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/** Sum of one line item's own receipts (by material) that haven't been pushed into Inventory/Stock
 *  yet - the per-item version of purchasing_po_unstocked_qty(), used to show "Recv: X Kg" against
 *  each item individually instead of one PO-wide blended figure. */
function purchasing_po_line_unstocked_qty(array $po, string $materialId): float {
    if ($materialId === '') return 0.0;
    $sum = 0.0;
    foreach (($po['receipts'] ?? []) as $rc) {
        if ((string)($rc['rawMaterialId'] ?? '') === $materialId && empty($rc['stockAdded'])) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/**
 * Atomically records Goods Receipt for a Purchase Order, one line item at a time. $quantities is
 * [materialId => qtyReceived] - lines not present or <= 0 are skipped. Each line is capped at its own
 * remaining pending quantity (that line's own ordered qty minus what's already been received against
 * it on this PO), using that line's own rate/GST% - lines are never blended together:
 * 1. Creates one Goods Receipt Note (GRN) per line actually received, each against its own material.
 * 2. Appends each receipt to the PO's receipts history; aggregate receivedQty/pendingQty/status updated.
 * 3. Posts proportional accounting entries per line.
 * 4. Raw material stock is only adjusted when $addToStock is true (Store Inventory does that separately).
 * 5. Prevents duplicate/over receiving per line.
 */
function purchasing_po_receive_goods(string $poId, array $quantities, string $date = '', string $invoiceNo = '', string $remarks = '', string $receivedBy = '', bool $addToStock = false): array {
    $po = db_find('purchaseOrders', $poId);
    if (!$po) throw new InvalidArgumentException("Purchase order {$poId} not found.");

    $companyId = (string)($po['companyId'] ?? (current_company()['id'] ?? ''));
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $newLines = [];
    $totalThisCall = 0.0;
    // Next GRN sequence number for this PO: the highest "-N" suffix ever used (across every receipt
    // still on file), not count($receipts) - a GRN deleted earlier (purchasing_grn_delete() physically
    // removes its row) shrinks that count, so count()+1 can land back on a number that's already in use
    // by a still-existing receipt for a DIFFERENT material, silently colliding two unrelated GRNs onto
    // the same id (and overwriting the earlier one's own `grn` table row, since db_save() there is
    // keyed by id).
    $grnSeqPrefix = 'GRN-' . $po['id'] . '-';
    $nextSeq = 1;
    foreach ($receipts as $rc) {
        $rid = (string)($rc['id'] ?? '');
        if (str_starts_with($rid, $grnSeqPrefix)) {
            $suffix = substr($rid, strlen($grnSeqPrefix));
            if (ctype_digit($suffix)) $nextSeq = max($nextSeq, (int)$suffix + 1);
        }
    }

    foreach (purchasing_po_lines($po) as $line) {
        $materialId = (string)($line['materialId'] ?? '');
        $qtyReceived = isset($quantities[$materialId]) ? (float)$quantities[$materialId] : 0.0;
        if ($qtyReceived <= 0) continue;

        $lineOrdered = (float)($line['qty'] ?? 0);
        $lineAlreadyReceived = purchasing_po_line_received_qty($po, $materialId);
        $lineRemaining = max(0.0, round($lineOrdered - $lineAlreadyReceived, 3));
        $actualQty = min($qtyReceived, $lineRemaining);
        if ($actualQty <= 0) continue;

        $rm = $materialId !== '' ? purchasing_company_material($materialId) : null;
        if (!$rm) $rm = purchasing_match_raw_material($companyId, (string)($line['item'] ?? ''), $materialId ?: null, false);
        if (!$rm) throw new RuntimeException('Could not match "' . ($line['item'] ?? '') . '" to a Material Master record for PO ' . $poId . '. Please add it in Material Master first.');

        $rate = (float)($line['rate'] ?? 0);
        $gstPct = (float)($line['gstPct'] ?? 0);
        $amount = round($actualQty * $rate, 2);
        $halfGst = $gstPct / 2;
        $cgstAmt = round($amount * $halfGst / 100, 2);
        $sgstAmt = round($amount * $halfGst / 100, 2);
        $totalAmt = round($amount + $cgstAmt + $sgstAmt, 2);
        $seq = $nextSeq + count($newLines);

        $newLines[] = [
            'rm' => $rm,
            'record' => [
                'id' => 'GRN-' . $po['id'] . '-' . $seq,
                'poId' => $po['id'],
                'date' => $date ?: today(),
                'qty' => $actualQty,
                'rate' => $rate,
                'gstPct' => $gstPct,
                'amount' => $amount,
                'cgstAmount' => $cgstAmt,
                'sgstAmount' => $sgstAmt,
                'totalAmount' => $totalAmt,
                'rawMaterialId' => $rm['id'],
                'rawMaterialName' => $rm['name'] ?? '',
                'item' => $line['item'] ?? ($rm['name'] ?? ''),
                'vendorId' => $po['vendorId'] ?? '',
                'invoiceNo' => trim($invoiceNo),
                'remarks' => trim($remarks),
                'receivedBy' => trim($receivedBy) ?: 'Stores',
                'createdAt' => date('Y-m-d H:i:s'),
                'stockAdded' => $addToStock,
            ],
        ];
        $totalThisCall = round($totalThisCall + $actualQty, 3);
    }

    if (!$newLines) {
        throw new InvalidArgumentException('Nothing to receive - enter a quantity for at least one item, within its own remaining pending amount.');
    }

    $orderedQty = (float)($po['qty'] ?? 0);
    $currentReceived = purchasing_po_received_qty($po);
    $newReceived = round($currentReceived + $totalThisCall, 3);
    $newPending = max(0.0, round($orderedQty - $newReceived, 3));
    $newStatus = ($newPending <= 0.0001) ? 'received' : 'partial';

    db_tx(function () use (&$po, $newLines, $receipts, $newReceived, $newPending, $newStatus, $addToStock, $companyId) {
        foreach ($newLines as $nl) {
            // Raw material stock is only adjusted when explicitly requested (Store Inventory) - the
            // Receive Goods partial-entry flow records each line's receipt without touching stock.
            if ($addToStock) purchasing_adjust_stock($nl['rm']['id'], $nl['record']['qty']);
            $receipts[] = $nl['record'];
        }
        $po['receipts'] = $receipts;
        $po['receivedQty'] = $newReceived;
        $po['pendingQty'] = $newPending;
        $po['status'] = $newStatus;
        // Legacy single-material field, kept pointing at the first line ever received so any old code
        // path that still reads it directly keeps working for a single-item PO.
        if (empty($po['rawMaterialId'])) $po['rawMaterialId'] = $newLines[0]['rm']['id'];
        db_save('purchaseOrders', $po);

        foreach ($newLines as $nl) {
            $rec = $nl['record'];
            accounts_sync_entries('purchaseorder_receipt', $rec['id'], $rec['date'], "GRN {$rec['id']} - {$po['id']} ({$nl['rm']['name']})", [
                ['accountName' => 'Purchases', 'accountType' => 'expense', 'drCr' => 'debit', 'amount' => $rec['amount']],
                ['accountName' => 'GST Input Credit', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => round($rec['cgstAmount'] + $rec['sgstAmount'], 2)],
                ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'credit', 'amount' => $rec['totalAmount']],
            ]);
            // First-class GRN record (the "grn" module) mirroring this receipt line, so it's listable
            // without digging through purchaseOrders.receipts. The receipt's own id is reused as the
            // GRN number, so both stay in lock-step automatically.
            db_save('grn', [
                'id' => $rec['id'], 'companyId' => $companyId, 'poId' => $po['id'], 'vendorId' => $rec['vendorId'] ?? '',
                'materialId' => $rec['rawMaterialId'] ?? '', 'date' => $rec['date'], 'qty' => $rec['qty'],
                'returnedQty' => 0, 'status' => $addToStock ? 'stocked' : 'pending_stock',
                'item' => $rec['item'] ?? '', 'rate' => $rec['rate'] ?? 0, 'gstPct' => $rec['gstPct'] ?? 0,
                'amount' => $rec['amount'] ?? 0, 'invoiceNo' => $rec['invoiceNo'] ?? '', 'remarks' => $rec['remarks'] ?? '',
                'receivedBy' => $rec['receivedBy'] ?? '', 'createdAt' => $rec['createdAt'] ?? date('Y-m-d H:i:s'),
            ]);
            if ($addToStock) {
                db_save('stockTransactions', [
                    'id' => uid('STX'), 'companyId' => $companyId, 'materialId' => $rec['rawMaterialId'] ?? '',
                    'date' => $rec['date'], 'qty' => $rec['qty'], 'type' => 'in', 'vendorId' => $rec['vendorId'] ?? '',
                    'grnId' => $rec['id'], 'poId' => $po['id'], 'item' => $rec['item'] ?? '',
                ]);
            }
        }
    });

    $receiptRecords = array_column($newLines, 'record');
    return [
        'ok' => true,
        'po' => $po,
        'receipts' => $receiptRecords,
        'receipt' => $receiptRecords[0], // back-compat for callers reading a single receipt
        'rawMaterial' => $newLines[0]['rm'], // back-compat for callers reading a single material
        'receivedQty' => $totalThisCall,
        'pendingQty' => $newPending,
        'status' => $newStatus,
    ];
}

/**
 * Edits a single Goods Receipt (GRN) - date, qty, invoice no. and remarks only (rate/GST% stay as
 * originally received). Qty is capped at this line's own remaining pending (its ordered qty minus
 * every other receipt already logged against it, regardless of their own stocked state), same rule as
 * Receive Goods itself. Re-syncs the PO's aggregate received/pending/status and the accounting entries
 * already posted for this receipt (accounts_sync_entries() is idempotent - safe to re-post with the
 * corrected amount). If the receipt has already been stored to inventory ('stockAdded'), the raw
 * material's stock balance and the matching Stock Movements (stockTransactions) row are adjusted by
 * the qty delta so they stay in sync with the corrected amount - never silently desyncing actual
 * stock. Caller wraps in db_tx() via this function itself.
 */
function purchasing_grn_edit(string $grnId, string $date, string $qty, string $invoiceNo, string $remarks): array {
    $grn = db_find('grn', $grnId);
    if (!$grn || ($grn['companyId'] ?? '') !== (current_company()['id'] ?? '')) {
        throw new InvalidArgumentException('GRN record not found.');
    }
    $po = db_find('purchaseOrders', $grn['poId'] ?? '');
    if (!$po) throw new InvalidArgumentException('Linked purchase order not found.');
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $idx = null;
    foreach ($receipts as $i => $rc) if (($rc['id'] ?? '') === $grnId) { $idx = $i; break; }
    if ($idx === null) throw new InvalidArgumentException('This GRN\'s receipt record could not be found on its purchase order.');
    if (!is_numeric($qty) || (float)$qty <= 0) throw new InvalidArgumentException('Received quantity must be greater than 0.');
    if ($date !== '' && ($e = validate_date($date, false, 'Received date'))) throw new InvalidArgumentException($e);
    $materialId = (string)($grn['materialId'] ?? '');
    // This GRN's receipts live as MULTIPLE separate rows once any of it has been Stored to Inventory
    // (purchasing_grn_store_partial() splits the stored portion into its own "$grnId-stored-N" row,
    // never mutating this own original row down to represent anything other than "what's still
    // unstocked") - every own row (this one + every "-stored-" split of it) together make up its real
    // total, so both the "how much is really left to receive" cap below and the edit itself must treat
    // them as one GRN, not let a split row count against itself as if it were a competing receipt.
    $ownStorePrefix = $grnId . '-stored-';
    $ownIndices = [];
    $oldTotalQty = 0.0;
    foreach ($receipts as $i => $rc) {
        $rid = (string)($rc['id'] ?? '');
        if ($rid === $grnId || str_starts_with($rid, $ownStorePrefix)) {
            $ownIndices[] = $i;
            $oldTotalQty += (float)($rc['qty'] ?? 0);
        }
    }
    $oldTotalQty = round($oldTotalQty, 3);
    $lineOrdered = 0.0;
    $lineFound = false;
    foreach (purchasing_po_lines($po) as $line) {
        if ((string)($line['materialId'] ?? '') === $materialId) { $lineOrdered = (float)($line['qty'] ?? 0); $lineFound = true; break; }
    }
    $otherReceived = 0.0;
    foreach ($receipts as $i => $rc) {
        if (!in_array($i, $ownIndices, true) && (string)($rc['rawMaterialId'] ?? '') === $materialId) $otherReceived += (float)($rc['qty'] ?? 0);
    }
    // No PO line item carries this receipt's own materialId (e.g. a receipt logged outside the normal
    // "Receive Goods" flow, such as scrap returned from a rework job) - there's no "ordered qty" to cap
    // it against, so it's only ever capped by this own GRN's existing total (shrinking/growing freely),
    // never forced down to 0 just because the lookup found nothing to compare it to.
    $maxQty = $lineFound ? max(0.0, round($lineOrdered - $otherReceived, 3)) : max((float)$qty, $oldTotalQty);
    $newQty = min((float)$qty, $maxQty);
    if ($newQty <= 0) throw new InvalidArgumentException('Nothing left to receive against this item - it is already fully received by other entries.');

    $newDate = $date !== '' ? $date : (string)($grn['date'] ?? today());
    $invoiceNo = trim($invoiceNo);
    $remarks = trim($remarks);
    $rate = (float)($receipts[$idx]['rate'] ?? 0);
    $gstPct = (float)($receipts[$idx]['gstPct'] ?? 0);
    $amount = round($newQty * $rate, 2);
    $halfGst = $gstPct / 2;
    $cgstAmt = round($amount * $halfGst / 100, 2);
    $sgstAmt = round($amount * $halfGst / 100, 2);
    $totalAmt = round($amount + $cgstAmt + $sgstAmt, 2);
    $totalDelta = round($newQty - $oldTotalQty, 3);

    db_tx(function () use (&$po, $receipts, $idx, $ownIndices, $newDate, $newQty, $invoiceNo, $remarks, $amount, $cgstAmt, $sgstAmt, $totalAmt, &$grn, $totalDelta, $materialId) {
        // Apply the delta: growing always lands on this row's own unstocked qty (so the extra shows up
        // as pending, exactly like any other newly-received qty, ready for its own Store Inventory
        // step); shrinking is taken from the unstocked qty first and only reaches into an already-
        // stocked split (pulling the difference back out of live stock) if there isn't enough unstocked
        // left to absorb the whole cut.
        if ($totalDelta > 0.0001) {
            $receipts[$idx]['qty'] = round((float)($receipts[$idx]['qty'] ?? 0) + $totalDelta, 3);
        } elseif ($totalDelta < -0.0001) {
            $need = -$totalDelta;
            $avail = (float)($receipts[$idx]['qty'] ?? 0);
            $take = min($avail, $need);
            $receipts[$idx]['qty'] = round($avail - $take, 3);
            $need = round($need - $take, 3);
            if ($need > 0.0001) {
                foreach (array_reverse($ownIndices) as $i2) {
                    if ($i2 === $idx || $need <= 0.0001) continue;
                    $splitQty = (float)($receipts[$i2]['qty'] ?? 0);
                    $take2 = min($splitQty, $need);
                    if ($take2 > 0.0001) {
                        if ($materialId !== '') purchasing_adjust_stock($materialId, -$take2);
                        $receipts[$i2]['qty'] = round($splitQty - $take2, 3);
                        $need = round($need - $take2, 3);
                    }
                }
            }
        }
        $receipts[$idx]['date'] = $newDate;
        $receipts[$idx]['invoiceNo'] = $invoiceNo;
        $receipts[$idx]['remarks'] = $remarks;
        $receipts[$idx]['amount'] = round((float)($receipts[$idx]['qty'] ?? 0) * (float)($receipts[$idx]['rate'] ?? 0), 2);
        $receipts[$idx]['cgstAmount'] = $cgstAmt;
        $receipts[$idx]['sgstAmount'] = $sgstAmt;
        $receipts[$idx]['totalAmount'] = $totalAmt;
        // Drop any split row this edit emptied out entirely - nothing left to represent. Re-key with
        // array_values() so it round-trips through JSON as an array, not an object, like every other
        // receipts rewrite in this module.
        $keptReceipts = [];
        $keptOwnIndices = [];
        foreach ($receipts as $i => $rc) {
            if (in_array($i, $ownIndices, true) && $i !== $idx && (float)($rc['qty'] ?? 0) <= 0.0001) continue;
            if (in_array($i, $ownIndices, true)) $keptOwnIndices[] = count($keptReceipts);
            if ($i === $idx) $idx = count($keptReceipts);
            $keptReceipts[] = $rc;
        }
        $receipts = $keptReceipts;
        $ownIndices = $keptOwnIndices;
        $po['receipts'] = $receipts;
        $newReceived = 0.0;
        foreach ($receipts as $rc) $newReceived += (float)($rc['qty'] ?? 0);
        $newReceived = round($newReceived, 3);
        $newPending = max(0.0, round((float)($po['qty'] ?? 0) - $newReceived, 3));
        $po['receivedQty'] = $newReceived;
        $po['pendingQty'] = $newPending;
        $po['status'] = $newPending <= 0.0001 ? 'received' : ($newReceived > 0 ? 'partial' : 'sent');
        db_save('purchaseOrders', $po);

        // This GRN's own storedQtyTotal / status are re-derived from the receipt rows just updated
        // above - never trusted as still correct from before this edit.
        $storedQtyTotal = 0.0;
        $unstockedQty = 0.0;
        foreach ($receipts as $i => $rc) {
            if (!in_array($i, $ownIndices, true)) continue;
            if ($i === $idx) { $unstockedQty += (float)($rc['qty'] ?? 0); continue; }
            $storedQtyTotal += (float)($rc['qty'] ?? 0);
        }
        $grn['date'] = $newDate;
        $grn['qty'] = round($storedQtyTotal + $unstockedQty, 3);
        $grn['invoiceNo'] = $invoiceNo;
        $grn['remarks'] = $remarks;
        $grn['amount'] = $amount;
        $grn['storedQtyTotal'] = round($storedQtyTotal, 3);
        $grn['status'] = $unstockedQty <= 0.0001 ? 'stocked' : 'pending_stock';
        db_save('grn', $grn);

        accounts_sync_entries('purchaseorder_receipt', $grn['id'], $newDate, "GRN {$grn['id']} - {$po['id']} ({$grn['item']})", [
            ['accountName' => 'Purchases', 'accountType' => 'expense', 'drCr' => 'debit', 'amount' => $amount],
            ['accountName' => 'GST Input Credit', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => round($cgstAmt + $sgstAmt, 2)],
            ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'credit', 'amount' => $totalAmt],
        ]);

        // Keep the Stock Movements ledger row(s) (one stockTransactions 'in' row per store action,
        // keyed by grnId) lined up with whatever each split row ends up holding after the edit above,
        // instead of silently leaving them desynced from the receipt.
        $tx = array_values(array_filter(db_where('stockTransactions', 'grnId', $grn['id']), fn($t) => ($t['type'] ?? '') === 'in'));
        if ($tx) {
            $txRow = $tx[0];
            $txRow['qty'] = $storedQtyTotal;
            $txRow['date'] = $newDate;
            db_save('stockTransactions', $txRow);
        }
    });

    return ['qty' => $newQty, 'maxQty' => $maxQty];
}

/**
 * Deletes a single Goods Receipt (GRN) only - never the Purchase Order it was logged against, and
 * never any other GRN. Removes just this receipt from the PO's own `receipts` history, re-syncs the
 * PO's aggregate receivedQty/pendingQty/status from whatever receipts remain (same recompute
 * purchasing_grn_edit() does), reverses this receipt's own stock + ledger effect only if it had
 * actually been Stored to Inventory, and removes its own stockTransactions/journalEntries rows - every
 * other receipt, the PO record itself, and the raw material's stock from any other receipt are left
 * untouched. Any Return/Debit Note already raised against this specific GRN is cascade-deleted first
 * (purchasing_return_delete() - reverses its own receipt/stock effect and removes its debit note +
 * ledger entries), the same way deleting a saved Inspection entry already cascades its own linked
 * Return, so a return record is never left pointing at a deleted GRN.
 */
function purchasing_grn_delete(string $grnId): array {
    $grn = db_find('grn', $grnId);
    if (!$grn || ($grn['companyId'] ?? '') !== (current_company()['id'] ?? '')) {
        throw new InvalidArgumentException('GRN record not found.');
    }

    db_tx(function () use ($grnId) {
        // A return against this GRN never mutates its own returnedQty anymore (see
        // purchasing_grn_deduct()) - it's recorded on the `returns` table instead, found here by grnId.
        foreach (db_where('returns', 'grnId', $grnId) as $r) {
            purchasing_return_delete((string)$r['id']);
        }
    });

    // Re-read fresh: purchasing_return_delete() above may have restored qty back onto this GRN's own PO
    // receipt line, so $qty/$wasStocked below must reflect that, not the stale pre-cascade state.
    $grn = db_find('grn', $grnId);
    $po = db_find('purchaseOrders', $grn['poId'] ?? '');
    if (!$po) throw new InvalidArgumentException('Linked purchase order not found.');
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $idx = null;
    foreach ($receipts as $i => $rc) if (($rc['id'] ?? '') === $grnId) { $idx = $i; break; }
    if ($idx === null) throw new InvalidArgumentException('This GRN\'s receipt record could not be found on its purchase order.');

    $materialId = (string)($grn['materialId'] ?? '');
    $qty = (float)($receipts[$idx]['qty'] ?? 0);
    $wasStocked = !empty($receipts[$idx]['stockAdded']);

    db_tx(function () use (&$po, $receipts, $idx, &$grn, $materialId, $qty, $wasStocked) {
        if ($wasStocked && $materialId !== '' && $qty > 0.0001) {
            purchasing_adjust_stock($materialId, -$qty);
            foreach (db_where('stockTransactions', 'grnId', $grn['id']) as $tx) {
                if (($tx['type'] ?? '') === 'in') db_delete('stockTransactions', $tx['id']);
            }
        }
        array_splice($receipts, $idx, 1);
        $po['receipts'] = $receipts;
        $newReceived = 0.0;
        foreach ($receipts as $rc) $newReceived += (float)($rc['qty'] ?? 0);
        $newReceived = round($newReceived, 3);
        $newPending = max(0.0, round((float)($po['qty'] ?? 0) - $newReceived, 3));
        $po['receivedQty'] = $newReceived;
        $po['pendingQty'] = $newPending;
        $po['status'] = $newPending <= 0.0001 && $newReceived > 0 ? 'received' : ($newReceived > 0 ? 'partial' : 'sent');
        db_save('purchaseOrders', $po);

        accounts_remove_entries('purchaseorder_receipt', $grn['id']);
        db_delete('grn', $grn['id']);
        // No DB-level FK cascade from inspections.grnId any more (it can point at either `grn` or
        // `msGrn` depending on each row's own `source`) - clean up explicitly instead.
        foreach (db_where('inspections', 'grnId', $grn['id']) as $insp) db_delete('inspections', $insp['id']);
    });

    return ['poId' => $po['id'], 'qty' => $qty];
}

/** Sum of this PO's logged receipts (from Receive Goods) that haven't been pushed into
 *  Inventory/Stock yet - i.e. recorded, but not yet reflected in the raw material's stock balance. */
function purchasing_po_unstocked_qty(array $po): float {
    $sum = 0.0;
    foreach (($po['receipts'] ?? []) as $rc) {
        if (empty($rc['stockAdded'])) $sum += (float)($rc['qty'] ?? 0);
    }
    return round($sum, 3);
}

/**
 * "Store Inventory": pushes exactly what's already been logged via Receive Goods - the same amount
 * shown by the "Recv: X Kg" indicator on the Purchase Orders list - into the matching raw material's
 * stock, one GRN at a time against the exact material each receipt was logged against, and marks each
 * as stocked so re-clicking never adds the same receipt's stock twice. It does NOT also receive any
 * quantity that was never logged via Receive Goods in the first place - that remains pending until a
 * Receive Goods entry is made for it. Never touches the PO's own ordered `qty`. Caller wraps in db_tx().
 * Returns null when there is nothing unstocked to push.
 */
function purchasing_po_apply_received(array $po): ?array {
    $unstockedQty = purchasing_po_unstocked_qty($po);
    if ($unstockedQty <= 0.0001) return null;

    db_tx(function () use (&$po, $unstockedQty) {
        $companyId = (string)($po['companyId'] ?? '');
        $receipts = $po['receipts'] ?? [];
        foreach ($receipts as &$rc) {
            if (!empty($rc['stockAdded'])) continue;
            $rm = ($rc['rawMaterialId'] ?? '') !== '' ? db_find('rawMaterials', $rc['rawMaterialId']) : null;
            if ($rm) purchasing_adjust_stock($rm['id'], (float)($rc['qty'] ?? 0));
            $rc['stockAdded'] = true;
            // Keep the GRN module's mirror + stock ledger in sync with this receipt being stocked.
            // A receipt logged before the GRN table existed has no matching row - skip it gracefully.
            $grn = db_find('grn', (string)($rc['id'] ?? ''));
            if ($grn && $grn['status'] !== 'stocked') {
                $grn['status'] = 'stocked';
                $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + (float)($rc['qty'] ?? 0), 3);
                db_save('grn', $grn);
                db_save('stockTransactions', [
                    'id' => uid('STX'), 'companyId' => $companyId, 'materialId' => $rc['rawMaterialId'] ?? '',
                    'date' => today(), 'qty' => $rc['qty'] ?? 0, 'type' => 'in', 'vendorId' => $rc['vendorId'] ?? ($po['vendorId'] ?? ''),
                    'grnId' => $rc['id'] ?? '', 'poId' => $po['id'], 'item' => $rc['item'] ?? '',
                ]);
            }
        }
        unset($rc);
        $po['receipts'] = $receipts;
        db_save('purchaseOrders', $po);
    });

    $finalPo = db_find('purchaseOrders', $po['id']);
    return [
        'ok' => true,
        'po' => $finalPo,
        'receivedQty' => $unstockedQty,
        'pendingQty' => purchasing_po_pending_qty($finalPo),
        'status' => $finalPo['status'] ?? 'partial',
    ];
}

/**
 * "Store Inventory" limited to a chosen set of materials (the checkbox variant of
 * purchasing_po_apply_received() - lets the user leave some unstocked items out and store the rest).
 * Every not-yet-stocked receipt for a material in $materialIds is pushed to stock, exactly as
 * purchasing_po_apply_received() would; receipts for any other material are left untouched, still
 * pending. Returns null when nothing in the selection was actually unstocked.
 */
function purchasing_po_apply_received_for_materials(array $po, array $materialIds): ?array {
    $wanted = array_fill_keys(array_map('strval', $materialIds), true);
    $pushedQty = 0.0;
    foreach (($po['receipts'] ?? []) as $rc) {
        if (!empty($rc['stockAdded']) || !isset($wanted[(string)($rc['rawMaterialId'] ?? '')])) continue;
        $pushedQty += (float)($rc['qty'] ?? 0);
    }
    if ($pushedQty <= 0.0001) return null;

    db_tx(function () use (&$po, $wanted) {
        $companyId = (string)($po['companyId'] ?? '');
        $receipts = $po['receipts'] ?? [];
        foreach ($receipts as &$rc) {
            if (!empty($rc['stockAdded']) || !isset($wanted[(string)($rc['rawMaterialId'] ?? '')])) continue;
            $rm = ($rc['rawMaterialId'] ?? '') !== '' ? db_find('rawMaterials', $rc['rawMaterialId']) : null;
            if ($rm) purchasing_adjust_stock($rm['id'], (float)($rc['qty'] ?? 0));
            $rc['stockAdded'] = true;
            $grn = db_find('grn', (string)($rc['id'] ?? ''));
            if ($grn && $grn['status'] !== 'stocked') {
                $grn['status'] = 'stocked';
                $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + (float)($rc['qty'] ?? 0), 3);
                db_save('grn', $grn);
                db_save('stockTransactions', [
                    'id' => uid('STX'), 'companyId' => $companyId, 'materialId' => $rc['rawMaterialId'] ?? '',
                    'date' => today(), 'qty' => $rc['qty'] ?? 0, 'type' => 'in', 'vendorId' => $rc['vendorId'] ?? ($po['vendorId'] ?? ''),
                    'grnId' => $rc['id'] ?? '', 'poId' => $po['id'], 'item' => $rc['item'] ?? '',
                ]);
            }
        }
        unset($rc);
        $po['receipts'] = $receipts;
        db_save('purchaseOrders', $po);
    });

    $finalPo = db_find('purchaseOrders', $po['id']);
    return [
        'ok' => true, 'po' => $finalPo, 'receivedQty' => $pushedQty,
        'pendingQty' => purchasing_po_pending_qty($finalPo), 'status' => $finalPo['status'] ?? 'partial',
    ];
}

/** Index of the receipt with this GRN id in a PO's `receipts` array, or null. */
function purchasing_grn_receipt_index(array $po, string $grnId): ?int {
    foreach (($po['receipts'] ?? []) as $i => $rc) {
        if ((string)($rc['id'] ?? '') === $grnId) return $i;
    }
    return null;
}

/** "Store Inventory" for exactly one GRN line (the GRN module's per-row action), instead of every
 *  unstocked receipt on the PO at once. Idempotent - throws if already stocked. */
function purchasing_grn_apply_received(string $grnId): array {
    $grn = db_find('grn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    if (($grn['status'] ?? '') === 'stocked') throw new RuntimeException('This GRN has already been stored to inventory.');
    $po = db_find('purchaseOrders', (string)($grn['poId'] ?? ''));
    if (!$po) throw new RuntimeException('Purchase order not found for this GRN.');
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $idx = purchasing_grn_receipt_index($po, $grnId);
    if ($idx === null) throw new RuntimeException('Receipt line not found on the purchase order for this GRN.');
    if (!empty($receipts[$idx]['stockAdded'])) throw new RuntimeException('This GRN has already been stored to inventory.');
    $qty = (float)($receipts[$idx]['qty'] ?? 0);
    if ($qty <= 0.0001) throw new RuntimeException('Nothing left to store for this GRN.');

    db_tx(function () use (&$po, $receipts, $idx, $qty, $grn) {
        purchasing_adjust_stock((string)$grn['materialId'], $qty);
        $receipts[$idx]['stockAdded'] = true;
        $po['receipts'] = $receipts;
        db_save('purchaseOrders', $po);
        $grn['status'] = 'stocked';
        $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + $qty, 3);
        db_save('grn', $grn);
        db_save('stockTransactions', [
            'id' => uid('STX'), 'companyId' => $grn['companyId'], 'materialId' => $grn['materialId'],
            'date' => today(), 'qty' => $qty, 'type' => 'in', 'vendorId' => $grn['vendorId'],
            'grnId' => $grn['id'], 'poId' => $grn['poId'], 'item' => $grn['item'] ?? '',
        ]);
    });
    return ['ok' => true, 'qty' => $qty];
}

/** The unstocked quantity still remaining on this GRN's own PO receipt line - the real ceiling for
 *  purchasing_grn_store_partial(), already reduced by any prior partial store and by any return
 *  deducted via purchasing_grn_deduct() (both mutate this same receipts[idx]['qty'] field). */
function purchasing_grn_unstocked_qty(string $grnId): float {
    $grn = db_find('grn', $grnId);
    if (!$grn || ($grn['status'] ?? '') === 'stocked') return 0.0;
    $po = db_find('purchaseOrders', (string)($grn['poId'] ?? ''));
    if (!$po) return 0.0;
    $idx = purchasing_grn_receipt_index($po, $grnId);
    if ($idx === null) return 0.0;
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    return max(0.0, round((float)($receipts[$idx]['qty'] ?? 0), 3));
}

/** Stores exactly $qty of this GRN's own unstocked receipt line into inventory - unlike
 *  purchasing_grn_apply_received() (all-or-nothing, the full remaining line at once), this allows
 *  storing only part of what's left, e.g. when an inspection accepts/stores less than the full
 *  received quantity. The receipt line's remaining unstocked qty shrinks by $qty; the GRN is only
 *  flipped to status=stocked once nothing unstocked is left on it, so a later inspection can still
 *  store (or return) the rest. Cumulative stored total is tracked on the GRN itself for audit/display. */
function purchasing_grn_store_partial(string $grnId, float $qty): array {
    if ($qty <= 0.0001) throw new InvalidArgumentException('Quantity must be greater than 0.');
    $grn = db_find('grn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    if (($grn['status'] ?? '') === 'stocked') throw new RuntimeException('This GRN has already been stored to inventory.');
    $po = db_find('purchaseOrders', (string)($grn['poId'] ?? ''));
    if (!$po) throw new RuntimeException('Purchase order not found for this GRN.');
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $idx = purchasing_grn_receipt_index($po, $grnId);
    if ($idx === null) throw new RuntimeException('Receipt line not found on the purchase order for this GRN.');
    $rawQty = round((float)($receipts[$idx]['qty'] ?? 0), 3);
    // Net out anything already returned against this GRN (purchasing_grn_deduct() records a return as
    // its own separate row rather than shrinking this receipt, so it wouldn't otherwise show up here) -
    // only for the bound check below; the receipt's own qty is still reduced by just $qty, never by the
    // returned amount too (that's already excluded from everything via the return's own negative row).
    $available = round($rawQty - purchasing_grn_total_returned($grnId), 3);
    if ($qty > $available + 0.0001) {
        throw new RuntimeException('Cannot store ' . purchasing_num($qty) . ' Kg - only ' . purchasing_num(max(0.0, $available)) . ' Kg is still unstocked on this GRN.');
    }

    db_tx(function () use (&$po, $receipts, $idx, $qty, $rawQty, &$grn) {
        purchasing_adjust_stock((string)$grn['materialId'], $qty);
        $remaining = round($rawQty - $qty, 3);
        // Split the stored portion into its own new receipt entry (stockAdded=true) instead of zeroing
        // or shrinking the original receipt's own qty - purchasing_po_received_qty() sums every receipt
        // regardless of stockAdded, so mutating the original down would silently erase part of what was
        // genuinely received (exactly the bug that made a fully-partial-stored GRN look like it had
        // received less than it actually had). The original entry keeps tracking only what's still
        // unstocked, shrinking normally as more of it gets stored, same as before.
        if ($remaining <= 0.0001) {
            $receipts[$idx]['qty'] = 0.0;
            $grn['status'] = 'stocked';
        } else {
            $receipts[$idx]['qty'] = $remaining;
        }
        $receipts[] = [
            'id' => $grn['id'] . '-stored-' . (count($receipts) + 1), 'poId' => $po['id'], 'date' => today(),
            'qty' => $qty, 'rate' => (float)($receipts[$idx]['rate'] ?? 0), 'rawMaterialId' => (string)($grn['materialId'] ?? ''),
            'item' => $grn['item'] ?? '', 'vendorId' => $grn['vendorId'] ?? '', 'stockAdded' => true,
        ];
        $po['receipts'] = $receipts;
        db_save('purchaseOrders', $po);
        $grn['storedQtyTotal'] = round((float)($grn['storedQtyTotal'] ?? 0) + $qty, 3);
        db_save('grn', $grn);
        db_save('stockTransactions', [
            'id' => uid('STX'), 'companyId' => $grn['companyId'], 'materialId' => $grn['materialId'],
            'date' => today(), 'qty' => $qty, 'type' => 'in', 'vendorId' => $grn['vendorId'],
            'grnId' => $grn['id'], 'poId' => $grn['poId'], 'item' => $grn['item'] ?? '',
        ]);
    });
    return ['ok' => true, 'qty' => $qty];
}

/** Deducts $qty from one specific GRN line (not oldest-first across a material, unlike
 *  purchasing_po_deduct_unstocked) - used when a Return is raised against a specific, user-chosen
 *  GRN. Caps against that GRN's own remaining qty (qty - returnedQty already returned), regardless of
 *  whether it's already been stocked: if stocked, the return pulls directly from live stock; if still
 *  pending, it reduces the PO's own unstocked receipt line so it's never later double-stocked. Returns
 *  ['path' => 'stocked'|'pending_stock', 'stockDelta' => float] for the caller to persist for reversal. */
/** Sum of returnedQty across every return-row purchasing_grn_deduct() has created against $grnId -
 *  the original GRN row is never mutated by a return (see purchasing_grn_deduct()), so "how much of
 *  this GRN has already been returned" lives here instead of on a returnedQty field that would get
 *  overwritten by each new return. */
/** Identifies which single "Receive Goods" action a GRN line came from: every line created by the
 *  same call to purchasing_po_receive_goods() shares the same PO, date, invoice no., remarks,
 *  received-by and the same createdAt minute (each line is stamped separately but within the same
 *  request) - used by the Goods Receipts list to show one row per receiving action instead of one row
 *  per material line, and by pages/grnbatchdetail.php to look the group back up from a URL. */
function purchasing_grn_batch_key(array $g): string {
    return ($g['poId'] ?? '') . '|' . ($g['date'] ?? '') . '|' . ($g['invoiceNo'] ?? '') . '|' . ($g['remarks'] ?? '') . '|' . ($g['receivedBy'] ?? '') . '|' . substr((string)($g['createdAt'] ?? ''), 0, 16);
}

/** Groups a list of GRN rows (already filtered/sorted) into their receiving batches, preserving
 *  the input order. Each group is itself ordered the same as it appears in $rows. */
function purchasing_grn_batches(array $rows): array {
    $groups = [];
    $order = [];
    foreach ($rows as $g) {
        $key = purchasing_grn_batch_key($g);
        if (!isset($groups[$key])) { $groups[$key] = []; $order[] = $key; }
        $groups[$key][] = $g;
    }
    return array_map(fn($k) => $groups[$k], $order);
}

/** Same batching idea as purchasing_grn_batch_key(), for the Material Supply side: groups msGrn rows
 *  logged together by one "Receive Goods" action against a Material Supply entry (ms_receive_goods()
 *  stamps every line from that same call with the same date/invoiceNo/remarks/receivedBy and the same
 *  createdAt minute) - used by the Goods Receipts list (source=ms) to show one row per receiving action
 *  instead of one row per item line, and by pages/msgrnbatchdetail.php to look the group back up from a URL. */
function ms_grn_batch_key(array $g): string {
    return ($g['materialSupplyId'] ?? '') . '|' . ($g['date'] ?? '') . '|' . ($g['invoiceNo'] ?? '') . '|' . ($g['remarks'] ?? '') . '|' . ($g['receivedBy'] ?? '') . '|' . substr((string)($g['createdAt'] ?? ''), 0, 16);
}

/** Groups a list of msGrn rows (already filtered/sorted) into their receiving batches, preserving
 *  the input order. Each group is itself ordered the same as it appears in $rows. */
function ms_grn_batches(array $rows): array {
    $groups = [];
    $order = [];
    foreach ($rows as $g) {
        $key = ms_grn_batch_key($g);
        if (!isset($groups[$key])) { $groups[$key] = []; $order[] = $key; }
        $groups[$key][] = $g;
    }
    return array_map(fn($k) => $groups[$k], $order);
}

function purchasing_grn_total_returned(string $grnId): float {
    $sum = 0.0;
    foreach (db_where('grn', 'relatedGrnId', $grnId) as $row) {
        if (($row['kind'] ?? '') === 'return') $sum += (float)($row['returnedQty'] ?? 0);
    }
    return round($sum, 3);
}

/** Deducts $qty from one specific GRN line (not oldest-first across a material, unlike
 *  purchasing_po_deduct_unstocked) - used when a Return is raised against a specific, user-chosen
 *  GRN. Caps against that GRN's own remaining qty (qty - everything already returned against it, via
 *  purchasing_grn_total_returned()), regardless of whether it's already been stocked: if stocked, the
 *  return pulls directly from live stock; if still pending, it adds a new negative entry to the PO's
 *  own receipts rather than shrinking the original receipt line, so every receive and every return
 *  stays its own immutable row (purchasing_po_line_received_qty() already just sums them, so the net
 *  received/pending the Purchase Orders list and the Receive Goods modal show is correctly reduced by
 *  the return and increased back when returned goods get re-received). Each return also gets its own
 *  brand-new `grn` table row (kind=return, relatedGrnId=$grnId) instead of mutating the original GRN's
 *  returnedQty - so the GRN list shows every receipt and every return as a separate line, never merged
 *  onto one row. Returns ['path' => 'stocked'|'pending_stock', 'stockDelta' => float,
 *  'returnGrnRowId' => string] - returnGrnRowId is what a later edit/delete of this return must pass
 *  to purchasing_grn_restore() to undo exactly this one return. */
function purchasing_grn_deduct(string $poId, string $grnId, float $qty): array {
    if ($qty <= 0.0001) throw new InvalidArgumentException('Quantity must be greater than 0.');
    $grn = db_find('grn', $grnId);
    if (!$grn || (string)($grn['poId'] ?? '') !== $poId) throw new RuntimeException('GRN record not found for this purchase order.');
    $remaining = round((float)($grn['qty'] ?? 0) - purchasing_grn_total_returned($grnId), 3);
    if ($qty > $remaining + 0.0001) {
        throw new RuntimeException('Returned quantity (' . purchasing_num($qty) . ') cannot exceed the available quantity on GRN ' . $grnId . ' (' . purchasing_num($remaining) . ').');
    }
    $stocked = ($grn['status'] ?? '') === 'stocked';
    $n = 1;
    do { $returnGrnRowId = $grnId . '-RTN' . $n; $n++; } while (db_find('grn', $returnGrnRowId));
    $stockDelta = 0.0;
    if ($stocked) {
        purchasing_adjust_stock((string)$grn['materialId'], -$qty);
        $stockDelta = $qty;
    } else {
        $po = db_find('purchaseOrders', $poId);
        if (!$po) throw new RuntimeException('Purchase order not found.');
        $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
        $receipts[] = [
            // Same id as the `grn` row below (purchasing_grn_restore() looks this receipt back up by
            // that id to undo exactly this one return).
            'id' => $returnGrnRowId, 'poId' => $poId, 'date' => today(),
            'qty' => -$qty, 'rawMaterialId' => (string)($grn['materialId'] ?? ''), 'item' => $grn['item'] ?? '',
            'vendorId' => $grn['vendorId'] ?? '', 'remarks' => 'Return against ' . $grnId, 'stockAdded' => false,
        ];
        $po['receipts'] = $receipts;
        $newReceived = 0.0;
        foreach ($receipts as $rc) $newReceived += (float)($rc['qty'] ?? 0);
        $po['receivedQty'] = round($newReceived, 3);
        $ordered = (float)($po['qty'] ?? 0);
        $po['pendingQty'] = max(0.0, round($ordered - $po['receivedQty'], 3));
        if ($po['pendingQty'] > 0.0001 && ($po['status'] ?? '') === 'received') $po['status'] = 'partial';
        db_save('purchaseOrders', $po);
    }
    db_save('grn', [
        'id' => $returnGrnRowId, 'companyId' => $grn['companyId'] ?? '', 'poId' => $poId,
        'vendorId' => $grn['vendorId'] ?? '', 'materialId' => $grn['materialId'] ?? '', 'date' => today(),
        'qty' => 0, 'returnedQty' => $qty, 'status' => $stocked ? 'stocked' : 'pending_stock',
        'item' => $grn['item'] ?? '', 'kind' => 'return', 'relatedGrnId' => $grnId,
    ]);
    return ['path' => $stocked ? 'stocked' : 'pending_stock', 'stockDelta' => $stockDelta, 'returnGrnRowId' => $returnGrnRowId];
}

/** Reverses purchasing_grn_deduct(): restores $qty back onto the GRN (and either live stock or the
 *  PO's own unstocked receipt line, following the GRN's CURRENT status rather than the path recorded
 *  at deduct time - if it's since been Stored to Inventory in the meantime, the restored qty is added
 *  back to live stock instead of a receipt line that's already been fully consumed into stock). */
/** Reverses one specific return created by purchasing_grn_deduct() - $returnGrnRowId is the
 *  returnGrnRowId that call returned (a `kind=return` row of its own, never the original GRN's id), so
 *  undoing one return never touches any other return raised against the same original GRN. Restores
 *  stock (if that return had pulled from live stock) or removes the negative receipt entry it added to
 *  the PO, based on what THIS return row itself recorded - never the original GRN's current status,
 *  which may have changed since (e.g. Stored to Inventory after the return was raised) - then deletes
 *  the return row entirely, since it's being fully undone, not left behind at 0. */
function purchasing_grn_restore(string $returnGrnRowId, float $qty): void {
    if ($qty <= 0.0001) return;
    $returnRow = db_find('grn', $returnGrnRowId);
    if (!$returnRow || ($returnRow['kind'] ?? '') !== 'return') return;
    if (($returnRow['status'] ?? '') === 'stocked') {
        purchasing_adjust_stock((string)($returnRow['materialId'] ?? ''), $qty);
    } else {
        $po = db_find('purchaseOrders', (string)($returnRow['poId'] ?? ''));
        if ($po) {
            $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
            // Drop the negative receipt entry this return added (same id as this return row - see
            // purchasing_grn_deduct()), rather than editing it in place, so the PO's receipt history
            // then shows only the real receive events again.
            $receipts = array_values(array_filter($receipts, fn($rc) => (string)($rc['id'] ?? '') !== $returnGrnRowId));
            $po['receipts'] = $receipts;
            $newReceived = 0.0;
            foreach ($receipts as $rc) $newReceived += (float)($rc['qty'] ?? 0);
            $po['receivedQty'] = round($newReceived, 3);
            $ordered = (float)($po['qty'] ?? 0);
            $po['pendingQty'] = max(0.0, round($ordered - $po['receivedQty'], 3));
            db_save('purchaseOrders', $po);
        }
    }
    db_delete('grn', $returnGrnRowId);
}

/** Edits an existing return IN PLACE (same `returns` row id, same `debitNotes` row id) - used only by
 *  the Inspection page's "Edit" flow, where changing the Return Qty/Reason/Amount is meant to update
 *  the SAME return it originally raised rather than leave the old one standing and raise a new one.
 *  Internally: fully reverses the return's old Recv/stock effect (same restore purchasing_grn_restore()
 *  / purchasing_po_restore_unstocked() does for a delete), re-applies the new qty exactly as raising a
 *  fresh return would (via purchasing_grn_deduct() / purchasing_po_deduct_unstocked()), then updates the
 *  same `returns`/`debitNotes` rows' own fields - so every OTHER return stays completely untouched, and
 *  this one return's identity (its ids) survives the edit. Caller wraps in db_tx(). */
function purchasing_grn_return_edit(string $returnId, float $newQty, string $newReason, float $newAmount): void {
    if ($newQty <= 0.0001) throw new InvalidArgumentException('Qty Returned must be greater than 0.');
    $r = db_find('returns', $returnId);
    if (!$r) throw new InvalidArgumentException('Return not found.');
    $poId = (string)($r['poId'] ?? '');
    $materialId = (string)($r['materialId'] ?? '');
    $grnId = (string)($r['grnId'] ?? '');
    $oldReturnGrnRowId = (string)($r['returnGrnRowId'] ?? '');
    $oldRecvQty = isset($r['recvQtyAdjusted']) ? (float)$r['recvQtyAdjusted'] : (float)($r['qty'] ?? 0);
    $oldStockQty = isset($r['stockQtyAdjusted']) ? (float)$r['stockQtyAdjusted'] : 0.0;

    if ($grnId !== '' && $oldReturnGrnRowId !== '') {
        purchasing_grn_restore($oldReturnGrnRowId, $oldRecvQty);
    } else {
        $po = db_find('purchaseOrders', $poId);
        if ($po) {
            if ($oldRecvQty > 0.0001) {
                purchasing_po_restore_unstocked($po, $oldRecvQty, $materialId, $po['item'] ?? '');
                db_save('purchaseOrders', $po);
            }
        }
        if ($oldStockQty > 0.0001 && $materialId !== '') purchasing_adjust_stock($materialId, $oldStockQty);
    }

    $newReturnGrnRowId = null;
    $newStockDelta = 0.0;
    if ($grnId !== '') {
        $grnResult = purchasing_grn_deduct($poId, $grnId, $newQty);
        $newReturnGrnRowId = $grnResult['returnGrnRowId'];
        $newStockDelta = $grnResult['stockDelta'];
        if ($newStockDelta > 0.0001) {
            db_save('stockTransactions', [
                'id' => uid('STX'), 'companyId' => $r['companyId'] ?? '', 'materialId' => $materialId, 'date' => today(),
                'qty' => $newStockDelta, 'type' => 'out', 'vendorId' => $r['vendorId'] ?? '', 'grnId' => $grnId, 'poId' => $poId,
                'item' => $r['item'] ?? '',
            ]);
        }
    } else {
        $poFresh = db_find('purchaseOrders', $poId);
        $materialFresh = db_find('rawMaterials', $materialId);
        if (!$poFresh || !$materialFresh) throw new RuntimeException('Purchase order or raw material no longer exists.');
        purchasing_po_deduct_unstocked($poFresh, $newQty, $materialId);
        db_save('purchaseOrders', $poFresh);
        $newStockDelta = max(0.0, min($newQty, round((float)($materialFresh['currentStock'] ?? 0), 3)));
        if ($newStockDelta > 0.0001) purchasing_adjust_stock($materialId, -$newStockDelta);
    }

    $r['qty'] = $newQty;
    $r['reason'] = $newReason;
    $r['debitAmount'] = $newAmount;
    $r['recvQtyAdjusted'] = $newQty;
    $r['stockQtyAdjusted'] = $newStockDelta;
    if ($newReturnGrnRowId !== null) $r['returnGrnRowId'] = $newReturnGrnRowId;
    db_save('returns', $r);

    if (!empty($r['debitNoteId'])) {
        $d = db_find('debitNotes', $r['debitNoteId']);
        if ($d) {
            $d['amount'] = $newAmount;
            $d['reason'] = $newReason;
            db_save('debitNotes', $d);
            purchasing_sync_debitnote_ledger($d['id'], 'Debit Note ' . $d['id'] . ' - ' . ($r['item'] ?? ''), $newAmount);
        }
    }
}

/** Fully undoes and deletes a return: restores the Recv/stock effect it had (same restore
 *  purchasing_grn_return_edit() does before re-applying a new qty), and removes its own `returns`,
 *  `debitNotes` and the debit note's `journalEntries` rows. Used both when "Raise Return" is unticked
 *  while editing an inspection entry that previously had one, and when that inspection entry itself is
 *  deleted (pages/grninspection.php's delete_inspection action). No-op if $returnId is blank or the
 *  return no longer exists. Caller wraps in db_tx(). */
function purchasing_return_delete(string $returnId): void {
    if ($returnId === '') return;
    $r = db_find('returns', $returnId);
    if (!$r) return;
    $returnGrnRowId = (string)($r['returnGrnRowId'] ?? '');
    $grnId = (string)($r['grnId'] ?? '');
    $recvQty = isset($r['recvQtyAdjusted']) ? (float)$r['recvQtyAdjusted'] : (float)($r['qty'] ?? 0);
    $stockQty = isset($r['stockQtyAdjusted']) ? (float)$r['stockQtyAdjusted'] : 0.0;
    if ($grnId !== '' && $returnGrnRowId !== '') {
        purchasing_grn_restore($returnGrnRowId, $recvQty);
    } else {
        $po = db_find('purchaseOrders', (string)($r['poId'] ?? ''));
        if ($po && $recvQty > 0.0001) {
            purchasing_po_restore_unstocked($po, $recvQty, (string)($r['materialId'] ?? ''), $po['item'] ?? '');
            db_save('purchaseOrders', $po);
        }
        if ($stockQty > 0.0001 && !empty($r['materialId'])) purchasing_adjust_stock((string)$r['materialId'], $stockQty);
    }
    if (!empty($r['debitNoteId'])) {
        foreach (array_filter(db_where('journalEntries', 'refId', $r['debitNoteId']), fn($j) => ($j['refType'] ?? '') === 'debitnote') as $j) db_delete('journalEntries', $j['id']);
        db_delete('debitNotes', $r['debitNoteId']);
    }
    db_delete('returns', $r['id']);
}

/** Collapses every 'in'-type stockTransactions row for $grnId down to exactly one, so the GRN's Stock
 *  Movements (IN/OUT) listing shows a single entry for this GRN's stored total rather than a growing
 *  pile of duplicate "+N IN" rows every time purchasing_grn_store_qty_edit() grows it (each growth
 *  otherwise goes through purchasing_grn_store_partial(), which - correctly, for a normal one-off Store
 *  Inventory action - always raises its own brand-new transaction row). Keeps the earliest row (oldest
 *  id) and sets its qty to the GRN's own current storedQtyTotal (the actual source of truth), deleting
 *  every other 'in' row for it; deletes the row entirely once storedQtyTotal is 0, so a fully-reversed
 *  edit (or a deleted inspection that zeroed it back out) leaves no stale "0 ... IN" entry behind. */
function purchasing_grn_consolidate_stock_in_tx(string $grnId): void {
    $grn = db_find('grn', $grnId);
    $total = round((float)($grn['storedQtyTotal'] ?? 0), 3);
    $rows = array_values(array_filter(db_where('stockTransactions', 'grnId', $grnId), fn($t) => ($t['type'] ?? '') === 'in'));
    if (!$rows) return;
    usort($rows, fn($a, $b) => strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));
    $keep = array_shift($rows);
    foreach ($rows as $extra) db_delete('stockTransactions', $extra['id']);
    if ($total <= 0.0001) {
        db_delete('stockTransactions', $keep['id']);
    } else {
        $keep['qty'] = $total;
        db_save('stockTransactions', $keep);
    }
}

/** Edits this GRN's own TOTAL Stored-to-Inventory qty (its storedQtyTotal, across every one of its own
 *  "$grnId-stored-N" split rows - there can be more than one, e.g. from separate partial-store actions
 *  over time) to exactly $newTotal - used only by the Inspection page's "Edit" flow. Growing the total
 *  reuses purchasing_grn_store_partial() for just the added portion (same behavior a normal Store
 *  Inventory action has: a new split row, the unstocked line shrinks by the same amount), then
 *  consolidates the Stock Movements entry back down to one (purchasing_grn_consolidate_stock_in_tx())
 *  so editing an inspection updates the SAME Stock Movements row instead of piling up a new one each
 *  time. Shrinking the total pulls back out of the most-recently-created split(s) first, adjusting live
 *  stock down and growing the unstocked line's own qty back up, until the new total is reached - so a
 *  single edit (or a deleted inspection, via grninspection.php) can never "lose" a different, earlier
 *  store action, only ever change this GRN's own combined total and its one Stock Movements entry to
 *  match - removed entirely once that total reaches 0. */
function purchasing_grn_store_qty_edit(string $grnId, float $newTotal): void {
    if ($newTotal < 0) throw new InvalidArgumentException('Stored Inventory Qty cannot be negative.');
    $grn = db_find('grn', $grnId);
    if (!$grn) throw new InvalidArgumentException("GRN $grnId not found.");
    $oldTotal = round((float)($grn['storedQtyTotal'] ?? 0), 3);
    $delta = round($newTotal - $oldTotal, 3);
    if (abs($delta) < 0.0005) return;

    if ($delta > 0) {
        // Growing: identical to a normal partial Store Inventory action for just the added amount -
        // purchasing_grn_store_partial() already enforces the "not more than what's still unstocked"
        // bound and keeps storedQtyTotal / status / stock / ledger all in sync.
        purchasing_grn_store_partial($grnId, $delta);
        purchasing_grn_consolidate_stock_in_tx($grnId);
        return;
    }

    // Shrinking: pull $need back out of this GRN's own split rows, most-recently-created first.
    $need = -$delta;
    $po = db_find('purchaseOrders', (string)($grn['poId'] ?? ''));
    if (!$po) throw new RuntimeException('Purchase order not found for this GRN.');
    $storePrefix = $grnId . '-stored-';

    db_tx(function () use (&$po, $grnId, $storePrefix, $need, &$grn) {
        $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
        $splitIndices = [];
        foreach ($receipts as $i => $rc) {
            if (str_starts_with((string)($rc['id'] ?? ''), $storePrefix)) $splitIndices[] = $i;
        }
        // Ids are "$grnId-stored-N" with an ever-increasing N, so sorting by id puts the most recently
        // created split last.
        usort($splitIndices, fn($a, $b) => strcmp((string)($receipts[$a]['id'] ?? ''), (string)($receipts[$b]['id'] ?? '')));

        $remaining = $need;
        foreach (array_reverse($splitIndices) as $i) {
            if ($remaining <= 0.0001) break;
            $splitQty = (float)($receipts[$i]['qty'] ?? 0);
            $take = min($splitQty, $remaining);
            if ($take > 0.0001) {
                if (!empty($grn['materialId'])) purchasing_adjust_stock((string)$grn['materialId'], -$take);
                $receipts[$i]['qty'] = round($splitQty - $take, 3);
                $remaining = round($remaining - $take, 3);
            }
        }
        $taken = round($need - $remaining, 3);
        foreach ($receipts as $i => $rc) {
            if ((string)($rc['id'] ?? '') === $grnId) { $receipts[$i]['qty'] = round((float)($rc['qty'] ?? 0) + $taken, 3); break; }
        }
        // Drop any split row this edit emptied out entirely.
        $receipts = array_values(array_filter($receipts, fn($rc) => !str_starts_with((string)($rc['id'] ?? ''), $storePrefix) || (float)($rc['qty'] ?? 0) > 0.0001));
        $po['receipts'] = $receipts;
        db_save('purchaseOrders', $po);

        $storedQtyTotal = 0.0;
        $unstockedQty = 0.0;
        foreach ($receipts as $rc) {
            $rid = (string)($rc['id'] ?? '');
            if ($rid === $grnId) $unstockedQty += (float)($rc['qty'] ?? 0);
            elseif (str_starts_with($rid, $storePrefix)) $storedQtyTotal += (float)($rc['qty'] ?? 0);
        }
        $grn['storedQtyTotal'] = round($storedQtyTotal, 3);
        $grn['status'] = ($unstockedQty <= 0.0001 && $storedQtyTotal > 0.0001) ? 'stocked' : 'pending_stock';
        db_save('grn', $grn);
    });
    // Also collapses any pre-existing duplicate 'in' rows for this GRN (e.g. left over from before this
    // consolidation existed) down to one, and removes it entirely once storedQtyTotal has reached 0 -
    // covers grninspection.php deleting an inspection entirely back down to nothing stored.
    purchasing_grn_consolidate_stock_in_tx($grnId);
}

/** Reverses the stock (only for receipts that were actually Stored to Inventory) + ledger effect of
 *  received goods for a purchase order. Caller wraps in db_tx(). */
function purchasing_po_reverse_received(array $po): void {
    if (!empty($po['receipts']) && is_array($po['receipts'])) {
        // Each receipt carries its own material (a multi-item PO can have receipts against several
        // different materials), so stock is reversed per receipt's own rawMaterialId, not lumped onto
        // a single PO-wide material.
        $stockedByMaterial = [];
        foreach ($po['receipts'] as $rc) {
            if (empty($rc['stockAdded'])) continue;
            $materialId = (string)($rc['rawMaterialId'] ?? '');
            if ($materialId === '') continue;
            $stockedByMaterial[$materialId] = ($stockedByMaterial[$materialId] ?? 0.0) + (float)($rc['qty'] ?? 0);
        }
        foreach ($stockedByMaterial as $materialId => $qty) {
            if ($qty > 0.0001) purchasing_adjust_stock($materialId, -$qty);
        }
    }
    // Remove ledger entries
    accounts_remove_entries('purchaseorder', $po['id']);
    if (!empty($po['receipts']) && is_array($po['receipts'])) {
        foreach ($po['receipts'] as $rc) {
            if (!empty($rc['id'])) accounts_remove_entries('purchaseorder_receipt', $rc['id']);
        }
    }
}

/**
 * Deducts $qty from one specific line item's own unstocked (not yet Stored to Inventory) receipts -
 * i.e. only receipts logged against $materialId, oldest first - used when a Return / Debit Note is
 * raised against goods that were received but not yet moved into stock. A multi-item PO can have
 * several different materials, so deducting is always scoped to the one being returned; it never
 * touches another line item's own receipts. Reduces the "Recv: X Kg" indicator for that item
 * (purchasing_po_line_unstocked_qty) and keeps receivedQty/pendingQty/status in sync. Caller
 * validates $qty <= purchasing_po_line_unstocked_qty($po, $materialId) beforehand and wraps in
 * db_tx(). Mutates $po in place; caller still needs to db_save() it.
 */
function purchasing_po_deduct_unstocked(array &$po, float $qty, string $materialId): float {
    if ($qty <= 0.0001) return 0.0;
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $receipts[] = [
        'id' => 'RTN-' . $po['id'] . '-' . (count($receipts) + 1) . '-' . substr(uniqid(), -5),
        'poId' => $po['id'], 'date' => today(), 'qty' => -$qty, 'rawMaterialId' => $materialId,
        'remarks' => 'Return (no specific GRN selected)', 'stockAdded' => false,
    ];
    $po['receipts'] = $receipts;
    $newReceived = 0.0;
    foreach ($receipts as $rc) $newReceived += (float)($rc['qty'] ?? 0);
    $po['receivedQty'] = round($newReceived, 3);
    $ordered = (float)($po['qty'] ?? 0);
    $po['pendingQty'] = max(0.0, round($ordered - $po['receivedQty'], 3));
    if ($po['pendingQty'] > 0.0001 && ($po['status'] ?? '') === 'received') $po['status'] = 'partial';
    return $qty;
}

/**
 * Reverses purchasing_po_deduct_unstocked(): re-adds $qty back onto the PO as a new unstocked
 * receipt (so it reappears in the "Recv: X Kg" indicator) and restores receivedQty/pendingQty.
 * Used when a Return/Debit Note that previously deducted this PO's Recv is edited or deleted.
 * Mutates $po in place; caller still needs to db_save() it, within the same db_tx().
 */
function purchasing_po_restore_unstocked(array &$po, float $qty, string $rawMaterialId, string $rawMaterialName): void {
    if ($qty <= 0.0001) return;
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    $receipts[] = [
        'id' => 'GRN-' . $po['id'] . '-R' . (count($receipts) + 1) . '-' . substr(uniqid(), -5),
        'poId' => $po['id'],
        'date' => today(),
        'qty' => round($qty, 3),
        'rate' => (float)($po['rate'] ?? 0),
        'amount' => 0, 'cgstAmount' => 0, 'sgstAmount' => 0, 'totalAmount' => 0,
        'rawMaterialId' => $rawMaterialId,
        'rawMaterialName' => $rawMaterialName,
        'vendorId' => $po['vendorId'] ?? '',
        'invoiceNo' => '', 'remarks' => 'Return reversed',
        'receivedBy' => 'System', 'createdAt' => date('Y-m-d H:i:s'),
        'stockAdded' => false,
    ];
    $po['receipts'] = $receipts;
    $before = purchasing_po_received_qty($po);
    $po['receivedQty'] = round($before + $qty, 3);
    $ordered = (float)($po['qty'] ?? 0);
    $po['pendingQty'] = max(0.0, round($ordered - $po['receivedQty'], 3));
}

/**
 * All purchase orders with at least one line item for a given raw material, for a company. Returns
 * each PO enriched with orderedQty/receivedQty/pendingQty scoped to THIS material's own line(s) only
 * - never the PO's whole blended qty/receivedQty, which would wrongly pull in other materials' pending
 * amounts on a multi-line PO - plus vendorName.
 */
function purchasing_material_po_history(string $companyId, string $materialId): array {
    $pos = array_values(array_filter(db_all('purchaseOrders'), fn($p) => ($p['companyId'] ?? '') === $companyId));
    $out = [];
    foreach ($pos as $p) {
        $lines = purchasing_po_lines($p);
        $lineOrdered = 0.0;
        $matched = false;
        foreach ($lines as $line) {
            $lineMatId = (string)($line['materialId'] ?? '');
            if ($lineMatId === $materialId) {
                $lineOrdered += (float)($line['qty'] ?? 0);
                $matched = true;
            } elseif ($lineMatId === '' && count($lines) === 1) {
                // Legacy single-item PO saved before materialId linking existed - fall back to matching
                // by item text, same as this function used to do for every PO.
                $candidate = purchasing_match_raw_material($companyId, (string)($line['item'] ?? ''), null);
                if ($candidate && ($candidate['id'] ?? '') === $materialId) {
                    $lineOrdered += (float)($line['qty'] ?? 0);
                    $matched = true;
                }
            }
        }
        if (!$matched) continue;
        $lineReceived = purchasing_po_line_received_qty($p, $materialId);
        $p['orderedQty'] = round($lineOrdered, 3);
        $p['receivedQty'] = round($lineReceived, 3);
        $p['pendingQty'] = max(0.0, round($lineOrdered - $lineReceived, 3));
        $p['vendorName'] = purchasing_vendor_name($p['vendorId'] ?? '');
        $out[] = $p;
    }
    usort($out, fn($a, $b) => strcmp((string)($b['orderDate'] ?? ''), (string)($a['orderDate'] ?? '')));
    return $out;
}

/**
 * All stock inward receipts (GRNs) for a given raw material across all purchase orders.
 * Returns sorted list by date descending.
 */
function purchasing_material_receipt_history(string $companyId, string $materialId): array {
    $pos = purchasing_material_po_history($companyId, $materialId);
    $receipts = [];
    foreach ($pos as $p) {
        $vendorName = $p['vendorName'] ?? purchasing_vendor_name($p['vendorId'] ?? '');
        if (!empty($p['receipts']) && is_array($p['receipts'])) {
            foreach ($p['receipts'] as $rc) {
                // A multi-line PO's receipts cover every material on it - only this material's own.
                if ((string)($rc['rawMaterialId'] ?? '') !== $materialId) continue;
                // This is a "Stock Inward" log - only receipt rows that have actually been Stored to
                // Inventory (stockAdded=true) belong here. A receipt still sitting received-but-not-yet-
                // stored (or a return's own negative entry) hasn't touched live stock yet, so it stays
                // out of this history - it's still visible as pending on the Purchase Order / GRN list's
                // own "Received Goods" figures instead.
                if (empty($rc['stockAdded'])) continue;
                $rc['poId'] = $p['id'];
                $rc['vendorName'] = $vendorName;
                $receipts[] = $rc;
            }
        } elseif (($p['status'] ?? '') === 'received' && (float)($p['qty'] ?? 0) > 0) {
            // Synthetic entry for legacy POs marked received before GRN logging was added
            $receipts[] = [
                'id' => 'GRN-' . $p['id'] . '-LEGACY',
                'poId' => $p['id'],
                'date' => $p['orderDate'] ?? today(),
                'qty' => (float)$p['qty'],
                'rate' => (float)($p['rate'] ?? 0),
                'amount' => round((float)$p['qty'] * (float)($p['rate'] ?? 0), 2),
                'vendorName' => $vendorName,
                'invoiceNo' => $p['referenceNo'] ?? '-',
                'receivedBy' => 'Stores',
                'rawMaterialId' => $materialId,
            ];
        }
    }
    usort($receipts, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')));
    return $receipts;
}

/**
 * Sum of pending incoming quantities on order for a raw material.
 */
function purchasing_material_incoming_qty(string $companyId, string $materialId): float {
    $pos = purchasing_material_po_history($companyId, $materialId);
    $incoming = 0.0;
    // This material's own pendingQty (set per-line above) is already 0 once its line is fully
    // received, regardless of the PO's overall blended status - no need to also gate on that status.
    foreach ($pos as $p) $incoming += (float)($p['pendingQty'] ?? 0);
    return round($incoming, 3);
}

/**
 * Create, update, or remove the journal entry pair (Dr Accounts Payable / Cr Purchase Returns) for a
 * debit note, keyed by refType=debitnote + refId=$dnId. Always looks up existing entries by that ref
 * first, so repeated calls (return edited via the return form, or the debit note edited directly on
 * pages/debitnotedetail.php) update the same two rows in place instead of posting duplicates.
 * Requires includes/modules/accounts.php to be loaded by the caller.
 */
function purchasing_sync_debitnote_ledger(string $dnId, string $narration, float $amt): void {
    $co = current_company();
    $existing = array_values(array_filter(db_where('journalEntries', 'refId', $dnId), fn($j) => ($j['refType'] ?? '') === 'debitnote'));
    if ($amt <= 0) {
        foreach ($existing as $j) db_delete('journalEntries', $j['id']);
        return;
    }
    if ($existing) {
        foreach ($existing as $j) db_save('journalEntries', array_merge($j, ['amount' => $amt, 'narration' => $narration]));
        return;
    }
    $payable = accounts_find_or_create_head('Accounts Payable', 'liability');
    $purchaseReturns = accounts_find_or_create_head('Purchase Returns', 'income');
    db_save('journalEntries', ['id' => uid('JE'), 'companyId' => $co['id'], 'date' => today(), 'accountId' => $payable['id'], 'drCr' => 'debit', 'amount' => $amt, 'narration' => $narration, 'refType' => 'debitnote', 'refId' => $dnId]);
    db_save('journalEntries', ['id' => uid('JE'), 'companyId' => $co['id'], 'date' => today(), 'accountId' => $purchaseReturns['id'], 'drCr' => 'credit', 'amount' => $amt, 'narration' => $narration, 'refType' => 'debitnote', 'refId' => $dnId]);
}

/** Custom Material Supply source types the user added (Vendor / Customer are built in). */
function ms_custom_sources(): array {
    return array_values(array_filter(array_map('strval', (array)setting_get('materialSources', [])), fn($x) => $x !== ''));
}

/** [{v,t,l}] source choices for the Material Supply form; l = built-in (cannot be edited or deleted). */
function ms_source_options(): array {
    $o = [['v' => 'Vendor', 't' => 'Vendor (we purchase raw material)', 'l' => 1], ['v' => 'Customer', 't' => 'Customer (job-work material)', 'l' => 1]];
    foreach (ms_custom_sources() as $x) $o[] = ['v' => $x, 't' => $x, 'l' => 0];
    return $o;
}

/** Purchase Order "Receipt": a Tally-style purchase voucher print (same boxed-grid language as the
 *  Tax Invoice in billing.php), showing our company as buyer/consignee and the vendor as supplier. Exits. */
function purchasing_po_print(array $p, bool $preview = false): void {
    $co = company($p['companyId'] ?? null) ?: current_company();
    $v = purchasing_vendor($p['vendorId'] ?? '');
    $qty = (float)($p['qty'] ?? 0);
    $printLines = purchasing_po_lines($p);
    $taxTotals = purchasing_po_tax_totals($p);
    $amount = $taxTotals['subtotal'];
    $cgstRate = (float)($p['cgstRate'] ?? 0);
    $sgstRate = (float)($p['sgstRate'] ?? 0);
    $cgstAmount = $taxTotals['cgstAmount'];
    $sgstAmount = $taxTotals['sgstAmount'];
    $grandTotal = $taxTotals['grandTotal'];
    $advanceAmount = round((float)($p['advanceAmount'] ?? 0), 2);
    $balanceAmount = max(0.0, round($grandTotal - $advanceAmount, 2));

    $coState = billing_gstin_state_code($co['gstin'] ?? '');
    $vState = billing_gstin_state_code($v['gstin'] ?? '');
    $coStateName = EWB_STATES[$coState] ?? '';
    $vStateName = EWB_STATES[$vState] ?? '';

    $field = function (string $label, string $value, bool $mono = false, int $colspan = 3) {
        echo '<td colspan="' . $colspan . '"><span class="lbl">' . h($label) . '</span>' . ($value !== '' ? '<br><b' . ($mono ? ' class="mono"' : '') . '>' . h($value) . '</b>' : '') . '</td>';
    };

    ob_start();
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Purchase Order <?= h($p['id']) ?></title>
<style>
  *{box-sizing:border-box;}
  <?php // Grey canvas is only for the on-screen "paper on a desk" preview look - Dompdf (actual PDF /
        // print output) renders with its default 'screen' media type, so it ignores the @media print
        // override below and would otherwise print/PDF this grey wherever the sheet falls short of a
        // full page, reading as an unfilled/cut-off page even once the content itself reaches the
        // bottom margin. ?>
  body{font-family:"DejaVu Sans",Arial,Helvetica,sans-serif;color:#000;background:<?= $preview ? '#f0f0f0' : '#fff' ?>;margin:0;font-size:11.5px;line-height:1.35;}
  .toolbar{padding:10px 20px;border-bottom:1px solid #ddd;display:flex;gap:10px;align-items:center;background:#fff;position:sticky;top:0;z-index:10;}
  .toolbar a{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border:1px solid #ccc;border-radius:6px;color:#333;text-decoration:none;font-size:12px;font-weight:600;}
  .toolbar a.print-btn{background:#c0392b;color:#fff;border-color:#c0392b;}
  .toolbar span{color:#777;font-size:11.5px;}
  /* .sheet is a flex column pinned to the full A4 printable height (297mm page - 8mm top/bottom
     @page margins = 281mm) regardless of how short the PO is, and .box (the bordered outer frame)
     is itself a flex column with flex:1, so its border always stretches down to the bottom of that
     height. The slack between a short item list and that full height is absorbed by #posItemsFiller
     - a blank row inside the items table itself (set via the script at the end of the page, which
     measures the actual rendered gap after layout) - so a short PO reads as a longer item list
     filling the sheet, rather than leaving a dead gap between the PAN line and the signature block. */
  .sheet{width:100%;margin:0;background:#fff;display:flex;flex-direction:column;min-height:281mm;}
  .box{flex:1;display:flex;flex-direction:column;}
  /* On-screen only: show the sheet at realistic A4 proportions (210mm, ~8mm inset to stand in for the
     @page print margin, which only takes effect once actually printed/PDF'd) centered on the grey
     canvas, like a real sheet of paper - instead of stretching edge-to-edge of whatever width the
     browser window happens to be, which made it look like a shrunken strip rather than a full page.
     Print output is untouched (stays full-bleed into the @page-defined printable area). */
  <?php if ($preview): ?>
  @media screen{
    .sheet{max-width:210mm;margin:16px auto;padding:8mm;box-shadow:0 2px 14px rgba(0,0,0,.2);}
  }
  <?php endif; ?>
  .doc-title{text-align:center;font-weight:700;font-size:12.5px;letter-spacing:.5px;padding:3px 8px;}
  /* A plain table (not flexbox - Dompdf doesn't reliably render display:flex; it was collapsing the
     logo/brand/title into stacked lines instead of sitting side by side) for the dark letterhead banner. */
  .doc-letterhead{width:100%;border-collapse:collapse;background:#1c1c1c;border-radius:4px;margin-bottom:8px;}
  .doc-letterhead td{border:0;padding:8px 14px;color:#fff;vertical-align:middle;}
  .doc-letterhead .brand-cell{width:1%;white-space:nowrap;}
  .doc-letterhead .brand-inner{border:0;border-collapse:collapse;}
  .doc-letterhead .brand-inner td{border:0;padding:0;vertical-align:middle;}
  .doc-letterhead .sq{width:28px;height:28px;border-radius:7px;background:linear-gradient(135deg,#ff8a3d,#e8590c);text-align:center;font-size:11px;font-weight:800;color:#fff;}
  .doc-letterhead .sq img{width:28px;height:28px;object-fit:cover;}
  .doc-letterhead .brand-label{font-size:15px;font-weight:700;padding-left:8px !important;white-space:nowrap;}
  .doc-letterhead .doc-title-label{font-size:18px;font-weight:800;letter-spacing:.3px;text-align:right;}
  @media print{.doc-letterhead{-webkit-print-color-adjust:exact;print-color-adjust:exact;}}
  .box{border:1.5pt solid #000;}
  .t{width:100%;border-collapse:collapse;}
  .t td,.t th{border:1.5pt solid #000;padding:3px 6px;font-size:11px;vertical-align:top;overflow-wrap:anywhere;word-break:break-word;}
  .t th{font-weight:700;text-align:left;background:#f0f0f0;}
  /* The .box div already draws the outer frame, so every row's outer-edge cell suppresses its own
     matching border - otherwise it stacks a second line directly against the box's border. */
  .items-table tr>*:first-child{border-left:none;}
  .items-table tr>*:last-child{border-right:none;}
  .center{text-align:center;} .right{text-align:right;} .mono{font-variant-numeric:tabular-nums;} .italic{font-style:italic;}
  .company-name{font-weight:800;font-size:14px;letter-spacing:.1px;}
  .lbl{font-size:9.5px;font-weight:400;color:#555;}
  .grand td{font-weight:800;}
  .meta td{padding:3px 6px;}
  .meta tr:first-child td{border-top:none;}
  .meta td:first-child{border-left:none;}
  .meta td:last-child{border-right:none;}
  .footer-note{text-align:center;font-weight:700;font-size:10.5px;letter-spacing:.3px;color:#000;padding:6px 0 0;}
  @page{size:A4 portrait;margin:8mm;}
  @media print{
    html,body{margin:0;padding:0;background:#fff;}
    .toolbar{display:none;}
    .t td,.t th{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .t th{background:#f0f0f0 !important;}
  }
</style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= h($_SERVER['HTTP_REFERER'] ?? url('purchaseorderdetail', ['id' => $p['id']])) ?>" data-back>&larr; Back</a>
    <span>This is an A4 preview. Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <div class="sheet">
    <table class="doc-letterhead"><tr>
      <td class="brand-cell">
        <table class="brand-inner"><tr>
          <td class="sq"><?php if (!empty($co['logo'])): ?><img src="<?= h($co['logo']) ?>"><?php else: ?><?= h(strtoupper(substr((string)($co['code'] ?? 'TG'), 0, 2))) ?><?php endif; ?></td>
          <td class="brand-label"><?= h($co['name'] ?? 'Turbo Group ERP') ?></td>
        </tr></table>
      </td>
      <td class="doc-title-label">Purchase Order</td>
    </tr></table>
    <div class="box">
      <!-- Header: company info left, PO metadata right. The outer .box div already draws the frame,
           so this table's outer-facing cell edges suppress their own border - otherwise each one
           would stack a second line directly against the box's border instead of sharing one line.
           Both cells also suppress their own bottom border: the left cell (Invoice/Consignee/Supplier)
           and the right cell (a NESTED meta table) rarely end up exactly the same rendered height, so
           relying on "both cells' bottom borders line up" leaves a disconnected stub wherever they
           don't - the items table's own top border (a single row of plain cells, not a nested table,
           so it always renders at one consistent height) draws that boundary line instead. -->
      <table class="t hdr-table" style="table-layout:fixed">
        <colgroup><col style="width:50%"><col style="width:50%"></colgroup>
        <tr>
          <td style="padding:0;vertical-align:top;border-top:none;border-left:none;border-bottom:none">
            <div style="padding:4px 6px">
              <span class="lbl">Invoice To</span>
              <div class="company-name" style="margin-top:2px"><?= h($co['name'] ?? '') ?></div>
              <?php if (!empty($co['address'])): ?><div><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
              <?php if (!empty($co['gstin'])): ?><div style="margin-top:3px">GSTIN/UIN: <b><?= h($co['gstin']) ?></b></div><?php endif; ?>
              <?php if ($coState): ?><div>State Name: <?= h($coStateName) ?>, Code: <?= h($coState) ?></div><?php endif; ?>
            </div>
            <div style="padding:4px 6px;border-top:1.5pt solid #000">
              <span class="lbl">Consignee (Ship to)</span>
              <div style="font-weight:700;font-size:12px;margin-top:2px"><?= h($co['name'] ?? '') ?></div>
              <?php if (!empty($co['address'])): ?><div><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
              <?php if (!empty($co['gstin'])): ?><div style="margin-top:3px">GSTIN/UIN: <b><?= h($co['gstin']) ?></b></div><?php endif; ?>
              <?php if ($coState): ?><div>State Name: <?= h($coStateName) ?>, Code: <?= h($coState) ?></div><?php endif; ?>
            </div>
            <div style="padding:4px 6px;border-top:1.5pt solid #000">
              <span class="lbl">Supplier (Bill from)</span>
              <div style="font-weight:700;font-size:12px;margin-top:2px"><?= h($v['name'] ?? '-') ?></div>
              <?php if (!empty($v['contactPerson'])): ?><div>Attn: <?= h($v['contactPerson']) ?></div><?php endif; ?>
              <?php if (!empty($v['address'])): ?><div><?= nl2br(h($v['address'])) ?></div><?php endif; ?>
              <?php $vCityStatePin = implode(', ', array_filter([$v['city'] ?? '', $v['state'] ?? '', $v['pincode'] ?? ''])); ?>
              <?php if ($vCityStatePin !== ''): ?><div><?= h($vCityStatePin) ?></div><?php endif; ?>
              <?php if (!empty($v['gstin'])): ?><div style="margin-top:3px">GSTIN/UIN: <b><?= h($v['gstin']) ?></b></div><?php endif; ?>
              <?php if (!empty($v['pan'])): ?><div>PAN: <b><?= h($v['pan']) ?></b></div><?php endif; ?>
              <?php if ($vState): ?><div>State Name: <?= h($vStateName) ?>, Code: <?= h($vState) ?></div><?php endif; ?>
            </div>
          </td>
          <td style="padding:0;vertical-align:top;border-top:none;border-right:none;border-bottom:none">
            <table class="t meta" style="border:0;table-layout:fixed">
              <colgroup><col style="width:16.66%"><col style="width:16.67%"><col style="width:16.67%"><col style="width:16.66%"><col style="width:16.67%"><col style="width:16.67%"></colgroup>
              <tr>
                <?php $field('Voucher No.', $p['id'], true, 2); ?>
                <?php $field('Mode/Terms of Payment', $p['paymentTerms'] ?? '', false, 2); ?>
                <?php $field('Dated', fmt_date($p['orderDate'] ?? ''), false, 2); ?>
              </tr>
              <tr><?php $field('Reference No. & Date.', $p['referenceNo'] ?? ''); ?><?php $field('Other References', $p['otherReferences'] ?? ''); ?></tr>
              <tr><?php $field('Dispatched through', $p['dispatchedThrough'] ?? '', true); ?><?php $field('Destination', $p['destination'] ?? ''); ?></tr>
              <tr><td colspan="6" style="border-bottom:none"><span class="lbl">Terms of Delivery</span></td></tr>
            </table>
          </td>
        </tr>
      </table>
      <!-- Items table. Its header row's own top border is the single source of the line closing off
           the header box above (see the hdr-table comment), so it's left enabled here - a
           "border-top:none" on the <table> itself has no effect (tables carry no visible border of
           their own, only their cells do). -->
      <table class="t items-table" id="posItemsTable">
        <thead><tr>
          <th style="width:5%">Sl<br>No</th>
          <th>Description of Goods</th>
          <th style="width:13%">Due on</th>
          <th class="right" style="width:11%">Quantity</th>
          <th class="right" style="width:11%">Rate</th>
          <th class="center" style="width:6%">per</th>
          <th class="right" style="width:13%">Amount (₹)</th>
        </tr></thead>
        <tbody>
          <?php foreach ($printLines as $pli => $pline):
              $plQty = (float)($pline['qty'] ?? 0);
              $plRate = (float)($pline['rate'] ?? 0);
              $plAmount = round($plQty * $plRate, 2);
          ?>
          <tr>
            <td class="center"><?= $pli + 1 ?></td>
            <td><?= h((string)($pline['item'] ?? '')) ?></td>
            <td><?= !empty($p['expectedDate']) ? h(fmt_date($p['expectedDate'])) : '-' ?></td>
            <td class="right mono"><?= h(purchasing_num($plQty)) ?> Kg</td>
            <td class="right mono"><?= h(indian_number($plRate)) ?></td>
            <td class="center">Kg</td>
            <td class="right mono"><?= h(indian_number($plAmount)) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php // CGST/SGST/Total rows below deliberately use every cell's plain default border (no
          // per-side "none" overrides) - mixing "none" with a default solid border on adjacent cells
          // is exactly what caused the vertical grid lines to show small gaps at row seams in
          // border-collapse mode. A uniform grid has no such mismatch to resolve. ?>
          <?php if ($cgstAmount > 0): ?>
          <tr>
            <td></td>
            <td class="right italic">Output CGST <?= h(purchasing_num($cgstRate)) ?>%</td>
            <td></td>
            <td></td>
            <td class="right mono"><?= h(purchasing_num($cgstRate)) ?>%</td>
            <td></td>
            <td class="right mono"><?= h(indian_number($cgstAmount)) ?></td>
          </tr>
          <?php endif; ?>
          <?php if ($sgstAmount > 0): ?>
          <tr>
            <td></td>
            <td class="right italic">Output SGST <?= h(purchasing_num($sgstRate)) ?>%</td>
            <td></td>
            <td></td>
            <td class="right mono"><?= h(purchasing_num($sgstRate)) ?>%</td>
            <td></td>
            <td class="right mono"><?= h(indian_number($sgstAmount)) ?></td>
          </tr>
          <?php endif; ?>
          <!-- Filler row: height set by the script at the end of the page to whatever's left of the
               A4 sheet, so the items table itself (not a gap further down the page) absorbs the slack
               on a short PO. -->
          <tr id="posItemsFiller">
            <td colspan="7" style="border-left:none;border-right:none;border-top:none;border-bottom:none;height:0;padding:0"></td>
          </tr>
          <!-- Total row: plain default border on every cell, same reasoning as the CGST/SGST rows above. -->
          <tr>
            <td colspan="3"></td>
            <td class="right mono"><b><?= h(purchasing_num($qty)) ?> Kg</b></td>
            <td colspan="2" class="right" style="white-space:nowrap"><b>Total</b></td>
            <td class="right mono"><b>₹ <?= h(indian_number($grandTotal)) ?></b></td>
          </tr>
          <?php if ($advanceAmount > 0.005): ?>
          <tr>
            <td colspan="4"></td>
            <td colspan="2" class="right" style="white-space:nowrap">Advance Amount Paid</td>
            <td class="right mono">− ₹ <?= h(indian_number($advanceAmount)) ?></td>
          </tr>
          <tr>
            <td colspan="4"></td>
            <td colspan="2" class="right" style="white-space:nowrap"><b>Balance Amount</b></td>
            <td class="right mono"><b>₹ <?= h(indian_number($balanceAmount)) ?></b></td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
      <!-- Amount in words. The table above already draws this boundary line (its Total row's own
           bottom border), so both cells here suppress their own top border - a "border-top:none" on
           the <table> tag itself has no effect, since a <table> element has no visible border of its
           own in this template, only its cells do. Omitted on the receipt preview ($preview), shown
           only on the PDF/print export. -->
      <?php if (!$preview): ?>
      <table class="t" style="table-layout:fixed;page-break-inside:avoid;break-inside:avoid">
        <tr>
          <td style="border-left:none;border-right:none;border-top:none;width:80%">
            <span class="lbl">Amount Chargeable (in words)</span>
            <div style="font-weight:700;margin-top:2px;font-size:11px"><?= h(billing_amount_in_words($grandTotal)) ?></div>
          </td>
          <td class="right italic" style="border-right:none;border-top:none;vertical-align:bottom;width:20%">E. &amp; O.E.</td>
        </tr>
      </table>
      <?php endif; ?>
      <!-- PAN -->
      <?php $pan = billing_gstin_pan($co['gstin'] ?? ''); ?>
      <?php if ($pan): ?>
      <table class="t" style="page-break-inside:avoid;break-inside:avoid">
        <tr><td style="border-left:none;border-right:none;border-top:none;border-bottom:none"><span class="lbl">Company's PAN</span> : <b class="mono"><?= h($pan) ?></b></td></tr>
      </table>
      <?php endif; ?>
      <!-- Signature section. "Prepared by" / "Verified by" / "Authorised Signatory" are each preceded
           by a fixed-height blank spacer div so all three labels land on the same line - the third
           cell's spacer is shortened by the height of its extra "for <company>" line above it, so
           that line doesn't push its label lower than the other two. Deliberately plain block divs
           with explicit pixel heights (no %-height/flex trick on the div) - a percentage height on a
           direct child of a <td> isn't a reliable sizing context across browsers/print engines and
           was rendering the column divider borders with a visible kink partway down. -->
      <table class="t" style="border-top:none;page-break-inside:avoid;break-inside:avoid;table-layout:fixed">
        <tr>
          <td style="width:34%;border-left:none;padding:9px 6px 6px;vertical-align:top">
            <div style="height:38px"></div>
            <div style="font-size:10.5px;line-height:1.3">Prepared by</div>
          </td>
          <td style="width:33%;border-left:none;padding:9px 6px 6px;vertical-align:top">
            <div style="height:38px"></div>
            <div style="font-size:10.5px;line-height:1.3">Verified by</div>
          </td>
          <td style="width:33%;border-left:none;border-right:none;padding:9px 6px 6px;vertical-align:top" class="right">
            <div style="font-size:10.5px;line-height:1.3">for <b><?= h($co['name'] ?? '') ?></b></div>
            <div style="height:24px"></div>
            <div style="font-size:10.5px;line-height:1.3">Authorised Signatory</div>
          </td>
        </tr>
      </table>
    </div>
    <div class="footer-note">SUBJECT TO COIMBATORE JURISDICTION</div>
  </div>
  <script>
    // Stretches the items table's filler row so the table itself reaches down to the bottom of the
    // sheet (above the signature block), instead of leaving the slack as a blank gap further down
    // the page. Measured after layout since it depends on the rendered height of every other row/
    // table on the sheet, which varies with item count, GST lines, PAN presence, etc.
    //
    // Recomputed on 'beforeprint' (not just 'load') because the on-screen layout and the print
    // layout are different boxes: the @media screen rule gives .sheet its own padding/centering for
    // the "paper on a desk" preview look, which print doesn't have (print uses the @page margin
    // instead). A shortfall measured once at 'load', against the smaller screen-mode box, undersizes
    // the filler for the taller print-mode box, leaving a dead gap between the signature block and
    // the bottom border once actually printed/PDF'd even though the on-screen preview looked full.
    function sizePosItemsFiller() {
      var box = document.querySelector('.box');
      var filler = document.getElementById('posItemsFiller');
      if (!box || !filler) return;
      filler.firstElementChild.style.height = '0px';
      var sum = 0;
      box.querySelectorAll(':scope > table').forEach(function (t) { sum += t.getBoundingClientRect().height; });
      var shortfall = box.getBoundingClientRect().height - sum;
      if (shortfall > 0) filler.firstElementChild.style.height = shortfall + 'px';
    }
    window.addEventListener('beforeprint', sizePosItemsFiller);
    window.addEventListener('load', function () {
      sizePosItemsFiller();
      <?php if ($preview): ?>
      // Two animation-frame ticks force the browser to fully relayout/repaint after the filler
      // height change above before print() rasterizes the page - calling print() in the same tick
      // as the DOM mutation let the print preview (Ctrl+P panel) capture a stale layout pass where
      // the box's border hadn't grown to match the now-taller items table yet, so the border looked
      // like it stopped short of the signature row even though the live page was already correct.
      // The 'beforeprint' listener above then re-measures against the actual print-mode box once
      // print() below triggers it.
      requestAnimationFrame(function () { requestAnimationFrame(function () { window.print(); }); });
      <?php endif; ?>
    });
  </script>
</body></html>
    <?php
    // Preview: show the live HTML page in the browser (working Back link + "Print / Save PDF" button
    // triggering the native print dialog), same as billing_invoice_print_preview(). Non-preview: render
    // the same markup to an actual downloadable PDF via pdf_stream()/Dompdf, which also strips the
    // toolbar first since it has no meaning inside a static PDF file.
    if ($preview) {
        echo ob_get_clean();
        exit;
    }
    pdf_stream('Purchase Order ' . $p['id'], ob_get_clean(), '', 'a4', 'portrait', true);
}
