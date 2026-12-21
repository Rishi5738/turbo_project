<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$listUrl = url('grn', ['tab' => 'grn', 'source' => 'ms']);
$grnId = (string)get('id');
$grn = $grnId !== '' ? db_find('msGrn', $grnId) : null;
if (!$grn || ($grn['companyId'] ?? '') !== $co['id']) {
    flash_error('GRN not found.');
    redirect($listUrl);
}
$m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
if (!$m) {
    flash_error('Material supply entry not found for this GRN.');
    redirect($listUrl);
}
$lineIndex = (int)($grn['lineIndex'] ?? 0);
$lines = ms_line_items($m);
$itemName = $grn['item'] ?? (string)($lines[$lineIndex]['material'] ?? '-');
$unit = $grn['unit'] ?? (string)($lines[$lineIndex]['unit'] ?? 'Kg');
$selfUrl = url('msgrninspection', ['id' => $grn['id']]);

// This GRN row's own current remaining qty - everything not yet returned or stored - is the cap every
// quantity on this page is validated against, except Qty Returned when a different sibling GRN is
// picked below via "Select GRN (Optional)" (that one's own remaining qty applies instead). This row's
// own 'qty' is always its full original received amount (never mutated by a return or a store, same as
// the Purchase Order side's own grn.qty) - so remaining is always derived from it minus returnedQty and
// storedQtyTotal, never read directly as "what's left".
$remainingQty = round((float)($grn['qty'] ?? 0) - (float)($grn['returnedQty'] ?? 0) - (float)($grn['storedQtyTotal'] ?? 0), 3);
$stocked = ($grn['status'] ?? 'pending_stock') === 'stocked';
$completed = $stocked || $remainingQty <= 0.0001;

