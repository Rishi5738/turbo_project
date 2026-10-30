<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$id = purchasing_id('componentEditId');
$c = $id !== '' ? purchasing_require('components', $id, 'components', 'Component') : null;
$custs = db_scoped('customers');
$tools = db_scoped('tools');
$toolById = [];
foreach ($tools as $t) $toolById[$t['id']] = $t;

if (is_post()) {
    csrf_verify();
    $name = post('cmpName');
    $num = fn($k) => post($k) === '' ? null : post_num($k);
    // Tools Required: parallel cmpToolId[]/cmpToolQty[] rows (mirrors the vendor material-supply-list
    // pattern) - what each piece of this component consumes at Dispatch, deducted from Tools stock.
    $rawToolIds = (array)($_POST['cmpToolId'] ?? []);
    $rawToolQtys = (array)($_POST['cmpToolQty'] ?? []);
    $toolsRequired = [];
    foreach ($rawToolIds as $i => $tid) {
        $tid = trim((string)$tid);
        if ($tid === '' || !isset($toolById[$tid])) continue;
        $qty = isset($rawToolQtys[$i]) ? (float)$rawToolQtys[$i] : 0.0;
        if ($qty <= 0) continue;
        $toolsRequired[] = ['toolId' => $tid, 'qtyPerPiece' => $qty];
    }
    $data = [
        'name' => $name,
        'customerId' => post('cmpCustomer'),
        'drawingNo' => post('cmpDrawing'),
        'material' => post('cmpMaterial'),
        'diameter' => $num('cmpDiameter'),
        'length' => $num('cmpLength'),
        'weight' => $num('cmpWeight'),
        'tolerance' => post('cmpTolerance'),
        'remarks' => trim((string)($_POST['cmpRemarks'] ?? '')),
        'toolsRequired' => $toolsRequired,
    ];
    // components.customerId is NOT NULL + FK in the DB schema, so a customer is mandatory
    if ($name === '') $err = 'Component name is required';
    elseif ($data['customerId'] === '') $err = 'Please select a customer for this component (each component must belong to a customer)';
    elseif (!purchasing_company_customer($data['customerId'])) $err = 'The selected customer was not found in this company. Please choose another customer';
    else $err = purchasing_first_error([
        purchasing_len_error($name, 'Component name', 150),
        purchasing_len_error($data['drawingNo'], 'Drawing no.', 100),
        purchasing_len_error($data['material'], 'Material', 150),
        purchasing_len_error($data['tolerance'], 'Tolerance', 50),
        purchasing_len_error($data['remarks'], 'Remarks', 5000),
        purchasing_num_error(post('cmpDiameter'), 'Diameter', 0, 99999999, false),
        purchasing_num_error(post('cmpLength'), 'Length', 0, 99999999, false),
        purchasing_num_error(post('cmpWeight'), 'Weight', 0, 99999999, false),
    ]);
    if ($err !== null) {
        flash_error($err);
        $c = array_merge($c ?? [], $data);
    } else {
        if ($c) {
            db_save('components', array_merge($c, $data));
            flash_success('Component updated');
        } else {
            db_save('components', array_merge(['id' => uid('CMP'), 'companyId' => $co['id']], $data));
            flash_success('Component added');
        }
        redirect(url('components'));
    }
}

