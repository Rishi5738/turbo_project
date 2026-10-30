<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_guard('machinemaster');

$co = current_company();
$ptId = (is_post() ? post('ptId') : '') ?: get('ptEditId') ?: get('id');
$p = null;
if ($ptId) {
    $p = db_find('processTypes', $ptId);
    if (!$p || ($p['companyId'] ?? null) !== $co['id']) {
        flash_error('Process type not found');
        redirect(url('machinemaster', ['mmTab' => 'processtypes']));
    }
}

$err = '';
if (is_post()) {
    csrf_verify();
    $name = trim(post('ptName'));
    $expected = post_num('ptExpected');
    $rawExp = post('ptExpected');
    $dup = false;
    foreach (db_scoped('processTypes') as $x) if (strcasecmp($x['name'] ?? '', $name) === 0 && ($x['id'] ?? '') !== $ptId) $dup = true;
    if ($name === '') $err = 'Process type name is required';
    elseif (mb_strlen($name) > 150) $err = 'Process type name must be at most 150 characters';
    elseif ($dup) $err = 'A process type named "' . $name . '" already exists';
    elseif ($rawExp !== '' && !is_numeric($rawExp)) $err = 'Expected / hour must be a number';
    elseif ($expected < 0 || $expected > 99999999) $err = 'Expected / hour must be between 0 and 99,999,999';
    if ($err) {
        $p = ($p ?? []);
        $p['name'] = $name; $p['expectedPerHour'] = $expected;
    } else {
        $data = ['name' => $name, 'expectedPerHour' => $expected];
        if ($ptId) {
            db_save('processTypes', $data + $p);
            flash_success('Process type updated');
        } else {
            db_save('processTypes', ['id' => uid('PT'), 'companyId' => $co['id']] + $data);
            flash_success('Process type added');
        }
        redirect(url('machinemaster', ['mmTab' => 'processtypes']));
    }
}

layout_start('machinemaster');
if ($err) echo '<div class="alert alert-danger">' . h($err) . '</div>';
$expVal = $p && isset($p['expectedPerHour']) ? core_num($p['expectedPerHour']) : '40';
?>
    <div class="page-head"><div><h3><?= $ptId ? 'Edit Process Type' : 'Add Process Type' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" action="<?= h(url('processtypeform')) ?>">
    <?= csrf_field() ?>
    <div class="card-pp">
      <div class="row g-3">
        <input type="hidden" name="ptId" value="<?= h($ptId) ?>">
        <div class="col-8"><label class="form-label">PROCESS TYPE NAME *</label><input class="form-control" name="ptName" value="<?= h($p['name'] ?? '') ?>" placeholder="e.g. CNC Polish"></div>
        <div class="col-4"><label class="form-label">EXPECTED / HOUR (Pcs)</label><input type="number" class="form-control" name="ptExpected" value="<?= h($expVal) ?>" title="Used as the baseline for the Cycle Time Report"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Process Type</button>
        <a class="btn-soft" href="<?= h(url('machinemaster', ['mmTab' => 'processtypes'])) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </div>
    </form>
<?php layout_end();
