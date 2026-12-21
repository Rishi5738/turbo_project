<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('plasticprod');

$co = current_company();
$pbId = get('id') ?: post('id');
$pb = null;
if ($pbId !== '') {
    $pb = db_find('plasticBatches', $pbId);
    if (!$pb || ($pb['companyId'] ?? '') !== $co['id']) {
        flash_error('Production batch not found');
        redirect(url('plasticprod'));
    }
    $pb['entries'] = $pb['entries'] ?? [];
    $pb['finishingEntries'] = $pb['finishingEntries'] ?? [];
}
$detailUrl = fn(string $tab, array $x = []) => url('plasticprod', ['id' => $pbId, 'tab' => $tab] + $x);

/** Machines of the active company of one type. */
$machinesOf = fn(string $type) => array_values(array_filter(db_scoped('machines'), fn($m) => ($m['type'] ?? '') === $type));
$machineOpts = function (string $type, ?string $sel) use ($machinesOf) {
    $o = '';
    foreach ($machinesOf($type) as $m) $o .= '<option value="' . h($m['id']) . '"' . ($sel === $m['id'] ? ' selected' : '') . '>' . h($m['name']) . '</option>';
    return $o;
};
$findIdx = function (array $list, string $id) {
    foreach ($list as $i => $e) if (($e['id'] ?? '') === $id) return $i;
    return null;
};
/** Rework figures of a batch: [total rejected at finishing, already sent to rework]. */
$reworkFigures = function () use ($pb, $pbId) {
    $rej = 0.0;
    foreach ($pb['finishingEntries'] as $e) $rej += (float)($e['qtyRejected'] ?? 0);
    $sent = 0.0;
    foreach (db_all('reworkEntries') as $r) if (($r['jobCardId'] ?? '') === $pbId) $sent += (float)($r['qty'] ?? 0);
    return [$rej, $sent];
};

