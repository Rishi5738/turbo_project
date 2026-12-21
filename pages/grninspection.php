<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php'; // accounts_find_or_create_head() via purchasing_sync_debitnote_ledger()
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_detail_grid() for the saved-details summary
require_login();

$co = current_company();
$listUrl = url('grn', ['tab' => 'grn', 'source' => 'po']);
$selfUrl = url('grninspection', ['id' => get('id')]);
$grnId = (string)get('id');
$g = $grnId !== '' ? db_find('grn', $grnId) : null;
if (!$g || ($g['companyId'] ?? '') !== $co['id']) {
    flash_error('GRN not found.');
    redirect($listUrl);
}
$po = db_find('purchaseOrders', $g['poId'] ?? '');
if (!$po) {
    flash_error('Purchase order not found for this GRN.');
    redirect($listUrl);
}
$materialId = (string)($g['materialId'] ?? '');
$materialNames = [];
$materialUnits = [];
foreach (db_scoped('rawMaterials') as $m) {
    $materialNames[$m['id']] = $m['name'] ?? '';
    $materialUnits[$m['id']] = $m['unit'] ?? 'Kg';
}
$itemName = $materialNames[$materialId] ?? ($g['item'] ?? '-');
// This entire page is scoped to one GRN/one material throughout - every Kg label on it uses this.
$materialUnit = $materialUnits[$materialId] ?? 'Kg';

