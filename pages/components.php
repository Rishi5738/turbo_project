<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

/** Number-or-dash cell text: 0 is a real value, null/missing is not. */
function cmp_val(array $c, string $k): string {
    return isset($c[$k]) && $c[$k] !== '' ? purchasing_num($c[$k]) : '-';
}

// Finished Goods Sheet download
if (get('sheet') !== '') {
    $c = purchasing_require('components', get('sheet'), 'components', 'Component');
    $cust = !empty($c['customerId']) ? purchasing_customer($c['customerId']) : null;
    $rows = [
        ['Component / Part Name', $c['name'] ?? ''],
        ['Customer', $cust['name'] ?? '-'],
        ['Drawing No.', ($c['drawingNo'] ?? '') ?: '-'],
        ['Material', ($c['material'] ?? '') ?: '-'],
        ['Diameter (mm)', cmp_val($c, 'diameter')],
        ['Length (mm)', cmp_val($c, 'length')],
        ['Weight (Kg)', cmp_val($c, 'weight')],
        ['Tolerance', ($c['tolerance'] ?? '') ?: '-'],
        ['Specification / Remarks', ($c['remarks'] ?? '') ?: '-'],
    ];
    csv_download(preg_replace('/[^a-z0-9]+/i', '_', (string)($c['name'] ?? 'Component')) . '_Finished_Goods_Sheet.csv', ['Finished Goods Sheet'], $rows);
}

$all = db_scoped('components');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $c) {
        $cust = !empty($c['customerId']) ? purchasing_customer($c['customerId']) : null;
        $rows[] = [
            $c['name'] ?? '',
            $cust['name'] ?? '',
            $c['drawingNo'] ?? '',
            $c['material'] ?? '',
            cmp_val($c, 'diameter') === '-' ? '' : cmp_val($c, 'diameter'),
            cmp_val($c, 'length') === '-' ? '' : cmp_val($c, 'length'),
            cmp_val($c, 'weight') === '-' ? '' : cmp_val($c, 'weight'),
            $c['tolerance'] ?? '',
            $c['remarks'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Components.csv', [
        'Component Name', 'Customer', 'Drawing No.', 'Material',
        'Diameter (mm)', 'Length (mm)', 'Weight (Kg)', 'Tolerance', 'Specification / Remarks'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $c) {
        $cust = !empty($c['customerId']) ? purchasing_customer($c['customerId']) : null;
        $rows[] = [$i + 1, h($c['name'] ?? '-'), h($cust['name'] ?? '-'), h(($c['drawingNo'] ?? '') ?: '-'), h(($c['material'] ?? '') ?: '-'),
            h(cmp_val($c, 'diameter')), h(cmp_val($c, 'length')), h(cmp_val($c, 'weight'))];
    }
    print_document('Component List', ['#', 'Component', 'Customer', 'Drawing No.', 'Material', 'Dia (mm)', 'Length (mm)', 'Weight (Kg)'], $rows);
}

$viewC = get('view') !== '' ? purchasing_require('components', get('view'), 'components', 'Component') : null;

layout_start('components');

// "View Specification" (was a modal)
if ($viewC) {
    $c = $viewC;
    $cust = !empty($c['customerId']) ? purchasing_customer($c['customerId']) : null;
    $unit = fn($k, $u) => isset($c[$k]) && $c[$k] !== '' ? h(purchasing_num($c[$k]) . ' ' . $u) : '-';
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow(url('components')) ?>
        <div><h3>Component &mdash; <?= h($c['name'] ?? '') ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('components', ['sheet' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-csv me-1"></i>Download Finished Goods Sheet</a>
        <a class="btn btn-pp" href="<?= h(url('componentform', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>
      </div>
    </div>
    <div class="card-pp">
    <div class="row g-2" style="font-size:12.8px">
      <div class="col-6"><b>Customer:</b> <?= h($cust['name'] ?? '-') ?></div>
      <div class="col-6"><b>Drawing No.:</b> <?= h(($c['drawingNo'] ?? '') ?: '-') ?></div>
      <div class="col-6"><b>Material:</b> <?= h(($c['material'] ?? '') ?: '-') ?></div>
      <div class="col-6"><b>Tolerance:</b> <?= h(($c['tolerance'] ?? '') ?: '-') ?></div>
      <div class="col-4"><b>Diameter:</b> <?= $unit('diameter', 'mm') ?></div>
      <div class="col-4"><b>Length:</b> <?= $unit('length', 'mm') ?></div>
      <div class="col-4"><b>Weight:</b> <?= $unit('weight', 'Kg') ?></div>
      <?php if (!empty($c['remarks'])): ?><div class="col-12"><b>Specification / Remarks:</b> <?= h($c['remarks']) ?></div><?php endif; ?>
    </div>
    </div>
    <?php
    layout_end();
    exit;
}

$pg = paginate($all);
?>
    <div class="page-head">
      <div><h3>Component Master</h3><div class="desc"><?= h($co['name']) ?> &middot; component / part specifications used as Finished Goods</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('componentform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Component</a>
      </div>
    </div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Component Name</th><th>Customer</th><th>Drawing No.</th><th>Material</th><th>Diameter (mm)</th><th>Length (mm)</th><th>Weight (Kg)</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($pg['rows'] as $i => $c): $cust = !empty($c['customerId']) ? purchasing_customer($c['customerId']) : null; ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
            <td><?= h($c['name'] ?? '') ?></td>
            <td><?= h($cust['name'] ?? '-') ?></td>
            <td class="mono"><?= h(($c['drawingNo'] ?? '') ?: '-') ?></td>
            <td><?= h(($c['material'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= h(cmp_val($c, 'diameter')) ?></td>
            <td class="mono"><?= h(cmp_val($c, 'length')) ?></td>
            <td class="mono"><?= h(cmp_val($c, 'weight')) ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View Specification', 'icon' => 'fa-eye', 'href' => url('components', ['view' => $c['id']])],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('componentform', ['id' => $c['id']])],
                  ['label' => 'Download Finished Goods Sheet', 'icon' => 'fa-file-csv', 'href' => url('components', ['sheet' => $c['id']])],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pg['rows']): ?><tr><td colspan="9"><?= empty_state('No components added yet') ?></td></tr><?php endif; ?>
        </tbody>
      </table>
      <?= $all ? pager_html($pg) : '' ?>
    </div>
<?php layout_end();