$errs = [];
$sticky = null;      // posted values re-shown after a validation error
$stickyKind = '';
if ($pb && is_post()) {
    csrf_verify();
    $action = post('action');
    if ($action === 'add_molding' || $action === 'update_molding') {
        $upd = $action === 'update_molding';
        $idx = $upd ? $findIdx($pb['entries'], post('entryId')) : null;
        if ($upd && $idx === null) {
            flash_error('Molding entry not found (it may have been deleted)');
            redirect($detailUrl('molding'));
        }
        $errs = production_check_numbers(['pb_rmkg' => ['Raw material', false], 'pb_qty' => ['Qty produced', true], 'pb_waste' => ['Waste', false]]);
        $errs = array_merge($errs, production_check_text(['pb_operator' => 'Operator']));
        if (!production_valid_date(post('pb_date'))) $errs[] = 'Please enter a valid date';
        if (post('pb_machine') !== '' && !in_array(post('pb_machine'), array_column($machinesOf('Molding'), 'id'), true)) $errs[] = 'Selected machine is not valid';
        if (!in_array(post('pb_shift'), ['Day', 'Night'], true)) $errs[] = 'Please choose Day or Night shift';
        $vals = ['date' => post('pb_date'), 'machineId' => post('pb_machine'), 'shift' => post('pb_shift'), 'rawMaterialKg' => post_num('pb_rmkg'),
            'qtyProduced' => post_num('pb_qty'), 'wasteKg' => post_num('pb_waste'), 'operator' => post('pb_operator')];
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $sticky = $vals + ['id' => $upd ? post('entryId') : ''];
            $stickyKind = 'molding';
        } else {
            if ($upd) $pb['entries'][$idx] = $vals + $pb['entries'][$idx];
            else $pb['entries'][] = ['id' => uid('E')] + $vals;
            db_save('plasticBatches', $pb);
            flash_success($upd ? 'Molding entry updated' : 'Molding entry saved');
            redirect($detailUrl('molding'));
        }
    } elseif ($action === 'add_finishing' || $action === 'update_finishing') {
        $upd = $action === 'update_finishing';
        $idx = $upd ? $findIdx($pb['finishingEntries'], post('entryId')) : null;
        if ($upd && $idx === null) {
            flash_error('Finishing entry not found (it may have been deleted)');
            redirect($detailUrl('finishing'));
        }
        $errs = production_check_numbers(['pb_finished' => ['Qty finished', true], 'pb_rejected' => ['Qty rejected', true]]);
        $errs = array_merge($errs, production_check_text(['pb_foperator' => 'Operator']));
        if (!production_valid_date(post('pb_fdate'))) $errs[] = 'Please enter a valid date';
        if (post('pb_fmachine') !== '' && !in_array(post('pb_fmachine'), array_column($machinesOf('Finishing'), 'id'), true)) $errs[] = 'Selected machine is not valid';
        $vals = ['date' => post('pb_fdate'), 'machineId' => post('pb_fmachine'), 'qtyFinished' => post_num('pb_finished'),
            'qtyRejected' => post_num('pb_rejected'), 'operator' => post('pb_foperator')];
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $sticky = $vals + ['id' => $upd ? post('entryId') : ''];
            $stickyKind = 'finishing';
        } else {
            if ($upd) $pb['finishingEntries'][$idx] = $vals + $pb['finishingEntries'][$idx];
            else $pb['finishingEntries'][] = ['id' => uid('E')] + $vals;
            db_save('plasticBatches', $pb);
            flash_success($upd ? 'Finishing entry updated' : 'Finishing entry saved');
            redirect($detailUrl('finishing'));
        }
    } elseif ($action === 'delete_molding_confirmed' || $action === 'delete_finishing_confirmed') {
        $key = $action === 'delete_molding_confirmed' ? 'entries' : 'finishingEntries';
        $tabBack = $key === 'entries' ? 'molding' : 'finishing';
        $before = count($pb[$key]);
        $pb[$key] = array_values(array_filter($pb[$key], fn($e) => ($e['id'] ?? '') !== post('entryId')));
        if (count($pb[$key]) === $before) {
            flash_error('Entry not found (it may already be deleted)');
        } else {
            db_save('plasticBatches', $pb);
            flash_success('Entry deleted');
        }
        redirect($detailUrl($tabBack));
    } elseif ($action === 'submit_rework') {
        $errs = production_check_numbers(['rwQty' => ['Rework quantity', true]]);
        $errs = array_merge($errs, production_check_text(['rwReason' => 'Reason', 'rwAction' => 'Action taken', 'rwBy' => 'Reworked by']));
        if (!production_valid_date(post('rwDate'))) $errs[] = 'Please enter a valid date';
        if (!in_array(post('rwStatus'), ['in-progress', 'completed'], true)) $errs[] = 'Please choose a valid status';
        if (!$errs && post_num('rwQty') <= 0) $errs[] = 'Rework quantity must be greater than zero';
        if ($errs) {
            foreach ($errs as $m) flash_error($m);
            $stickyKind = 'rework';
        } else {
            $ident = production_record_identity($pbId);
            $reworkRow = array_merge($ident, [
                'id' => uid('RW'),
                'companyId' => $co['id'],
                'jobCardId' => $pbId,
                'stage' => 'Finishing',
                'date' => post('rwDate'),
                'qty' => post_num('rwQty'),
                'reason' => post('rwReason'),
                'action' => post('rwAction'),
                'status' => post('rwStatus'),
                'reworkedBy' => post('rwBy'),
                'addedToProduction' => false,
                'recoveredQty' => 0,
                'scrappedQty' => 0,
            ]);
            db_save('reworkEntries', $reworkRow);
            if (post('rwStatus') === 'completed') {
                production_sync_rework_scrap($reworkRow);
            }
            flash_success('Rework logged for ' . $pbId);
            redirect($detailUrl('finishing'));
        }
    } else {
        flash_error('Unknown action');
        redirect($detailUrl(get('tab') ?: 'molding'));
    }
}

if ($pb && !is_post()) {
    if (get('editMolding') !== '' && $findIdx($pb['entries'], get('editMolding')) === null) {
        flash_error('Molding entry not found');
        redirect($detailUrl('molding'));
    }
    if (get('editFinishing') !== '' && $findIdx($pb['finishingEntries'], get('editFinishing')) === null) {
        flash_error('Finishing entry not found');
        redirect($detailUrl('finishing'));
    }
}

