<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('rework');

$co = current_company();
$rid = get('reworkCompleteId') ?: (get('id') ?: post('reworkCompleteId'));
$r = db_find('reworkEntries', $rid);
if (!$r || ($r['companyId'] ?? '') !== $co['id']) {
    flash_error('Rework entry not found');
    redirect(url('rework'));
}
$r = production_hydrate_record_identity($r, true, 'reworkEntries');
$progress = production_rework_progress($r);
$remaining = $progress['remainingQty'];
if ($remaining <= 0.0001) {
    flash_error('This rework entry has already been fully completed');
    redirect(url('rework'));
}

if (is_post()) {
    csrf_verify();
    $checked = post_num('rcQtyChecked');
    $recovered = post_num('rcQtyRecovered');
    $scrapped = post_num('rcQtyScrapped');
    $notes = post('rcNotes');
    $errs = production_check_numbers(['rcQtyChecked' => ['Qty to check', true], 'rcQtyRecovered' => ['Recovered quantity', true, true], 'rcQtyScrapped' => ['Scrapped quantity', true, true]]);
    $errs = array_merge($errs, production_check_text(['rcNotes' => 'Completion notes']));
    if (!$errs && $checked > $remaining) $errs[] = 'Qty to check (' . $checked . ') cannot exceed the ' . $remaining . ' pcs still remaining in this rework';
    if (!$errs && abs($recovered + $scrapped - $checked) > 0.0001) $errs[] = 'Recovered + Scrapped (' . ($recovered + $scrapped) . ') must add up to exactly the Qty to Check (' . $checked . ')';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
    } else {
        $done = db_tx(function () use ($r, $recovered, $scrapped, $notes) {
            $fresh = db_find('reworkEntries', $r['id']);
            if (!$fresh) return false;
            $progress = production_rework_progress($fresh);
            if ($progress['remainingQty'] <= 0.0001 || $recovered + $scrapped > $progress['remainingQty'] + 0.0001) return false;
            $batchQty = round($recovered + $scrapped, 3);

            $ref = (string)($r['jobCardId'] ?? '');
            $fiEntryId = '';
            if (strpos($ref, 'JC-') === 0 || strpos($ref, 'jc-') === 0) {
                $j = db_find('jobCards', $ref);
                if ($j && isset($j['stages']['Final Inspection'])) {
                    $fiEntryId = uid('E');
                    $j['stages']['Final Inspection']['entries'][] = ['id' => $fiEntryId, 'date' => today(), 'qtyChecked' => $batchQty, 'qtyPassed' => $recovered,
                        'qtyRejected' => max(0, $scrapped), 'inspector' => $r['reworkedBy'] ?? '',
                        // Re-processing of pieces that were already machined and already checked once
                        // (the original Final Inspection entry that sent them to rework in the first
                        // place) - never counted again against Machining Qty Done's own remaining-to-
                        // check figure (production_fi_check_remaining()), or that qty would effectively
                        // get subtracted twice for the same pieces.
                        'isReworkRecovery' => true,
                        'remarks' => 'Rework recovery (' . $r['id'] . ')' . ($notes !== '' ? ': ' . $notes : '')];
                    db_save('jobCards', $j);
                    // A rework-recovery piece is just as much "finished stock" as a normal Final
                    // Inspection PASSED piece - mirrors the stock-add in pages/jobcarddetail.php so
                    // recovered qty actually shows up in Inventory/Stock, not just in the job card's
                    // own Final Inspection history.
                    if ($recovered > 0) production_add_finished_stock((string)($j['item'] ?? ''), $recovered);
                }
            } elseif (strpos($ref, 'PB-') === 0 || strpos($ref, 'pb-') === 0) {
                $p = db_find('plasticBatches', $ref);
                if ($p) {
                    $p['finishingEntries'] = $p['finishingEntries'] ?? [];
                    if ($p['finishingEntries']) {
                        $lastMachine = end($p['finishingEntries'])['machineId'] ?? '';
                    } else {
                        $lastMachine = '';
                        foreach (db_scoped('machines') as $m) if (($m['type'] ?? '') === 'Finishing') { $lastMachine = $m['id']; break; }
                    }
                    $fiEntryId = uid('E');
                    $p['finishingEntries'][] = ['id' => $fiEntryId, 'date' => today(), 'machineId' => $lastMachine, 'qtyFinished' => $recovered,
                        'qtyRejected' => max(0, $scrapped), 'operator' => (($r['reworkedBy'] ?? '') ?: '-') . ' (rework recovery)'];
                    db_save('plasticBatches', $p);
                }
            }

            $completions = $progress['completions'];
            // A legacy pre-batch row (synthesized by production_rework_progress(), id 'legacy') is never
            // itself persisted - this new batch is simply appended alongside whatever that row already
            // represented, same as it would be for a row that already had a real completions array.
            $completions = array_values(array_filter($completions, fn($c) => ($c['id'] ?? '') !== 'legacy'));
            $completions[] = ['id' => uid('RWC'), 'date' => today(), 'recoveredQty' => $recovered, 'scrappedQty' => $scrapped, 'notes' => $notes, 'fiEntryId' => $fiEntryId];

            $totalRecovered = (float)($fresh['recoveredQty'] ?? 0) + $recovered;
            $totalScrapped = (float)($fresh['scrappedQty'] ?? 0) + $scrapped;
            $nowDone = round($totalRecovered + $totalScrapped, 3);
            $fullyDone = $nowDone >= (float)($fresh['qty'] ?? 0) - 0.0001;

            $fresh['completions'] = $completions;
            $fresh['recoveredQty'] = $totalRecovered;
            $fresh['scrappedQty'] = $totalScrapped;
            $fresh['completionDate'] = today();
            $fresh['completionNotes'] = $notes;
            $fresh['status'] = $fullyDone ? 'completed' : 'in-progress';
            $fresh['addedToProduction'] = $fullyDone;
            db_save('reworkEntries', $fresh);
            production_sync_rework_scrap($fresh);
            return ['fullyDone' => $fullyDone, 'remainingAfter' => max(0.0, round((float)($fresh['qty'] ?? 0) - $nowDone, 3))];
        });
        if ($done === false) {
            flash_error('This rework entry has already been fully completed, or someone else just logged a batch against it — please check Rework History.');
            redirect(url('rework'));
        }
        $msg = indian_number($recovered) . ' pcs added back to production';
        if ($scrapped > 0) $msg .= ', ' . indian_number($scrapped) . ' pcs logged to Scrap Management';
        $msg .= ' from rework ' . $r['id'];
        $msg .= $done['fullyDone'] ? ' — rework now fully complete.' : (' — ' . indian_number($done['remainingAfter']) . ' pcs still remaining in rework.');
        flash_success($msg);
        redirect(url('rework'));
    }
}