// Removes one saved inspection log entry, and undoes everything it raised - mirrors
// pages/grninspection.php's own delete_inspection action: its own linked return (if any, via
// ms_return_delete()), and whatever it stored to Inventory/Stock (via ms_grn_store_for_inspection(),
// zeroing out just THIS entry's own dedicated stock-movement row - every other inspection entry's own
// contribution to this same GRN is untouched).
if (is_post() && post('action') === 'delete_inspection') {
    csrf_verify();
    $delId = (string)post('inspId');
    $delRec = $delId !== '' ? db_find('inspections', $delId) : null;
    if (!$delRec || ($delRec['companyId'] ?? '') !== $co['id'] || ($delRec['grnId'] ?? '') !== $grnId) {
        flash_error('Inspection record not found.');
    } else {
        $delStoredQty = round((float)($delRec['storedQty'] ?? 0), 3);
        try {
            db_tx(function () use ($delRec, $delId, $grnId) {
                if (!empty($delRec['returnId'])) ms_return_delete((string)$delRec['returnId']);
                ms_grn_store_for_inspection($grnId, $delId, 0.0);
                db_delete('inspections', $delId);
            });
            $msg = 'Inspection record deleted.';
            if (!empty($delRec['returnId'])) $msg .= ' Its linked Return was also reversed and removed.';
            if ($delStoredQty > 0.0001) $msg .= ' ' . purchasing_num($delStoredQty) . ' ' . $unit . ' was taken back out of Inventory / Stock.';
            flash_success($msg);
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
    }
    redirect($selfUrl);
}

if (is_post() && post('action') === 'save_inspection') {
    csrf_verify();
    // "Inspection Edit": when set, Save updates the SAME inspection/return/store-inventory entries
    // instead of raising new ones - see ms_grn_return_edit()/ms_grn_store_qty_edit(). Mirrors
    // pages/grninspection.php's own editInspectionId/editReturnId handling.
    $editInspectionId = trim((string)post('editInspectionId'));
    $editReturnId = trim((string)post('editReturnId'));
    // "Inspection Edit": reached via the GRN list's own "Edit" action (?edit=1) - edits an existing saved
    // inspection entry in place instead of raising a new one. Receipt Details (Date/Qty/Invoice/Remarks)
    // is never edited from this form any more - only via its own Save button further above, which posts
    // separately to the GRN list's "Edit GRN" handler (pages/grn.php's edit_grn action) - mirrors the
    // Purchase Order Inspection screen exactly, so the "nothing left to inspect" guard below only applies
    // outside edit mode, same as there.
    $editMode = post('editMode') === '1';
    $redirectUrl = $editMode ? url('msgrninspection', ['id' => $grn['id'], 'edit' => 1]) : $selfUrl;
    if ($completed && !$editMode) {
        flash_error('Nothing left to inspect on this GRN - it has already been fully returned or stored.');
        redirect($redirectUrl);
    }
    $inspector = trim((string)post('inspector'));
    $inspDate = trim((string)post('inspDate'));
    $remarks = trim((string)post('remarks'));
    $raiseReturn = post('raiseReturn') === '1';
    $returnGrnId = trim((string)post('returnGrnId'));
    $returnQtyRaw = trim((string)post('returnQty'));
    $returnReason = trim((string)post('returnReason'));

    $inspectedQtyRaw = trim((string)post('inspectedQty'));

    $errors = [];
    // Receipt Details is never edited from this page any more - only via its own Save button further
    // above - so every cap below is always against this GRN's actual current Received Qty.
    $recvQtyFloat = $remainingQty;
    // Editing an existing inspection entry: its own old Returned/Stored Qty are still baked into
    // $remainingQty above (they're only reversed server-side once the save transaction below actually
    // runs) - add them back here, same as pages/grninspection.php's own capQty adjustment, so re-entering
    // (or increasing) either figure on the same entry isn't blocked by its own prior contribution.
    $existingInspForEdit = ($editMode && $editInspectionId !== '') ? db_find('inspections', $editInspectionId) : null;
    if ($existingInspForEdit) {
        $recvQtyFloat = round($recvQtyFloat + (float)($existingInspForEdit['storedQty'] ?? 0) + (float)($existingInspForEdit['returnedQty'] ?? 0), 3);
    }

    if (mb_strlen($inspector) > 150) $errors[] = 'Inspector name must be at most 150 characters.';
    if ($inspDate !== '' && ($e = validate_date($inspDate, false, 'Inspection date'))) $errors[] = $e;
    if (mb_strlen($remarks) > 1000) $errors[] = 'Remarks must be at most 1000 characters.';
    if (($e = purchasing_num_error($inspectedQtyRaw, 'Inspected Qty', 0, $recvQtyFloat, true, true)) !== null) $errors[] = $e;
    $inspectedQty = $inspectedQtyRaw !== '' && is_numeric($inspectedQtyRaw) ? (float)$inspectedQtyRaw : $recvQtyFloat;

    // "Select GRN (Optional)": a return can be raised against any sibling GRN of this same Material
    // Supply line (not just this one), same as the Purchase Order Inspection screen's own "Select GRN"
    // picker - defaults to this GRN itself when left blank.
    $targetGrnId = $returnGrnId !== '' ? $returnGrnId : $grn['id'];
    $targetGrn = ($targetGrnId === $grn['id']) ? $grn : db_find('msGrn', $targetGrnId);
    $targetGrnValid = $targetGrn
        && (string)($targetGrn['companyId'] ?? '') === $co['id']
        && (string)($targetGrn['materialSupplyId'] ?? '') === (string)$m['id']
        && (int)($targetGrn['lineIndex'] ?? -1) === $lineIndex;
    // The selected GRN IS this one, and its own Received Qty is being changed in this same submit - use
    // the new value (not yet saved) rather than the stale one still on $targetGrn.
    $targetGrnQty = ($targetGrnValid && $targetGrnId === $grn['id']) ? $recvQtyFloat : (float)($targetGrn['qty'] ?? 0);
    // Qty Returned is further capped at Inspected Qty when the selected GRN IS this one (you can't
    // return more than you inspected) - same as the Purchase Order Inspection screen - but not when a
    // different sibling GRN is picked, since Inspected Qty only ever applies to this GRN's own line.
    $returnCap = ($targetGrnId === $grn['id'] && $inspectedQty > 0.0001) ? min($targetGrnQty, $inspectedQty) : $targetGrnQty;
    $returnQty = 0.0;
    if ($raiseReturn) {
        if (!$targetGrnValid) {
            $errors[] = 'Selected GRN was not found for this material supply entry.';
        } else {
            if (($e = purchasing_num_error($returnQtyRaw, 'Qty Returned', 0, $returnCap, true, true)) !== null) $errors[] = $e;
        }
        if (($e = purchasing_len_error($returnReason, 'Reason', 500)) !== null) $errors[] = $e;
        $returnQty = $returnQtyRaw !== '' ? (float)$returnQtyRaw : 0.0;
    }
    // Stored Inventory Qty is a read-only, auto-computed field on the form (Inspected Qty minus Qty
    // Returned), same as the Purchase Order Inspection screen - recomputed here server-side too rather
    // than trusted from the posted value, since that's the actual source of truth.
    $storedQty = $inspectedQty > 0.0001 ? max(0.0, round($inspectedQty - ($raiseReturn ? $returnQty : 0.0), 3)) : 0.0;

    // Inspection Report / Photo: required on every save (at least one file), same rule (5 MB each,
    // PDF/JPG/PNG) as the Purchase Order Inspection screen - multiple files are supported.
    [$reportFilesData, $reportFileErr] = purchasing_read_uploaded_files('reportFile', 5 * 1024 * 1024,
        ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'], 'Inspection Report / Photo');
    if ($reportFileErr) {
        $errors[] = $reportFileErr;
    } elseif (!$reportFilesData) {
        $errors[] = 'Inspection Report / Photo is required.';
    }

    if ($errors) {
        flash_error(implode(' ', $errors));
        redirect($redirectUrl);
    }

    try {
        db_tx(function () use ($co, $grn, $m, $lineIndex, $itemName, $unit, $inspector, $inspDate, $remarks, $recvQtyFloat, $inspectedQty, $raiseReturn, $targetGrnId, $returnQty, $returnReason, $storedQty, $reportFilesData, $editMode, $editInspectionId, $editReturnId) {
            $inspId = ($editMode && $editInspectionId !== '') ? $editInspectionId : uid('INSP');
            // Which return (if any) this inspection entry ends up linked to, so Delete and a later Edit
            // can find it again by inspections.returnId instead of guessing.
            $linkedReturnId = ($editMode && $editReturnId !== '') ? $editReturnId : null;

            if ($raiseReturn && $returnQty > 0.0001) {
                if ($editMode && $editReturnId !== '') {
                    // Update the SAME return this inspection originally raised - see ms_grn_return_edit()
                    // for exactly what it reverses and re-applies.
                    ms_grn_return_edit($editReturnId, $returnQty, $returnReason);
                } else {
                    $linkedReturnId = ms_grn_deduct($targetGrnId, $returnQty, $returnReason, $inspDate);
                }
            } elseif ($editMode && $editReturnId !== '') {
                // "Raise Return" was unticked while editing an entry that previously had one - fully
                // undo it.
                ms_return_delete($editReturnId);
                $linkedReturnId = null;
            }

            // Every saved inspection entry keeps its OWN dedicated Stock Movements row for whatever it
            // stores (ms_grn_store_for_inspection(), keyed by this entry's own $inspId) - never merged
            // into a single running GRN total - so editing or deleting one entry only ever touches its
            // own row, and every other inspection's own contribution to this same GRN stays untouched.
            ms_grn_store_for_inspection($grn['id'], $inspId, $storedQty);
            db_save('inspections', [
                'id' => $inspId,
                'companyId' => $co['id'],
                'source' => 'ms',
                'grnId' => $grn['id'],
                'materialSupplyId' => $m['id'],
                'soId' => $m['soId'] ?? '',
                'lineIndex' => $lineIndex,
                'item' => $itemName,
                'unit' => $unit,
                'date' => $inspDate !== '' ? $inspDate : today(),
                'inspector' => $inspector,
                'remarks' => $remarks,
                'receivedQty' => $recvQtyFloat,
                'inspectedQty' => $inspectedQty,
                'returnedQty' => $raiseReturn ? $returnQty : 0.0,
                'storedQty' => $storedQty,
                'reportFiles' => $reportFilesData,
                'returnId' => $linkedReturnId,
            ]);
        });
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
        redirect($redirectUrl);
    }

    $msg = $editMode ? 'Inspection updated.' : 'Inspection saved.';
    if ($raiseReturn && $returnQty > 0.0001) $msg .= ' Return logged to Material Supply.';
    if ($storedQty > 0.0001) $msg .= ' Stored to inventory.';
    flash_success($msg);
    redirect($editMode ? $redirectUrl : $listUrl);
}

// Every GRN logged against this same Material Supply entry + line item, each with its own remaining
// qty - same "Select GRN (Optional)" picker the Purchase Order Inspection screen offers, so a return
// here can be traced to one exact receipt instead of always this GRN alone.
$grnOptions = [];
foreach (db_where('msGrn', 'materialSupplyId', $m['id']) as $row) {
    if ((int)($row['lineIndex'] ?? -1) !== $lineIndex) continue;
    // A partial "Store Inventory" split row ("<id>-stored-N", see ms_grn_store_partial()) is never a
    // receipt anyone logged and is always already fully stocked - never offer it as a return target
    // (ms_grn_deduct() itself would reject it anyway once stocked), same as it's left off the GRN list.
    if (str_contains((string)($row['id'] ?? ''), '-stored-')) continue;
    if (($row['status'] ?? 'pending_stock') === 'stocked' && $row['id'] !== $grn['id']) continue;
    $rowRemaining = round((float)($row['qty'] ?? 0), 3);
    if ($rowRemaining <= 0.0001 && $row['id'] !== $grn['id']) continue;
    $grnOptions[] = ['id' => (string)$row['id'], 'remaining' => purchasing_num($rowRemaining)];
}

// Every inspection ever saved against this GRN - a brand-new row per Save, never overwritten, so the
// full history stays visible and survives a refresh.
$savedInspections = db_where('inspections', 'grnId', $grn['id']);
usort($savedInspections, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
$pg = paginate($savedInspections, 10);

// Unrelated to Receipt Details, which now has its own always-editable form/Save button further below,
// same as the Purchase Order Inspection screen - this only governs editing an existing saved inspection
// entry (reached via the GRN list's own "Edit" action, ?edit=1).
$editMode = get('edit') === '1';
// In edit mode, prefill the inspection entry form below with whichever saved inspection the user
// clicked Edit on (?inspId=...), or the most recently saved one when no inspId is given - mirrors
// pages/grninspection.php's own $prefillInsp.
$editInspId = (string)get('inspId');
$prefillInsp = null;
if ($editMode && $savedInspections) {
    if ($editInspId !== '') {
        foreach ($savedInspections as $r) { if ((string)($r['id'] ?? '') === $editInspId) { $prefillInsp = $r; break; } }
    }
    if (!$prefillInsp) $prefillInsp = $savedInspections[0];
}
// The inspection entry being edited carries its own returnId (see save_inspection above) - use THAT
// specific return, not just whichever return on this GRN happens to be newest, so editing one entry
// never accidentally shows/edits a different entry's return.
$existingReturn = ($editMode && $prefillInsp && !empty($prefillInsp['returnId'])) ? db_find('msReturns', (string)$prefillInsp['returnId']) : null;
// Same addback as the save_inspection handler's own $recvQtyFloat adjustment, applied here too so the
// form's own "(Remainder: X)" hint and every field's max="" actually matches what Save will allow,
// instead of understating it by this entry's own already-baked-in old contribution.
$displayRemainingQty = $remainingQty;
if ($editMode && $prefillInsp) {
    $displayRemainingQty = round($displayRemainingQty + (float)($prefillInsp['storedQty'] ?? 0) + (float)($prefillInsp['returnedQty'] ?? 0), 3);
}
$otherReceivedForEdit = 0.0;
foreach (($m['receipts'] ?? []) as $rc) {
    if (($rc['id'] ?? '') !== $grn['id'] && (int)($rc['lineIndex'] ?? -1) === $lineIndex) $otherReceivedForEdit += (float)($rc['qty'] ?? 0);
}
$lineQtyForEdit = (float)($lines[$lineIndex]['qty'] ?? 0);
$editMaxQty = max((float)($grn['qty'] ?? 0), round($lineQtyForEdit - $otherReceivedForEdit, 3));

layout_start('grn');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= h($grn['id']) ?></div></div>
      </div>
    </div>
    <!-- This GRN's own receipt info, always an editable form with its own Save button - same "Edit GRN"
         handler (pages/grn.php's edit_grn action -> ms_grn_edit()) the GRN list's own Edit GRN modal
         uses, just reachable from two different pages. returnTo=inspection brings Save back here instead
         of the GRN list. Mirrors the Purchase Order Inspection screen's own Receipt Details card exactly. -->
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Receipt Details</div>
      <form method="post" action="<?= h(url('grn', ['tab' => 'grn', 'source' => 'ms'])) ?>" id="receiptDetailsForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="edit_grn">
        <input type="hidden" name="id" value="<?= h($grn['id']) ?>">
        <input type="hidden" name="returnTo" value="inspection">
        <div class="row g-3 mb-2">
          <div class="col-6"><label class="form-label">GRN NO.</label><input class="form-control mono" value="<?= h($grn['id']) ?>" disabled></div>
          <div class="col-6"><label class="form-label">ITEM</label><input class="form-control" value="<?= h($itemName) ?>" disabled></div>
          <div class="col-6">
            <label class="form-label">RECEIVED QTY (<?= h($unit) ?>) *</label>
            <input type="number" step="any" min="0.001" max="<?= h($editMaxQty) ?>" class="form-control" name="qty" id="grnEditQtyInput" value="<?= h(purchasing_num((float)($grn['qty'] ?? 0))) ?>" required>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Up to <?= h(purchasing_num($editMaxQty)) ?> <?= h($unit) ?> - this item's own remaining pending, including what's already logged here.</div>
          </div>
          <div class="col-6"><label class="form-label">RECEIVED DATE</label><input type="date" class="form-control" name="date" value="<?= h($grn['date'] ?? '') ?>"></div>
          <div class="col-6"><label class="form-label">INVOICE / DC NO.</label><input type="text" class="form-control" name="invoiceNo" value="<?= h($grn['invoiceNo'] ?? '') ?>"></div>
          <div class="col-6"><label class="form-label">RECEIVED BY</label><input class="form-control" value="<?= h(($grn['receivedBy'] ?? '') ?: '-') ?>" disabled></div>
          <div class="col-12"><label class="form-label">REMARKS</label><input type="text" class="form-control" name="remarks" value="<?= h($grn['remarks'] ?? '') ?>"></div>
        </div>
        <div class="d-flex gap-2 mt-2">
          <button type="submit" class="btn btn-pp"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
        </div>
      </form>
    </div>
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Saved Inspection Records (<?= count($savedInspections) ?>)</div>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th style="width:4%">#</th><th>Date</th><th>Inspector</th><th>Inspected</th><th>Returned</th><th>Stored</th><th style="width:220px">Remarks</th><th>Report</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($pg['rows'] as $i => $r): $i += $pg['start'];
              $rDateLabel = !empty($r['date']) ? fmt_date($r['date']) : 'unknown date';
          ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td><?= h(!empty($r['date']) ? fmt_date($r['date']) : '-') ?></td>
            <td><?= h(($r['inspector'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= isset($r['inspectedQty']) ? h(purchasing_num($r['inspectedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td class="mono"><?= (float)($r['returnedQty'] ?? 0) > 0 ? h(purchasing_num($r['returnedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td class="mono"><?= (float)($r['storedQty'] ?? 0) > 0 ? h(purchasing_num($r['storedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td style="white-space:normal;max-width:220px"><div style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden" title="<?= h(($r['remarks'] ?? '') ?: '') ?>"><?= h(($r['remarks'] ?? '') ?: '-') ?></div></td>
            <td><?php
              $repFiles = !empty($r['reportFiles']) && is_array($r['reportFiles']) ? $r['reportFiles'] : (!empty($r['reportFile']['dataUrl']) ? [$r['reportFile']] : []);
              if ($repFiles) {
                  foreach ($repFiles as $rfi => $rf) {
                      if (empty($rf['dataUrl'])) continue;
                      echo ($rfi > 0 ? ' ' : '') . '<a href="' . h($rf['dataUrl']) . '" target="_blank" rel="noopener" title="' . h($rf['name'] ?? '') . '"><i class="fa-solid fa-paperclip"></i></a>';
                  }
              } else {
                  echo '-';
              }
            ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?php
                $rHasReturn = !empty($r['returnId']);
                $rStoredQty = round((float)($r['storedQty'] ?? 0), 3);
                $rConfirmMsg = 'Delete this inspection record (' . $rDateLabel . ')?';
                $rConfirmMsg .= $rHasReturn ? ' Its linked Return will also be deleted and reversed.' : ' This entry has no Return linked to it.';
                $rConfirmMsg .= $rStoredQty > 0.0001 ? (' ' . purchasing_num($rStoredQty) . ' ' . $unit . ' it stored to Inventory / Stock will also be taken back out.') : ' It did not store anything to Inventory / Stock.';
              ?>
              <?= action_menu([
                ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('msgrninspection', ['id' => $grn['id'], 'edit' => 1, 'inspId' => $r['id']]) . '#inspectionForm'],
                ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => $selfUrl, 'fields' => ['action' => 'delete_inspection', 'inspId' => $r['id'] ?? ''], 'confirm' => $rConfirmMsg, 'confirmTitle' => ($rHasReturn || $rStoredQty > 0.0001) ? 'Delete Inspection Record and its linked records?' : 'Delete Inspection Record?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$pg['rows']): ?>
          <tr><td colspan="9"><?= empty_state('No inspection saved yet for this GRN - fill in the form below and click Save') ?></td></tr>
          <?php endif; ?>
        </tbody>
      </table>
      </div>
      <?= $savedInspections ? pager_html($pg) : '' ?>
    </div>
    <?php if ($completed && !$editMode): ?>
    <div class="card-pp">
      <div style="font-size:13px;color:var(--pp-stone-500)">This GRN has already been fully <?= $stocked ? 'stored to inventory' : 'returned' ?> - there is nothing left to inspect.</div>
    </div>
    <?php else: ?>
    <div class="card-pp">
      <div id="inspFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="d-flex align-items-center justify-content-between" style="margin:0 0 10px">
        <div class="nav-section" style="margin:0"><?= $editMode ? 'Edit Inspection Entry' : 'New Inspection Entry' ?></div>
        <?php if ($editMode): ?>
        <!-- Saving here updates the SAME record being edited (see save_inspection's editInspectionId
             handling) - to log a genuinely separate, additional inspection batch instead, leave edit
             mode first via this link, which lands back on a blank "New Inspection Entry" form for this
             same GRN (no edit=1/inspId - $selfUrl - rather than Cancel's own route away to the whole GRN
             list). Saving THAT form always adds a brand-new row, same as it always did. -->
        <a href="<?= h($selfUrl) ?>#inspectionForm" style="font-size:12.5px;font-weight:700;text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add New Entry Instead</a>
        <?php endif; ?>
      </div>
      <form method="post" action="<?= h($selfUrl) ?>" id="inspectionForm" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <?php if ($editMode): ?>
        <input type="hidden" name="editMode" value="1">
        <input type="hidden" name="editInspectionId" value="<?= h($prefillInsp['id'] ?? '') ?>">
        <input type="hidden" name="editReturnId" value="<?= h($existingReturn['id'] ?? '') ?>">
        <?php endif; ?>
        <input type="hidden" name="action" value="save_inspection">
        <div class="row g-3 mb-2">
          <div class="col-6">
            <label class="form-label">INSPECTOR NAME</label>
            <input class="form-control" name="inspector" maxlength="150" placeholder="Name of inspector" value="<?= h($prefillInsp['inspector'] ?? '') ?>">
          </div>
          <div class="col-6">
            <label class="form-label">INSPECTION DATE</label>
            <input type="date" class="form-control" name="inspDate" value="<?= h(($prefillInsp['date'] ?? '') ?: today()) ?>">
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label">INSPECTED QTY (<?= h($unit) ?>) (Remainder: <span id="inspRemainderQty"><?= h(purchasing_num($displayRemainingQty)) ?></span> <?= h($unit) ?>)</label>
          <input type="number" step="any" min="0.001" max="<?= h($displayRemainingQty) ?>" class="form-control" name="inspectedQty" id="inspInspectedQty" value="<?= h($prefillInsp['inspectedQty'] ?? purchasing_num($displayRemainingQty)) ?>">
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspInspectedQtyErr"></div>
        </div>
        <div class="mb-3">
          <label class="form-label">REMARKS / CONDITION</label>
          <textarea class="form-control" name="remarks" rows="3" maxlength="1000" placeholder="Condition / Gate Entry / inspection notes"><?= h($prefillInsp['remarks'] ?? '') ?></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">INSPECTION REPORT / PHOTO (PDF, JPG or PNG) *</label>
          <input type="file" class="form-control" name="reportFile[]" id="inspReportFile" accept=".pdf,.jpg,.jpeg,.png" multiple data-filepicker data-max-bytes="5242880">
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:4px">Required - max 5 MB each. You can select multiple files.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspReportFileErr"></div>
        </div>

        <div class="nav-section" style="margin:24px 0 10px">Raise Return / Store Inventory</div>
        <div class="mb-3">
          <label class="form-label">SELECT GRN (OPTIONAL)</label>
          <select class="form-select" name="returnGrnId" id="inspGrn">
            <?php $selectedGrnId = $existingReturn ? ($existingReturn['grnId'] ?? '') : $grn['id']; ?>
            <?php foreach ($grnOptions as $go): ?><option value="<?= h($go['id']) ?>" <?= $go['id'] === $selectedGrnId ? 'selected' : '' ?>><?= h($go['id']) ?> &mdash; <?= h($go['remaining']) ?> <?= h($unit) ?> available</option><?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3" style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="raiseReturn" id="inspEnableReturn" value="1" style="width:16px;height:16px;margin:0" <?= $existingReturn ? 'checked' : '' ?>>
          <label for="inspEnableReturn" style="font-size:12.5px;font-weight:600;margin:0">Raise Return (material handed back to the customer - no debit note, no money changes hands)</label>
        </div>
        <div class="mb-3">
          <label class="form-label">QTY RETURNED (<?= h($unit) ?>) *</label>
          <input type="number" step="any" min="0" max="<?= h($displayRemainingQty) ?>" class="form-control" name="returnQty" id="inspQty" placeholder="e.g. 5" value="<?= h($existingReturn['qty'] ?? '') ?>" <?= $existingReturn ? '' : 'disabled' ?>>
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px" id="inspQtyHint">Check "Raise Return" above to enter the return details.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspQtyErr"></div>
        </div>
        <div class="mb-3">
          <label class="form-label">REASON</label>
          <textarea class="form-control" name="returnReason" id="inspReason" rows="3" placeholder="e.g. Excess material, not required" <?= $existingReturn ? '' : 'disabled' ?>><?= h($existingReturn['reason'] ?? '') ?></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">STORED INVENTORY QTY (<?= h($unit) ?>)</label>
          <!-- Read-only: filled in automatically from Inspected Qty minus Qty Returned, same as the
               Purchase Order Inspection screen's own Stored Inventory Qty field - never typed in
               directly. Still a real, enabled form field (not disabled) so its auto-computed value
               posts along with the rest of the form. -->
          <input type="number" step="any" min="0" max="<?= h($displayRemainingQty) ?>" class="form-control" name="storedQty" id="inspStoredQty" placeholder="e.g. <?= h(purchasing_num($displayRemainingQty)) ?>" readonly style="background:var(--pp-stone-50,#f8f9fa)">
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px">Auto-filled: Inspected Qty minus Qty Returned.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspStoredQtyErr"></div>
        </div>

        <div class="d-flex gap-2 mt-2">
          <a href="<?= h($listUrl) ?>" class="btn btn-pp-outline">Cancel</a>
          <button type="submit" class="btn btn-pp"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var remainingQty = <?= json_encode($displayRemainingQty) ?>;
      var unit = <?= json_encode($unit) ?>;
      // This GRN's own already-returned/stored totals (minus this same entry's own prior contribution,
      // when editing it - see $displayRemainingQty above), so remainingQty can be correctly re-derived
      // (newQty - alreadyConsumed) when Receipt Details' own RECEIVED QTY (the full original amount,
      // not the remainder) is edited live below, instead of being set equal to the new total outright.
      var alreadyConsumed = <?= json_encode(round((float)($grn['returnedQty'] ?? 0) + (float)($grn['storedQtyTotal'] ?? 0) - ($displayRemainingQty - $remainingQty), 3)) ?>;

      var enableCheckbox = document.getElementById('inspEnableReturn');
      var grnOptions = <?= json_encode($grnOptions) ?>;
      var thisGrnId = <?= json_encode($grn['id']) ?>;
      var grnSelect = document.getElementById('inspGrn');
      var qtyInput = document.getElementById('inspQty');
      var qtyHint = document.getElementById('inspQtyHint');
      var qtyErr = document.getElementById('inspQtyErr');
      var reasonInput = document.getElementById('inspReason');
      var inspectedQtyInput = document.getElementById('inspInspectedQty');
      var inspectedQtyErr = document.getElementById('inspInspectedQtyErr');
      var storedQtyInput = document.getElementById('inspStoredQty');
      var storedQtyErr = document.getElementById('inspStoredQtyErr');
      var errBox = document.getElementById('inspFormError');
      var form = document.getElementById('inspectionForm');

      function setFieldError(input, errEl, msg) {
        if (msg) {
          errEl.textContent = msg;
          errEl.style.display = '';
          input.classList.add('is-invalid');
        } else {
          errEl.textContent = '';
          errEl.style.display = 'none';
          input.classList.remove('is-invalid');
        }
      }
      // The selected GRN's own remaining qty (from "Select GRN (Optional)") - this GRN itself when left
      // blank, same as the Purchase Order Inspection screen's own currentRecvQty().
      function selectedGrnQty() {
        if (!grnSelect.value || grnSelect.value === thisGrnId) return remainingQty;
        for (var i = 0; i < grnOptions.length; i++) {
          if (grnOptions[i].id === grnSelect.value) return parseFloat(grnOptions[i].remaining) || 0;
        }
        return remainingQty;
      }
      // Qty Returned's real allowed max: the selected GRN's own remaining qty, further narrowed down to
      // Inspected Qty when the selection IS this GRN (you can never return more than you inspected) -
      // mirrors the Purchase Order Inspection screen's own returnCap().
      function returnCap() {
        var base = selectedGrnQty();
        if (grnSelect.value && grnSelect.value !== thisGrnId) return base;
        var inspected = parseFloat(inspectedQtyInput.value);
        if (isFinite(inspected) && inspected > 0) return Math.min(base, inspected);
        return base;
      }
      function syncHint() {
        if (!enableCheckbox.checked) { qtyHint.textContent = 'Check "Raise Return" above to enter the return details.'; return; }
        var allowed = returnCap();
        var inspected = parseFloat(inspectedQtyInput.value);
        var cappedByInspected = isFinite(inspected) && inspected > 0 && allowed === inspected;
        qtyInput.max = allowed > 0 ? allowed : 0;
        qtyHint.textContent = allowed > 0
          ? ('Allowed: up to ' + allowed + ' ' + unit + (cappedByInspected ? ' (Inspected Qty)' : ''))
          : ('No ' + unit + ' available to return');
      }
      function validateReturnQty() {
        if (!enableCheckbox.checked) { setFieldError(qtyInput, qtyErr, ''); return true; }
        var cap = returnCap();
        var val = parseFloat(qtyInput.value);
        if (cap <= 0) { setFieldError(qtyInput, qtyErr, 'No quantity is available to return.'); return false; }
        if (!isFinite(val) || val <= 0) { setFieldError(qtyInput, qtyErr, 'Returned quantity must be greater than 0 ' + unit + '.'); return false; }
        if (val > cap) { setFieldError(qtyInput, qtyErr, 'Returned quantity cannot exceed the available quantity (' + cap + ' ' + unit + ').'); return false; }
        setFieldError(qtyInput, qtyErr, '');
        return true;
      }
      function validateInspectedQty() {
        var val = parseFloat(inspectedQtyInput.value);
        if (!isFinite(val) || val <= 0) { setFieldError(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty must be greater than 0 ' + unit + '.'); return false; }
        if (val > remainingQty) { setFieldError(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty cannot exceed the Remaining Qty (' + remainingQty + ' ' + unit + ').'); return false; }
        setFieldError(inspectedQtyInput, inspectedQtyErr, '');
        return true;
      }
      // Keeps Inspected Qty's own max attribute in sync when Receipt Details' own Received Qty is
      // edited (below) - Inspected Qty always applies to this GRN alone, never the selected return GRN.
      function syncInspectedCap() {
        inspectedQtyInput.max = remainingQty > 0 ? remainingQty : 0;
      }
      // Stored Inventory Qty is read-only and always auto-computed: it defaults to Inspected Qty, and
      // live-subtracts whatever's typed in Qty Returned (only while Raise Return is checked), same as
      // the Purchase Order Inspection screen's own syncStoredQty().
      function syncStoredQty() {
        var inspected = parseFloat(inspectedQtyInput.value);
        if (!isFinite(inspected) || inspected <= 0) { storedQtyInput.value = ''; setFieldError(storedQtyInput, storedQtyErr, ''); return; }
        var returned = enableCheckbox.checked ? parseFloat(qtyInput.value) : NaN;
        var remaining = Math.max(0, inspected - (isFinite(returned) ? returned : 0));
        storedQtyInput.value = (Math.round(remaining * 1000) / 1000);
        setFieldError(storedQtyInput, storedQtyErr, '');
      }

      inspectedQtyInput.addEventListener('input', function () {
        validateInspectedQty();
        syncHint();
        validateReturnQty();
        syncStoredQty();
      });

      enableCheckbox.addEventListener('change', function () {
        var on = enableCheckbox.checked;
        qtyInput.disabled = !on;
        reasonInput.disabled = !on;
        if (!on) { qtyInput.value = ''; reasonInput.value = ''; setFieldError(qtyInput, qtyErr, ''); }
        syncHint();
        syncStoredQty();
      });
      qtyInput.addEventListener('input', function () { validateReturnQty(); syncStoredQty(); });
      grnSelect.addEventListener('change', function () {
        syncHint();
        validateReturnQty();
      });
      syncHint();
      syncInspectedCap();
      syncStoredQty();

      // Receipt Details' own RECEIVED QTY field (only present in edit mode) - typing a new value there
      // updates every quantity field's max/cap here, live, and clamps down anything already typed that
      // would now exceed it, same as the Purchase Order Inspection screen's own grnEditQtyInput wiring.
      var grnEditQtyInput = document.getElementById('grnEditQtyInput');
      var remainderQtyLabel = document.getElementById('inspRemainderQty');
      if (grnEditQtyInput) {
        grnEditQtyInput.addEventListener('input', function () {
          var newQty = parseFloat(grnEditQtyInput.value);
          if (!isFinite(newQty) || newQty < 0) return;
          remainingQty = Math.max(0, Math.round((newQty - alreadyConsumed) * 1000) / 1000);
          // Keep the "(Remainder: X)" label in sync - it's server-rendered once on page load and
          // otherwise never updates on its own.
          if (remainderQtyLabel) remainderQtyLabel.textContent = remainingQty;
          if (parseFloat(inspectedQtyInput.value) > remainingQty) inspectedQtyInput.value = remainingQty;
          if (parseFloat(qtyInput.value) > remainingQty) qtyInput.value = remainingQty;
          validateInspectedQty();
          syncInspectedCap();
          syncHint();
          validateReturnQty();
          syncStoredQty();
        });
      }

      var reportFileInput = document.getElementById('inspReportFile');
      var reportFileErr = document.getElementById('inspReportFileErr');
      function validateReportFile() {
        var hasFile = reportFileInput.files && reportFileInput.files.length > 0;
        if (!hasFile) { setFieldError(reportFileInput, reportFileErr, 'Please upload the Inspection Report / Photo before saving.'); return false; }
        setFieldError(reportFileInput, reportFileErr, '');
        return true;
      }
      reportFileInput.addEventListener('change', validateReportFile);

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        errBox.style.display = 'none';
        var ok = true;
        if (!validateInspectedQty()) ok = false;
        if (!validateReportFile()) ok = false;
        if (enableCheckbox.checked && !validateReturnQty()) ok = false;
        if (!ok) {
          e.preventDefault();
          var firstInvalid = form.querySelector('.is-invalid');
          if (firstInvalid) firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    })();
    </script>
    <?php endif; ?>
<?php layout_end();
