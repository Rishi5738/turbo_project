<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();
production_guard('jobcards');

$jcId = get('id') ?: (get('jobCardDetailId') ?: post('id'));
$jc = production_jobcard($jcId);
if (!$jc) {
    flash_error('Job Card not found');
    redirect(url('jobcards'));
}
$allStages = stages();
$tabKeys = array_merge($allStages, ['ReadyForDispatch']);
$unlockedTabs = production_unlocked_tabs($jc);
// Dispatch stays unlocked on every tab/view of this job card - not just the one render that jumped to
// it - once the Finished Goods Stock shortcut actually makes it reachable (stock on hand, or already
// dispatched that way): see production_dispatch_stock_reachable()/jc_dispatched_via_skip(). It's kept
// out of production_unlocked_tabs() itself only to keep that function's own meaning (progress strictly
// via currentStage) unambiguous for its other callers.
if (!in_array('Dispatch', $unlockedTabs, true) && production_dispatch_stock_reachable($jc)) $unlockedTabs[] = 'Dispatch';
// Default landing tab always follows the job card's own actual progress (currentStage), never the
// stock-unlocked Dispatch tab added above - that shortcut makes Dispatch reachable/clickable, but
// shouldn't hijack where a plain "open this job card" link (with no tab in the URL) lands; the user
// still has to actually choose Dispatch (via its tab or the Finished Goods Stock badge) to land there.
$stageIdx = max(0, min((int)($jc['currentStage'] ?? 0), count($allStages) - 1));
$defaultTab = (($jc['stages'][end($allStages)]['status'] ?? '') === 'done') ? 'ReadyForDispatch' : $allStages[$stageIdx];
$tab = is_post() ? post('tab') : get('tab');
if (!in_array($tab, $tabKeys, true)) {
    $tab = $defaultTab;
} elseif (!in_array($tab, $unlockedTabs, true)) {
    // Requested stage hasn't been reached yet (currentStage not advanced that far, and the Finished
    // Goods Stock shortcut doesn't apply either) - bounce back to the furthest stage actually unlocked
    // rather than letting a typed/forged URL skip ahead.
    flash_error('Complete the previous stage first to unlock ' . ($tab === 'ReadyForDispatch' ? 'Dispatched' : $tab) . '.');
    $tab = $defaultTab;
}
$stage = $tab === 'ReadyForDispatch' ? 'Dispatch' : $tab;
$here = fn(string $t, array $extra = []) => url('jobcarddetail', ['id' => $jc['id'], 'tab' => $t] + $extra);

