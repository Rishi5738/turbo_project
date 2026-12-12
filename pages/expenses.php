<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
$c = current_company();

$all = accounts_sort_date(accounts_expenses(), true);
$total = 0; foreach ($all as $e) $total += (float)($e['amount'] ?? 0);
$nm = function ($id) { $a = accounts_head($id); return $a ? $a['name'] : ''; };

$export = get('export');
if ($export === 'csv') {
    $rows = [];
    foreach ($all as $e) {
        $rows[] = [
            $e['id'] ?? '',
            fmt_date($e['date'] ?? ''),
            $nm($e['categoryAccountId'] ?? ''),
            $e['amount'] ?? 0,
            $nm($e['paidFromAccountId'] ?? ''),
            $e['payee'] ?? '',
            $e['referenceNo'] ?? '',
            $e['narration'] ?? ''
        ];
    }
    csv_download($c['code'] . '_Expenses.csv', [
        'Expense Ref ID', 'Date', 'Category', 'Amount (₹)', 'Paid From',
        'Payee / Paid To', 'Reference / Bill No.', 'Narration / Description'
    ], $rows);
}
if ($export === 'print') {
    $rows = [];
    foreach ($all as $i => $e) $rows[] = [$i + 1, h(fmt_date($e['date'] ?? '')), h($nm($e['categoryAccountId'] ?? '') ?: '-'), '<span style="color:#dc2626">' . h(inr($e['amount'] ?? 0)) . '</span>', h($nm($e['paidFromAccountId'] ?? '') ?: '-'), h(($e['narration'] ?? '') ?: '-')];
    print_document('Expenses List', ['#', 'Date', 'Category', 'Amount', 'Paid From', 'Narration'], $rows,
        '<div style="text-align:right;font-weight:700;margin-top:8px">Total: ' . h(inr($total)) . '</div>');
}

if (get('action') === 'view') {
    $e = db_find('expenses', get('id'));
    if (!$e || ($e['companyId'] ?? '') !== $c['id']) { flash_error('Expense not found'); redirect(url('expenses')); }
    layout_start('expenses');
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('expenses')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Expense</h3><div class="desc"><?= h($c['name']) ?></div></div>
      </div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('expenseform', ['id' => $e['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a></div>
    </div>
    <div class="card-pp">
      <div class="row g-3" style="font-size:13px">
        <div class="col-6"><b>Date:</b> <?= h(fmt_date($e['date'] ?? '')) ?></div>
        <div class="col-6"><b>Amount:</b> <span class="mono" style="color:var(--pp-red);font-weight:700"><?= h(inr($e['amount'] ?? 0)) ?></span></div>
        <div class="col-6"><b>Category:</b> <?= h($nm($e['categoryAccountId'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Paid From:</b> <?= h($nm($e['paidFromAccountId'] ?? '') ?: '-') ?></div>
        <div class="col-12"><b>Narration:</b> <?= h(($e['narration'] ?? '') ?: '-') ?></div>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

layout_start('expenses');
?>
    <div class="page-head">
      <div><h3>Expenses</h3><div class="desc"><?= h($c['name']) ?> &middot; daily expense entries by category</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" target="_blank" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('expenseform')) ?>"><i class="fa-solid fa-plus me-1"></i>Add Expense</a>
      </div>
    </div>
    <div class="kpi-row"><div class="kpi-card red"><div class="lbl">Total Expenses</div><div class="val"><?= h(inr($total)) ?></div><div class="sub" id="expCount"><?= count($all) ?> entries</div></div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th style="width:10%">Date</th><th style="width:14%">Category</th><th style="width:10%;text-align:right">Amount</th><th style="width:13%">Paid From</th><th style="width:41%">Narration</th><th style="width:8%;text-align:right">Actions</th></tr></thead>
      <tbody id="expTbody"><tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading expenses&hellip;</div></td></tr></tbody>
    </table>
    <div id="expPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('expTbody');
  var pager = ppClientPaginate(document.getElementById('expPager'), function (pageItems, start) { render(pageItems, start); });

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function render(list, start) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">No expenses recorded yet</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (e, i) {
      i += start;
      var viewUrl = BASE + '/pages/expenses.php?action=view&id=' + encodeURIComponent(e.id);
      var editUrl = BASE + '/pages/expenseform.php?id=' + encodeURIComponent(e.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(fmtDate(e.date)) + '</td>' +
        '<td>' + esc(e.categoryName || '-') + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-red);font-weight:700">' + esc(inr(e.amount || 0)) + '</td>' +
        '<td>' + esc(e.paidFromName || '-') + '</td>' +
        '<td>' + esc(e.narration || '-') + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(viewUrl) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger exp-del" data-id="' + esc(e.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function load() {
    fetch(BASE + '/api/expenses.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { if (data.expenses) pager.setData(data.expenses); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">Could not load expenses.</div></td></tr>'; });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.exp-del');
    if (!btn) return;
    var msg = 'Are you sure you want to delete this expense? This cannot be undone. The linked journal entries will also be removed.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Expense?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/expenses.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete expense.'); })
        .catch(function () { alert('Could not delete expense.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