layout_start('plasticprod');

/* ------------------------------ batch detail ------------------------------ */
if ($pb):
    $tab = null;
    $head = '<div class="page-head"><div class="d-flex align-items-start gap-2"><a class="icon-btn" title="Back" style="margin-top:2px;text-decoration:none" href="' . h(url('plasticprod')) . '"><i class="fa-solid fa-arrow-left"></i></a>'
        . '<div><h3>Production Batch — ' . h($pbId) . '</h3><div class="desc">' . h($co['name']) . ' &middot; ' . h($pb['item'] ?? '') . '</div></div></div></div>';
    echo $head;

    /* send to rework form */
    if (get('action') === 'rework' || $stickyKind === 'rework'):
        [$rejTotal, $sentTotal] = $reworkFigures();
        $sug = max(0, $rejTotal - $sentTotal);
        $rv = fn($k, $d) => $stickyKind === 'rework' ? post($k) : $d; ?>
    <form method="post" class="card-pp">
      <?= csrf_field() ?><input type="hidden" name="action" value="submit_rework"><input type="hidden" name="id" value="<?= h($pbId) ?>">
      <h6><i class="fa-solid fa-arrows-rotate"></i> Send to Rework — <?= h($pbId) ?></h6>
      <div class="row g-3">
        <div class="col-12" style="font-size:12px;color:var(--pp-stone-500)">Total rejected at Finishing: <b><?= h($rejTotal) ?></b> &middot; Already sent to rework: <b><?= h($sentTotal) ?></b></div>
        <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="rwDate" value="<?= h($rv('rwDate', today())) ?>"></div>
        <div class="col-6"><label class="form-label">QTY FOR REWORK (Rework Input)</label><input type="number" step="any" min="0" class="form-control" name="rwQty" value="<?= h($rv('rwQty', $sug ?: 5)) ?>"></div>
        <div class="col-12"><label class="form-label">REASON</label><input class="form-control" name="rwReason" placeholder="e.g. Dia out of tolerance" value="<?= h($rv('rwReason', '')) ?>"></div>
        <div class="col-12"><label class="form-label">ACTION TAKEN</label><input class="form-control" name="rwAction" placeholder="e.g. Re-machined on CNC-01" value="<?= h($rv('rwAction', '')) ?>"></div>
        <div class="col-6"><label class="form-label">REWORKED BY</label><input class="form-control" name="rwBy" placeholder="Operator name" value="<?= h($rv('rwBy', '')) ?>"></div>
        <div class="col-6"><label class="form-label">STATUS</label>
          <select class="form-select" name="rwStatus"><option value="in-progress"<?= $rv('rwStatus', '') === 'completed' ? '' : ' selected' ?>>In Progress</option><option value="completed"<?= $rv('rwStatus', '') === 'completed' ? ' selected' : '' ?>>Completed</option></select>
        </div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Rework Entry</button>
        <a class="btn-soft" href="<?= h($detailUrl('finishing')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <?php layout_end(); exit; endif;

    $editM = get('editMolding');
    $editF = get('editFinishing');
    foreach (['action', 'editMolding', 'editFinishing', 'deleteMolding', 'deleteFinishing'] as $k) unset($_GET[$k]);
    echo '<div class="card-pp">' . tabs_html(['molding' => 'Molding Entry', 'finishing' => 'Finishing Entry'], 'tab', $tab);
    $actions = function (string $key, string $id) use ($detailUrl, $tab, $pbId) {
        $isM = $key === 'Molding';
        return '<td style="white-space:nowrap; text-align:right"><div class="d-inline-flex gap-1">'
            . '<a class="icon-btn" style="text-decoration:none" title="Edit Entry" href="' . h($detailUrl($tab, ['edit' . $key => $id])) . '"><i class="fa-solid fa-pen"></i></a>'
            . '<form method="post" action="' . h(url('plasticprod')) . '" style="display:inline-block">' . csrf_field()
            . '<input type="hidden" name="action" value="' . ($isM ? 'delete_molding_confirmed' : 'delete_finishing_confirmed') . '">'
            . '<input type="hidden" name="id" value="' . h($pbId) . '">'
            . '<input type="hidden" name="entryId" value="' . h($id) . '">'
            . '<button type="submit" class="icon-btn text-danger" style="border:0;background:none" title="Delete Entry"'
            . ' data-confirm="Are you sure you want to delete this ' . h($isM ? 'molding' : 'finishing') . ' entry? This cannot be undone." data-confirm-title="Delete Entry?" data-confirm-label="Delete">'
            . '<i class="fa-solid fa-trash-can"></i></button></form></div></td>';
    };
    if ($tab === 'molding'):
        $ed = null;
        if ($sticky !== null && $stickyKind === 'molding') $ed = $sticky;
        elseif ($editM !== '') {
            $i = $findIdx($pb['entries'], $editM);
            if ($i === null) flash_error('Molding entry not found'); else $ed = $pb['entries'][$i];
        }
        $isEd = $ed !== null && ($ed['id'] ?? '') !== '';
        $ev = fn($k, $d) => $ed[$k] ?? $d; ?>
    <div id="pbTabContent">
    <form method="post" class="card-pp mb-3">
      <?= csrf_field() ?><input type="hidden" name="action" value="<?= $isEd ? 'update_molding' : 'add_molding' ?>"><input type="hidden" name="id" value="<?= h($pbId) ?>">
      <?php if ($isEd): ?><input type="hidden" name="entryId" value="<?= h($ed['id']) ?>"><?php endif; ?>
      <h6><i class="fa-solid <?= $isEd ? 'fa-pen' : 'fa-plus-circle' ?>"></i> <?= $isEd ? 'Editing Molding Entry' : 'Add Hourly Molding Entry' ?></h6>
      <div class="row g-2">
        <div class="col-3"><label class="form-label">DATE</label><input type="date" class="form-control form-control-sm" name="pb_date" value="<?= h($ev('date', today())) ?>"></div>
        <div class="col-3"><label class="form-label">MACHINE</label><select class="form-select form-select-sm" name="pb_machine"><?= $machineOpts('Molding', $ev('machineId', null)) ?></select></div>
        <div class="col-2"><label class="form-label">SHIFT</label><select class="form-select form-select-sm" name="pb_shift"><option<?= $ev('shift', 'Day') === 'Day' ? ' selected' : '' ?>>Day</option><option<?= $ev('shift', 'Day') === 'Night' ? ' selected' : '' ?>>Night</option></select></div>
        <div class="col-2"><label class="form-label">RAW MATL (Kg)</label><input type="number" step="any" class="form-control form-control-sm" name="pb_rmkg" value="<?= h($ev('rawMaterialKg', 900)) ?>"></div>
        <div class="col-2"><label class="form-label">QTY PRODUCED (Pcs)</label><input type="number" step="any" min="0" class="form-control form-control-sm" name="pb_qty" value="<?= h($ev('qtyProduced', 480)) ?>"></div>
        <div class="col-3"><label class="form-label">WASTE (Kg)</label><input type="number" step="any" class="form-control form-control-sm" name="pb_waste" value="<?= h($ev('wasteKg', 20)) ?>"></div>
        <div class="col-4"><label class="form-label">OPERATOR</label><input class="form-control form-control-sm" name="pb_operator" placeholder="Operator name" value="<?= h($ev('operator', '')) ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-pp btn-sm" type="submit"><i class="fa-solid fa-floppy-disk me-1"></i><?= $isEd ? 'Update Entry' : 'Save Entry' ?></button>
        <?php if ($isEd): ?><a class="btn-soft" href="<?= h($detailUrl('molding')) ?>" style="text-decoration:none"><i class="fa-solid fa-xmark me-1"></i>Cancel Edit</a><?php endif; ?>
      </div>
    </form>
    <div class="card-pp">
      <h6><i class="fa-solid fa-table-list"></i> Molding Entries (<?= count($pb['entries']) ?>)</h6>
      <?php if ($pb['entries']): ?><table class="pp-table"><thead><tr><th>Date</th><th>Machine</th><th>Shift</th><th>RM Used</th><th>Qty Produced</th><th>Waste</th><th>Operator</th><th style="text-align:right">Actions</th></tr></thead><tbody>
      <?php foreach ($pb['entries'] as $e): ?><tr><td><?= h(fmt_date($e['date'] ?? '')) ?></td><td><?= h(production_machine_name($e['machineId'] ?? '') ?: '-') ?></td><td><?= h($e['shift'] ?? '') ?></td><td class="mono"><?= h($e['rawMaterialKg'] ?? 0) ?> Kg</td><td class="mono"><?= h($e['qtyProduced'] ?? 0) ?></td><td class="mono"><?= h($e['wasteKg'] ?? 0) ?> Kg</td><td><?= h($e['operator'] ?? '') ?></td><?= $actions('Molding', (string)($e['id'] ?? '')) ?></tr><?php endforeach; ?>
      </tbody></table>
      <?php else: ?><div class="empty-state"><i class="fa-solid fa-clock"></i>No molding entries yet</div><?php endif; ?>
    </div>
    </div>
    <?php else:
        $ed = null;
        if ($sticky !== null && $stickyKind === 'finishing') $ed = $sticky;
        elseif ($editF !== '') {
            $i = $findIdx($pb['finishingEntries'], $editF);
            if ($i === null) flash_error('Finishing entry not found'); else $ed = $pb['finishingEntries'][$i];
        }
        $isEd = $ed !== null && ($ed['id'] ?? '') !== '';
        $ev = fn($k, $d) => $ed[$k] ?? $d; ?>
    <div id="pbTabContent">
    <form method="post" class="card-pp mb-3">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= h($pbId) ?>">
      <?php if ($isEd): ?><input type="hidden" name="entryId" value="<?= h($ed['id']) ?>"><?php endif; ?>
      <h6><i class="fa-solid <?= $isEd ? 'fa-pen' : 'fa-plus-circle' ?>"></i> <?= $isEd ? 'Editing Finishing Entry' : 'Add Finishing Entry' ?></h6>
      <div class="row g-2">
        <div class="col-3"><label class="form-label">DATE</label><input type="date" class="form-control form-control-sm" name="pb_fdate" value="<?= h($ev('date', today())) ?>"></div>
        <div class="col-3"><label class="form-label">MACHINE / LINE</label><select class="form-select form-select-sm" name="pb_fmachine"><?= $machineOpts('Finishing', $ev('machineId', null)) ?></select></div>
        <div class="col-3"><label class="form-label">QTY FINISHED OK</label><input type="number" step="any" min="0" class="form-control form-control-sm" name="pb_finished" value="<?= h($ev('qtyFinished', 470)) ?>"></div>
        <div class="col-3"><label class="form-label">QTY REJECTED</label><input type="number" step="any" min="0" class="form-control form-control-sm" name="pb_rejected" value="<?= h($ev('qtyRejected', 10)) ?>"></div>
        <div class="col-4"><label class="form-label">OPERATOR</label><input class="form-control form-control-sm" name="pb_foperator" placeholder="Operator name" value="<?= h($ev('operator', '')) ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-3 flex-wrap">
        <?php if ($isEd): ?>
          <button class="btn btn-pp btn-sm" type="submit" name="action" value="update_finishing"><i class="fa-solid fa-floppy-disk me-1"></i>Update Entry</button>
          <a class="btn-soft" href="<?= h($detailUrl('finishing')) ?>" style="text-decoration:none"><i class="fa-solid fa-xmark me-1"></i>Cancel Edit</a>
        <?php else: ?>
          <button class="btn btn-pp btn-sm" type="submit" name="action" value="add_finishing"><i class="fa-solid fa-floppy-disk me-1"></i>Save Entry</button>
          <a class="btn-soft" href="<?= h($detailUrl('finishing', ['action' => 'rework'])) ?>" style="text-decoration:none"><i class="fa-solid fa-arrows-rotate me-1"></i>Send to Rework</a>
        <?php endif; ?>
      </div>
    </form>
    <div class="card-pp">
      <h6><i class="fa-solid fa-table-list"></i> Finishing Entries (<?= count($pb['finishingEntries']) ?>)</h6>
      <?php if ($pb['finishingEntries']): ?><table class="pp-table"><thead><tr><th>Date</th><th>Machine/Line</th><th>Finished OK</th><th>Rejected</th><th>Operator</th><th style="text-align:right">Actions</th></tr></thead><tbody>
      <?php foreach ($pb['finishingEntries'] as $e): ?><tr><td><?= h(fmt_date($e['date'] ?? '')) ?></td><td><?= h(production_machine_name($e['machineId'] ?? '') ?: '-') ?></td><td class="mono" style="color:var(--pp-green);font-weight:700"><?= h($e['qtyFinished'] ?? 0) ?></td><td class="mono" style="color:var(--pp-red);font-weight:700"><?= h($e['qtyRejected'] ?? 0) ?></td><td><?= h($e['operator'] ?? '') ?></td><?= $actions('Finishing', (string)($e['id'] ?? '')) ?></tr><?php endforeach; ?>
      </tbody></table>
      <?php else: ?><div class="empty-state"><i class="fa-solid fa-clock"></i>No finishing entries yet</div><?php endif; ?>
    </div>
    </div>
    <?php endif;
    echo '</div>';
    layout_end();
    exit;