/* ------------------------------ POST handlers ------------------------------ */
$fgError = false;
$insertErr = false;
$scrapErr = false;
$miError = false;
$reworkErr = false;
$stickyEntry = null;   // entry values re-shown in the form after a validation error
$stickyEditId = '';
if (is_post()) {
    csrf_verify();
    $action = post('action');
    $pStage = post('stage');
    if (!in_array($pStage, $allStages, true) || !in_array($pStage, $unlockedTabs, true)) $pStage = $stage;
    $jc['stages'][$pStage]['entries'] = $jc['stages'][$pStage]['entries'] ?? [];
    $jc['stages'][$pStage]['status'] = $jc['stages'][$pStage]['status'] ?? 'pending';

    if ($action === 'unlock_dispatch_stock') {
        // The "Finished Goods Stock - Dispatch" badge's own popup - deliberately unlocks the Dispatch
        // tab for this job card (production_dispatch_stock_reachable()'s jc['dispatchStockUnlocked']
        // flag) without navigating anywhere; re-checked server-side (production_dispatch_stock_available())
        // so this can't be used to unlock Dispatch when stock doesn't actually cover the order.
        if (production_dispatch_stock_available($jc)) {
            $jc['dispatchStockUnlocked'] = true;
            db_save('jobCards', $jc);
            flash_success('Dispatch unlocked - open the Dispatch tab whenever you\'re ready.');
        } else {
            flash_error('Finished Goods Stock no longer covers the full remaining order - Dispatch stays locked.');
        }
        redirect($here($tab));
    } elseif ($action === 'add_entry' || $action === 'update_entry') {
        $isUpdate = $action === 'update_entry';
        $idx = null;
        if ($isUpdate) {
            foreach ($jc['stages'][$pStage]['entries'] as $i => $e) if (($e['id'] ?? '') === post('entryId')) $idx = $i;
            if ($idx === null) {
                flash_error('Entry not found (it may have been deleted)');
                redirect($here($tab));
            }
        }
        $errs = production_entry_errors($pStage, production_stage_machines($pStage), $jc, $isUpdate ? post('entryId') : '');
        $base = $isUpdate ? $jc['stages'][$pStage]['entries'][$idx] : ['id' => uid('E'), 'date' => today()];
        $entry = production_entry_from_post($pStage, $base);
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $stickyEntry = $entry;
            $stickyEditId = $isUpdate ? post('entryId') : '';
        } else {
            if (($entry['date'] ?? '') === '') $entry['date'] = today();
            if ($isUpdate) {
                $jc['stages'][$pStage]['entries'][$idx] = $entry;
            } else {
                $jc['stages'][$pStage]['entries'][] = $entry;
                if ($jc['stages'][$pStage]['status'] === 'pending') $jc['stages'][$pStage]['status'] = 'in-progress';
            }
            if (in_array($pStage, ['Final Inspection', 'Dispatch'], true)) production_set_jc_part_name($jc, $entry['partName'] ?? '');
            // Keeps this entry's own REJECTED/REWORK quantities automatically mirrored into Scrap
            // Management / Rework History - no separate "Send Rejected Qty to Scrap" / "Log Rework" step
            // needed. Re-save the (mutated) entry back into its slot so the linked ids persist.
            if ($pStage === 'Final Inspection') {
                production_fi_sync_scrap_rework($jc, $entry);
                $jc['stages'][$pStage]['entries'][$isUpdate ? $idx : array_key_last($jc['stages'][$pStage]['entries'])] = $entry;
            }
            // A piece becomes finished stock the moment it's confirmed PASSED at Final Inspection (not
            // merely machined - rejected/rework pieces never hit stock); Dispatch draws that same stock
            // back down. Only the delta between the old and new qty is applied so editing an entry
            // doesn't double-count it.
            if ($pStage === 'Final Inspection' || $pStage === 'Dispatch') {
                $qtyField = $pStage === 'Final Inspection' ? 'qtyPassed' : 'qtyProduced';
                $oldQty = $isUpdate ? (float)($base[$qtyField] ?? 0) : 0.0;
                $newQty = (float)($entry[$qtyField] ?? 0);
                $delta = round($newQty - $oldQty, 3);
                $itemName = (string)($jc['item'] ?? '');
                if ($pStage === 'Final Inspection') {
                    if ($delta > 0) production_add_finished_stock($itemName, $delta);
                    elseif ($delta < 0) production_deduct_finished_stock($itemName, -$delta);
                } else {
                    if ($delta > 0) production_deduct_finished_stock($itemName, $delta);
                    elseif ($delta < 0) production_add_finished_stock($itemName, -$delta);
                    // Dispatching also consumes whatever tools the Component Master lists as required for
                    // this item (Tools Required: tool + qty-per-piece), deducted from Tools stock.
                    production_apply_tool_consumption($jc, db_find('saleOrders', $jc['soId'] ?? ''), $delta);
                }
            }
            db_save('jobCards', $jc);
            flash_success(($isUpdate ? 'Entry updated for ' : 'Entry saved for ') . $pStage);
            redirect($here($tab));
        }
    } elseif ($action === 'complete_stage') {
        if (($jc['stages'][$pStage]['status'] ?? '') === 'done') {
            flash_error($pStage . ' is already complete');
            redirect($here($tab));
        }
        // A stage with a qty ceiling against the job card's own Qty can't be marked complete until every
        // piece is actually accounted for - otherwise the stage would move on with pieces silently left
        // unallocated/unlogged/uninspected. Cutting and Forging have no such running total to check.
        $remainingLabel = ['Allocation' => 'unallocated', 'Machining' => 'remaining', 'Final Inspection' => 'not yet passed', 'Dispatch' => 'still to dispatch'][$pStage] ?? null;
        if ($remainingLabel !== null) {
            $remaining = match ($pStage) {
                'Allocation' => production_allocation_required_remaining($jc),
                'Machining' => production_machining_remaining($jc),
                // Gated on Qty Passed (not Qty Checked) - inspecting/passing more than ordered is fine,
                // but every ordered piece must actually have passed before moving on to Dispatch.
                'Final Inspection' => production_fi_pass_remaining($jc),
                // The full ordered Qty must actually be dispatched - production_dispatch_remaining() is
                // capped at what's currently available to ship and would wrongly read 0 (and let this
                // stage complete) on a partial dispatch while the rest is still awaiting Final Inspection.
                'Dispatch' => production_dispatch_order_remaining($jc),
            };
            if ($remaining > 0.0001) {
                flash_error('Cannot complete ' . $pStage . ' yet - ' . purchasing_num($remaining) . ' Pcs ' . $remainingLabel . '. Log the remaining quantity first.');
                redirect($here($tab));
            }
        }
        $next = production_complete_stage($jc, $pStage);
        db_save('jobCards', $jc);
        flash_success($pStage . ' marked complete');
        redirect($here($next));
    } elseif ($action === 'delete_entry_confirmed') {
        $before = count($jc['stages'][$pStage]['entries']);
        $delEntry = null;
        foreach ($jc['stages'][$pStage]['entries'] as $e) if (($e['id'] ?? '') === post('entryId')) { $delEntry = $e; break; }
        $jc['stages'][$pStage]['entries'] = array_values(array_filter($jc['stages'][$pStage]['entries'], fn($e) => ($e['id'] ?? '') !== post('entryId')));
        if (count($jc['stages'][$pStage]['entries']) === $before) {
            flash_error('Entry not found (it may already be deleted)');
        } else {
            // Undo this entry's effect on Finished Goods stock, mirroring the add/update sync above.
            $delQty = $pStage === 'Final Inspection' ? (float)($delEntry['qtyPassed'] ?? 0) : (float)($delEntry['qtyProduced'] ?? 0);
            if ($delQty > 0) {
                $itemName = (string)($jc['item'] ?? '');
                if ($pStage === 'Final Inspection') production_deduct_finished_stock($itemName, $delQty);
                elseif ($pStage === 'Dispatch') {
                    production_add_finished_stock($itemName, $delQty);
                    // Give back the tools that entry's dispatch had consumed.
                    production_apply_tool_consumption($jc, db_find('saleOrders', $jc['soId'] ?? ''), -$delQty);
                }
            }
            // Deleting a Final Inspection entry also removes whatever scrap/rework it had auto-generated
            // from its own REJECTED/REWORK quantities (production_fi_sync_scrap_rework()).
            if ($pStage === 'Final Inspection') {
                if (!empty($delEntry['fiScrapId'])) db_delete('scrapEntries', $delEntry['fiScrapId']);
                if (!empty($delEntry['fiReworkId'])) production_delete_rework($delEntry['fiReworkId']);
            }
            db_save('jobCards', $jc);
            flash_success('Entry deleted');
        }
        redirect($here($tab));
    } elseif ($action === 'scrap_log') {
        $sType = post('scrapType');
        $sStatus = post('scrapStatus');
        $errs = production_check_numbers(['scrapQty' => ['Scrap quantity', true], 'scrapWeight' => ['Scrap weight', false]]);
        if (!production_valid_date(post('scrapDate'))) $errs[] = 'Please enter a valid scrap date';
        if (!in_array($sType, production_scrap_type_options(), true)) $errs[] = 'Please choose a valid scrap type';
        if (!in_array($sStatus, ['in-store', 'sold', 'sent-recycle'], true)) $errs[] = 'Please choose a valid scrap status';
        if (!$errs && post_num('scrapQty') <= 0 && post_num('scrapWeight') <= 0) $errs[] = 'Enter a scrap quantity or weight greater than zero';
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $scrapErr = true;
        } else {
            db_save('scrapEntries', array_merge(production_jc_identity($jc),
                ['id' => uid('SC'), 'companyId' => $jc['companyId'], 'jobCardId' => $jc['id'], 'stage' => $pStage,
                'date' => post('scrapDate'), 'qtyPcs' => post_num('scrapQty'), 'weightKg' => post_num('scrapWeight'),
                'type' => $sType, 'disposedStatus' => $sStatus]));
            flash_success('Scrap entry logged for ' . $pStage);
            redirect(url('scrap'));
        }
    } elseif ($action === 'submit_rework') {
        $rwQty = post_num('rwQty');
        $rwDate = post('rwDate');
        $rwReason = trim((string)post('rwReason'));
        $rwAction = trim((string)post('rwAction'));
        $rwBy = trim((string)post('rwBy'));
        $rwStatus = post('rwStatus') === 'completed' ? 'completed' : 'in-progress';
        $errs = production_check_text(['rwReason' => 'Reason', 'rwAction' => 'Action taken', 'rwBy' => 'Reworked by']);
        if (!production_valid_date($rwDate)) $errs[] = 'Please enter a valid rework date';
        if ($rwQty <= 0) $errs[] = 'Enter a rework quantity greater than zero';
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $reworkErr = true;
        } else {
            $id = uid('RW');
            $ident = production_jc_identity($jc);
            $reworkRow = array_merge($ident, [
                'id' => $id,
                'companyId' => $jc['companyId'],
                'jobCardId' => $jc['id'],
                'stage' => $pStage,
                'date' => $rwDate,
                'qty' => $rwQty,
                'reason' => $rwReason,
                'action' => $rwAction,
                'reworkedBy' => $rwBy,
                'status' => $rwStatus,
                'addedToProduction' => false,
                'recoveredQty' => 0,
                'scrappedQty' => 0,
            ]);
            db_save('reworkEntries', $reworkRow);
            if ($rwStatus === 'completed') {
                production_sync_rework_scrap($reworkRow);
            }
            flash_success('Rework entry logged for ' . $pStage);
            redirect(url('rework'));
        }
    } elseif ($action === 'save_fg') {
        $name = post('fgParam');
        $errs = [];
        if ($name === '') $errs[] = 'Parameter name is required';
        $errs = array_merge($errs, production_check_text(['fgParam' => 'Parameter', 'fgSpec' => 'Specification', 'fgMethod' => 'Inspection method'], 150));
        foreach (['fgMin' => 'Min', 'fgMax' => 'Max', 'fgFirstOff' => 'First off'] as $k => $lbl) {
            if (post($k) !== '' && !is_numeric(post($k))) $errs[] = $lbl . ' must be a number';
        }
        if (!$errs && post('fgMin') !== '' && post('fgMax') !== '' && post_num('fgMin') > post_num('fgMax')) $errs[] = 'Min cannot be greater than Max';
        $rowId = post('rowId');
        $knownRows = array_column($jc['finishedGoodsChecks'] ?? [], 'id');
        if ($rowId !== '' && !in_array($rowId, $knownRows, true)) {
            flash_error('Parameter not found (it may have been deleted)');
            redirect($here($tab));
        }
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $fgError = true;
        } else {
            $num = fn($k) => post($k) !== '' ? post_num($k) : null;
            $data = ['parameter' => $name, 'specTolerance' => post('fgSpec'), 'inspectionMethod' => post('fgMethod'),
                'min' => $num('fgMin'), 'max' => $num('fgMax'), 'firstOff' => $num('fgFirstOff')];
            $jc['finishedGoodsChecks'] = $jc['finishedGoodsChecks'] ?? [];
            if ($rowId === '') {
                $jc['finishedGoodsChecks'][] = ['id' => uid('FG')] + $data + ['hourlyValues' => []];
                $msg = 'Parameter added to Finished Goods log';
            } else {
                foreach ($jc['finishedGoodsChecks'] as $i => $r) if (($r['id'] ?? '') === $rowId) $jc['finishedGoodsChecks'][$i] = array_merge($r, $data);
                $msg = 'Parameter updated';
            }
            db_save('jobCards', $jc);
            flash_success($msg);
            redirect($here($tab));
        }
    } elseif ($action === 'delete_fg_confirmed') {
        $before = count($jc['finishedGoodsChecks'] ?? []);
        $jc['finishedGoodsChecks'] = array_values(array_filter($jc['finishedGoodsChecks'] ?? [], fn($r) => ($r['id'] ?? '') !== post('rowId')));
        if (count($jc['finishedGoodsChecks']) === $before) {
            flash_error('Parameter not found (it may already be deleted)');
        } else {
            db_save('jobCards', $jc);
            flash_success('Parameter deleted');
        }
        redirect($here($tab));
    } elseif ($action === 'save_insert_life') {
        $slot = (int)post('toolIndex');
        if ($slot < 0 || $slot > 7) {
            flash_error('Invalid tool slot');
            redirect($here($tab));
        }
        $errs = production_check_text(['ilName' => 'Insert name', 'ilOperation' => 'Operation'], 150);
        $readings = [];
        foreach (range(1, 12) as $n) {
            $v = post('ilr' . $n);
            if ($v !== '' && !is_numeric($v)) $errs[] = 'Reading ' . $n . ' must be a number';
            $readings[] = $v !== '' && is_numeric($v) ? $v + 0 : null;
        }
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $insertErr = true;
        } else {
            $nums = array_values(array_filter($readings, fn($v) => $v !== null));
            $avg = $nums ? round(array_sum($nums) / count($nums), 3) : null;
            $jc['insertLifeChecks'] = $jc['insertLifeChecks'] ?? [];
            $jc['insertLifeChecks'][$slot] = ['insertName' => post('ilName'), 'operation' => post('ilOperation'), 'readings' => $readings, 'average' => $avg];
            ksort($jc['insertLifeChecks']);
            db_save('jobCards', $jc);
            flash_success('Tool ' . ($slot + 1) . ' insert life updated');
            redirect($here($tab));
        }
    } elseif ($action === 'save_fg_hours') {
        $vals = $_POST['fgv'] ?? [];
        $bad = false;
        foreach ($jc['finishedGoodsChecks'] ?? [] as $i => $r) {
            if (!isset($vals[$r['id']]) || !is_array($vals[$r['id']])) continue;
            $hv = [];
            foreach (PRODUCTION_FG_HOURS as $k => $_) {
                $x = $vals[$r['id']][$k] ?? '';
                $x = is_array($x) ? '' : trim((string)$x);
                if ($x !== '' && !is_numeric($x)) $bad = true;
                $hv[$k] = $x === '' || !is_numeric($x) ? null : $x + 0;
            }
            $jc['finishedGoodsChecks'][$i]['hourlyValues'] = $hv;
        }
        if ($bad) flash_error('Some hourly values were not numbers and were left blank');
        db_save('jobCards', $jc);
        flash_success('Hourly values saved');
        redirect($here($tab));
    } elseif ($action === 'save_material_issue') {
        $lineKey = trim((string)post('miMaterial'));
        $rowId = post('rowId');
        $jc['materialIssues'] = $jc['materialIssues'] ?? [];
        $existing = null;
        foreach ($jc['materialIssues'] as $mi) if (($mi['id'] ?? '') === $rowId) $existing = $mi;
        $line = null;
        if (str_starts_with($lineKey, 'inv:')) {
            $rmId = substr($lineKey, 4);
            $rm = db_find('rawMaterials', $rmId);
            if ($rm && ($rm['companyId'] ?? '') === $jc['companyId']) {
                // Live stock balance, with this row's own old qty added back when editing it (it hasn't
                // been restored to currentStock yet at this point), so re-saving the same qty always validates.
                $avail = (float)($rm['currentStock'] ?? 0);
                if ($existing && ($existing['materialId'] ?? '') === $rmId) $avail += (float)($existing['qty'] ?? 0);
                $line = ['key' => $lineKey, 'material' => $rm['name'] ?? '', 'unit' => $rm['unit'] ?? 'Kg', 'materialId' => $rm['id'], 'available' => round($avail, 2)];
            }
        } else {
            foreach (production_jc_material_supplies($jc) as $l) if ($l['key'] === $lineKey) { $line = $l; break; }
        }
        $qtyRaw = trim((string)post('miQty'));
        $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
        $miDate = post('miDate');
        $issuedBy = post('miBy');
        if ($rowId !== '' && !$existing) {
            flash_error('Material issue not found (it may have been deleted)');
            redirect($here($tab));
        }
        $errs = production_check_text(['miBy' => 'Issued by']);
        if (!$line) $errs[] = 'Please select a raw material';
        if ($qtyRaw === '' || !is_numeric($qtyRaw) || $qty <= 0) $errs[] = 'Quantity must be greater than zero';
        if ($miDate !== '' && !production_valid_date($miDate)) $errs[] = 'Please enter a valid date';
        if (!$errs && $line) {
            $available = isset($line['materialId']) ? $line['available'] : round($line['suppliedQty'] - production_ms_line_issued($line['key'], $jc['id'], $existing['id'] ?? ''), 2);
            if ($qty > $available) $errs[] = 'Quantity (' . purchasing_num($qty) . ') exceeds available stock of ' . $line['material'] . ' (' . purchasing_num($available) . ' ' . $line['unit'] . ')';
        }
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $miError = true;
        } else {
            $newRow = ['id' => $existing['id'] ?? uid('MI'), 'materialName' => $line['material'], 'unit' => $line['unit'],
                'qty' => $qty, 'date' => $miDate ?: today(), 'issuedBy' => $issuedBy];
            $newRow += isset($line['materialId'])
                ? ['materialId' => $line['materialId']]
                : ['msLineKey' => $line['key'], 'msId' => $line['msId']];
            db_tx(function () use (&$jc, $existing, &$newRow) {
                // A row sourced from Inventory/Stock (or a legacy row issued before this card's material
                // came from linked Material Supply entries) deducted straight from the pooled Raw
                // Materials stock; restore that before applying the replacement row's own deduction (if
                // any), since a Material Supply-linked row's balance is computed live from materialIssues
                // instead. GRN itself only tracks what's been received, not what's since been issued out -
                // that's this pooled stock total, and these transactions are its movement history.
                if ($existing && !empty($existing['materialId'])) {
                    purchasing_adjust_stock($existing['materialId'], (float)($existing['qty'] ?? 0));
                    // Reverse this issue's own GRN allocation(s) with one IN row per GRN it was drawn
                    // from (falling back to one untraced row for a pre-FIFO-tracking legacy issue), so
                    // Stock Movements stays correct per-GRN, not just in the pooled total.
                    $oldAllocs = $existing['grnAllocations'] ?? [['grnId' => '', 'poId' => '', 'qty' => (float)($existing['qty'] ?? 0)]];
                    foreach ($oldAllocs as $alloc) {
                        if ((float)($alloc['qty'] ?? 0) <= 0) continue;
                        db_save('stockTransactions', [
                            'id' => uid('STX'), 'companyId' => $jc['companyId'], 'materialId' => $existing['materialId'],
                            'date' => today(), 'qty' => (float)$alloc['qty'], 'type' => 'in',
                            'grnId' => $alloc['grnId'] ?? '', 'poId' => $alloc['poId'] ?? '', 'jobCardId' => $jc['id'], 'item' => $existing['materialName'] ?? '',
                        ]);
                    }
                }
                if (!empty($newRow['materialId'])) {
                    purchasing_adjust_stock($newRow['materialId'], -(float)$newRow['qty']);
                    // Attribute this issuance to the specific GRN batch(es) it was actually drawn from
                    // (oldest stocked GRN first), so the GRN module's Stock Movements (IN/OUT) tab shows
                    // a real GRN No./PO No. instead of "-", even though the picker above just lists a
                    // pooled per-material total. One OUT row per GRN involved - a fresh row every time,
                    // never overwriting a previous one.
                    $newRow['grnAllocations'] = production_grn_fifo_allocate($newRow['materialId'], (float)$newRow['qty']);
                    foreach ($newRow['grnAllocations'] as $alloc) {
                        if ((float)($alloc['qty'] ?? 0) <= 0) continue;
                        db_save('stockTransactions', [
                            'id' => uid('STX'), 'companyId' => $jc['companyId'], 'materialId' => $newRow['materialId'],
                            'date' => $newRow['date'], 'qty' => (float)$alloc['qty'], 'type' => 'out',
                            'grnId' => $alloc['grnId'] ?? '', 'poId' => $alloc['poId'] ?? '', 'jobCardId' => $jc['id'], 'item' => $newRow['materialName'] ?? '',
                        ]);
                    }
                }
                if ($existing) {
                    foreach ($jc['materialIssues'] as $i => $mi) if (($mi['id'] ?? '') === $newRow['id']) $jc['materialIssues'][$i] = $newRow;
                } else {
                    $jc['materialIssues'][] = $newRow;
                }
                db_save('jobCards', $jc);
            });
            flash_success($existing ? 'Material issue updated' : 'Material issued to ' . $jc['id']);
            redirect($here($tab));
        }
    } elseif ($action === 'delete_material_issue_confirmed') {
        $rowId = post('rowId');
        $jc['materialIssues'] = $jc['materialIssues'] ?? [];
        $existing = null;
        foreach ($jc['materialIssues'] as $mi) if (($mi['id'] ?? '') === $rowId) $existing = $mi;
        if (!$existing) {
            flash_error('Material issue not found (it may already be deleted)');
        } else {
            db_tx(function () use (&$jc, $existing, $rowId) {
                // Legacy rows deducted from Raw Materials stock directly; restore it. Material
                // Supply-linked rows need no restore step — removing the row restores the available
                // balance automatically since it's computed live from what remains in materialIssues.
                if (!empty($existing['materialId'])) {
                    purchasing_adjust_stock($existing['materialId'], (float)($existing['qty'] ?? 0));
                    // Append a reversal IN row per GRN this issue was originally drawn from (falling back
                    // to one untraced row for a pre-FIFO-tracking legacy issue), rather than removing
                    // history - the GRN page's Stock Movements tab keeps every issue and reversal as its
                    // own line, correct per-GRN.
                    $oldAllocs = $existing['grnAllocations'] ?? [['grnId' => '', 'poId' => '', 'qty' => (float)($existing['qty'] ?? 0)]];
                    foreach ($oldAllocs as $alloc) {
                        if ((float)($alloc['qty'] ?? 0) <= 0) continue;
                        db_save('stockTransactions', [
                            'id' => uid('STX'), 'companyId' => $jc['companyId'], 'materialId' => $existing['materialId'],
                            'date' => today(), 'qty' => (float)$alloc['qty'], 'type' => 'in',
                            'grnId' => $alloc['grnId'] ?? '', 'poId' => $alloc['poId'] ?? '', 'jobCardId' => $jc['id'], 'item' => $existing['materialName'] ?? '',
                        ]);
                    }
                }
                $jc['materialIssues'] = array_values(array_filter($jc['materialIssues'], fn($mi) => ($mi['id'] ?? '') !== $rowId));
                db_save('jobCards', $jc);
            });
            flash_success('Material issue deleted and stock restored');
        }
        redirect($here($tab));

    } else {
        flash_error('Unknown action');
        redirect($here($tab));
    }
}

