<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_guard('machinemaster');

$co = current_company();
$machineId = (is_post() ? post('mId') : '') ?: get('machineEditId') ?: get('id');
$m = null;
if ($machineId) {
    $m = db_find('machines', $machineId);
    if (!$m || ($m['companyId'] ?? null) !== $co['id']) {
        flash_error('Machine not found');
        redirect(url('machinemaster'));
    }
}

$err = '';
if (is_post()) {
    csrf_verify();
    $name = trim(post('mName'));
    $type = in_array(post('mType'), CORE_MACHINE_TYPES, true) ? post('mType') : CORE_MACHINE_TYPES[0];
    $status = post('mStatus') === 'idle' ? 'idle' : 'running';
    $opNo = (int)post('mOpNo');
    $dup = false;
    foreach (db_scoped('machines') as $x) if (strcasecmp($x['name'] ?? '', $name) === 0 && ($x['id'] ?? '') !== $machineId) $dup = true;
    if ($name === '') $err = 'Machine name is required';
    elseif (mb_strlen($name) > 150) $err = 'Machine name must be at most 150 characters';
    elseif ($dup) $err = 'A machine named "' . $name . '" already exists';
    if ($err) {
        $m = ($m ?? []) + ['name' => $name];
        $m['name'] = $name; $m['type'] = $type; $m['status'] = $status; $m['defaultOperationNo'] = $opNo ?: null;
    } else {
        $data = ['name' => $name, 'type' => $type, 'status' => $status, 'defaultOperationNo' => ($type === 'Machining' && $opNo >= 1 && $opNo <= 6) ? $opNo : null];
        if ($machineId) {
            db_save('machines', $data + $m);
            flash_success('Machine updated');
        } else {
            db_save('machines', ['id' => uid('MC'), 'companyId' => $co['id']] + $data);
            flash_success('Machine added');
        }
        redirect(url('machinemaster'));
    }
}

$isEdit = (bool)$machineId;
layout_start('machinemaster');
if ($err) echo '<div class="alert alert-danger">' . h($err) . '</div>';
?>
    <div class="page-head"><div><h3><?= $isEdit ? 'Edit Machine' : 'Add Machine' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" action="<?= h(url('machineform')) ?>">
    <?= csrf_field() ?>
    <div class="card-pp">
      <input type="hidden" name="mId" value="<?= h($machineId) ?>">
      <div class="row g-3">
        <div class="col-8"><label class="form-label">MACHINE NAME *</label><input class="form-control" name="mName" value="<?= h($m['name'] ?? '') ?>" placeholder="e.g. CNC-13"></div>
        <div class="col-4"><label class="form-label">TYPE *</label><select class="form-select" name="mType"><?php foreach (CORE_MACHINE_TYPES as $t): ?><option <?= ($m['type'] ?? '') === $t ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div>
        <div class="col-6"><label class="form-label">STATUS</label><select class="form-select" name="mStatus"><option value="running" <?= !$m || ($m['status'] ?? 'running') === 'running' ? 'selected' : '' ?>>Running</option><option value="idle" <?= $m && ($m['status'] ?? '') === 'idle' ? 'selected' : '' ?>>Idle</option></select></div>
        <div class="col-6"><label class="form-label">DEFAULT OPERATION NO. <span style="font-weight:400;color:var(--pp-stone-500)">(Machining only)</span></label>
          <select class="form-select" name="mOpNo"><option value="">-</option><?php foreach ([1, 2, 3, 4, 5, 6] as $n): ?><option value="<?= $n ?>" <?= $m && (int)($m['defaultOperationNo'] ?? 0) === $n ? 'selected' : '' ?>><?= h(core_ordinal($n)) ?> Operation</option><?php endforeach; ?></select>
        </div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Machine</button>
        <a class="btn-soft" href="<?= h(url('machinemaster')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </div>
    </form>
<?php layout_end();
