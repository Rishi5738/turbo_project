<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();

// ---- printable salary slip (?export=slip&id=) and CSV/PDF list exports stay server-rendered ----
if (get('export') === 'slip') {
    $s = db_find('salarySlips', get('id'));
    $e = $s ? hrms_emp_any($s['empId'] ?? null) : null;
    if (!$s || !$e || ($s['companyId'] ?? '') !== $co['id']) { flash_error('Salary slip not found.'); redirect(url('salary')); }
    $sh = hrms_shift($e['shiftId'] ?? null);
    $row = fn($l, $v, $style = '') => '<tr><td>' . h($l) . '</td><td class="mono" style="text-align:right;' . $style . '">' . h($v) . '</td></tr>';
    $body = '<div class="row g-2 mb-3" style="font-size:12.8px">'
        . '<div class="col-6"><b>Employee:</b> ' . h($e['name'] ?? '') . '</div>'
        . '<div class="col-6"><b>Emp ID:</b> ' . h($e['id']) . '</div>'
        . '<div class="col-6"><b>Designation:</b> ' . h($e['designation'] ?? '') . '</div>'
        . '<div class="col-6"><b>Department:</b> ' . h($e['dept'] ?? '') . '</div>'
        . '<div class="col-6"><b>Shift:</b> ' . ($sh ? h($sh['name']) : '-') . '</div>'
        . '<div class="col-6"><b>Salary Month:</b> ' . h($s['month'] ?? '') . '</div>'
        . '<div class="col-6"><b>Bank A/C:</b> <span class="mono">' . h(($e['bankAccountNo'] ?? '') ?: '-') . '</span></div>'
        . '<div class="col-6"><b>Generated:</b> ' . h(fmt_date($s['generatedDate'] ?? '')) . '</div></div>'
        . '<table class="pp-table"><thead><tr><th>Description</th><th style="text-align:right">Amount</th></tr></thead><tbody>'
        . $row('Present / Absent Days', ($s['presentDays'] ?? '-') . ' / ' . ($s['absentDays'] ?? '-'))
        . $row('OT Hours', ($s['otHours'] ?? 0) . ' hrs')
        . $row('Basic Salary (pro-rated)', inr($s['basic'] ?? 0))
        . $row('Overtime (OT) Amount', inr($s['otAmount'] ?? 0), 'color:var(--pp-amber)')
        . $row('Deductions', '-' . inr($s['deductions'] ?? 0), 'color:var(--pp-red)')
        . $row('Advance Deducted', '-' . inr($s['advanceDeducted'] ?? 0), 'color:var(--pp-red)')
        . '<tr><td><b>Net Pay</b></td><td class="mono" style="text-align:right;font-weight:800">' . h(inr($s['netPay'] ?? 0)) . '</td></tr>'
        . '</tbody></table>'
        . '<div class="mt-3" style="font-size:12px">Status: <span class="badge-pp badge-green">' . h(strtoupper($s['status'] ?? 'paid')) . '</span></div>';
    print_document('Salary Slip — ' . ($s['month'] ?? ''), [], [], $body, company($s['companyId']) ?: $co);
}

