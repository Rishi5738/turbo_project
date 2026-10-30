<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('jobcards');

$co = current_company();
if (($co['type'] ?? '') !== 'forging') {
    flash_error('Job cards are only available for forging companies');
    redirect(url('dashboard'));
}
$allSos = db_scoped('saleOrders');
$usedSources = production_used_job_sources();

// One dropdown option per Sale Order: picking it creates every job card the order still needs in one
// step (production_create_jobcards_for_so_order()) - a job card for each of its own "company"-type
// lines, and, for any line already supplied via a Customer-sourced Material Supply entry, one job card
// per that entry's own material line instead (tagged with the entry's id, e.g. "(MS-xxxx)").
$soOptions = [];
foreach ($allSos as $s) {
    if (!production_so_has_unused_jobcard_lines($s, $usedSources)) continue;
    $msIds = array_values(array_unique(array_map(fn($m) => $m['id'], production_ms_by_so_line($s['id']))));
    $soOptions[] = ['so' => $s, 'msIds' => $msIds];
}

if (is_post()) {
    csrf_verify();
    $soId = trim((string)post('jcSO'));
    $so = null;
    foreach ($allSos as $s) if ($s['id'] === $soId) { $so = $s; break; }
    if (!$so) {
        flash_error('Please select a sale order');
    } else {
        try {
            $assignedTo = trim((string)post('assignedTo'));
            $ids = db_tx(fn() => production_create_jobcards_for_so_order($co, $so, $assignedTo));
            flash_success(count($ids) > 1 ? 'Job Cards ' . implode(', ', $ids) . ' created' : 'Job Card ' . $ids[0] . ' created');
            redirect(url('jobcards'));
        } catch (RuntimeException $ex) {
            flash_error($ex->getMessage());
        }
    }
}

$sel = is_post() ? post('jcSO') : (get('soId') ?: get('jcSO'));
layout_start('jobcards');
?>
    <div class="page-head"><div><h3>New Job Card</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" id="jobCardForm" class="card-pp">
      <?= csrf_field() ?>
      <div id="jcFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-12">
          <label class="form-label">SALE ORDER *</label>
          <select class="form-select" name="jcSO" data-highlight="&middot;" data-searchable="1" data-search-placeholder="Type to search sale order…">
            <?php foreach ($soOptions as $o): ?>
              <option value="<?= h($o['so']['id']) ?>"<?= $sel === $o['so']['id'] ? ' selected' : '' ?>><?= h($o['so']['id']) ?> &middot; <?= h(production_customer_name($o['so']) ?: '-') ?><?= $o['msIds'] ? ' (' . h(implode(', ', $o['msIds'])) . ')' : '' ?></option>
            <?php endforeach; ?>
            <?php if (!$soOptions): ?><option value=""><?= $allSos ? 'All sale orders already have job cards for every line' : 'Create a sale order first' ?></option><?php endif; ?>
          </select>
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:6px">Creates a job card for every line of this order that doesn't have one yet - all at once.</div>
        </div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Create Job Card</button>
        <a class="btn-soft" href="<?= h(url('jobcards')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var form = document.getElementById('jobCardForm');
  var errBox = document.getElementById('jcFormError');

  function showError(msg) {
    errBox.textContent = msg;
    errBox.style.display = '';
    errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    errBox.style.display = 'none';
    var fd = new FormData(form);
    var payload = {};
    fd.forEach(function (v, k) { payload[k] = v; });

    fetch(BASE + '/api/jobcards.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
      body: JSON.stringify(payload)
    })
      .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
      .then(function (res) {
        if (res.ok) {
          window.location.href = '<?= url('jobcards') ?>';
        } else {
          showError(res.data.error || 'Could not create job card.');
        }
      })
      .catch(function () { showError('Could not create job card. Please check your connection and try again.'); });
  });
})();
</script>
<?php layout_end();