/* ------------------------------ export ------------------------------ */
if (get('export') === 'csv') {
    [$hd, $rows] = production_stage_report($jc, $stage);
    if (!$rows) {
        flash_error('No entries to export for ' . $stage);
        redirect($here($tab));
    }
    csv_download($jc['id'] . '_' . str_replace(' ', '_', $stage) . '_Report.csv', $hd, $rows);
}
if (get('export') === 'fglog') {
    production_fg_log_print($jc);
}

$so = db_find('saleOrders', $jc['soId'] ?? '');
$cust = db_find('customers', ($jc['customerId'] ?? '') ?: ($so['customerId'] ?? ''));

$pageHead = function () use ($jc, $cust, $here, $tab) {
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px;text-decoration:none" href="<?= h(url('jobcards')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
          <h3>Job Card</h3>
          <div class="desc"><?= h($jc['id']) ?> &middot; <?= h($jc['item'] ?? '') ?> (<?= h($jc['qty'] ?? 0) ?> pcs) <?= $cust ? '&middot; Customer: ' . h($cust['name']) : '' ?></div>
        </div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('reportToolLife')) ?>" style="text-decoration:none"><i class="fa-solid fa-hourglass-half me-1"></i>Tool Life Monitoring</a>
        <button type="button" class="btn-soft text-danger btn-delete-jc" data-id="<?= h($jc['id']) ?>" title="Delete Job Card"><i class="fa-solid fa-trash me-1"></i>Delete</button>
      </div>
    </div>
<?php };


