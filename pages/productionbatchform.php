<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('plasticprod');

$co = current_company();
if (($co['type'] ?? '') !== 'plastic') {
    flash_error('Production batches are only available for plastic companies');
    redirect(url('dashboard'));
}
$sos = db_scoped('saleOrders');
$soLineOptions = [];
foreach ($sos as $s) foreach (sales_line_items($s) as $i => $l) $soLineOptions[] = ['so' => $s, 'lineIndex' => $i, 'line' => $l];

if (is_post()) {
    csrf_verify();
    $src = production_resolve_job_source((string)post('pbSO'), $sos, []);
    $so = ($src && $src['type'] === 'so') ? $src['row'] : null;
    $line = $so ? $src['line'] : null;
    $errs = [];
    if (!$so) $errs[] = 'Please create a sale order first';
    $errs = array_merge($errs, production_check_numbers(['pbBom' => ['BOM (Kg per Pc)', false]]));
    if (!$errs && post('pbBom') !== '' && post_num('pbBom') <= 0) $errs[] = 'BOM (Kg per Pc) must be greater than zero';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
    } else {
        $id = db_tx(function () use ($co, $so, $src, $line) {
            $n = 4000 + count(db_all('plasticBatches')) + 1;
            while (db_find('plasticBatches', 'PB-' . $co['code'] . '-' . $n)) $n++;
            $id = 'PB-' . $co['code'] . '-' . $n;
            db_save('plasticBatches', ['id' => $id, 'companyId' => $co['id'], 'soId' => $so['id'], 'soLineIndex' => $src['lineIndex'], 'item' => $line['item'] ?? '',
                'bomKgPerPc' => post_num('pbBom') ?: 1, 'targetQty' => $line['qty'] ?? 0, 'createdDate' => today(), 'status' => 'in-progress', 'entries' => [], 'finishingEntries' => []]);
            return $id;
        });
        flash_success('Production Batch ' . $id . ' created');
        redirect(url('plasticprod'));
    }
}

$sel = is_post() ? post('pbSO') : (get('soId') ?: get('pbSO'));
layout_start('plasticprod');
?>
    <div class="page-head"><div><h3>New Production Batch</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">SALE ORDER</label><select class="form-select" name="pbSO">
          <?php foreach ($soLineOptions as $o): $v = $o['so']['id'] . '|' . $o['lineIndex']; ?><option value="<?= h($v) ?>"<?= $sel === $v ? ' selected' : '' ?>><?= h($o['so']['id']) ?><?= count(sales_line_items($o['so'])) > 1 ? ' (Line ' . ($o['lineIndex'] + 1) . ')' : '' ?> — <?= h($o['line']['item'] ?? '') ?> (<?= h($o['line']['qty'] ?? 0) ?> pcs)</option><?php endforeach; ?><?php if (!$soLineOptions): ?><option value="">Create a sale order first</option><?php endif; ?>
        </select></div>
        <div class="col-6"><label class="form-label">BOM (Kg per Pc)</label><input type="number" step="any" class="form-control" name="pbBom" value="<?= h(is_post() ? post('pbBom') : '2.0') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Create Batch</button>
        <a class="btn-soft" href="<?= h(url('plasticprod')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
<?php layout_end();
