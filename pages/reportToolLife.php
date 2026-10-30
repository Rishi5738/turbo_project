<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_forge_only('reportToolLife');

// Job Cards' own Insert Life Monitoring slots (Machining tab -> Insert Life Monitoring), which are
// logged per job card and otherwise only ever shown on that job card's printed inspection log.
$jcInserts = [];
foreach (db_scoped('jobCards') as $jc) {
    foreach ($jc['insertLifeChecks'] ?? [] as $i => $row) {
        $name = trim((string)($row['insertName'] ?? ''));
        if ($name === '') continue;
        $readings = array_values(array_filter($row['readings'] ?? [], fn($v) => $v !== null && $v !== ''));
        $jcInserts[] = ['jcId' => $jc['id'], 'item' => $jc['item'] ?? '', 'slot' => $i + 1, 'insertName' => $name,
            'operation' => $row['operation'] ?? '', 'readingCount' => count($readings), 'average' => $row['average'] ?? null];
    }
}
usort($jcInserts, fn($a, $b) => strnatcasecmp((string)($b['jcId'] ?? ''), (string)($a['jcId'] ?? '')));

layout_start('reportToolLife');
?>
    <div class="page-head"><div><h3>Tool Life Monitoring</h3><div class="desc"><?= h(current_company()['name']) ?> &middot; tracked against rated life in hours, most worn first</div></div></div>
    <div class="card-pp">
      <h6 style="margin-bottom:12px"><i class="fa-solid fa-ruler"></i> Insert Life Monitoring — Logged on Job Cards</h6>
      <table class="pp-table">
        <thead><tr><th>Job Card</th><th>Item</th><th>Tool No</th><th>Insert Name</th><th>Operation</th><th>Readings Logged</th><th>Average</th></tr></thead>
        <tbody>
        <?php foreach ($jcInserts as $r): ?>
          <tr>
            <td><a href="<?= h(url('jobcarddetail', ['id' => $r['jcId'], 'tab' => 'Machining'])) ?>" class="mono" style="font-weight:700"><?= h($r['jcId']) ?></a></td>
            <td><?= h($r['item'] ?: '-') ?></td>
            <td>TOOL <?= (int)$r['slot'] ?></td>
            <td><?= h($r['insertName']) ?></td>
            <td><?= h($r['operation'] ?: '-') ?></td>
            <td class="mono"><?= (int)$r['readingCount'] ?> / 12</td>
            <td class="mono"><?= $r['average'] !== null && $r['average'] !== '' ? h($r['average']) : '-' ?></td>
          </tr>
        <?php endforeach; if (!$jcInserts): ?>
          <tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-ruler"></i>No Insert Life Monitoring entries logged on any job card yet</div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
<?php layout_end();