/* ------------------------------ scrap form page ------------------------------ */
$scrapKind = $scrapErr ? post('scrapKind') : get('action');
$scrapMode = $scrapErr || $scrapKind === 'scrap' || $scrapKind === 'scrap_rejected';
if ($scrapMode) {
    $sStage = $scrapKind === 'scrap_rejected' ? 'Final Inspection' : (in_array($scrapErr ? post('stage') : get('stage'), $allStages, true) ? ($scrapErr ? post('stage') : get('stage')) : $stage);
    $suggested = $sStage === 'Final Inspection' ? production_fi_rejected_suggested_scrap($jc) : 0;
    layout_start('jobcards');
    $pageHead();
    ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="scrap_log"><input type="hidden" name="id" value="<?= h($jc['id']) ?>">
      <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="stage" value="<?= h($sStage) ?>"><input type="hidden" name="scrapKind" value="<?= h($scrapKind) ?>">
      <h6><i class="fa-solid fa-trash-can"></i> <?= $scrapKind === 'scrap_rejected' ? 'Send Rejected Qty to Scrap — Final Inspection' : 'Log Scrap — ' . h($sStage) ?></h6>
      <?= production_scrap_form_fields($sStage, $suggested, $scrapErr ? ['scrapDate' => post('scrapDate'), 'scrapType' => post('scrapType'), 'scrapQty' => post('scrapQty'), 'scrapWeight' => post('scrapWeight'), 'scrapStatus' => post('scrapStatus')] : [], production_jc_identity($jc)) ?>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Scrap Entry</button>
        <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php
    layout_end();
    exit;
}