if (get('export') === 'csv') {
    $all = db_scoped('salarySlips');
    $rows = [];
    foreach ($all as $s) {
        $e = hrms_emp_any($s['empId'] ?? null); if (!$e) continue;
        $rows[] = [
            $s['id'] ?? '',
            $e['id'],
            $e['name'],
            $e['dept'] ?? '',
            $e['designation'] ?? '',
            $s['month'] ?? '',
            $s['presentDays'] ?? 0,
            $s['absentDays'] ?? 0,
            $s['basic'] ?? 0,
            $s['otHours'] ?? 0,
            $s['otAmount'] ?? 0,
            $s['deductions'] ?? 0,
            $s['advanceDeducted'] ?? 0,
            $s['netPay'] ?? 0,
            fmt_date($s['paymentDate'] ?? ''),
            $e['bankName'] ?? '',
            $e['bankAccountNo'] ?? '',
            $s['status'] ?? 'paid'
        ];
    }
    csv_download($co['code'] . '_SalarySlips.csv', [
        'Slip No.', 'Emp ID', 'Employee Name', 'Department', 'Designation',
        'Month', 'Present Days', 'Absent Days', 'Basic Salary (₹, pro-rated)', 'OT Hours', 'OT Amount (₹)',
        'Deductions (₹)', 'Advance Deducted (₹)', 'Net Pay (₹)', 'Payment Date', 'Bank Name',
        'Account Number', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $all = db_scoped('salarySlips');
    $rows = [];
    foreach ($all as $i => $s) {
        $e = hrms_emp_any($s['empId'] ?? null); if (!$e) continue;
        $rows[] = [$i + 1, h($e['name'] ?? '-'), h($s['month'] ?? '-'), h(inr($s['basic'] ?? 0)),
            '<span style="color:#ca8a04">' . h(inr($s['otAmount'] ?? 0)) . '</span>',
            '<span style="color:#dc2626">-' . h(inr($s['deductions'] ?? 0)) . '</span>',
            '<b>' . h(inr($s['netPay'] ?? 0)) . '</b>',
            h(strtoupper($s['status'] ?? 'paid'))];
    }
    print_document('Salary Slips List', ['#', 'Employee', 'Month', 'Basic', 'OT Amount', 'Deductions', 'Net Pay', 'Status'], $rows);
}

layout_start('salary');
?>
    <div class="page-head">
      <div><h3>Salary Slips</h3><div class="desc"><?= h($co['name']) ?> &middot; auto-generated from attendance &amp; OT</div></div>
      <div class="page-head-right">
        <?= hrms_export_buttons('btnExportSalary') ?>
        <a class="btn btn-pp" id="btnGenSalary" href="<?= h(url('salaryform')) ?>" style="text-decoration:none"><i class="fa-solid fa-file-invoice-dollar me-1"></i>Generate Salary Slip</a>
      </div>
    </div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>Employee</th><th>Month</th><th>Present/Absent</th><th style="text-align:right">Basic</th><th style="text-align:right">OT Amount</th><th style="text-align:right">Deductions</th><th style="text-align:right">Advance</th><th style="text-align:right">Net Pay</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody id="salaryTbody"><tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading salary slips&hellip;</div></td></tr></tbody>
    </table>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('salaryTbody');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function inr(v) {
    var n = Number(v) || 0;
    return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 });
  }

  function load() {
    fetch(BASE + '/api/salary.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { render(data.salarySlips || []); })
      .catch(function () {
        tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state">Could not load salary slips.</div></td></tr>';
      });
  }

  function render(list) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No salary slips generated</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (s, i) {
      var viewUrl = BASE + '/pages/salarydetail.php?id=' + encodeURIComponent(s.id);
      var editUrl = BASE + '/pages/salaryform.php?id=' + encodeURIComponent(s.id);
      var printUrl = BASE + '/pages/salary.php?export=slip&id=' + encodeURIComponent(s.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(s.empName || '') + '</td><td>' + esc(s.month || '') + '</td>' +
        '<td class="mono">' + esc(s.presentDays != null ? s.presentDays : '-') + ' / ' + esc(s.absentDays != null ? s.absentDays : '-') + '</td>' +
        '<td class="mono" style="text-align:right">' + esc(inr(s.basic)) + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-amber)">' + esc(inr(s.otAmount)) + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-red)">-' + esc(inr(s.deductions)) + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-red)">-' + esc(inr(s.advanceDeducted)) + '</td>' +
        '<td class="mono" style="text-align:right;font-weight:800">' + esc(inr(s.netPay)) + '</td>' +
        '<td><span class="badge-pp badge-green">' + esc(String(s.status || 'paid').toUpperCase()) + '</span></td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(viewUrl) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(printUrl) + '"><i class="fa-solid fa-print"></i>Print Slip</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger sal-del" data-id="' + esc(s.id) + '" data-name="' + esc((s.empName || '') + ' — ' + (s.month || '')) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.sal-del');
    if (!btn) return;
    var msg = 'Delete Salary Slip for ' + btn.dataset.name + '? Are you sure? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Salary Slip?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/salary.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) {
          if (res.ok) { load(); }
          else { alert(res.data.error || 'Could not delete salary slip.'); }
        })
        .catch(function () { alert('Could not delete salary slip.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
