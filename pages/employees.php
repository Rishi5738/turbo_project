<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();

// ---- POST actions ----
if (is_post()) {
    csrf_verify();
    $action = post('action');
    $emp = hrms_emp(post('id'));
    if ($action === 'delete_confirmed') {
        if ($emp) {
            $dep = hrms_dependents($emp['id']);
            if ($dep['outstanding'] > 0) {
                flash_error('Cannot delete ' . ($emp['name'] ?? $emp['id']) . ': salary advance of ' . inr($dep['outstanding']) . ' is still outstanding. Record the repayment first.');
                redirect(url('employees'));
            }
            db_tx(function () use ($emp, $dep) {
                foreach ($dep['attendance'] as $r) db_delete('attendance', $r['id']);
                foreach ($dep['salarySlips'] as $r) db_delete('salarySlips', $r['id']);
                foreach ($dep['advances'] as $r) db_delete('advances', $r['id']);
                db_delete('employees', $emp['id']);
            });
            flash_success('Employee deleted');
        } else {
            flash_error('Employee not found.');
        }
        redirect(url('employees'));
    }
    if ($action === 'add_attachments') {
        if (!$emp) { flash_error('Employee not found.'); redirect(url('employees')); }
        [$files, $err] = hrms_read_attachments('attachments');
        if ($err) {
            flash_error($err);
        } elseif ($files) {
            $emp['attachments'] = array_merge($emp['attachments'] ?? [], $files);
            db_save('employees', $emp);
            flash_success('Attachment(s) added');
        }
        redirect(url('employees', ['action' => 'view', 'id' => $emp['id']]));
    }
    redirect(url('employees'));
}

$list = db_scoped('employees');