// Removes one saved inspection log entry, and undoes everything it raised:
// - its own linked Return/Debit Note, via returnId (purchasing_return_delete()), exactly as unticking
//   "Raise Return" while editing already does;
// - whatever it stored to Inventory/Stock, via its own storedQty - pulled back out using the same
//   purchasing_grn_store_qty_edit() a shrinking edit already uses, which lowers the GRN's
//   storedQtyTotal, the raw material's currentStock, and (if nothing stocked is left) flips the GRN
//   back to pending_stock.
if (is_post() && post('action') === 'delete_inspection') {
    csrf_verify();
    $delId = (string)post('inspId');
    $delRec = $delId !== '' ? db_find('inspections', $delId) : null;
    if (!$delRec || ($delRec['companyId'] ?? '') !== $co['id'] || ($delRec['grnId'] ?? '') !== $grnId) {
        flash_error('Inspection record not found.');
    } else {
        $delStoredQty = round((float)($delRec['storedQty'] ?? 0), 3);
        try {
            db_tx(function () use ($delRec, $delId, $grnId, $delStoredQty) {
                if (!empty($delRec['returnId'])) purchasing_return_delete((string)$delRec['returnId']);
                if ($delStoredQty > 0.0001) {
                    $grnFresh = db_find('grn', $grnId);
                    if ($grnFresh) {
                        $newTotal = max(0.0, round((float)($grnFresh['storedQtyTotal'] ?? 0) - $delStoredQty, 3));
                        purchasing_grn_store_qty_edit($grnId, $newTotal);
                    }
                }
                db_delete('inspections', $delId);
            });
            $msg = 'Inspection record deleted.';
            if (!empty($delRec['returnId'])) $msg .= ' Its linked Return was also reversed and removed.';
            if ($delStoredQty > 0.0001) $msg .= ' ' . purchasing_num($delStoredQty) . ' ' . $materialUnit . ' was taken back out of Inventory / Stock.';
            flash_success($msg);
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
    }
    redirect($selfUrl);
}

// Inspection Details: each "Save" inserts a brand-new row into its own `inspections` table
// (database/inspections_migration.sql) instead of overwriting fields on this GRN record - so every
// inspection ever raised against a GRN stays on file as its own permanent entry, never lost or
// replaced by the next one. Listed in full below, and across every GRN on the Inspection Sheet module.
$receivedQty = purchasing_num((float)($g['qty'] ?? 0));
$stocked = ($g['status'] ?? 'pending_stock') === 'stocked';

// Single "Save" button on the combined page now does all three things in one click (previously three
// separate buttons/forms: Save Inspection, Raise Return, Store Inventory): it always saves the
// inspection entry, and - automatically, no separate confirmation step - also raises the return (when
// "Raise Return" is checked) and/or stores the entered quantity into inventory (when Stored Inventory
// Qty > 0), all inside one transaction.
if (is_post() && post('action') === 'save_all') {
    csrf_verify();
    $inspector = trim((string)post('inspector'));
    $inspDate = trim((string)post('inspDate'));
    $result = trim((string)post('result'));
    $remarks = trim((string)post('remarks'));
    $inspectedQtyRaw = trim((string)post('inspectedQty'));
    $raiseReturn = post('raiseReturn') === '1';
    $returnGrnId = trim((string)post('returnGrnId'));
    $returnQtyRaw = trim((string)post('returnQty'));
    $returnAmtRaw = trim((string)post('returnAmount'));
    $returnReason = trim((string)post('returnReason'));
    // "Inspection Edit": when set, Save updates the SAME inspection/return/store-inventory entries
    // instead of raising new ones - see purchasing_grn_return_edit() / purchasing_grn_store_qty_edit().
    $editMode = post('editMode') === '1';
    $editInspectionId = trim((string)post('editInspectionId'));
    $editReturnId = trim((string)post('editReturnId'));
    $editingReturn = ($editMode && $editReturnId !== '') ? db_find('returns', $editReturnId) : null;
    $redirectUrl = $editMode ? url('grninspection', ['id' => $g['id'], 'edit' => 1]) : $selfUrl;

    $errors = [];
    if (mb_strlen($inspector) > 150) $errors[] = 'Inspector name must be at most 150 characters.';
    if ($inspDate !== '' && ($e = validate_date($inspDate, false, 'Inspection date'))) $errors[] = $e;
    if ($result !== '' && !in_array($result, ['Pass', 'Fail'], true)) $errors[] = 'Result must be Pass or Fail.';
    if (mb_strlen($remarks) > 1000) $errors[] = 'Remarks must be at most 1000 characters.';
    // Receipt Details (Date / Qty / Invoice / Remarks) is never edited from this page - only via its own
    // Save button further above, which posts separately to the GRN list's "Edit GRN" handler - so every
    // cap below is always against this GRN's actual current Received Qty.
    $recvQtyFloat = (float)($g['qty'] ?? 0);

    // Inspection Report / Photo: required on every new inspection (at least one file); on an edit, only
    // required again if the entry being edited doesn't already have one on file - newly uploaded files
    // are added to whatever's already on file (multiple files are supported); an existing file is only
    // dropped when its own "Remove" checkbox (removeReportFile[], keyed by its position in the list
    // shown) was ticked.
    $existingInspectionForFile = ($editMode && $editInspectionId !== '') ? db_find('inspections', $editInspectionId) : null;
    $reportFilesData = [];
    if ($existingInspectionForFile) {
        if (!empty($existingInspectionForFile['reportFiles']) && is_array($existingInspectionForFile['reportFiles'])) {
            $reportFilesData = $existingInspectionForFile['reportFiles'];
        } elseif (!empty($existingInspectionForFile['reportFile']['dataUrl'])) {
            // Legacy single-file entry saved before multiple files were supported.
            $reportFilesData = [$existingInspectionForFile['reportFile']];
        }
    }
    $removeReportFileIdx = array_map('intval', (array)($_POST['removeReportFile'] ?? []));
    if ($removeReportFileIdx) {
        $reportFilesData = array_values(array_filter($reportFilesData, fn($f, $idx) => !in_array($idx, $removeReportFileIdx, true), ARRAY_FILTER_USE_BOTH));
    }
    [$newReportFiles, $reportFileErr] = purchasing_read_uploaded_files('reportFile', 5 * 1024 * 1024,
        ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'], 'Inspection Report / Photo');
    if ($reportFileErr) {
        $errors[] = $reportFileErr;
    } else {
        $reportFilesData = array_merge($reportFilesData, $newReportFiles);
        if (!$reportFilesData) $errors[] = 'Inspection Report / Photo is required.';
    }

    // Every Kg quantity on this form - Inspected, Returned, Stored - is capped at whatever the
    // currently selected "Select GRN" option makes available (that one receipt's qty minus anything
    // already returned from it, e.g. 30 Kg of a 40 Kg receipt with 10 Kg already returned) - or, when
    // "All receipts" is chosen, the blended unstocked total across every receipt on this PO+material.
    $capGrn = $returnGrnId !== '' ? db_find('grn', $returnGrnId) : null;
    $capGrnValid = $capGrn && (string)($capGrn['poId'] ?? '') === (string)$po['id'];
    $capGrnQty = (float)($capGrn['qty'] ?? 0);
    // The selected GRN IS this one, and its own Received Qty is being changed in this same submit -
    // use the new value (not yet saved) rather than the stale one still on $capGrn/$g.
    if ($capGrn && (string)$capGrn['id'] === (string)$g['id']) $capGrnQty = $recvQtyFloat;
    $capQty = $capGrnValid ? max(0.0, round($capGrnQty - purchasing_grn_total_returned($returnGrnId), 3)) : (float)purchasing_po_line_unstocked_qty($po, $materialId);
    // Editing an existing return against the SAME GRN it already reduced: add its own old qty back -
    // it hasn't actually been reversed yet at validation time (only purchasing_grn_return_edit(), called
    // from inside the save transaction below, does that) - so the cap must not double-count it.
    if ($editingReturn && (string)($editingReturn['grnId'] ?? '') === $returnGrnId) {
        // Covers both paths: a specific GRN (editingReturn and the current selection are the same GRN)
        // and the legacy "All receipts" blended path (both sides empty string).
        $capQty = round($capQty + (float)($editingReturn['qty'] ?? 0), 3);
    }
    // Editing an existing inspection entry: its own old Stored Inventory Qty is still baked into this
    // GRN's (and this PO line's) unstocked total above - it isn't actually reversed until
    // purchasing_grn_store_qty_edit() runs inside the save transaction below - so, like the return's own
    // old qty just above, add it back here too, otherwise re-entering (or increasing) Inspected Qty on
    // the same entry fails as "exceeding" a total that already includes this entry's own prior share.
    if ($editMode && $editInspectionId !== '' && $existingInspectionForFile) {
        $capQty = round($capQty + (float)($existingInspectionForFile['storedQty'] ?? 0), 3);
    }
    $capLabel = purchasing_num($capQty);

    if (($e = purchasing_num_error($inspectedQtyRaw, 'Inspected Qty', 0, $capQty > 0 ? $capQty : 9999999999, true, true)) !== null) $errors[] = $e;
    $inspectedQty = $inspectedQtyRaw !== '' ? (float)$inspectedQtyRaw : 0.0;
    // Stored Inventory Qty is a read-only, auto-computed field on the form (Inspected Qty minus Qty
    // Returned) - recomputed here server-side too rather than trusted from the posted value, since
    // that's the actual source of truth and the field is never meant to be typed into directly.
    $returnQtyPosted = is_numeric($returnQtyRaw) ? (float)$returnQtyRaw : 0.0;
    $storedQty = $inspectedQty > 0.0001 ? max(0.0, round($inspectedQty - ($raiseReturn ? $returnQtyPosted : 0.0), 3)) : 0.0;

    // Qty Returned is further capped at Inspected Qty (you can't return more than you inspected) -
    // whenever an Inspected Qty is entered, it narrows the return cap below the selected GRN's own
    // available quantity (e.g. Inspected 5 Kg of a 10 Kg available GRN -> only 1 to 5 Kg returnable).
    $returnCap = ($inspectedQty > 0.0001) ? min($capQty, $inspectedQty) : $capQty;
    $returnCapLabel = purchasing_num($returnCap);

    $returnQty = 0.0; $returnAmt = 0.0; $material = null;
    if ($raiseReturn) {
        if (($e = purchasing_num_error($returnQtyRaw, 'Qty Returned', 0, 9999999999, true, true)) !== null) $errors[] = $e;
        if (($e = purchasing_num_error($returnAmtRaw, 'Debit Amount', 0, 9999999999, true)) !== null) $errors[] = $e;
        if (($e = purchasing_len_error($returnReason, 'Reason', 500)) !== null) $errors[] = $e;
        $returnQty = $returnQtyRaw !== '' ? (float)$returnQtyRaw : 0.0;
        $returnAmt = $returnAmtRaw !== '' ? (float)$returnAmtRaw : 0.0;
        $material = purchasing_company_material($materialId);
        if (!$material) {
            $errors[] = 'Raw material for this GRN was not found.';
        } elseif (!$errors) {
            if ($returnGrnId !== '' && !$capGrnValid) {
                $errors[] = 'Selected GRN was not found for this purchase order.';
            } elseif ($returnCap <= 0) {
                $errors[] = 'No quantity is available to return for this item.';
            } elseif ($returnQty > $returnCap) {
                $errors[] = ($inspectedQty > 0.0001 && $returnCap === $inspectedQty)
                    ? ('Returned quantity (' . purchasing_num($returnQty) . ' ' . $materialUnit . ') cannot exceed the Inspected Qty (' . $returnCapLabel . ' ' . $materialUnit . ').')
                    : ('Returned quantity (' . purchasing_num($returnQty) . ' ' . $materialUnit . ') cannot exceed the available quantity for the selected GRN (' . $returnCapLabel . ' ' . $materialUnit . ').');
            }
        }
    }
    // Stored Inventory Qty always applies to THIS GRN (the one this page is for), independently of
    // whichever GRN is selected for the return above.
    if ($editMode) {
        // In edit mode, Stored Inventory Qty is this GRN's new TOTAL stored qty (not an amount to add) -
        // see purchasing_grn_store_qty_edit(), which treats every one of this GRN's own "-stored-N"
        // split rows as one combined pool. The only hard ceiling is its own (possibly just-edited)
        // Received Qty; purchasing_grn_store_qty_edit() itself is the authoritative check for the rest.
        if ($storedQty > $recvQtyFloat + 0.0001) {
            $errors[] = 'Stored Inventory Qty (' . purchasing_num($storedQty) . ' ' . $materialUnit . ') cannot exceed the Received Qty (' . purchasing_num($recvQtyFloat) . ' ' . $materialUnit . ') for this GRN.';
        }
    } elseif ($storedQty > 0.0001) {
        // Not editing - same additive "Store Inventory" behavior as always: capped at what's actually
        // still unstocked on this GRN's own PO receipt line (already reduced by any prior partial store
        // or return).
        $grnUnstocked = purchasing_grn_unstocked_qty($g['id']);
        if ($stocked) {
            $errors[] = 'This GRN has already been stored to inventory.';
        } elseif ($storedQty > $grnUnstocked + 0.0001) {
            $errors[] = 'Stored Inventory Qty (' . purchasing_num($storedQty) . ' ' . $materialUnit . ') cannot exceed what is still unstocked on this GRN (' . purchasing_num($grnUnstocked) . ' ' . $materialUnit . ').';
        }
    }

    if ($errors) {
        flash_error(implode(' ', $errors));
        redirect($redirectUrl);
    }

    try {
        db_tx(function () use ($co, $g, $po, $materialId, $itemName, $inspector, $inspDate, $result, $remarks, $recvQtyFloat, $inspectedQty, $storedQty, $raiseReturn, $returnGrnId, $returnQty, $returnAmt, $returnReason, $material, $stocked, $editMode, $editInspectionId, $editReturnId, $reportFilesData) {
        $inspId = ($editMode && $editInspectionId !== '') ? $editInspectionId : uid('INSP');
        // Which return (if any) this inspection entry ends up linked to, so Delete and a later Edit can
        // find it again by inspections.returnId instead of guessing from the GRN's most recent return.
        $linkedReturnId = ($editMode && $editReturnId !== '') ? $editReturnId : null;

        if ($raiseReturn) {
            if ($editMode && $editReturnId !== '') {
                // Update the SAME return/debit note this inspection originally raised - see
                // purchasing_grn_return_edit() for exactly what it reverses and re-applies.
                purchasing_grn_return_edit($editReturnId, $returnQty, $returnReason, $returnAmt);
            } else {
                do { $rtnId = 'RTN-' . $co['code'] . '-' . purchasing_pad(counter_next('rtn')); } while (db_find('returns', $rtnId));
                do { $dnId = 'DN-' . $co['code'] . '-' . purchasing_pad(counter_next('dn')); } while (db_find('debitNotes', $dnId));
                $grnStockPath = null; $stockDeduct = 0.0; $returnGrnRowId = null;
                if ($returnGrnId !== '') {
                    $grnResult = purchasing_grn_deduct($po['id'], $returnGrnId, $returnQty);
                    $grnStockPath = $grnResult['path'];
                    $stockDeduct = $grnResult['stockDelta'];
                    $returnGrnRowId = $grnResult['returnGrnRowId'];
                    if ($stockDeduct > 0.0001) {
                        db_save('stockTransactions', [
                            'id' => uid('STX'), 'companyId' => $co['id'], 'materialId' => $materialId, 'date' => today(),
                            'qty' => $stockDeduct, 'type' => 'out', 'vendorId' => $po['vendorId'] ?? '', 'grnId' => $returnGrnId, 'poId' => $po['id'],
                            'item' => $material['name'] ?? '',
                        ]);
                    }
                } else {
                    $poFresh = db_find('purchaseOrders', $po['id']);
                    $materialFresh = db_find('rawMaterials', $materialId);
                    purchasing_po_deduct_unstocked($poFresh, $returnQty, $materialId);
                    db_save('purchaseOrders', $poFresh);
                    $stockDeduct = max(0.0, min($returnQty, round((float)($materialFresh['currentStock'] ?? 0), 3)));
                    if ($stockDeduct > 0.0001) purchasing_adjust_stock($materialId, -$stockDeduct);
                }
                db_save('returns', [
                    'id' => $rtnId, 'companyId' => $co['id'], 'poId' => $po['id'], 'vendorId' => $po['vendorId'] ?? '', 'item' => $material['name'] ?? ($po['item'] ?? ''),
                    'materialId' => $materialId, 'qty' => $returnQty, 'reason' => $returnReason, 'date' => today(), 'debitNoteId' => $dnId, 'debitAmount' => $returnAmt,
                    'returnDCNo' => 'RDC-' . $co['code'] . '-' . purchasing_pad(count(db_all('returns')) + 1, 4),
                    'recvQtyAdjusted' => $returnQty, 'stockQtyAdjusted' => $stockDeduct,
                    'grnId' => $returnGrnId !== '' ? $returnGrnId : null, 'grnStockPath' => $grnStockPath, 'returnGrnRowId' => $returnGrnRowId,
                ]);
                db_save('debitNotes', [
                    'id' => $dnId, 'companyId' => $co['id'], 'vendorId' => $po['vendorId'] ?? '', 'returnId' => $rtnId,
                    'amount' => $returnAmt, 'date' => today(), 'reason' => $returnReason, 'status' => 'issued',
                ]);
                purchasing_sync_debitnote_ledger($dnId, 'Debit Note ' . $dnId . ' - ' . ($material['name'] ?? $po['item'] ?? ''), $returnAmt);
                $linkedReturnId = $rtnId;
            }
        } elseif ($editMode && $editReturnId !== '') {
            // "Raise Return" was unticked while editing an entry that previously had one - fully undo it.
            purchasing_return_delete($editReturnId);
            $linkedReturnId = null;
        }

        db_save('inspections', [
            'id' => $inspId,
            'companyId' => $co['id'],
            'grnId' => $g['id'],
            'poId' => $g['poId'] ?? '',
            'materialId' => $g['materialId'] ?? '',
            'date' => $inspDate !== '' ? $inspDate : today(),
            'result' => $result,
            'item' => $itemName,
            'inspector' => $inspector,
            'remarks' => $remarks,
            'receivedQty' => $recvQtyFloat,
            'inspectedQty' => $inspectedQty,
            'storedQty' => $storedQty,
            'reportFiles' => $reportFilesData,
            'returnId' => $linkedReturnId,
        ]);

        if ($editMode) {
            // Target total, across every one of this GRN's own store-split rows - see
            // purchasing_grn_store_qty_edit().
            purchasing_grn_store_qty_edit($g['id'], $storedQty);
        } elseif ($storedQty > 0.0001 && !$stocked) {
            purchasing_grn_store_partial($g['id'], $storedQty);
        }
        });
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
        redirect($redirectUrl);
    }

    $msg = $editMode ? 'Inspection updated.' : 'Inspection saved.';
    if ($raiseReturn) $msg .= $editMode ? ' Return updated.' : ' Return raised.';
    if ($storedQty > 0.0001) $msg .= $editMode ? ' Inventory updated.' : (!$stocked ? ' Stored to inventory.' : '');
    flash_success($msg);
    redirect($redirectUrl);
}

$rate = 0.0;
foreach (purchasing_po_lines($po) as $line) {
    if ((string)($line['materialId'] ?? '') === $materialId) { $rate = (float)($line['rate'] ?? 0); break; }
}

// Every GRN logged against this same PO + material, each with its own remaining (qty - already
// returned) - same "Select GRN (Optional)" picker returnform.php offers, so a return here can be
// traced to one exact receipt instead of this material's blended total across every receipt.
$grnOptions = [];
foreach (db_where('grn', 'poId', $po['id']) as $row) {
    if ((string)($row['materialId'] ?? '') !== $materialId) continue;
    if (($row['kind'] ?? '') === 'return') continue; // a return's own row isn't a receipt to pick
    // Remaining has to subtract whatever's already been stored to inventory too, not just returned -
    // otherwise a GRN that's COMPLETED (fully returned + stored, see grn.php's own $completed) still
    // shows a leftover "available" figure here even though nothing is actually left to return against it.
    $storedForRow = (float)($row['storedQtyTotal'] ?? 0);
    $remaining = round((float)($row['qty'] ?? 0) - purchasing_grn_total_returned((string)$row['id']) - $storedForRow, 3);
    if ($remaining <= 0.0001 && $row['id'] !== $g['id']) continue;
    $grnOptions[] = ['id' => (string)$row['id'], 'remaining' => purchasing_num($remaining)];
}
$blendedRecv = purchasing_num(purchasing_po_line_unstocked_qty($po, $materialId));

// Every inspection ever saved against this GRN - each "Save Inspection" below adds a new row here,
// never overwrites one, so the full history stays visible (and survives a refresh, since it's read
// straight from the database on every page load).
$savedInspections = db_where('inspections', 'grnId', $g['id']);
usort($savedInspections, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

// "Inspection Edit": reached via the Saved Inspection Records' own "Edit" action (?edit=1) - prefills
// the "New Inspection Entry" form below with an existing saved inspection instead of leaving it blank.
// Unrelated to Receipt Details, which now has its own always-editable form/Save button further below.
$editMode = get('edit') === '1';
// Received Qty's own ceiling for the Receipt Details form below - this item's ordered qty minus
// whatever's already received on every OTHER receipt against this same PO+material (purchasing_grn_edit()
// itself is the authoritative check; this is just what the form's own max="" hints at).
// Mirrors purchasing_grn_edit()'s own cap exactly (own-store-split rows excluded from "other received",
// and no artificial 0 cap when this material isn't on any PO line item at all - e.g. a receipt logged
// outside the normal "Receive Goods" flow, such as scrap returned from a rework job) so this hint never
// promises a quantity Save would then reject.
$ownStorePrefixForEdit = $g['id'] . '-stored-';
$ownTotalForEdit = 0.0;
foreach (($po['receipts'] ?? []) as $rc) {
    $rid = (string)($rc['id'] ?? '');
    if ($rid === $g['id'] || str_starts_with($rid, $ownStorePrefixForEdit)) $ownTotalForEdit += (float)($rc['qty'] ?? 0);
}
$ownTotalForEdit = round($ownTotalForEdit, 3);
$lineOrderedForEdit = 0.0;
$lineFoundForEdit = false;
foreach (purchasing_po_lines($po) as $line) {
    if ((string)($line['materialId'] ?? '') === $materialId) { $lineOrderedForEdit = (float)($line['qty'] ?? 0); $lineFoundForEdit = true; break; }
}
$otherReceivedForEdit = 0.0;
foreach (($po['receipts'] ?? []) as $rc) {
    $rid = (string)($rc['id'] ?? '');
    if ($rid !== $g['id'] && !str_starts_with($rid, $ownStorePrefixForEdit) && (string)($rc['rawMaterialId'] ?? '') === $materialId) $otherReceivedForEdit += (float)($rc['qty'] ?? 0);
}
$editMaxQty = $lineFoundForEdit ? max((float)($g['qty'] ?? 0), round($lineOrderedForEdit - $otherReceivedForEdit, 3)) : $ownTotalForEdit;
// In edit mode, prefill the inspection entry form below with whichever saved inspection the user
// clicked Edit on (?inspId=...), or the most recently saved one when no inspId is given - instead of
// leaving it blank, so the current values are visible to correct.
$editInspId = (string)get('inspId');
$prefillInsp = null;
if ($editMode && $savedInspections) {
    if ($editInspId !== '') {
        foreach ($savedInspections as $r) { if ((string)($r['id'] ?? '') === $editInspId) { $prefillInsp = $r; break; } }
    }
    if (!$prefillInsp) $prefillInsp = $savedInspections[0];
}
// Shown next to the Inspected Qty label as a hint only (never auto-filled into the field itself) -
// matches $grnOptions' own "remaining" for THIS GRN exactly (the same figure the "Select GRN" dropdown
// below shows, and what Inspected Qty is actually validated against when it's the one selected by
// default) - not a separately recomputed figure that can disagree with it.
$inspectedQtyRemainder = $blendedRecv;
foreach ($grnOptions as $go) {
    if ($go['id'] === $g['id']) { $inspectedQtyRemainder = $go['remaining']; break; }
}
// In edit mode, also find this GRN's own most recent Return and most recent "Store Inventory" split
// entry (if any), so the Raise Return / Store Inventory section is prefilled with what actually exists
// in the database - and so save_all (below) knows exactly which return/store entry to update IN PLACE
// rather than raise as a brand-new one, per purchasing_grn_return_edit() / purchasing_grn_store_qty_edit().
$existingReturn = null;
// This GRN's own current stored total (its storedQtyTotal field) - in edit mode, Stored Inventory Qty
// is prefilled with and then edited AS this total (across every one of this GRN's own "-stored-N" split
// rows, however many there are), via purchasing_grn_store_qty_edit().
$existingStoreQty = (float)($g['storedQtyTotal'] ?? 0);
if ($editMode) {
    // The inspection entry being edited carries its own returnId (see save_all below) - use THAT
    // specific return, not just whichever return on this GRN happens to be newest, so editing one
    // entry never accidentally shows/edits a different entry's return.
    if ($prefillInsp && !empty($prefillInsp['returnId'])) {
        $existingReturn = db_find('returns', (string)$prefillInsp['returnId']);
    }
    if (!$existingReturn) {
        // Fallback for inspection entries saved before returnId existed - best guess is still the
        // GRN's own most recent return.
        $grnReturns = db_where('returns', 'grnId', $g['id']);
        usort($grnReturns, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        $existingReturn = $grnReturns[0] ?? null;
    }
}

layout_start('grn');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= h($g['id']) ?></div></div>
      </div>
    </div>
    <!-- This GRN's own receipt info - directly editable here, with its own Save button, posting to the
         same "Edit GRN" handler (pages/grn.php's edit_grn action -> purchasing_grn_edit()) the GRN
         list's own Edit GRN modal uses - one place that actually changes a receipt, just reachable from
         two different pages. returnTo=inspection brings Save back here instead of the GRN list. -->
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Receipt Details</div>
      <form method="post" action="<?= h(url('grn', ['tab' => 'grn', 'source' => 'po'])) ?>" id="receiptDetailsForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="edit_grn">
        <input type="hidden" name="id" value="<?= h($g['id']) ?>">
        <input type="hidden" name="returnTo" value="inspection">
        <div class="row g-3 mb-2">
          <div class="col-6"><label class="form-label">GRN NO.</label><input class="form-control mono" value="<?= h($g['id']) ?>" disabled></div>
          <div class="col-6"><label class="form-label">ITEM</label><input class="form-control" value="<?= h($itemName) ?>" disabled></div>
          <div class="col-6">
            <label class="form-label">RECEIVED QTY (<?= h($materialUnit) ?>) *</label>
            <input type="number" step="any" min="0.001" max="<?= h($editMaxQty) ?>" class="form-control" name="qty" id="grnEditQtyInput" value="<?= h($receivedQty) ?>" required>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Up to <?= h(purchasing_num($editMaxQty)) ?> <?= h($materialUnit) ?> - this item's ordered qty minus what's already received on every other receipt.</div>
          </div>
          <div class="col-6"><label class="form-label">RECEIVED DATE</label><input type="date" class="form-control" name="date" value="<?= h($g['date'] ?? '') ?>"></div>
          <div class="col-6"><label class="form-label">INVOICE / DC NO.</label><input type="text" class="form-control" name="invoiceNo" value="<?= h($g['invoiceNo'] ?? '') ?>"></div>
          <div class="col-6"><label class="form-label">RECEIVED BY</label><input class="form-control" value="<?= h(($g['receivedBy'] ?? '') ?: '-') ?>" disabled></div>
          <div class="col-12"><label class="form-label">REMARKS</label><input type="text" class="form-control" name="remarks" value="<?= h($g['remarks'] ?? '') ?>"></div>
        </div>
        <div class="d-flex gap-2 mt-2">
          <button type="submit" class="btn btn-pp"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
        </div>
      </form>
    </div>
    <!-- Every inspection ever saved against this GRN - a brand-new row per "Save Inspection" below,
         never an overwrite, read straight from the `inspections` table so it's always accurate and
         survives a page refresh. -->
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Saved Inspection Records (<?= count($savedInspections) ?>)</div>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th style="width:4%">#</th><th>Date</th><th>Inspector</th><th>Inspected</th><th>Qty Returned (<?= h($materialUnit) ?>)</th><th>Stored Inventory Qty (<?= h($materialUnit) ?>)</th><th>Result</th><th style="width:220px">Remarks</th><th>Report</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($savedInspections as $i => $r):
              $rDateLabel = !empty($r['date']) ? fmt_date($r['date']) : 'unknown date';
              $rReturn = !empty($r['returnId']) ? db_find('returns', (string)$r['returnId']) : null;
          ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td><?= h($rDateLabel !== 'unknown date' ? $rDateLabel : '-') ?></td>
            <td><?= h(($r['inspector'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= isset($r['inspectedQty']) ? h(purchasing_num($r['inspectedQty'])) . ' ' . h($materialUnit) : '-' ?></td>
            <td class="mono"><?= $rReturn ? h(purchasing_num($rReturn['qty'] ?? 0)) . ' ' . h($materialUnit) : '-' ?></td>
            <td class="mono"><?= isset($r['storedQty']) ? h(purchasing_num($r['storedQty'])) . ' ' . h($materialUnit) : '-' ?></td>
            <td><?php if (($r['result'] ?? '') !== ''): ?><span class="badge-pp <?= $r['result'] === 'Pass' ? 'badge-green' : 'badge-red' ?>"><?= h(strtoupper($r['result'])) ?></span><?php else: ?><span class="badge-pp badge-stone">NOT RECORDED</span><?php endif; ?></td>
            <td style="white-space:normal;max-width:220px"><div style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden" title="<?= h(($r['remarks'] ?? '') ?: '') ?>"><?= h(($r['remarks'] ?? '') ?: '-') ?></div></td>
            <td><?php
              $repFiles = !empty($r['reportFiles']) && is_array($r['reportFiles']) ? $r['reportFiles'] : (!empty($r['reportFile']['dataUrl']) ? [$r['reportFile']] : []);
              if ($repFiles) {
                  foreach ($repFiles as $rfi => $rf) {
                      if (empty($rf['dataUrl'])) continue;
                      echo ($rfi > 0 ? ' ' : '') . '<a href="#" data-preview="' . h($rf['dataUrl']) . '" data-download="' . h($rf['dataUrl']) . '" data-name="' . h($rf['name'] ?? '') . '" title="' . h($rf['name'] ?? '') . '"><i class="fa-solid fa-paperclip"></i></a>';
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
                $rConfirmMsg .= $rHasReturn ? ' Its linked Return will also be deleted and reversed (receipt qty / stock restored, debit note removed).' : ' This entry has no Return linked to it.';
                $rConfirmMsg .= $rStoredQty > 0.0001 ? (' ' . purchasing_num($rStoredQty) . ' ' . $materialUnit . ' it stored to Inventory / Stock will also be taken back out.') : ' It did not store anything to Inventory / Stock.';
              ?>
              <?= action_menu([
                ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('grninspection', ['id' => $g['id'], 'edit' => 1, 'inspId' => $r['id']]) . '#inspectionForm'],
                ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => $selfUrl, 'fields' => ['action' => 'delete_inspection', 'inspId' => $r['id'] ?? ''], 'confirm' => $rConfirmMsg, 'confirmTitle' => ($rHasReturn || $rStoredQty > 0.0001) ? 'Delete Inspection Record and its linked records?' : 'Delete Inspection Record?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$savedInspections): ?>
          <tr><td colspan="10"><?= empty_state('No inspection saved yet for this GRN - fill in the form below and click Save') ?></td></tr>
          <?php endif; ?>
        </tbody>
      </table>
      </div>
    </div>
    <!-- Inspection entry and Raise Return / Store Inventory combined into one card, one form, with a
         single Save button: clicking Save always saves the inspection entry, and - automatically, no
         separate confirmation step - also raises the return (when "Raise Return" is checked) and/or
         stores the entered quantity into inventory (when Stored Inventory Qty > 0). See the save_all
         handler above. -->
    <div class="card-pp">
      <div id="inspFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="nav-section" style="margin:0 0 10px">New Inspection Entry</div>
      <!-- Blank for a brand-new inspection; in edit mode (reached via the GRN list's "Edit" action),
           prefilled from the most recently saved inspection so its current values are visible to
           correct - Save still inserts a new row (see save_all above), never overwrites the old one. -->
      <form method="post" action="<?= h($selfUrl) ?>" id="inspectionForm" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_all">
        <?php if ($editMode): ?>
        <input type="hidden" name="editMode" value="1">
        <input type="hidden" name="editInspectionId" value="<?= h($prefillInsp['id'] ?? '') ?>">
        <input type="hidden" name="editReturnId" value="<?= h($existingReturn['id'] ?? '') ?>">
        <?php endif; ?>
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
          <label class="form-label">INSPECTED QTY (<?= h($materialUnit) ?>) &mdash; Remainder Qty: <?= h($inspectedQtyRemainder) ?> <span style="color:#dc2626">*</span></label>
          <!-- Blank for a brand-new entry - typed in manually, never auto-filled with the remainder
               shown above (that's a hint only). Editing an existing saved entry (Saved Inspection
               Records' own Edit icon) prefills it with THAT entry's own previously saved value, so
               what's shown is what was actually saved, ready to correct - not recalculated from scratch.
               The single mandatory field on this form besides the report file - every other field here
               (Inspector Name, Remarks, Raise Return, etc.) stays optional. -->
          <input type="number" step="any" min="0.001" max="<?= h($receivedQty) ?>" class="form-control" name="inspectedQty" id="inspInspectedQty" placeholder="Enter inspected qty" value="<?= h($prefillInsp['inspectedQty'] ?? '') ?>" required>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspInspectedQtyErr"></div>
        </div>
        <div class="mb-3">
          <label class="form-label">REMARKS / CONDITION</label>
          <textarea class="form-control" name="remarks" rows="3" maxlength="1000" placeholder="Condition / Gate Entry / inspection notes"><?= h($prefillInsp['remarks'] ?? '') ?></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">INSPECTION REPORT / PHOTO (PDF, JPG or PNG) *</label>
          <input type="file" class="form-control" name="reportFile[]" id="inspReportFile" accept=".pdf,.jpg,.jpeg,.png" multiple data-filepicker data-max-bytes="5242880">
          <?php
            $prefillReportFiles = !empty($prefillInsp['reportFiles']) && is_array($prefillInsp['reportFiles'])
                ? $prefillInsp['reportFiles'] : (!empty($prefillInsp['reportFile']['name']) ? [$prefillInsp['reportFile']] : []);
          ?>
          <?php if ($prefillReportFiles): ?>
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:6px">
            Currently on file (click a name to view it; tick Remove to drop it on Save):
            <div class="fp-list" style="margin-top:4px">
              <?php foreach ($prefillReportFiles as $pfi => $pf): if (empty($pf['dataUrl'])) continue; ?>
              <div class="fp-file">
                <span class="fp-name" data-preview="<?= h($pf['dataUrl']) ?>" data-download="<?= h($pf['dataUrl']) ?>" data-name="<?= h($pf['name'] ?? '') ?>" style="cursor:pointer"><i class="fa-solid fa-file"></i> <?= h($pf['name'] ?? '') ?></span>
                <label style="display:flex;align-items:center;gap:4px;font-weight:600;cursor:pointer;white-space:nowrap">
                  <input type="checkbox" name="removeReportFile[]" value="<?= (int)$pfi ?>" style="width:14px;height:14px;margin:0"> Remove
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php else: ?>
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:4px">Required - max 5 MB each. You can select multiple files.</div>
          <?php endif; ?>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspReportFileErr"></div>
        </div>

        <div class="nav-section" style="margin:24px 0 10px">Raise Return / Store Inventory</div>
        <div class="mb-3">
          <label class="form-label">SELECT GRN (OPTIONAL)</label>
          <select class="form-select" name="returnGrnId" id="inspGrn">
            <option value="">All receipts (blended Recv total)</option>
            <?php $selectedGrnId = $existingReturn ? ($existingReturn['grnId'] ?? '') : $g['id']; ?>
            <?php foreach ($grnOptions as $go): ?><option value="<?= h($go['id']) ?>" <?= $go['id'] === $selectedGrnId ? 'selected' : '' ?>><?= h($go['id']) ?> &mdash; <?= h($go['remaining']) ?> <?= h($materialUnit) ?> available</option><?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3" style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="raiseReturn" id="inspEnableReturn" value="1" style="width:16px;height:16px;margin:0" <?= $existingReturn ? 'checked' : '' ?>>
          <label for="inspEnableReturn" style="font-size:12.5px;font-weight:600;margin:0">Raise Return (Unlock return fields only when clicking Raise Return.)</label>
        </div>
        <div class="mb-3">
          <label class="form-label">QTY RETURNED (<?= h($materialUnit) ?>) *</label>
          <input type="number" step="any" min="0" class="form-control" name="returnQty" id="inspQty" placeholder="e.g. 5" value="<?= h($existingReturn['qty'] ?? '') ?>" <?= $existingReturn ? '' : 'disabled' ?>>
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px" id="inspQtyHint">Check "Raise Return" above to enter the return details.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspQtyErr"></div>
        </div>
        <!-- Debit Amount: not shown as its own field - auto-computed (Qty Returned x this item's PO
             rate) the same way Stored Inventory Qty is auto-filled below, via the rate*qty calc in the
             script. Still a real hidden input so its value posts with the rest of the form. -->
        <input type="hidden" name="returnAmount" id="inspAmount" value="<?= h($existingReturn['debitAmount'] ?? 0) ?>" <?= $existingReturn ? '' : 'disabled' ?>>
        <div class="mb-3">
          <label class="form-label">REASON</label>
          <textarea class="form-control" name="returnReason" id="inspReason" rows="3" placeholder="e.g. Dia out of tolerance" <?= $existingReturn ? '' : 'disabled' ?>><?= h($existingReturn['reason'] ?? '') ?></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">STORED INVENTORY QTY (<?= h($materialUnit) ?>)</label>
          <!-- Read-only: filled in automatically from Inspected Qty minus Qty Returned (see
               syncStoredQty() below) - never typed in directly. Still a real, enabled form field (not
               disabled) so its auto-computed value posts along with the rest of the form. -->
          <input type="number" step="any" min="0" max="<?= h($receivedQty) ?>" class="form-control" name="storedQty" id="inspStoredQty" placeholder="e.g. <?= h($receivedQty) ?>" readonly style="background:var(--pp-stone-50,#f8f9fa)" <?= ($stocked && !$editMode) ? 'disabled' : '' ?>>
          <?php if ($stocked && !$editMode): ?><div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px">This GRN has already been stored to inventory.</div><?php else: ?><div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px">Auto-filled: Inspected Qty minus Qty Returned.</div><?php endif; ?>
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
      var grnOptions = <?= json_encode($grnOptions) ?>;
      var blendedRecv = <?= json_encode($blendedRecv) ?>;
      var rate = <?= json_encode($rate) ?>;
      var materialUnit = <?= json_encode($materialUnit) ?>;
      // Editing an existing return: its own old qty is still counted as "already returned" in every
      // remaining/cap figure above (it's only reversed server-side once Save is actually submitted), so
      // add it back here too - otherwise the client-side cap would be tighter than what Save will
      // actually allow, and block legitimately re-entering the same or a larger qty.
      var existingReturnGrnId = <?= json_encode($existingReturn['grnId'] ?? '') ?>;
      var existingReturnQty = <?= json_encode((float)($existingReturn['qty'] ?? 0)) ?>;
      // Editing an existing inspection entry: its own old Stored Inventory Qty is still baked into
      // every "remaining"/"unstocked" figure above (it's only reversed server-side once Save is
      // actually submitted) - add it back here too, the same way existingReturnQty is, so re-entering
      // (or increasing) Inspected Qty on the same entry isn't blocked by its own prior contribution.
      var existingStoredQty = <?= json_encode((float)($prefillInsp['storedQty'] ?? 0)) ?>;
      // Live-sync with the Receipt Details "Edit" form's own RECEIVED QTY field (a separate form/Save,
      // see above) - typing a new value there updates the caps every quantity field on this form is
      // validated against, without needing that other form to actually be saved first.
      var thisGrnId = <?= json_encode($g['id']) ?>;
      var returnedAgainstThisGrn = <?= json_encode(purchasing_grn_total_returned($g['id'])) ?>;
      var storedAgainstThisGrn = <?= json_encode((float)($g['storedQtyTotal'] ?? 0)) ?>;
      var hasExistingReportFile = <?= json_encode(!empty($prefillReportFiles)) ?>;

      var grnSelect = document.getElementById('inspGrn');
      var enableCheckbox = document.getElementById('inspEnableReturn');
      var qtyInput = document.getElementById('inspQty');
      var qtyHint = document.getElementById('inspQtyHint');
      var qtyErr = document.getElementById('inspQtyErr');
      var amountInput = document.getElementById('inspAmount');
      var reasonInput = document.getElementById('inspReason');
      var inspectedQtyInput = document.getElementById('inspInspectedQty');
      var inspectedQtyErr = document.getElementById('inspInspectedQtyErr');
      var storedQtyInput = document.getElementById('inspStoredQty');
      var storedQtyErr = document.getElementById('inspStoredQtyErr');
      var errBox = document.getElementById('inspFormError');
      var form = document.getElementById('inspectionForm');

      // The single cap every Kg quantity on this form is validated against: whatever the "Select GRN"
      // dropdown currently makes available (that one receipt's qty minus anything already returned
      // from it), or the blended unstocked total across every receipt when "All receipts" is chosen.
      function currentRecvQty() {
        var base;
        if (!grnSelect.value) {
          base = blendedRecv;
        } else {
          base = 0;
          for (var i = 0; i < grnOptions.length; i++) {
            if (grnOptions[i].id === grnSelect.value) { base = parseFloat(grnOptions[i].remaining) || 0; break; }
          }
        }
        if (existingReturnQty > 0 && (grnSelect.value === existingReturnGrnId || (!grnSelect.value && !existingReturnGrnId))) {
          base += existingReturnQty;
        }
        if (existingStoredQty > 0) {
          base += existingStoredQty;
        }
        return base;
      }
      // Qty Returned's real allowed max: the selected GRN's available quantity, further narrowed down
      // to Inspected Qty when one is entered - you can never return more than you inspected.
      function returnCap() {
        var grnCap = currentRecvQty();
        var inspected = parseFloat(inspectedQtyInput.value);
        if (isFinite(inspected) && inspected > 0) return Math.min(grnCap, inspected);
        return grnCap;
      }
      function syncHint() {
        if (!enableCheckbox.checked) { qtyHint.textContent = 'Check "Raise Return" above to enter the return details.'; return; }
        var allowed = returnCap();
        var inspected = parseFloat(inspectedQtyInput.value);
        var cappedByInspected = isFinite(inspected) && inspected > 0 && allowed === inspected;
        qtyInput.max = allowed > 0 ? allowed : 0;
        qtyHint.textContent = allowed > 0
          ? ('Allowed: up to ' + allowed + ' ' + materialUnit + ' (' + (cappedByInspected ? 'Inspected Qty' : 'available quantity for the selected GRN') + ')')
          : 'No quantity available to return';
      }
      function recalcAmount() {
        var qty = parseFloat(qtyInput.value);
        if (!isFinite(rate) || !isFinite(qty) || qty <= 0) return;
        amountInput.value = Math.round(rate * qty * 100) / 100;
      }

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
      // Inspected Qty and Stored Inventory Qty are capped the same way as Qty Returned - against the
      // selected GRN's available quantity - even though they're not part of the return itself.
      function validateCap(input, errEl, label) {
        input.max = currentRecvQty() > 0 ? currentRecvQty() : 0;
        if (input.disabled || input.value.trim() === '') { setFieldError(input, errEl, ''); return true; }
        var cap = currentRecvQty();
        var val = parseFloat(input.value);
        if (!isFinite(val) || val < 0) { setFieldError(input, errEl, label + ' must be a valid number.'); return false; }
        if (val > cap + 0.0001) { setFieldError(input, errEl, label + ' cannot exceed the available quantity for the selected GRN (' + cap + ' ' + materialUnit + ').'); return false; }
        setFieldError(input, errEl, '');
        return true;
      }
      // Stored Inventory Qty is read-only and always auto-computed: it defaults to Inspected Qty, and
      // live-subtracts whatever's typed in Qty Returned (only while Raise Return is checked), so it
      // always reflects "what's left of what was inspected after any return" with no manual entry.
      function syncStoredQty() {
        var inspected = parseFloat(inspectedQtyInput.value);
        if (!isFinite(inspected) || inspected <= 0) { storedQtyInput.value = ''; setFieldError(storedQtyInput, storedQtyErr, ''); return; }
        var returned = enableCheckbox.checked ? parseFloat(qtyInput.value) : NaN;
        var remaining = Math.max(0, inspected - (isFinite(returned) ? returned : 0));
        storedQtyInput.value = (Math.round(remaining * 1000) / 1000);
        validateCap(storedQtyInput, storedQtyErr, 'Stored Inventory Qty');
      }
      function validateReturnQty() {
        if (!enableCheckbox.checked) { setFieldError(qtyInput, qtyErr, ''); return true; }
        var cap = returnCap();
        var qtyVal = parseFloat(qtyInput.value);
        var inspected = parseFloat(inspectedQtyInput.value);
        var cappedByInspected = isFinite(inspected) && inspected > 0 && cap === inspected;
        var capNote = cappedByInspected ? 'Inspected Qty' : 'available quantity for the selected GRN';
        if (cap <= 0) { setFieldError(qtyInput, qtyErr, 'No quantity is available to return.'); return false; }
        if (!isFinite(qtyVal) || qtyVal <= 0) { setFieldError(qtyInput, qtyErr, 'Returned quantity must be greater than 0 ' + materialUnit + '.'); return false; }
        if (qtyVal > cap) { setFieldError(qtyInput, qtyErr, 'Returned quantity cannot exceed the ' + capNote + ' (' + cap + ' ' + materialUnit + ').'); return false; }
        setFieldError(qtyInput, qtyErr, '');
        return true;
      }

      // Qty Returned / Debit Amount / Reason stay disabled (and blank) until this checkbox is ticked -
      // unticking it again re-disables and clears them, so a return can never be raised by accident.
      enableCheckbox.addEventListener('change', function () {
        var on = enableCheckbox.checked;
        qtyInput.disabled = !on;
        amountInput.disabled = !on;
        reasonInput.disabled = !on;
        if (!on) { qtyInput.value = ''; amountInput.value = ''; reasonInput.value = ''; setFieldError(qtyInput, qtyErr, ''); }
        syncHint();
        syncStoredQty();
      });
      grnSelect.addEventListener('change', function () {
        syncHint();
        validateCap(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty');
        validateReturnQty();
        syncStoredQty();
      });
      qtyInput.addEventListener('input', function () { recalcAmount(); validateReturnQty(); syncStoredQty(); });
      // Changing Inspected Qty live-narrows (or widens) Qty Returned's own allowed range, re-checks
      // whatever is already typed there, and refreshes the auto-computed Stored Inventory Qty - all
      // three fields are linked off this one value.
      inspectedQtyInput.addEventListener('input', function () {
        validateCap(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty');
        syncHint();
        validateReturnQty();
        syncStoredQty();
      });
      syncHint();
      validateCap(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty');
      syncStoredQty();

      // Receipt Details' own RECEIVED QTY field (its own separate form/Save button above) - typing a
      // new value there updates this GRN's own entry in grnOptions and every quantity field's max/cap
      // here, live, and clamps down anything already typed that would now exceed it - a preview only;
      // nothing is actually saved until that card's own Save button is clicked.
      var grnEditQtyInput = document.getElementById('grnEditQtyInput');
      if (grnEditQtyInput) {
        grnEditQtyInput.addEventListener('input', function () {
          var newQty = parseFloat(grnEditQtyInput.value);
          if (!isFinite(newQty) || newQty < 0) return;
          for (var i = 0; i < grnOptions.length; i++) {
            if (grnOptions[i].id === thisGrnId) {
              grnOptions[i].remaining = Math.max(0, Math.round((newQty - returnedAgainstThisGrn - storedAgainstThisGrn) * 1000) / 1000);
              break;
            }
          }
          var cap = currentRecvQty();
          if (parseFloat(inspectedQtyInput.value) > cap) inspectedQtyInput.value = cap;
          if (parseFloat(qtyInput.value) > cap) qtyInput.value = cap;
          validateCap(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty');
          syncHint();
          validateReturnQty();
          syncStoredQty();
        });
      }

      // Inspection Report / Photo: required unless this entry already has one on file and no new file
      // is chosen (choosing a new file always replaces it) - validated here (inline, next to the field)
      // and again server-side, which is the authoritative check.
      var reportFileInput = document.getElementById('inspReportFile');
      var reportFileErr = document.getElementById('inspReportFileErr');
      function validateReportFile() {
        var hasNewFile = reportFileInput.files && reportFileInput.files.length > 0;
        if (!hasNewFile && !hasExistingReportFile) {
          setFieldError(reportFileInput, reportFileErr, 'Please upload the Inspection Report / Photo before saving.');
          return false;
        }
        setFieldError(reportFileInput, reportFileErr, '');
        return true;
      }
      reportFileInput.addEventListener('change', validateReportFile);

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      // One Save button submits the whole form (inspection entry + optional return + optional store).
      // Every quantity field is re-validated against the selected GRN's available quantity here; any
      // failure keeps its own inline error visible and blocks the submit - the server (save_all
      // handler) re-checks everything again regardless, as the authoritative source of truth.
      form.addEventListener('submit', function (e) {
        errBox.style.display = 'none';
        var ok = true;
        if (!validateCap(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty')) ok = false;
        if (!validateCap(storedQtyInput, storedQtyErr, 'Stored Inventory Qty')) ok = false;
        if (!validateReportFile()) ok = false;
        if (enableCheckbox.checked) {
          if (!validateReturnQty()) ok = false;
          var amtVal = parseFloat(amountInput.value);
          if (!isFinite(amtVal) || amtVal < 0) { showError('Enter a valid debit amount.'); ok = false; }
        }
        if (!ok) {
          e.preventDefault();
          var firstInvalid = form.querySelector('.is-invalid');
          if (firstInvalid) firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    })();
    </script>
<?php layout_end();