layout_start('components');
$f = fn($k) => h(isset($c[$k]) ? purchasing_num($c[$k]) : '');
?>
    <div class="page-head"><div><h3><?= $id !== '' ? 'Edit Component' : 'New Component' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <div class="row g-3">
        <div class="col-6"><label class="form-label">COMPONENT / PART NAME *</label><input class="form-control" name="cmpName" value="<?= $f('name') ?>" placeholder="e.g. Flange Forging FL40"></div>
        <div class="col-6"><label class="form-label">CUSTOMER *</label>
          <select class="form-select" name="cmpCustomer"><option value="">Select customer...</option>
            <?php foreach ($custs as $cu): ?><option value="<?= h($cu['id']) ?>" <?= ($c['customerId'] ?? '') === $cu['id'] ? 'selected' : '' ?>><?= h($cu['name'] ?? '') ?></option><?php endforeach; ?>
          </select>
          <?php if (!$custs): ?><div style="font-size:11.5px;color:var(--pp-red);margin-top:4px">No customers yet &mdash; <a href="<?= h(url('customerform')) ?>">add a customer</a> first.</div><?php endif; ?>
        </div>
        <div class="col-6"><label class="form-label">DRAWING NO.</label><input class="form-control" name="cmpDrawing" value="<?= $f('drawingNo') ?>" placeholder="e.g. FL40-REV3"></div>
        <div class="col-6"><label class="form-label">MATERIAL</label><input class="form-control" name="cmpMaterial" value="<?= $f('material') ?>" placeholder="e.g. Steel Round Bar 40mm"></div>
        <div class="col-3"><label class="form-label">DIAMETER (mm)</label><input type="number" step="0.01" class="form-control" name="cmpDiameter" value="<?= $f('diameter') ?>"></div>
        <div class="col-3"><label class="form-label">LENGTH (mm)</label><input type="number" step="0.01" class="form-control" name="cmpLength" value="<?= $f('length') ?>"></div>
        <div class="col-3"><label class="form-label">WEIGHT (Kg)</label><input type="number" step="0.01" class="form-control" name="cmpWeight" value="<?= $f('weight') ?>"></div>
        <div class="col-3"><label class="form-label">TOLERANCE</label><input class="form-control" name="cmpTolerance" value="<?= $f('tolerance') ?>" placeholder="e.g. ±0.05mm"></div>
        <div class="col-12"><label class="form-label">SPECIFICATION / REMARKS</label><textarea class="form-control" name="cmpRemarks" rows="2" placeholder="Any additional specification notes"><?= $f('remarks') ?></textarea></div>
      </div>
      <div class="mt-4">
        <label class="form-label">TOOLS REQUIRED (per piece)</label>
        <?php if (!$tools): ?><div style="font-size:11.5px;color:var(--pp-stone-500);margin-bottom:4px">No tools in Tools inventory yet &mdash; <a href="<?= h(url('toolform')) ?>">add one first</a> to consume stock automatically on Dispatch.</div><?php endif; ?>
        <div class="table-responsive">
          <table class="pp-table" id="cmpToolsTable">
            <thead><tr>
              <th style="min-width:200px">Tool</th>
              <th style="width:150px">Qty per piece</th>
              <th style="width:36px"></th>
            </tr></thead>
            <tbody id="cmpToolsBody">
              <?php $toolRows = ($c['toolsRequired'] ?? []) ?: [['toolId' => '', 'qtyPerPiece' => '']]; foreach ($toolRows as $tr): $rtid = (string)($tr['toolId'] ?? ''); ?>
              <tr class="cmp-tool-row">
                <td>
                  <select class="form-select" name="cmpToolId[]">
                    <option value="" <?= $rtid === '' ? 'selected' : '' ?>>Select tool...</option>
                    <?php foreach ($tools as $t): ?><option value="<?= h($t['id']) ?>" <?= $rtid === (string)$t['id'] ? 'selected' : '' ?>><?= h($t['name'] ?? '') ?></option><?php endforeach; ?>
                  </select>
                </td>
                <td><input type="number" step="0.001" min="0" class="form-control" name="cmpToolQty[]" value="<?= h(($tr['qtyPerPiece'] ?? '') !== '' ? $tr['qtyPerPiece'] : '') ?>" placeholder="0.000"></td>
                <td style="text-align:center"><button type="button" class="icon-btn cmp-tool-remove" title="Remove item"><i class="fa-solid fa-xmark"></i></button></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <button type="button" class="btn-soft" id="cmpAddToolBtn" style="margin-top:4px"><i class="fa-solid fa-plus me-1"></i>Add Tool</button>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Component</button>
        <a class="btn-soft" href="<?= h(url('components')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
      var cmpToolsBody = document.getElementById('cmpToolsBody');
      var cmpAddToolBtn = document.getElementById('cmpAddToolBtn');
      var cmpToolOptionsHtml = <?= json_encode('<option value="">Select tool...</option>' . implode('', array_map(fn($t) => '<option value="' . h($t['id']) . '">' . h($t['name'] ?? '') . '</option>', $tools)), JSON_UNESCAPED_UNICODE) ?>;
      function cmpAddToolRow() {
        var tr = document.createElement('tr');
        tr.className = 'cmp-tool-row';
        tr.innerHTML =
          '<td><select class="form-select" name="cmpToolId[]">' + cmpToolOptionsHtml + '</select></td>' +
          '<td><input type="number" step="0.001" min="0" class="form-control" name="cmpToolQty[]" placeholder="0.000"></td>' +
          '<td style="text-align:center"><button type="button" class="icon-btn cmp-tool-remove" title="Remove item"><i class="fa-solid fa-xmark"></i></button></td>';
        cmpToolsBody.appendChild(tr);
      }
      if (cmpAddToolBtn) cmpAddToolBtn.addEventListener('click', cmpAddToolRow);
      if (cmpToolsBody) cmpToolsBody.addEventListener('click', function (e) {
        var btn = e.target.closest('.cmp-tool-remove');
        if (!btn) return;
        var rows = cmpToolsBody.querySelectorAll('tr.cmp-tool-row');
        if (rows.length <= 1) {
          var tr = btn.closest('tr');
          tr.querySelector('select').value = '';
          tr.querySelector('input').value = '';
        } else {
          btn.closest('tr').remove();
        }
      });
    </script>
<?php layout_end();
