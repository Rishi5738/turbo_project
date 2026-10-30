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
if (!empty($r['addedToProduction'])) {
    flash_error('This rework entry has already been completed');
    redirect(url('rework'));
}

if (is_post()) {
    csrf_verify();
    $recovered = post_num('rcQtyRecovered');
    $scrapped = post_num('rcQtyScrapped');
    $notes = post('rcNotes');
    $qty = (float)($r['qty'] ?? 0);
    $errs = production_check_numbers(['rcQtyRecovered' => ['Recovered quantity', true, true], 'rcQtyScrapped' => ['Scrapped quantity', true, true]]);
    $errs = array_merge($errs, production_check_text(['rcNotes' => 'Completion notes']));
    if (!$errs && $recovered > $qty) $errs[] = 'Recovered quantity must be between 0 and ' . $qty;
    if (!$errs && $recovered + $scrapped > $qty) $errs[] = 'Recovered + scrapped (' . ($recovered + $scrapped) . ') cannot exceed the ' . $qty . ' pcs sent for rework';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
    } else {
        $done = db_tx(function () use ($r, $recovered, $scrapped, $notes, $qty) {
            $fresh = db_find('reworkEntries', $r['id']);
            if (!$fresh || !empty($fresh['addedToProduction'])) return false;
            $r['status'] = 'completed';
            $r['addedToProduction'] = true;
            $r['recoveredQty'] = $recovered;
            $r['scrappedQty'] = $scrapped;
            $r['completionDate'] = today();
            $r['completionNotes'] = $notes;
            $ref = (string)($r['jobCardId'] ?? '');
            if (strpos($ref, 'JC-') === 0 || strpos($ref, 'jc-') === 0) {
                $j = db_find('jobCards', $ref);
                if ($j && isset($j['stages']['Final Inspection'])) {
                    $j['stages']['Final Inspection']['entries'][] = ['id' => uid('E'), 'date' => today(), 'qtyChecked' => $qty, 'qtyPassed' => $recovered,
                        'qtyRejected' => max(0, $qty - $recovered), 'inspector' => $r['reworkedBy'] ?? '',
                        'remarks' => 'Rework recovery (' . $r['id'] . ')' . ($notes !== '' ? ': ' . $notes : '')];
                    db_save('jobCards', $j);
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
                    $p['finishingEntries'][] = ['id' => uid('E'), 'date' => today(), 'machineId' => $lastMachine, 'qtyFinished' => $recovered,
                        'qtyRejected' => max(0, $qty - $recovered), 'operator' => (($r['reworkedBy'] ?? '') ?: '-') . ' (rework recovery)'];
                    db_save('plasticBatches', $p);
                }
            }
            db_save('reworkEntries', $r);
            production_sync_rework_scrap($r);
            return true;
        });
        if (!$done) {
            flash_error('This rework entry has already been completed');
            redirect(url('rework'));
        }
        $msg = indian_number($recovered) . ' pcs added back to production';
        if ($scrapped > 0) $msg .= ', ' . indian_number($scrapped) . ' pcs logged to Scrap Management';
        $msg .= ' from rework ' . $r['id'];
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
          </div>
        </div>
        <div class="col-6"><label class="form-label">QTY RECOVERED (OK) — will be added to production</label><input type="number" class="form-control" id="rcRecovered" name="rcQtyRecovered" value="<?= h(is_post() ? post('rcQtyRecovered') : ($r['qty'] ?? 0)) ?>" min="0" max="<?= h($r['qty'] ?? 0) ?>"></div>
        <div class="col-6"><label class="form-label">QTY SCRAPPED (Not Recoverable)</label><input type="number" class="form-control" id="rcScrapped" name="rcQtyScrapped" value="<?= h(is_post() ? post('rcQtyScrapped') : 0) ?>" min="0" max="<?= h($r['qty'] ?? 0) ?>"></div>
        <div class="col-12"><label class="form-label">COMPLETION NOTES</label><input class="form-control" name="rcNotes" placeholder="Optional notes" value="<?= h(is_post() ? post('rcNotes') : '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Mark Complete &amp; Add to Production</button>
        <a class="btn-soft" href="<?= h(url('rework')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var qty = <?= (int)($r['qty'] ?? 0) ?>;
      var rec = document.getElementById('rcRecovered'), scr = document.getElementById('rcScrapped');
      function num(el) { return Math.max(0, parseFloat(el.value) || 0); }
      // Recovered + Scrapped can never exceed the quantity sent for rework — clamp the OTHER field
      // instead of letting both sit at values that only fail after submit.
      rec.addEventListener('input', function () {
        if (num(rec) > qty) rec.value = qty;
        if (num(rec) + num(scr) > qty) scr.value = Math.max(0, qty - num(rec));
      });
      scr.addEventListener('input', function () {
        if (num(scr) > qty) scr.value = qty;
        if (num(rec) + num(scr) > qty) rec.value = Math.max(0, qty - num(scr));
      });
    })();
    </script>
<?php layout_end();
