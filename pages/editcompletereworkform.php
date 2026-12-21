<?php
/**
 * Corrects the Action Taken and/or one chosen completion batch of a rework entry (wrong quantity or
 * action typed in originally) - edits reworkEntries in place and keeps the linked Job Card's Final
 * Inspection "rework recovery" entry (or plastic batch finishing entry) and Scrap Management in sync
 * with the correction, instead of leaving them pointing at the old numbers.
 * Which batch is edited is picked via `batchId` (any batch's own id, including the first, second, etc.
 * - not just the most recent one); it falls back to the last batch when no id is given, for links saved
 * before this param existed.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('rework');

$co = current_company();
$rid = get('reworkEditId') ?: post('reworkEditId');
$batchId = get('batchId') ?: post('batchId');
$r = db_find('reworkEntries', $rid);
if (!$r || ($r['companyId'] ?? '') !== $co['id']) {
    flash_error('Rework entry not found');
    redirect(url('rework'));
}
$r = production_hydrate_record_identity($r, true, 'reworkEntries');
$progress = production_rework_progress($r);
if (!$progress['completions']) {
    flash_error('This rework entry has no completed batch yet to edit');
    redirect(url('rework'));
}
$batchIdx = null;
if ($batchId !== '' && $batchId !== null) {
    foreach ($progress['completions'] as $i => $c) if (($c['id'] ?? '') === $batchId) { $batchIdx = $i; break; }
}
if ($batchIdx === null) $batchIdx = array_key_last($progress['completions']);
$lastBatch = $progress['completions'][$batchIdx];
$isLegacy = ($lastBatch['id'] ?? '') === 'legacy';
// The room this batch can grow into: everything not already accounted for by every OTHER batch (i.e.
// the full qty, minus every batch except this one).
$otherDone = $progress['doneQty'] - ((float)($lastBatch['recoveredQty'] ?? 0) + (float)($lastBatch['scrappedQty'] ?? 0));
$batchCap = max(0.0, round((float)($r['qty'] ?? 0) - $otherDone, 3));

if (is_post()) {
    csrf_verify();
    $action = post('rcAction');
    $recovered = post_num('rcQtyRecovered');
    $scrapped = post_num('rcQtyScrapped');
    $notes = post('rcNotes');
    $errs = production_check_numbers(['rcQtyRecovered' => ['Recovered quantity', true, true], 'rcQtyScrapped' => ['Scrapped quantity', true, true]]);
    $errs = array_merge($errs, production_check_text(['rcNotes' => 'Completion notes', 'rcAction' => 'Action Taken']));
    if (!$errs && $recovered + $scrapped <= 0) $errs[] = 'Enter a Recovered or Scrapped quantity greater than zero';
    if (!$errs && $recovered + $scrapped > $batchCap) $errs[] = 'Recovered + scrapped (' . ($recovered + $scrapped) . ') cannot exceed ' . $batchCap . ' pcs for this batch';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
    } else {
        db_tx(function () use ($r, $progress, $lastBatch, $batchIdx, $isLegacy, $action, $recovered, $scrapped, $notes) {
            $fresh = db_find('reworkEntries', $r['id']);
            if (!$fresh) return;
            $fresh['action'] = $action;

            // Re-point the Job Card's (or plastic batch's) existing recovery entry at the corrected
            // numbers instead of adding a second one - a legacy row never had one to find, so it's left
            // alone (nothing to update there).
            $fiEntryId = (string)($lastBatch['fiEntryId'] ?? '');
            $batchQty = round($recovered + $scrapped, 3);
            if ($fiEntryId !== '') {
                $ref = (string)($fresh['jobCardId'] ?? '');
                if (strpos($ref, 'JC-') === 0 || strpos($ref, 'jc-') === 0) {
                    $j = db_find('jobCards', $ref);
                    if ($j && isset($j['stages']['Final Inspection']['entries'])) {
                        foreach ($j['stages']['Final Inspection']['entries'] as &$e) {
                            if (($e['id'] ?? '') === $fiEntryId) {
                                $e['qtyChecked'] = $batchQty;
                                $e['qtyPassed'] = $recovered;
                                $e['qtyRejected'] = max(0, $scrapped);
                                $e['remarks'] = 'Rework recovery (' . $fresh['id'] . ')' . ($notes !== '' ? ': ' . $notes : '');
                                break;
                            }
                        }
                        unset($e);
                        db_save('jobCards', $j);
                        // Keep Finished Goods stock in step with the corrected recovered qty - only the
                        // delta between the old and new recovered qty is applied, same pattern as
                        // pages/jobcarddetail.php, so correcting this batch doesn't double-count it.
                        $recoveredDelta = round($recovered - (float)($lastBatch['recoveredQty'] ?? 0), 3);
                        $itemName = (string)($j['item'] ?? '');
                        if ($recoveredDelta > 0) production_add_finished_stock($itemName, $recoveredDelta);
                        elseif ($recoveredDelta < 0) production_deduct_finished_stock($itemName, -$recoveredDelta);
                    }
                } elseif (strpos($ref, 'PB-') === 0 || strpos($ref, 'pb-') === 0) {
                    $p = db_find('plasticBatches', $ref);
                    if ($p && !empty($p['finishingEntries'])) {
                        foreach ($p['finishingEntries'] as &$fe) {
                            if (($fe['id'] ?? '') === $fiEntryId) {
                                $fe['qtyFinished'] = $recovered;
                                $fe['qtyRejected'] = max(0, $scrapped);
                                break;
                            }
                        }
                        unset($fe);
                        db_save('plasticBatches', $p);
                    }
                }
            }

            $completions = $progress['completions'];
            if ($isLegacy) {
                $completions = [['id' => uid('RWC'), 'date' => $lastBatch['date'] ?? today(), 'recoveredQty' => $recovered, 'scrappedQty' => $scrapped, 'notes' => $notes, 'fiEntryId' => '']];
            } else {
                $completions[$batchIdx]['recoveredQty'] = $recovered;
                $completions[$batchIdx]['scrappedQty'] = $scrapped;
                $completions[$batchIdx]['notes'] = $notes;
            }

            $totalRecovered = 0.0; $totalScrapped = 0.0;
            foreach ($completions as $c) { $totalRecovered += (float)($c['recoveredQty'] ?? 0); $totalScrapped += (float)($c['scrappedQty'] ?? 0); }
            $nowDone = round($totalRecovered + $totalScrapped, 3);
            $fullyDone = $nowDone >= (float)($fresh['qty'] ?? 0) - 0.0001;

            $fresh['completions'] = $completions;
            $fresh['recoveredQty'] = $totalRecovered;
            $fresh['scrappedQty'] = $totalScrapped;
            $fresh['completionNotes'] = $notes;
            $fresh['status'] = $fullyDone ? 'completed' : 'in-progress';
            $fresh['addedToProduction'] = $fullyDone;
            db_save('reworkEntries', $fresh);
            production_sync_rework_scrap($fresh);
        });
        flash_success('Rework ' . $r['id'] . ' updated — Job Card kept in sync.');
        redirect(url('rework'));
    }
}

layout_start('rework');
?>
    <div class="page-head"><div><h3>Edit Complete Rework</h3><div class="desc"><?= h($co['name']) ?> &middot; corrects Batch <?= $batchIdx + 1 ?> of <?= count($progress['completions']) ?> and keeps the Job Card in sync</div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?><input type="hidden" name="reworkEditId" value="<?= h($r['id']) ?>"><input type="hidden" name="batchId" value="<?= h($batchId !== '' && $batchId !== null ? $batchId : ($lastBatch['id'] ?? '')) ?>">
      <div class="row g-3">
        <?php
          $fld = fn($label, $val) => '<div class="col-md-4"><div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:2px">'
              . h($label) . '</div><div style="font-size:13px;font-weight:600">' . $val . '</div></div>';
        ?>
        <div class="col-12" style="background:var(--pp-stone-50);border-radius:8px;padding:12px 14px">
          <div class="row g-3">
            <?= $fld('Job Card', '<span class="mono">' . h($r['jobCardId'] ?? '') . '</span>') ?>
            <?= $fld('Customer', h(($r['customerName'] ?? '') ?: '-')) ?>
            <?= $fld('Product', h(($r['productName'] ?? '') ?: '-')) ?>
            <?= $fld('Sent for Rework', h($r['qty'] ?? 0) . ' pcs on ' . h(fmt_date($r['date'] ?? ''))) ?>
            <?= $fld('Reason', h(($r['reason'] ?? '') ?: '-')) ?>
            <?= $fld('This Batch Cap', '<span style="color:var(--pp-orange)">' . h(indian_number($batchCap)) . ' pcs</span>') ?>
          </div>
        </div>
        <div class="col-12"><label class="form-label">ACTION TAKEN</label><input class="form-control" name="rcAction" value="<?= h(is_post() ? post('rcAction') : ($r['action'] ?? '')) ?>" placeholder="e.g. Re-machined, re-polished"></div>
        <div class="col-6">
          <label class="form-label">QTY RECOVERED (OK)</label>
          <input type="number" step="any" class="form-control" id="rcRecovered" name="rcQtyRecovered" value="<?= h(is_post() ? post('rcQtyRecovered') : ($lastBatch['recoveredQty'] ?? 0)) ?>" min="0" max="<?= h($batchCap) ?>">
          <div id="rcRecoveredErr" class="invalid-feedback" style="display:none;font-size:11.5px;color:var(--pp-red);margin-top:4px"></div>
        </div>
        <div class="col-6">
          <label class="form-label">QTY SCRAPPED</label>
          <input type="number" step="any" class="form-control" id="rcScrapped" name="rcQtyScrapped" value="<?= h(is_post() ? post('rcQtyScrapped') : ($lastBatch['scrappedQty'] ?? 0)) ?>" min="0" max="<?= h($batchCap) ?>">
          <div id="rcScrappedErr" class="invalid-feedback" style="display:none;font-size:11.5px;color:var(--pp-red);margin-top:4px"></div>
        </div>
        <div class="col-12"><label class="form-label">COMPLETION NOTES</label><input class="form-control" name="rcNotes" value="<?= h(is_post() ? post('rcNotes') : ($lastBatch['notes'] ?? '')) ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit" id="rcSubmitBtn">Save Correction</button>
        <a class="btn-soft" href="<?= h(url('rework')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var cap = <?= (float)$batchCap ?>;
      var rec = document.getElementById('rcRecovered'), scr = document.getElementById('rcScrapped');
      var recErr = document.getElementById('rcRecoveredErr'), scrErr = document.getElementById('rcScrappedErr');
      var submitBtn = document.getElementById('rcSubmitBtn');
      function num(el) { return Math.max(0, parseFloat(el.value) || 0); }
      function markInvalid(el, errEl, msg) { el.classList.add('is-invalid'); errEl.textContent = msg; errEl.style.display = ''; }
      function markValid(el, errEl) { el.classList.remove('is-invalid'); errEl.style.display = 'none'; }
      function validate() {
        var r = num(rec), s = num(scr), ok = true;
        if (r > cap) { markInvalid(rec, recErr, 'Cannot exceed ' + cap + ' pcs for this batch.'); ok = false; } else markValid(rec, recErr);
        if (s > cap) { markInvalid(scr, scrErr, 'Cannot exceed ' + cap + ' pcs for this batch.'); ok = false; } else markValid(scr, scrErr);
        if (ok && r + s > cap) { markInvalid(rec, recErr, 'Recovered + Scrapped (' + (r + s) + ') cannot exceed ' + cap + ' pcs.'); ok = false; }
        submitBtn.disabled = !ok;
        return ok;
      }
      rec.addEventListener('input', validate);
      scr.addEventListener('input', validate);
      validate();
    })();
    </script>
<?php layout_end();