/* ------------------------------ rework form page ------------------------------ */
$reworkKind = $reworkErr ? post('stage') : get('action');
$reworkMode = $reworkErr || $reworkKind === 'rework';
if ($reworkMode) {
    $rwStage = in_array($reworkErr ? post('stage') : get('stage'), $allStages, true) ? ($reworkErr ? post('stage') : get('stage')) : $stage;
    $rwSuggested = production_fi_rework_suggested($jc);
    $rv = fn($k, $d) => $reworkErr ? post($k) : $d;
    layout_start('jobcards');
    $pageHead();
    ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="submit_rework"><input type="hidden" name="id" value="<?= h($jc['id']) ?>">
      <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="stage" value="<?= h($rwStage) ?>">
      <h6><i class="fa-solid fa-arrows-rotate"></i> Log Rework — <?= h($rwStage) ?></h6>
      <?php $rwId = production_jc_identity($jc); ?>
      <div class="row g-3">
        <div class="col-6"><label class="form-label">CUSTOMER NAME</label><input class="form-control" value="<?= h($rwId['customerName']) ?>" readonly></div>
        <div class="col-6"><label class="form-label">PRODUCT NAME</label><input class="form-control" value="<?= h($rwId['productName']) ?>" readonly></div>
        <div class="col-6"><label class="form-label">DRAWING NUMBER</label><input class="form-control" value="<?= h($rwId['drawingNumber']) ?>" readonly></div>
        <div class="col-6"><label class="form-label">PART NAME</label><input class="form-control" value="<?= h($rwId['partName']) ?>" readonly></div>
        <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="rwDate" value="<?= h($rv('rwDate', today())) ?>"></div>
        <div class="col-6"><label class="form-label">QTY FOR REWORK</label><input type="number" step="any" min="0" class="form-control" name="rwQty" value="<?= h($rv('rwQty', $rwSuggested ?: '')) ?>"></div>
        <div class="col-12"><label class="form-label">REASON</label><input class="form-control" name="rwReason" placeholder="e.g. Dia out of tolerance" value="<?= h($rv('rwReason', '')) ?>"></div>
        <div class="col-12"><label class="form-label">ACTION TAKEN</label><input class="form-control" name="rwAction" placeholder="e.g. Re-machined on CNC-01" value="<?= h($rv('rwAction', '')) ?>"></div>
        <div class="col-6"><label class="form-label">REWORKED BY</label><input class="form-control" name="rwBy" placeholder="Operator name" value="<?= h($rv('rwBy', '')) ?>"></div>
        <div class="col-6"><label class="form-label">STATUS</label>
          <select class="form-select" name="rwStatus"><option value="in-progress"<?= $rv('rwStatus', '') === 'completed' ? '' : ' selected' ?>>In Progress</option><option value="completed"<?= $rv('rwStatus', '') === 'completed' ? ' selected' : '' ?>>Completed</option></select>
        </div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Rework Entry</button>
        <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php
    layout_end();
    exit;
}

/* ------------------------------ material issue form page ------------------------------ */
$miForm = $miError ? post('rowId') . '' : null;
if ($miForm === null && get('miForm') !== '') $miForm = get('miForm') === 'new' ? '' : get('miForm');
if ($miForm !== null) {
    $row = [];
    foreach ($jc['materialIssues'] ?? [] as $r) if ($r['id'] === $miForm) $row = $r;
    $isEdit = $miForm !== '';
    $selectedValue = $miError ? post('miMaterial') : (!empty($row['materialId']) ? 'inv:' . $row['materialId'] : (!empty($row['msLineKey']) ? $row['msLineKey'] : ''));
    if ($miError) $row = ['qty' => post('miQty'), 'date' => post('miDate'), 'issuedBy' => post('miBy')];
    $msLines = production_jc_material_supplies($jc);
    foreach ($msLines as &$l) {
        $l['available'] = round($l['suppliedQty'] - production_ms_line_issued($l['key'], $jc['id'], $isEdit ? $miForm : ''), 2);
    }
    unset($l);
    // Inventory/Stock: the pooled on-hand balance per raw material (what GRN receipts have added to over
    // time, minus everything already issued out) - GRN itself only tracks whether goods were received,
    // not what's since been consumed, so issuing draws from this running total instead of one GRN batch.
    $invLines = [];
    foreach (db_scoped('rawMaterials') as $rm) {
        $avail = (float)($rm['currentStock'] ?? 0);
        if ($isEdit && ($row['materialId'] ?? '') === $rm['id']) $avail += (float)($row['qty'] ?? 0);
        if (round($avail, 2) <= 0) continue;
        $invLines[] = ['key' => 'inv:' . $rm['id'], 'materialId' => $rm['id'], 'material' => $rm['name'] ?? '', 'unit' => $rm['unit'] ?? 'Kg', 'available' => round($avail, 2)];
    }
    layout_start('jobcards');
    $pageHead();
    ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_material_issue"><input type="hidden" name="id" value="<?= h($jc['id']) ?>">
      <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="rowId" value="<?= h($miForm) ?>">
      <h6><i class="fa-solid fa-dolly"></i> <?= $isEdit ? 'Edit Material Issue' : 'Issue Material to Job Card' ?></h6>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">RAW MATERIAL <span style="font-weight:400;color:var(--pp-stone-500)">(from Material Supply entries linked to this job card's sale order, or from Inventory / Stock)</span></label>
          <select class="form-select" name="miMaterial">
            <option value="" <?= $selectedValue === '' ? 'selected' : '' ?>>Select</option>
            <?php if ($msLines): ?>
            <optgroup label="Material Supply">
              <?php foreach ($msLines as $l): ?><option value="<?= h($l['key']) ?>" <?= $selectedValue === $l['key'] ? 'selected' : '' ?>><?= h($l['material']) ?> &mdash; <?= h(purchasing_num($l['available'])) ?> <?= h($l['unit']) ?> available &middot; <?= h($l['msId']) ?></option><?php endforeach; ?>
            </optgroup>
            <?php endif; ?>
            <?php if ($invLines): ?>
            <optgroup label="Inventory / Stock">
              <?php foreach ($invLines as $l): ?><option value="<?= h($l['key']) ?>" <?= $selectedValue === $l['key'] ? 'selected' : '' ?>><?= h($l['material']) ?> &mdash; <?= h(purchasing_num($l['available'])) ?> <?= h($l['unit']) ?> in stock</option><?php endforeach; ?>
            </optgroup>
            <?php endif; ?>
          </select>
        </div>
        <div class="col-6"><label class="form-label">QTY</label><input type="number" step="any" class="form-control" name="miQty" value="<?= h($row['qty'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="miDate" value="<?= h(($row['date'] ?? '') ?: today()) ?>"></div>
        <div class="col-12"><label class="form-label">ISSUED BY</label><input class="form-control" name="miBy" placeholder="Store keeper / operator name" value="<?= h($row['issuedBy'] ?? '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $isEdit ? 'Save Changes' : 'Issue Material' ?></button>
        <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php
    layout_end();
    exit;
}

/* ------------------------------ insert life monitoring form page ------------------------------ */
$ilForm = $insertErr ? post('toolIndex') : (get('ilForm') !== '' ? get('ilForm') : null);
if ($ilForm !== null && $ilForm !== false && is_numeric($ilForm) && (int)$ilForm >= 0 && (int)$ilForm <= 7) {
    $slot = (int)$ilForm;
    $row = $jc['insertLifeChecks'][$slot] ?? [];
    if ($insertErr) {
        $row = ['insertName' => post('ilName'), 'operation' => post('ilOperation'), 'readings' => array_map(fn($n) => post('ilr' . $n), range(1, 12))];
    }
    layout_start('jobcards');
    $pageHead();
    ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_insert_life"><input type="hidden" name="id" value="<?= h($jc['id']) ?>">
      <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="toolIndex" value="<?= h($slot) ?>">
      <h6><i class="fa-solid fa-screwdriver-wrench"></i> Tool <?= $slot + 1 ?> &mdash; Insert Life Monitoring</h6>
      <div class="row g-3">
        <div class="col-6"><label class="form-label">INSERT NAME</label><input class="form-control" name="ilName" placeholder="e.g. CNMG 120408" value="<?= h($row['insertName'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">OPERATION</label><input class="form-control" name="ilOperation" placeholder="e.g. Turning" value="<?= h($row['operation'] ?? '') ?>"></div>
        <?php for ($n = 1; $n <= 12; $n++): ?>
        <div class="col-3"><label class="form-label">READING <?= $n ?></label><input type="number" step="any" class="form-control" name="ilr<?= $n ?>" value="<?= h($row['readings'][$n - 1] ?? '') ?>"></div>
        <?php endfor; ?>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Changes</button>
        <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php
    layout_end();
    exit;
}

