<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();

$co = current_company();

// Shared with notifications.php's "Sale order delivery alerts" sweep (notifications_so_reminder_days())
// so changing it here changes the exact same threshold the bell notification fires on.
if (is_post() && post('action') === 'save_days') {
    csrf_verify();
    $daysRaw = trim((string)post('reminderDays'));
    if (!ctype_digit($daysRaw) || (int)$daysRaw < 1 || (int)$daysRaw > 90) {
        flash_error('Enter a whole number of days from 1 to 90.');
    } else {
        setting_set('soReminderDays', (int)$daysRaw);
        flash_success('Sale Order delivery reminder updated to ' . (int)$daysRaw . ' day(s) before the due date.');
    }
    redirect(url('remindermaster'));
}

$reminderDays = (int)setting_get('soReminderDays', 15);
$today = today();

layout_start('remindermaster');
?>
    <div class="page-head">
      <div><h3>Reminder Master</h3><div class="desc"><?= h($co['name']) ?> &middot; Sale Order delivery reminders</div></div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-bell" style="color:var(--pp-blue)"></i> Sale Order Delivery Reminder
      </h5>
      <form method="post" action="<?= h(url('remindermaster')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_days">
        <div class="row g-3 align-items-end">
          <div class="col-sm-4 col-md-3">
            <label class="form-label" style="font-weight:600;font-size:12px">NOTIFY THIS MANY DAYS BEFORE DELIVERY DUE DATE *</label>
            <input type="number" class="form-control" name="reminderDays" min="1" max="90" value="<?= h($reminderDays) ?>" required>
          </div>
          <div class="col-sm-auto">
            <button class="btn btn-pp" type="submit">Save</button>
          </div>
          <div class="col-md-5 ms-md-auto">
            <div style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;font-size:12px;color:var(--pp-stone-500);line-height:1.6">
              Currently notifying <b style="color:#1C1917"><?= h($reminderDays) ?> day(s)</b> before each Sale Order's Delivery Due Date —
              e.g. a due date of <b style="color:#1C1917"><?= h(fmt_date(add_days($today, $reminderDays))) ?></b> would start notifying today.
            </div>
          </div>
        </div>
        <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:12px">
          When a Sale Order's Delivery Due Date comes within this many days (and once it's created, right after
          the Delivery Due Date is set), a reminder appears in the notification bell and stays until the order
          is marked Completed.
        </div>
      </form>
    </div>

    <div class="card-pp card-flush mt-3">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-truck-fast"></i> Sale Orders Due Within <span id="remDaysLabel"><?= h($reminderDays) ?></span> Day(s)</h6>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th>SO No.</th><th>Customer</th><th>Item</th><th>Delivery Due Date</th><th>Status</th></tr></thead>
        <tbody id="remTbody"><tr><td colspan="5"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="remPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('remTbody');
  var pager = ppClientPaginate(document.getElementById('remPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 20 });
  var reminderDays = <?= (int)$reminderDays ?>;

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }
  function statusBadge(daysLeft) {
    if (daysLeft < 0) return '<span class="badge-pp badge-red">OVERDUE BY ' + Math.abs(daysLeft) + 'D</span>';
    if (daysLeft === 0) return '<span class="badge-pp badge-amber">DUE TODAY</span>';
    return '<span class="badge-pp badge-blue">DUE IN ' + daysLeft + 'D</span>';
  }

  function render(list, start) {
    if (!list.length) {
      tbody.innerHTML = '<tr><td colspan="5"><div class="empty-state"><i class="fa-solid fa-check-circle"></i>No sale orders due within ' + reminderDays + ' day(s)</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (r) {
      var view = BASE + '/pages/saleorderdetail.php?id=' + encodeURIComponent(r.soId);
      var tr = document.createElement('tr');
      tr.dataset.href = view;
      tr.innerHTML =
        '<td class="mono" style="font-weight:600"><a href="' + esc(view) + '" style="color:inherit;text-decoration:none">' + esc(r.soId) + '</a></td>' +
        '<td>' + esc(r.customerName || '-') + '</td>' +
        '<td>' + esc(r.item || '') + '</td>' +
        '<td>' + esc(fmtDate(r.dueDate)) + '</td>' +
        '<td>' + statusBadge(r.daysLeft) + '</td>';
      tbody.appendChild(tr);
    });
  }

  fetch(BASE + '/api/remindermaster.php', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) {
      reminderDays = data.reminderDays != null ? data.reminderDays : reminderDays;
      document.getElementById('remDaysLabel').textContent = reminderDays;
      pager.setData(data.rows || []);
    })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="5"><div class="empty-state">Could not load reminders.</div></td></tr>'; });
})();
</script>
<?php layout_end();
