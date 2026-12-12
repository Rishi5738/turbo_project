<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();

// ---- printable salary slip (?export=slip&id=) and CSV/PDF list exports stay server-rendered ----
if (get('export') === 'slip' || get('export') === 'slippreview') {
    $s = db_find('salarySlips', get('id'));
    $e = $s ? hrms_emp_any($s['empId'] ?? null) : null;
    if (!$s || !$e || ($s['companyId'] ?? '') !== $co['id']) { flash_error('Salary slip not found.'); redirect(url('salary')); }
    $sh = hrms_shift($e['shiftId'] ?? null);
    $slipCo = company($s['companyId']) ?: $co;
    if (get('export') === 'slippreview') {
        hrms_salary_slip_print_preview($s, $e, $sh, $slipCo, get('autoprint') !== '0');
    }
    hrms_salary_slip_print($s, $e, $sh, $slipCo);
}

// Bulk: several selected slips, each on its own A4 page, built strictly one row at a time (one
// slip's own $s/$e/$sh/$co) so no employee's figures ever land on another's page.
if (get('export') === 'slipsmulti' || get('export') === 'slipsmultipreview') {
    $ids = array_values(array_filter(array_map('trim', explode(',', (string)get('ids')))));
    $slips = [];
    foreach ($ids as $sid) {
        $s = db_find('salarySlips', $sid);
        if (!$s || ($s['companyId'] ?? '') !== $co['id']) continue;
        $e = hrms_emp_any($s['empId'] ?? null);
        if (!$e) continue;
        $slips[] = ['s' => $s, 'e' => $e, 'sh' => hrms_shift($e['shiftId'] ?? null), 'co' => company($s['companyId']) ?: $co];
    }
    if (!$slips) { flash_error('No valid salary slips selected.'); redirect(url('salary')); }
    if (get('export') === 'slipsmultipreview') {
        hrms_salary_slips_print_preview($slips, get('autoprint') !== '0');
    }
    hrms_salary_slips_print($slips);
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
        <button type="button" class="btn-soft" id="btnPrintSelected" style="display:none" disabled><i class="fa-solid fa-print me-1"></i>Print Selected (<span id="printSelectedCount">0</span>)</button>
        <?= hrms_export_buttons('btnExportSalary') ?>
        <a class="btn btn-pp" id="btnGenSalary" href="<?= h(url('salaryform')) ?>" style="text-decoration:none"><i class="fa-solid fa-file-invoice-dollar me-1"></i>Generate Salary Slip</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="salarySearch" class="list-search-box" placeholder="Search by employee or month…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Status</label>
        <select class="form-select form-select-sm" id="salaryStatusFilter">
          <option value="">All Status</option>
          <option value="paid">Paid</option>
          <option value="pending">Pending</option>
        </select>
      </div>
    </div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:3%"><input type="checkbox" id="salarySelectAll"></th><th style="width:4%">S.No</th><th>Employee</th><th>Month</th><th>Present/Absent</th><th style="text-align:right">Basic</th><th style="text-align:right">OT Amount</th><th style="text-align:right">Deductions</th><th style="text-align:right">Advance</th><th style="text-align:right">Net Pay</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody id="salaryTbody"><tr><td colspan="12"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading salary slips&hellip;</div></td></tr></tbody>
    </table>
    <div id="salaryPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('salaryTbody');
  var pager = ppClientPaginate(document.getElementById('salaryPager'), function (pageItems, start) { render(pageItems, start); });
  var searchEl = document.getElementById('salarySearch');
  var statusEl = document.getElementById('salaryStatusFilter');
  var allSlips = [];
  var selectedIds = {};
  var selectAllEl = document.getElementById('salarySelectAll');
  var printSelectedBtn = document.getElementById('btnPrintSelected');
  var printSelectedCountEl = document.getElementById('printSelectedCount');

  function updatePrintSelectedUI() {
    var count = Object.keys(selectedIds).length;
    printSelectedCountEl.textContent = count;
    printSelectedBtn.style.display = count > 0 ? '' : 'none';
    printSelectedBtn.disabled = count === 0;
  }

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function inr(v) {
    var n = Number(v) || 0;
    return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 });
  }

  function applyFilters() {
    var q = (searchEl.value || '').trim().toLowerCase();
    var status = statusEl.value || '';
    var filtered = allSlips.filter(function (s) {
      if (status && (s.status || 'paid') !== status) return false;
      if (!q) return true;
      var hay = ((s.empName || '') + ' ' + (s.month || '')).toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    pager.setData(filtered);
  }

  searchEl.addEventListener('input', applyFilters);
  statusEl.addEventListener('change', applyFilters);

  function load() {
    fetch(BASE + '/api/salary.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allSlips = data.salarySlips || []; applyFilters(); })
      .catch(function () {
        tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state">Could not load salary slips.</div></td></tr>';
      });
  }

  function render(list, start) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="12"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No salary slips generated</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (s, i) {
      i += start;
      var viewUrl = BASE + '/pages/salarydetail.php?id=' + encodeURIComponent(s.id);
      var editUrl = BASE + '/pages/salaryform.php?id=' + encodeURIComponent(s.id);
      var printUrl = BASE + '/pages/salary.php?export=slippreview&id=' + encodeURIComponent(s.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td><input type="checkbox" class="sal-pick" data-id="' + esc(s.id) + '"' + (selectedIds[s.id] ? ' checked' : '') + '></td>' +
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
            '<li><a class="dropdown-item" href="' + esc(printUrl) + '" target="_blank"><i class="fa-solid fa-print"></i>Print Slip</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger sal-del" data-id="' + esc(s.id) + '" data-name="' + esc((s.empName || '') + ' — ' + (s.month || '')) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
    var visibleIds = list.map(function (s) { return s.id; });
    selectAllEl.checked = visibleIds.length > 0 && visibleIds.every(function (id) { return selectedIds[id]; });
  }

  tbody.addEventListener('change', function (e) {
    var box = e.target.closest('.sal-pick');
    if (!box) return;
    if (box.checked) selectedIds[box.dataset.id] = true; else delete selectedIds[box.dataset.id];
    updatePrintSelectedUI();
  });

  selectAllEl.addEventListener('change', function () {
    tbody.querySelectorAll('.sal-pick').forEach(function (box) {
      box.checked = selectAllEl.checked;
      if (selectAllEl.checked) selectedIds[box.dataset.id] = true; else delete selectedIds[box.dataset.id];
    });
    updatePrintSelectedUI();
  });

  printSelectedBtn.addEventListener('click', function () {
    var ids = Object.keys(selectedIds);
    if (!ids.length) return;
    var url = BASE + '/pages/salary.php?export=slipsmultipreview&ids=' + encodeURIComponent(ids.join(','));
    window.open(url, '_blank');
  });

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