/* ------------------------------ finished goods parameter form page ------------------------------ */
$fgForm = $fgError ? post('rowId') . '' : null;
if ($fgForm === null && get('fgForm') !== '') $fgForm = get('fgForm') === 'new' ? '' : get('fgForm');
if ($fgForm !== null) {
    $row = [];
    foreach ($jc['finishedGoodsChecks'] ?? [] as $r) if ($r['id'] === $fgForm) $row = $r;
    if ($fgError) $row = ['parameter' => post('fgParam'), 'specTolerance' => post('fgSpec'), 'inspectionMethod' => post('fgMethod'), 'min' => post('fgMin') !== '' ? post('fgMin') : null, 'max' => post('fgMax') !== '' ? post('fgMax') : null, 'firstOff' => post('fgFirstOff') !== '' ? post('fgFirstOff') : null];
    $isEdit = $fgForm !== '';
    layout_start('jobcards');
    $pageHead();
    ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_fg"><input type="hidden" name="id" value="<?= h($jc['id']) ?>">
      <input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="rowId" value="<?= h($fgForm) ?>">
      <h6><i class="fa-solid fa-clipboard-check"></i> <?= $isEdit ? 'Edit Finished Goods Parameter' : 'Add Finished Goods Parameter' ?></h6>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">PARAMETERS *</label><input class="form-control" name="fgParam" placeholder="e.g. Outer Diameter" value="<?= h($row['parameter'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">SPECIFICATION WITH TOLERANCE</label><input class="form-control" name="fgSpec" placeholder="e.g. 40 &plusmn; 0.05 mm" value="<?= h($row['specTolerance'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">INSPECTION METHOD</label><input class="form-control" name="fgMethod" placeholder="e.g. Vernier Caliper" value="<?= h($row['inspectionMethod'] ?? '') ?>"></div>
        <div class="col-4"><label class="form-label">MIN</label><input type="number" step="any" class="form-control" name="fgMin" value="<?= h($row['min'] ?? '') ?>"></div>
        <div class="col-4"><label class="form-label">MAX</label><input type="number" step="any" class="form-control" name="fgMax" value="<?= h($row['max'] ?? '') ?>"></div>
        <div class="col-4"><label class="form-label">FIRST OFF</label><input type="number" step="any" class="form-control" name="fgFirstOff" value="<?= h($row['firstOff'] ?? '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $isEdit ? 'Save Changes' : 'Add Parameter' ?></button>
        <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php
    layout_end();
    exit;
}

/* ------------------------------ main page ------------------------------ */
$viewId = get('viewEntry');
$editId = $stickyEntry !== null ? $stickyEditId : get('editEntry');
foreach (['viewEntry', 'editEntry', 'stage', 'export'] as $k) unset($_GET[$k]);
$_GET['tab'] = $tab;
$st = $jc['stages'][$stage] ?? ['status' => 'pending', 'entries' => []];
$entries = $st['entries'] ?? [];
$statusVal = $st['status'] ?? 'pending';
$machines = production_stage_machines($stage);
$stageLabel = $tab === 'ReadyForDispatch' ? 'Dispatched' : $tab;

$editing = null;
if ($editId !== '') foreach ($entries as $e) if (($e['id'] ?? '') === $editId) $editing = $e;
$viewing = null;
if ($viewId !== '') foreach ($entries as $e) if (($e['id'] ?? '') === $viewId) $viewing = $e;
if (($editId !== '' && !$editing) || ($viewId !== '' && !$viewing)) flash_error('Entry not found (it may have been deleted)');
$formVals = $stickyEntry ?? $editing ?: [];
if ($stickyEntry !== null && $editing) $editing = $stickyEntry;
// Dispatch has nothing left to add once the full ordered Qty is already logged (production_dispatch_
// remaining() would then read 0, which only ever blocks a new entry with a confusing "Enter 1 to 0 Pcs"
// error) - show a plain "fully dispatched, mark complete" note and the Mark Stage Complete button instead
// of a blank entry form nobody can actually submit.
$dispatchFullyLogged = $stage === 'Dispatch' && !$editing && $statusVal !== 'done' && production_dispatch_order_remaining($jc) <= 0.0001;

layout_start('jobcards');
$pageHead();
echo production_jc_source_card($jc);
$tabDefs = [];
foreach ($allStages as $s) $tabDefs[$s] = $s;
$tabDefs['ReadyForDispatch'] = 'Dispatched';
?>
    <div class="card-pp">
    <div>
      <div class="d-flex align-items-start justify-content-between gap-3">
        <div style="flex:1;min-width:0"><?= production_stage_track($jc, $tab === 'Dispatch' && production_dispatch_stock_reachable($jc)) ?></div>
        <?php $finStockBadge = production_jc_finished_stock_badge($jc); if ($finStockBadge): ?>
        <div style="margin-top:4px"><?= $finStockBadge ?></div>
        <?php endif; ?>
      </div>
      <div class="mt-3"><?= production_stage_tabs_html($tabDefs, $unlockedTabs, $tab) ?></div>
      <div id="jcTabContent">
    <?php if ($viewing) echo production_entry_view($viewing, $stage, $here($tab)); ?>
    <form method="post" class="card-pp mb-3">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= h($jc['id']) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>"><input type="hidden" name="stage" value="<?= h($stage) ?>">
      <?php if ($editing): ?><input type="hidden" name="entryId" value="<?= h($editing['id']) ?>"><?php endif; ?>
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h6 class="mb-0"><i class="fa-solid <?= $editing ? 'fa-pen' : 'fa-plus-circle' ?>"></i> <?= $editing ? 'Editing Entry — ' : 'Add Hourly Entry — ' ?><?= h($stageLabel) ?></h6>
        <div class="d-flex align-items-center gap-2">
          <span class="badge-pp badge-stone" title="Job Card's total ordered quantity">Total Qty: <?= h(purchasing_num((float)($jc['qty'] ?? 0))) ?> Pcs</span>
          <span class="badge-pp <?= $statusVal === 'done' ? 'badge-green' : ($statusVal === 'in-progress' ? 'badge-amber' : 'badge-stone') ?>"><?= h(strtoupper(str_replace('-', ' ', $statusVal))) ?></span>
        </div>
      </div>
      <?php if ($dispatchFullyLogged): ?>
      <div class="empty-state" style="padding:12px 0"><i class="fa-solid fa-circle-check" style="color:var(--pp-green-600, #16a34a)"></i> Full order quantity (<?= h(purchasing_num((float)($jc['qty'] ?? 0))) ?> Pcs) is already dispatched - click "Mark Stage Complete &amp; Move Next" below to finish this stage.</div>
      <?php else: ?>
      <div class="row g-2"><?= production_entry_fields($stage, $machines, $formVals, $jc) ?></div>
      <?php endif; ?>
      <div class="d-flex gap-2 mt-3 flex-wrap">
        <?php if ($editing): ?>
          <button class="btn btn-pp btn-sm" type="submit" name="action" value="update_entry"><i class="fa-solid fa-floppy-disk me-1"></i>Update Entry</button>
          <a class="btn-soft" href="<?= h($here($tab)) ?>" style="text-decoration:none"><i class="fa-solid fa-xmark me-1"></i>Cancel Edit</a>
        <?php else: ?>
          <?php if (!$dispatchFullyLogged): ?><button class="btn btn-pp btn-sm" type="submit" name="action" value="add_entry"><i class="fa-solid fa-floppy-disk me-1"></i>Save Entry</button><?php endif; ?>
          <?php if ($statusVal !== 'done'): ?><button class="btn-soft" type="submit" name="action" value="complete_stage"><i class="fa-solid fa-check me-1"></i>Mark Stage Complete &amp; Move Next</button><?php endif; ?>
          <?php if ($stage !== 'Final Inspection' && $stage !== 'Allocation' && count($entries) > 0): ?><a class="btn-soft" href="<?= h($here($tab, ['action' => 'scrap', 'stage' => $stage])) ?>" style="text-decoration:none"><i class="fa-solid fa-trash-can me-1"></i>Log Scrap</a><?php endif; ?>
          <?php if ($stage !== 'Final Inspection' && $stage !== 'Allocation' && count($entries) > 0): ?><a class="btn-soft" href="<?= h($here($tab, ['action' => 'rework', 'stage' => $stage])) ?>" style="text-decoration:none"><i class="fa-solid fa-arrows-rotate me-1"></i>Log Rework</a><?php endif; ?>
          <a class="btn-soft" href="<?= h($here($tab, ['miForm' => 'new'])) ?>" style="text-decoration:none"><i class="fa-solid fa-dolly me-1"></i>Issue Material</a>
        <?php endif; ?>
      </div>
    </form>
    <div class="card-pp card-flush mt-3">
      <div class="d-flex justify-content-between align-items-center p-3 pb-2">
        <h6 class="mb-0"><i class="fa-solid fa-table-list"></i> Logged Entries — <?= h($stage) ?> (<?= count($entries) ?>)</h6>
        <a class="btn-soft" href="<?= h($here($tab, ['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-csv me-1"></i>Download Report</a>
      </div>
      <div style="overflow-x:auto"><?= production_stage_entries($jc, $stage, $entries, $tab) ?></div>
    </div>
    <?php $issues = $jc['materialIssues'] ?? []; ?>
    <div class="card-pp card-flush mt-3">
      <div class="d-flex justify-content-between align-items-center p-3 pb-2">
        <h6 class="mb-0"><i class="fa-solid fa-dolly"></i> Material Issued to Job Card (<?= count($issues) ?>)</h6>
        <a class="btn-soft" href="<?= h($here($tab, ['miForm' => 'new'])) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Issue Material</a>
      </div>
      <table class="pp-table">
        <thead><tr><th>Date</th><th>Material</th><th>Source</th><th class="fg-num">Qty</th><th>Issued By</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($issues as $mi): ?>
          <tr>
            <td><?= h(fmt_date($mi['date'] ?? '')) ?></td>
            <td><?= h($mi['materialName'] ?? '') ?></td>
            <td><?php if (!empty($mi['msId'])): ?><span class="badge-pp badge-purple"><?= h($mi['msId']) ?></span>
                <?php elseif (!empty($mi['materialId'])): ?><span class="badge-pp badge-blue">Inventory / Stock</span>
                <?php else: ?>-<?php endif; ?></td>
            <td class="mono fg-num"><?= h(purchasing_num($mi['qty'] ?? 0)) ?></td>
            <td><?= h(($mi['issuedBy'] ?? '') ?: '-') ?></td>
            <td style="white-space:nowrap; text-align:right">
              <div class="d-inline-flex gap-1">
                <a class="icon-btn" style="text-decoration:none" title="Edit" href="<?= h($here($tab, ['miForm' => $mi['id']])) ?>"><i class="fa-solid fa-pen"></i></a>
                <form method="post" action="<?= h(url('jobcarddetail')) ?>" style="display:inline-block"><?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete_material_issue_confirmed">
                  <input type="hidden" name="id" value="<?= h($jc['id']) ?>">
                  <input type="hidden" name="tab" value="<?= h($tab) ?>">
                  <input type="hidden" name="rowId" value="<?= h($mi['id']) ?>">
                  <button type="submit" class="icon-btn text-danger" style="border:0;background:none" title="Delete"
                    data-confirm="Are you sure you want to delete this material issue? The issued quantity will be restored to stock. This cannot be undone." data-confirm-title="Delete Material Issue?" data-confirm-label="Delete">
                    <i class="fa-solid fa-trash-can"></i></button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$issues): ?><tr><td colspan="6"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No material issued to this job card yet</div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($stage === 'Machining'):
        $rows = $jc['finishedGoodsChecks'] ?? [];
        $hours = PRODUCTION_FG_HOURS;
        $inserts = $jc['insertLifeChecks'] ?? []; ?>
    <div class="card-pp mt-3">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0"><i class="fa-solid fa-screwdriver-wrench"></i> Insert Life Monitoring</h6>
      </div>
      <div style="overflow-x:auto">
        <table class="pp-table">
          <thead>
            <tr>
              <th>Tool No</th><th>Insert Name</th><th>Operation</th>
              <?php for ($n = 1; $n <= 12; $n++): ?><th class="fg-num"><?= $n ?></th><?php endfor; ?>
              <th class="fg-num">Average</th><th style="text-align:right">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php for ($slot = 0; $slot < 8; $slot++): $ir = $inserts[$slot] ?? null; ?>
            <tr>
              <td class="mono" style="font-weight:700">TOOL <?= $slot + 1 ?></td>
              <td><?= $ir ? h(($ir['insertName'] ?? '') ?: '-') : '-' ?></td>
              <td><?= $ir ? h(($ir['operation'] ?? '') ?: '-') : '-' ?></td>
              <?php for ($n = 1; $n <= 12; $n++): ?><td class="mono fg-num"><?= $ir && isset($ir['readings'][$n - 1]) && $ir['readings'][$n - 1] !== null ? h($ir['readings'][$n - 1]) : '-' ?></td><?php endfor; ?>
              <td class="mono fg-num"><?= $ir && isset($ir['average']) && $ir['average'] !== null ? h($ir['average']) : '-' ?></td>
              <td style="white-space:nowrap; text-align:right">
                <a class="icon-btn" style="text-decoration:none" title="Edit Tool <?= $slot + 1 ?>" href="<?= h($here($tab, ['ilForm' => $slot])) ?>"><i class="fa-solid fa-pen"></i></a>
              </td>
            </tr>
            <?php endfor; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="card-pp mt-3">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0"><i class="fa-solid fa-clipboard-check"></i> Finished Goods — Hourly Inspection Log</h6>
        <div class="d-flex gap-2">
          <?php if ($rows): ?><button class="btn-soft" type="submit" form="fgHoursForm"><i class="fa-solid fa-floppy-disk me-1"></i>Save Hourly Values</button><?php endif; ?>
          <a class="btn-soft" href="<?= h($here($tab, ['export' => 'fglog'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>Log Sheet PDF</a>
          <a class="btn-soft" href="<?= h($here($tab, ['fgForm' => 'new'])) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Parameter</a>
        </div>
      </div>
      <form method="post" id="fgHoursForm" style="overflow-x:auto">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_fg_hours"><input type="hidden" name="id" value="<?= h($jc['id']) ?>"><input type="hidden" name="tab" value="<?= h($tab) ?>">
        <table class="pp-table fg-table">
          <thead>
            <tr>
              <th rowspan="2" class="fg-sl">SL. NO.</th><th rowspan="2">PARAMETERS</th><th rowspan="2">SPECIFICATION WITH TOLERANCE</th><th rowspan="2">INSPECTION METHOD</th>
              <th rowspan="2" class="fg-num">MIN</th><th rowspan="2" class="fg-num">MAX</th><th rowspan="2" class="fg-num">FIRST OFF</th>
              <th colspan="<?= count($hours) ?>" class="fg-group">INPROCESS INSPECTION &middot; OBSERVED VALUES</th>
              <th rowspan="2" style="text-align:right">ACTIONS</th>
            </tr>
            <tr><?php foreach ($hours as $slot): ?><th class="fg-hour"><?= h($slot) ?></th><?php endforeach; ?></tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $idx => $r): ?>
              <tr>
                <td class="mono fg-sl" style="color:var(--pp-stone-400)"><?= $idx + 1 ?></td>
                <td style="font-weight:700"><?= h($r['parameter'] ?? '') ?></td>
                <td><?= h(($r['specTolerance'] ?? '') ?: '-') ?></td>
                <td><?= h(($r['inspectionMethod'] ?? '') ?: '-') ?></td>
                <td class="mono fg-num"><?= isset($r['min']) ? h($r['min']) : '-' ?></td>
                <td class="mono fg-num"><?= isset($r['max']) ? h($r['max']) : '-' ?></td>
                <td class="mono fg-num"><?= isset($r['firstOff']) ? h($r['firstOff']) : '-' ?></td>
                <?php foreach ($hours as $i => $slot): ?>
                  <td class="fg-hour"><input type="text" inputmode="decimal" pattern="-?[0-9]*\.?[0-9]*" autocomplete="off" class="form-control form-control-sm fg-input" name="fgv[<?= h($r['id']) ?>][<?= $i ?>]" value="<?= h($r['hourlyValues'][$i] ?? '') ?>"></td>
                <?php endforeach; ?>
                <td style="white-space:nowrap; text-align:right">
                  <div class="d-inline-flex gap-1">
                    <a class="icon-btn" style="text-decoration:none" title="Edit Parameter" href="<?= h($here($tab, ['fgForm' => $r['id']])) ?>"><i class="fa-solid fa-pen"></i></a>
                    <button type="button" class="icon-btn text-danger fg-del-param" style="border:0;background:none" title="Delete Parameter" data-id="<?= h($jc['id']) ?>" data-tab="<?= h($tab) ?>" data-row="<?= h($r['id']) ?>"><i class="fa-solid fa-trash-can"></i></button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="<?= 8 + count($hours) ?>"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No inspection parameters added yet</div></td></tr><?php endif; ?>
          </tbody>
        </table>
      </form>
    </div>
    <?php endif; ?>
      </div>
    </div>
    </div>

    <!-- Delete Confirmation Modal Popup -->
    <div id="deleteJcModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.6);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px)">
      <div class="card-pp" style="max-width:440px;width:92%;margin:auto;box-shadow:0 20px 40px rgba(0,0,0,0.25);border-radius:12px;padding:24px;background:var(--pp-card);border:1px solid var(--pp-stone-200);animation:jcPopIn .18s ease-out">
        <div class="d-flex align-items-center justify-content-between mb-3 pb-2" style="border-bottom:1px solid var(--pp-stone-200)">
          <h5 style="margin:0;font-size:16.5px;font-weight:700;color:#1C1917"><i class="fa-solid fa-triangle-exclamation text-danger me-2"></i>Delete Job Card</h5>
          <button type="button" onclick="closeJcDeleteModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--pp-stone-400);line-height:1">&times;</button>
        </div>
        <form method="post" action="<?= h(url('jobcards')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" id="modalJcId" value="">
          <p style="font-size:14px;color:var(--pp-stone-700);margin-bottom:10px">
            Are you sure you want to delete Job Card <b id="modalJcText" class="mono text-dark"><?= h($jc['id']) ?></b>?
          </p>
          <div class="alert alert-warning py-2 px-3" style="font-size:12.5px;margin-bottom:20px;border-radius:6px">
            <i class="fa-solid fa-circle-info me-1"></i>Its linked order will become available again in New Job Card. This action cannot be undone.
          </div>
          <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-soft" onclick="closeJcDeleteModal()">Cancel</button>
            <button type="submit" class="btn btn-danger" style="background:#dc2626;border-color:#dc2626;color:#fff"><i class="fa-solid fa-trash me-1"></i>Delete Job Card</button>
          </div>
        </form>
      </div>
    </div>
    <!-- Finished Goods Stock -> Dispatch quantity confirm popup (production_jc_finished_stock_badge()) -->
    <div id="jcDispatchQtyModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.6);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px)">
      <div class="card-pp" style="max-width:420px;width:92%;margin:auto;box-shadow:0 20px 40px rgba(0,0,0,0.25);border-radius:12px;padding:24px;background:var(--pp-card);border:1px solid var(--pp-stone-200);animation:jcPopIn .18s ease-out">
        <div class="d-flex align-items-center justify-content-between mb-3 pb-2" style="border-bottom:1px solid var(--pp-stone-200)">
          <h5 style="margin:0;font-size:16.5px;font-weight:700;color:#1C1917"><i class="fa-solid fa-circle-check me-2" style="color:var(--pp-green)"></i>Unlock Dispatch?</h5>
          <button type="button" onclick="closeJcDispatchQtyModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--pp-stone-400);line-height:1">&times;</button>
        </div>
        <p style="font-size:14px;color:var(--pp-stone-700);margin-bottom:20px">
          Up to <b id="jcDqQty" class="text-dark"></b> Pcs of <b id="jcDqItem" class="text-dark"></b> is available in Finished Goods Stock. Unlock the Dispatch tab now? You'll stay here - open the Dispatch tab yourself whenever you're ready.
        </p>
        <div class="d-flex justify-content-end gap-2">
          <button type="button" class="btn btn-soft" onclick="closeJcDispatchQtyModal()">Cancel</button>
          <button type="button" id="jcDqGo" class="btn" style="background:var(--pp-green);border-color:var(--pp-green);color:#fff"><i class="fa-solid fa-unlock me-1"></i>Unlock Dispatch</button>
        </div>
      </div>
    </div>
    <style>
      @keyframes jcPopIn { from { opacity: 0; transform: scale(0.96); } to { opacity: 1; transform: scale(1); } }
    </style>
    <script>
      function openJcDeleteModal(id) {
        var m = document.getElementById('deleteJcModal');
        if (!m) return;
        document.getElementById('modalJcId').value = id;
        document.getElementById('modalJcText').textContent = id;
        m.style.display = 'flex';
      }
      function closeJcDeleteModal() {
        var m = document.getElementById('deleteJcModal');
        if (m) m.style.display = 'none';
      }
      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.btn-delete-jc');
        if (btn) {
          e.preventDefault();
          openJcDeleteModal(btn.dataset.id);
        } else {
          var modal = document.getElementById('deleteJcModal');
          if (modal && e.target === modal) closeJcDeleteModal();
        }
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeJcDeleteModal();
      });

      // Delete Parameter button lives inside #fgHoursForm, so it can't be its own nested <form> -
      // build a detached one on confirm instead of submitting the enclosing hourly-values form.
      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.fg-del-param');
        if (!btn) return;
        var msg = 'Are you sure you want to delete this inspection parameter? This cannot be undone.';
        var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Parameter?', label: 'Delete' }) : Promise.resolve(confirm(msg));
        confirmed.then(function (ok) {
          if (!ok) return;
          var f = document.createElement('form');
          f.method = 'post';
          f.action = <?= json_encode(url('jobcarddetail')) ?>;
          f.style.display = 'none';
          var add = function (n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); };
          add('csrf', <?= json_encode(csrf_token()) ?>);
          add('action', 'delete_fg_confirmed');
          add('id', btn.dataset.id);
          add('tab', btn.dataset.tab);
          add('rowId', btn.dataset.row);
          document.body.appendChild(f);
          f.submit();
        });
      });

      // "Finished Goods Stock - Dispatch (N pcs)" badge (production_jc_finished_stock_badge()) - this
      // popup only appears while Dispatch is NOT yet unlocked (stock covers the order, but the user
      // hasn't deliberately unlocked it - see production_dispatch_stock_reachable()). Clicking "OK"
      // submits the 'unlock_dispatch_stock' POST action - this actually unlocks Dispatch for every tab/
      // view of this job card from now on - and redirects right back to the SAME tab (stays on
      // Allocation, say), never jumping to Dispatch itself. "Cancel"/X just closes without unlocking.
      (function () {
        var modal = document.getElementById('jcDispatchQtyModal'), qtyEl = document.getElementById('jcDqQty'),
            itemEl = document.getElementById('jcDqItem'), goBtn = document.getElementById('jcDqGo');
        window.closeJcDispatchQtyModal = function () { if (modal) modal.style.display = 'none'; };
        document.addEventListener('click', function (e) {
          var link = e.target.closest('[data-jc-dispatch-confirm]');
          if (!link || !modal) return;
          e.preventDefault();
          qtyEl.textContent = link.dataset.jcDispatchQty;
          itemEl.textContent = link.dataset.jcDispatchItem;
          modal.style.display = 'flex';
        });
        modal.addEventListener('click', function (e) { if (e.target === modal) closeJcDispatchQtyModal(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal.style.display !== 'none') closeJcDispatchQtyModal(); });
        goBtn.addEventListener('click', function () {
          var f = document.createElement('form');
          f.method = 'post';
          f.action = <?= json_encode(url('jobcarddetail')) ?>;
          f.style.display = 'none';
          var add = function (n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); };
          add('csrf', <?= json_encode(csrf_token()) ?>);
          add('action', 'unlock_dispatch_stock');
          add('id', <?= json_encode($jc['id']) ?>);
          add('tab', <?= json_encode($tab) ?>);
          document.body.appendChild(f);
          f.submit();
        });
      })();
    </script>
<?php layout_end();