// ---- exports ----
if (get('export') === 'csv') {
    $rows = [];
    foreach ($list as $e) {
        $sh = hrms_shift($e['shiftId'] ?? null);
        $rows[] = [
            $e['id'],
            $e['name'] ?? '',
            $e['phone'] ?? '',
            $e['dept'] ?? '',
            $e['designation'] ?? '',
            $sh ? $sh['name'] : '',
            fmt_date($e['doj'] ?? ''),
            $e['salary'] ?? 0,
            $e['bioId'] ?? '',
            $e['bankName'] ?? '',
            $e['bankBranch'] ?? '',
            $e['bankAccountNo'] ?? '',
            $e['bankIfsc'] ?? '',
            $e['bankAccountHolder'] ?? '',
            $e['status'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Employees.csv', [
        'Emp ID', 'Name', 'Phone', 'Department', 'Designation', 'Shift', 'Date of Joining',
        'Monthly Salary (₹)', 'Biometric User ID', 'Bank Name', 'Branch',
        'Account Number', 'IFSC Code', 'Account Holder', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($list as $i => $e) {
        $sh = hrms_shift($e['shiftId'] ?? null);
        $rows[] = [h($i + 1), h($e['id']), h($e['name'] ?? '-'), h($e['dept'] ?? '-'), h($e['designation'] ?? '-'), h($sh ? $sh['name'] : '-'), h(fmt_date($e['doj'] ?? '')), h(inr($e['salary'] ?? 0)), h(strtoupper(($e['status'] ?? '') ?: 'active'))];
    }
    print_document('Employees List', ['#', 'Emp ID', 'Name', 'Department', 'Designation', 'Shift', 'DOJ', 'Salary', 'Status'], $rows);
}

// ---- employee detail (was a modal) ----
if (get('action') === 'view') {
    $e = hrms_emp(get('id'));
    if (!$e) { flash_error('Employee not found.'); redirect(url('employees')); }
    $sh = hrms_shift($e['shiftId'] ?? null);
    $atts = $e['attachments'] ?? [];
    layout_start('employees');
    ?>
    <div class="page-head">
      <div><h3>Employee — <?= h($e['name'] ?? $e['id']) ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
      <div class="page-head-right">
        <a class="btn btn-pp" href="<?= h(url('empform', ['id' => $e['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>
        <a class="btn-soft" href="<?= h(url('employees')) ?>" style="text-decoration:none">Close</a>
      </div>
    </div>
    <div class="card-pp">
    <div class="row g-2 mb-3" style="font-size:12.8px">
      <div class="col-4"><b>Emp ID:</b> <?= h($e['id']) ?></div>
      <div class="col-4"><b>Department:</b> <?= h($e['dept'] ?? '') ?></div>
      <div class="col-4"><b>Designation:</b> <?= h($e['designation'] ?? '') ?></div>
      <div class="col-4"><b>Shift:</b> <?= $sh ? h($sh['name']) : '-' ?></div>
      <div class="col-4"><b>Phone:</b> <?= h(($e['phone'] ?? '') ?: '-') ?></div>
      <div class="col-4"><b>DOJ:</b> <?= h(fmt_date($e['doj'] ?? '')) ?></div>
      <div class="col-4"><b>Salary:</b> <?= h(inr($e['salary'] ?? 0)) ?></div>
      <div class="col-4"><b>Status:</b> <span class="badge-pp badge-green"><?= h(strtoupper($e['status'] ?? 'active')) ?></span></div>
    </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-location-dot"></i> Address Details</h6>
      <div class="row g-2" style="font-size:12.8px">
        <div class="col-12"><b>Address:</b> <?= h(($e['address'] ?? '') ?: '-') ?></div>
        <div class="col-4"><b>City:</b> <?= h(($e['city'] ?? '') ?: '-') ?></div>
        <div class="col-4"><b>State:</b> <?= h(($e['state'] ?? '') ?: '-') ?></div>
        <div class="col-4"><b>Pincode:</b> <span class="mono"><?= h(($e['pincode'] ?? '') ?: '-') ?></span></div>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-building-columns"></i> Bank Details</h6>
      <div class="row g-2" style="font-size:12.8px">
        <div class="col-6"><b>Bank Name:</b> <?= h(($e['bankName'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Branch:</b> <?= h(($e['bankBranch'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Account No.:</b> <span class="mono"><?= h(($e['bankAccountNo'] ?? '') ?: '-') ?></span></div>
        <div class="col-6"><b>IFSC:</b> <span class="mono"><?= h(($e['bankIfsc'] ?? '') ?: '-') ?></span></div>
        <div class="col-12"><b>Account Holder:</b> <?= h(($e['bankAccountHolder'] ?? '') ?: '-') ?></div>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-paperclip"></i> Attachments (<?= count($atts) ?>)</h6>
      <?php if ($atts): foreach ($atts as $f): ?>
        <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
          <div style="font-size:12.5px"><i class="fa-solid fa-file me-2" style="color:var(--pp-stone-400)"></i><?= h($f['name'] ?? '') ?> <span style="color:var(--pp-stone-400)">(<?= h(hrms_file_size_label((int)($f['size'] ?? 0))) ?>) &middot; uploaded <?= h(fmt_date($f['uploadDate'] ?? '')) ?></span></div>
          <a class="btn-soft" href="<?= h($f['dataUrl'] ?? '#') ?>" download="<?= h($f['name'] ?? 'file') ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download</a>
        </div>
      <?php endforeach; else: ?>
        <div class="empty-state"><i class="fa-solid fa-inbox"></i>No attachments uploaded</div>
      <?php endif; ?>
      <form method="post" enctype="multipart/form-data" class="mt-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_attachments">
        <input type="hidden" name="id" value="<?= h($e['id']) ?>">
        <label class="form-label">ADD MORE ATTACHMENTS</label>
        <input type="file" class="form-control" name="attachments[]" multiple>
        <div class="mt-2"><button class="btn btn-pp" type="submit">Upload</button></div>
      </form>
    </div>
    <?php
    layout_end();
    exit;
}

// ---- list ----
layout_start('employees');
?>
    <div class="page-head">
      <div><h3>Employees</h3><div class="desc"><?= h($co['name']) ?> &middot; <span id="empCount"><?= count($list) ?></span> employees</div></div>
      <div class="page-head-right">
        <?= hrms_export_buttons('btnExportEmployees') ?>
        <a class="btn btn-pp" id="btnNewEmp" href="<?= h(url('empform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Employee</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="empSearch" class="list-search-box" placeholder="Search by name, Emp ID, department or designation…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Status</label>
        <select class="form-select form-select-sm" id="empStatusFilter">
          <option value="">All Status</option>
          <option value="active">Active</option>
          <option value="inactive">Inactive</option>
        </select>
      </div>
    </div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>Emp ID</th><th>Name</th><th>Department</th><th>Designation</th><th>Shift</th><th>DOJ</th><th style="text-align:right">Salary</th><th>Files</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody id="empTbody"><tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading employees&hellip;</div></td></tr></tbody>
    </table>
    <div id="empPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('empTbody');
  var countEl = document.getElementById('empCount');
  var pager = ppClientPaginate(document.getElementById('empPager'), function (pageItems, start) { render(pageItems, start); });
  var searchEl = document.getElementById('empSearch');
  var statusEl = document.getElementById('empStatusFilter');
  var allEmps = [];

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(s) {
    if (!s) return '';
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s);
    if (!m) return s;
    return m[3] + '/' + m[2] + '/' + m[1];
  }
  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }

  function applyFilters() {
    var q = (searchEl.value || '').trim().toLowerCase();
    var status = statusEl.value || '';
    var filtered = allEmps.filter(function (e) {
      if (status && (e.status || 'active') !== status) return false;
      if (!q) return true;
      var hay = ((e.name || '') + ' ' + (e.id || '') + ' ' + (e.dept || '') + ' ' + (e.designation || '')).toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    countEl.textContent = filtered.length;
    pager.setData(filtered);
  }

  searchEl.addEventListener('input', applyFilters);
  statusEl.addEventListener('change', applyFilters);

  function load() {
    fetch(BASE + '/api/employees.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        allEmps = data.employees || [];
        applyFilters();
      })
      .catch(function () {
        tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state">Could not load employees.</div></td></tr>';
      });
  }

  function render(list, start) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No employees added</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (e, i) {
      i += start;
      var fileCount = (e.attachments || []).length;
      var viewUrl = BASE + '/pages/employees.php?action=view&id=' + encodeURIComponent(e.id);
      var editUrl = BASE + '/pages/empform.php?id=' + encodeURIComponent(e.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono">' + esc(e.id) + '</td><td>' + esc(e.name || '') + '</td><td>' + esc(e.dept || '') + '</td><td>' + esc(e.designation || '') + '</td>' +
        '<td>' + esc(e.shiftName || '-') + '</td><td>' + esc(fmtDate(e.doj)) + '</td><td class="mono" style="text-align:right">' + esc(inr(e.salary)) + '</td>' +
        '<td>' + (fileCount ? '<span class="badge-pp badge-blue"><i class="fa-solid fa-paperclip me-1"></i>' + fileCount + '</span>' : '<span class="badge-pp badge-stone">0</span>') + '</td>' +
        '<td><span class="badge-pp badge-green">' + esc((e.status || 'active').toUpperCase()) + '</span></td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(viewUrl) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger emp-del" data-id="' + esc(e.id) + '" data-name="' + esc(e.name || e.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.emp-del');
    if (!btn) return;
    var confirmed = window.ppConfirm
      ? window.ppConfirm('Are you sure you want to delete ' + btn.dataset.name + '? This cannot be undone.', { title: 'Delete Employee?', label: 'Delete' })
      : Promise.resolve(confirm('Are you sure you want to delete ' + btn.dataset.name + '? This cannot be undone.'));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/employees.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) {
          if (res.ok) { load(); }
          else { alert(res.data.error || 'Could not delete employee.'); }
        })
        .catch(function () { alert('Could not delete employee.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
