<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_guard('reportInspection');

$co = current_company();
$materials = db_scoped('rawMaterials');
$selId = is_post() ? post('inspMaterialId') : get('inspMaterialId');
$mat = null;
foreach ($materials as $m) if ($m['id'] === $selId) $mat = $m;
if (!$mat && $materials) { $mat = $materials[0]; $selId = $mat['id']; }
$params = $mat ? core_inspection_params($mat['name'] ?? '') : [];

$sticky = null; // re-shown spec/actual/result values after a validation error, keyed by parameter index
if (is_post()) {
    csrf_verify();
    // No-JS fallback: the <noscript> Load button re-submits with the newly picked material so the
    // page re-renders with that material's params (JS instead does this via api/reports.php?type=inspectionparams).
    if (post('action') === 'load') redirect(url('reportInspection', ['inspMaterialId' => $selId]));
    if (!$mat) { flash_error('Select a material first'); redirect(url('reportInspection')); }
    $missing = [];
    foreach ($params as $i => $p) {
        if (!in_array(post('inspResult_' . $i), ['Pass', 'Fail'], true)) $missing[] = $p;
    }
    if ($missing) {
        flash_error('Choose Pass or Fail for every parameter before downloading (missing: ' . implode(', ', $missing) . ')');
        $sticky = [];
        foreach ($params as $i => $p) $sticky[$i] = ['spec' => post('inspSpec_' . $i), 'actual' => post('inspActual_' . $i), 'result' => post('inspResult_' . $i)];
    } else {
        $rows = [['Material', $mat['name'] ?? ''], ['Heat Number', post('inspHeatNo')], ['Date', post('inspDate')], ['Inspector', post('inspInspector')], [], ['Parameter', 'Specified / Standard', 'Actual Value', 'Result']];
        foreach ($params as $i => $p) $rows[] = [$p, post('inspSpec_' . $i), post('inspActual_' . $i), post('inspResult_' . $i)];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $co['code'] . '_Inspection_Sheet_' . preg_replace('/[^a-z0-9]+/i', '_', $mat['name'] ?? '') . '.csv') . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $r) fputcsv($out, array_map('csv_format_cell', $r));
        fclose($out);
        exit;
    }
}

layout_start('reportInspection');
?>
    <form method="post" action="<?= h(url('reportInspection')) ?>">
    <?= csrf_field() ?>
    <div class="page-head">
      <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; checklist parameters change automatically based on the material selected</div></div>
      <div class="page-head-right"><button class="btn btn-pp" type="submit" name="action" value="download"><i class="fa-solid fa-file-csv me-1"></i>Download Sheet</button></div>
    </div>
    <div class="card-pp">
      <div class="row g-3">
        <div class="col-3"><label class="form-label">MATERIAL *</label>
          <select class="form-select" name="inspMaterialId" id="inspMaterial"><?php foreach ($materials as $m): ?><option value="<?= h($m['id']) ?>" <?= $m['id'] === $selId ? 'selected' : '' ?>><?= h($m['name'] ?? '') ?></option><?php endforeach; if (!$materials): ?><option value="">Add a raw material first</option><?php endif; ?></select>
          <noscript><button class="btn-soft mt-2" type="submit" name="action" value="load">Load</button></noscript>
        </div>
        <div class="col-3"><label class="form-label">HEAT NUMBER</label><input class="form-control" name="inspHeatNo" placeholder="Heat / batch no." value="<?= h($sticky !== null ? post('inspHeatNo') : '') ?>"></div>
        <div class="col-3"><label class="form-label">DATE</label><input type="date" class="form-control" name="inspDate" value="<?= h($sticky !== null ? post('inspDate') : today()) ?>"></div>
        <div class="col-3"><label class="form-label">INSPECTOR</label><input class="form-control" name="inspInspector" placeholder="Inspector name" value="<?= h($sticky !== null ? post('inspInspector') : '') ?>"></div>
      </div>
    </div>
    <div id="inspParamsWrap">
    <?php if ($params): ?>
    <div class="card-pp card-flush">
      <table class="pp-table" style="table-layout:fixed">
        <thead><tr><th style="width:22%">Parameter</th><th style="width:28%">Specified / Standard</th><th style="width:28%">Actual Value</th><th style="width:22%">Result</th></tr></thead>
        <tbody>
        <?php foreach ($params as $i => $p): $sv = $sticky[$i] ?? ['spec' => '', 'actual' => '', 'result' => '']; ?>
          <tr>
            <td><?= h($p) ?></td>
            <td><input class="form-control form-control-sm" name="inspSpec_<?= $i ?>" placeholder="Standard / tolerance" value="<?= h($sv['spec']) ?>"></td>
            <td><input class="form-control form-control-sm" name="inspActual_<?= $i ?>" placeholder="Measured value" value="<?= h($sv['actual']) ?>"></td>
            <td><select class="form-select form-select-sm" name="inspResult_<?= $i ?>"><option value="" disabled hidden<?= $sv['result'] === '' ? ' selected' : '' ?>>Select</option><option value="Pass"<?= $sv['result'] === 'Pass' ? ' selected' : '' ?>>Pass</option><option value="Fail"<?= $sv['result'] === 'Fail' ? ' selected' : '' ?>>Fail</option></select></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
    <div class="card-pp"><div class="empty-state"><i class="fa-solid fa-inbox"></i>Add a raw material under Inventory to generate an inspection sheet</div></div>
    <?php endif; ?>
    </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var select = document.getElementById('inspMaterial');
      var wrap = document.getElementById('inspParamsWrap');

      function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }

      function buildParamsHtml(params) {
        if (!params.length) {
          return '<div class="card-pp"><div class="empty-state"><i class="fa-solid fa-inbox"></i>Add a raw material under Inventory to generate an inspection sheet</div></div>';
        }
        var rows = params.map(function (p, i) {
          return '<tr><td>' + esc(p) + '</td>' +
            '<td><input class="form-control form-control-sm" name="inspSpec_' + i + '" placeholder="Standard / tolerance"></td>' +
            '<td><input class="form-control form-control-sm" name="inspActual_' + i + '" placeholder="Measured value"></td>' +
            '<td><select class="form-select form-select-sm" name="inspResult_' + i + '"><option value="" disabled hidden selected>Select</option><option value="Pass">Pass</option><option value="Fail">Fail</option></select></td></tr>';
        }).join('');
        return '<div class="card-pp card-flush"><table class="pp-table" style="table-layout:fixed">' +
          '<thead><tr><th style="width:22%">Parameter</th><th style="width:28%">Specified / Standard</th><th style="width:28%">Actual Value</th><th style="width:22%">Result</th></tr></thead>' +
          '<tbody>' + rows + '</tbody></table></div>';
      }

      if (select) {
        select.addEventListener('change', function () {
          var materialId = select.value;
          if (!materialId) { wrap.innerHTML = buildParamsHtml([]); return; }
          fetch(BASE + '/api/reports.php?type=inspectionparams&materialId=' + encodeURIComponent(materialId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) { wrap.innerHTML = buildParamsHtml(data.params || []); })
            .catch(function () { wrap.innerHTML = '<div class="card-pp"><div class="empty-state">Could not load checklist parameters.</div></div>'; });
        });
      }
    })();
    </script>
<?php layout_end();