endif;

/* ------------------------------ list ------------------------------ */
$list = db_scoped('plasticBatches');
?>
    <div class="page-head">
      <div><h3>Plastic Production</h3><div class="desc"><?= h($co['name']) ?> &middot; BOM-based conversion, hourly machine entry, qty-wise delivery</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('productionbatchform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Production Batch</a></div>
    </div>
    <?php if (!$list): ?><div class="card-pp"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No production batches yet</div></div><?php endif; ?>
    <?php foreach ($list as $p):
        $ent = $p['entries'] ?? [];
        $fin = $p['finishingEntries'] ?? [];
        $produced = array_sum(array_map(fn($e) => (float)($e['qtyProduced'] ?? 0), $ent));
        $wasteKg = array_sum(array_map(fn($e) => (float)($e['wasteKg'] ?? 0), $ent));
        $rmUsed = array_sum(array_map(fn($e) => (float)($e['rawMaterialKg'] ?? 0), $ent));
        $finished = array_sum(array_map(fn($e) => (float)($e['qtyFinished'] ?? 0), $fin));
        $rejected = array_sum(array_map(fn($e) => (float)($e['qtyRejected'] ?? 0), $fin));
        $target = (float)($p['targetQty'] ?? 0);
        $pct = $target > 0 ? min(100, (int)round($produced / $target * 100)) : ($produced > 0 ? 100 : 0);
        $meta = [h($p['item'] ?? ''), 'Target: <span class="mono">' . h($p['targetQty'] ?? 0) . ' pcs</span>', 'BOM: <span class="mono">' . h($p['bomKgPerPc'] ?? 0) . ' Kg/pc</span>', 'Created: ' . h(fmt_date($p['createdDate'] ?? ''))];
    ?>
    <div class="card-pp">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div style="flex:1;min-width:280px">
          <b style="font-size:14.5px"><?= h($p['id']) ?></b>
          <?= production_meta_strip($meta) ?>
        </div>
        <div><a class="btn-soft" href="<?= h(url('plasticprod', ['id' => $p['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-list-check me-1"></i>Open Batch</a></div>
      </div>
      <div class="progress mb-2" style="height:8px;border-radius:6px;background:var(--pp-stone-100)"><div class="progress-bar" style="width:<?= $pct ?>%;background:var(--pp-orange)"></div></div>
      <div class="stat-strip">
        <div class="chip">Molded: <b><?= h($produced) ?></b> pcs</div>
        <div class="chip">Finished OK: <b><?= h($finished) ?></b> pcs</div>
        <div class="chip">Rejected: <b style="color:var(--pp-red)"><?= h($rejected) ?></b> pcs</div>
        <div class="chip">RM Used: <b><?= h($rmUsed) ?></b> Kg</div>
        <div class="chip">Waste: <b style="color:var(--pp-amber)"><?= h($wasteKg) ?></b> Kg</div>
      </div>
    </div>
    <?php endforeach; ?>
<?php layout_end();