layout_start('rework');
?>
    <div class="page-head"><div><h3>Complete Rework</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?><input type="hidden" name="reworkCompleteId" value="<?= h($r['id']) ?>">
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
            <?= $fld('Drawing No.', h(($r['drawingNumber'] ?? '') ?: '-')) ?>
            <?= $fld('Part Name', h(($r['partName'] ?? '') ?: '-')) ?>
            <?= $fld('Stage', h(($r['stage'] ?? '') ?: '-')) ?>
            <?= $fld('Sent for Rework', h($r['qty'] ?? 0) . ' pcs on ' . h(fmt_date($r['date'] ?? ''))) ?>
            <?= $fld('Reason', h(($r['reason'] ?? '') ?: '-')) ?>
            <?= $fld('Action Taken', h(($r['action'] ?? '') ?: '-')) ?>
            <?php if ($progress['doneQty'] > 0): ?>
            <?= $fld('Already Completed', h(indian_number($progress['doneQty'])) . ' of ' . h(indian_number($r['qty'] ?? 0)) . ' pcs (' . count(array_filter($progress['completions'], fn($c) => ($c['id'] ?? '') !== 'legacy')) . ' earlier batch' . (count($progress['completions']) === 1 ? '' : 'es') . ')') ?>
            <?php endif; ?>
            <?= $fld('Remaining to Complete', '<span style="color:var(--pp-orange)">' . h(indian_number($remaining)) . ' pcs</span>') ?>
          </div>
        </div>
        <div class="col-4">
          <label class="form-label">QTY TO CHECK (this batch)</label>
          <input type="number" step="any" class="form-control" id="rcChecked" name="rcQtyChecked" value="<?= h(is_post() ? post('rcQtyChecked') : $remaining) ?>" min="0" max="<?= h($remaining) ?>" placeholder="Enter qty to check first">
          <div id="rcCheckedErr" class="invalid-feedback" style="display:none;font-size:11.5px;color:var(--pp-red);margin-top:4px"></div>
        </div>
        <div class="col-4">
          <label class="form-label">QTY RECOVERED (OK) — will be added to production</label>
          <input type="number" step="any" class="form-control" id="rcRecovered" name="rcQtyRecovered" value="<?= h(is_post() ? post('rcQtyRecovered') : $remaining) ?>" min="0" max="<?= h($remaining) ?>">
          <div id="rcRecoveredErr" class="invalid-feedback" style="display:none;font-size:11.5px;color:var(--pp-red);margin-top:4px"></div>
        </div>
        <div class="col-4">
          <label class="form-label">QTY SCRAPPED (Not Recoverable)</label>
          <input type="number" step="any" class="form-control" id="rcScrapped" name="rcQtyScrapped" value="<?= h(is_post() ? post('rcQtyScrapped') : 0) ?>" min="0" max="<?= h($remaining) ?>">
          <div id="rcScrappedErr" class="invalid-feedback" style="display:none;font-size:11.5px;color:var(--pp-red);margin-top:4px"></div>
        </div>
        <div class="col-12"><label class="form-label">COMPLETION NOTES</label><input class="form-control" name="rcNotes" placeholder="Optional notes" value="<?= h(is_post() ? post('rcNotes') : '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit" id="rcSubmitBtn">Mark Complete &amp; Add to Production</button>
        <a class="btn-soft" href="<?= h(url('rework')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var remaining = <?= (float)$remaining ?>;
      var chk = document.getElementById('rcChecked'), rec = document.getElementById('rcRecovered'), scr = document.getElementById('rcScrapped');
      var chkErr = document.getElementById('rcCheckedErr'), recErr = document.getElementById('rcRecoveredErr'), scrErr = document.getElementById('rcScrappedErr');
      var submitBtn = document.getElementById('rcSubmitBtn');
      function num(el) { return Math.max(0, parseFloat(el.value) || 0); }
      function markInvalid(el, errEl, msg) {
        el.classList.add('is-invalid');
        errEl.textContent = msg;
        errEl.style.display = '';
      }
      function markValid(el, errEl) {
        el.classList.remove('is-invalid');
        errEl.style.display = 'none';
      }
      // Recovered defaults to following Qty to Check (so a single-field batch "just works" the way it
      // used to), but only until the user actually edits Recovered/Scrapped by hand - same lock pattern
      // as Final Inspection's own Qty Checked -> Passed auto-fill.
      var manualSplit = false;
      function validate() {
        var c = num(chk), r = num(rec), s = num(scr), ok = true;
        if (c <= 0 || c > remaining) { markInvalid(chk, chkErr, 'Enter a quantity greater than 0 up to ' + remaining + ' pcs still remaining in this rework.'); ok = false; }
        else markValid(chk, chkErr);
        if (ok && Math.abs(r + s - c) > 0.0001) {
          markInvalid(rec, recErr, 'Recovered + Scrapped (' + (r + s) + ') must add up to exactly the Qty to Check (' + c + ').');
          markInvalid(scr, scrErr, '');
          scrErr.style.display = 'none';
          ok = false;
        } else {
          markValid(rec, recErr);
          markValid(scr, scrErr);
        }
        submitBtn.disabled = !ok;
        return ok;
      }
      chk.addEventListener('input', function () {
        if (!manualSplit) { rec.value = num(chk); scr.value = 0; }
        validate();
      });
      rec.addEventListener('input', function () { manualSplit = true; validate(); });
      scr.addEventListener('input', function () { manualSplit = true; validate(); });
      validate();
    })();
    </script>
<?php layout_end();
