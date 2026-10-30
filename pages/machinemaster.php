<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();

layout_start('machinemaster');
$machines = db_scoped('machines');
$procTypes = db_scoped('processTypes');
$isMachines = get('mmTab') !== 'processtypes';
?>
    <div class="page-head">
      <div><h3>Machine &amp; Process Master</h3><div class="desc"><?= h(current_company()['name']) ?> &middot; machines (incl. CNC 1-12 / VMC 1-6) and machining process types</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h($isMachines ? url('machineform') : url('processtypeform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i><?= $isMachines ? 'Add Machine' : 'Add Process Type' ?></a></div>
    </div>
    <?= tabs_html(['machines' => 'Machines', 'processtypes' => 'Process Types'], 'mmTab') ?>
    <div class="card-pp">
      <?php if ($isMachines): ?>
        <table class="pp-table">
          <thead><tr><th>Machine Name</th><th>Type</th><th>Default Operation No.</th><th>Status</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($machines as $m): $st = $m['status'] ?? ''; $op = (int)($m['defaultOperationNo'] ?? 0); ?>
            <tr>
              <td><?= h($m['name'] ?? '') ?></td><td><?= h($m['type'] ?? '') ?></td>
              <td class="mono"><?= ($m['type'] ?? '') === 'Machining' ? ($op ? h(core_ordinal($op)) . ' Operation' : '-') : '-' ?></td>
              <td><span class="badge-pp <?= $st === 'running' ? 'badge-green' : 'badge-stone' ?>"><?= h(strtoupper($st)) ?></span></td>
              <td><a class="icon-btn" href="<?= h(url('machineform', ['machineEditId' => $m['id']])) ?>" title="Edit"><i class="fa-solid fa-pen"></i></a></td>
            </tr>
          <?php endforeach; if (!$machines): ?>
            <tr><td colspan="5"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No machines added yet</div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      <?php else: ?>
        <table class="pp-table">
          <thead><tr><th>Process Type</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($procTypes as $p): ?>
            <tr><td><?= h($p['name'] ?? '') ?></td><td><a class="icon-btn" href="<?= h(url('processtypeform', ['ptEditId' => $p['id']])) ?>" title="Edit"><i class="fa-solid fa-pen"></i></a></td></tr>
          <?php endforeach; if (!$procTypes): ?>
            <tr><td colspan="2"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No process types added yet</div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
<?php layout_end();
