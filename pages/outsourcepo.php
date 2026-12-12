<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

if (is_post() && post('action') === 'receive') {
    csrf_verify();
    $o = purchasing_require('outsourcePOs', post('id'), 'outsourcepo', 'Outsource PO');
    if (($o['status'] ?? '') === 'received') {
        flash_error($o['id'] . ' is already received');
        redirect(url('outsourcepo'));
    }
    db_tx(function () use ($o) {
        $o['status'] = 'received';
        $o['receivedDate'] = today();
        $o['qtyReceivedKg'] = (int)round(((float)($o['qtySentKg'] ?? 0)) * 0.9);
        db_save('outsourcePOs', $o);
        foreach (purchasing_raw_materials($o['companyId']) as $rm) {
            if (str_contains((string)($rm['name'] ?? ''), 'Recycled')) {
                $rm['currentStock'] = (float)($rm['currentStock'] ?? 0) + $o['qtyReceivedKg'];
                db_save('rawMaterials', $rm);
                break;
            }
        }
    });
    flash_success($o['id'] . ' marked received, recycled stock updated');
    redirect(url('outsourcepo'));
}

$all = db_scoped('outsourcePOs');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $o) {
        $vn = purchasing_vendor_name($o['vendorId'] ?? '');
        $sent = (float)($o['qtySentKg'] ?? 0);
        $recv = (float)($o['qtyReceivedKg'] ?? 0);
        $pending = max(0, $sent - $recv);
        $rows[] = [
            $o['id'],
            $vn === '-' ? '' : $vn,
            $o['item'] ?? '',
            $sent,
            $recv,
            $pending,
            fmt_date($o['sentDate'] ?? ''),
            !empty($o['receivedDate']) ? fmt_date($o['receivedDate']) : '',
            $o['notes'] ?? '',
            $o['status'] ?? ''
        ];
    }
    csv_download($co['code'] . '_OutsourcePO.csv', [
        'PO No.', 'Vendor', 'Item / Material', 'Qty Sent (Kg)', 'Qty Received (Kg)',
        'Pending Qty (Kg)', 'Sent Date', 'Received Date', 'Notes', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $o) {
        $rows[] = [$i + 1, h($o['id']), h(purchasing_vendor_name($o['vendorId'] ?? '')), h($o['item'] ?? '-'), h(($o['qtySentKg'] ?? 0) . ' Kg'),
            h(($o['qtyReceivedKg'] ?? 0) . ' Kg'), h(!empty($o['sentDate']) ? fmt_date($o['sentDate']) : '-'),
            h(!empty($o['receivedDate']) ? fmt_date($o['receivedDate']) : '-'), h(upper($o['status'] ?? '-'))];
    }
    print_document('Outsource Recycle PO List', ['#', 'PO No.', 'Vendor', 'Item', 'Qty Sent', 'Qty Received', 'Sent Date', 'Received Date', 'Status'], $rows);
}

$vendorNames = [];
foreach (db_scoped('vendors') as $v) $vendorNames[$v['id']] = $v['name'] ?? '';

layout_start('outsourcepo');
?>
    <div class="page-head">
      <div><h3>Outsource Recycle PO</h3><div class="desc"><?= h($co['name']) ?> &middot; waste plastic sent to external vendor for recycling</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('outsourcepoform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Outsource PO</a>
      </div>
    </div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>PO No.</th><th>Vendor</th><th>Item</th><th>Qty Sent</th><th>Qty Received</th><th>Sent Date</th><th>Received Date</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="opoTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading outsource POs&hellip;</div></td></tr></tbody>
      </table>
      <div id="opoPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('opoTbody');
  var pager = ppClientPaginate(document.getElementById('opoPager'), function (pageItems, start) { render(pageItems, start); });
  var csrf = window.CSRF_TOKEN || '';
  var vendorNames = <?= json_encode($vendorNames) ?>;

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(iso) {
    if (!iso) return '';
    var p = String(iso).split('-');
    if (p.length !== 3) return iso;
    var m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return p[2] + ' ' + m[parseInt(p[1], 10) - 1] + ' ' + p[0];
  }

  function render(list, start) {
    tbody.innerHTML = '';
    if (!list.length) {
      tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No outsource POs yet</div></td></tr>';
      return;
    }
    list.forEach(function (o, i) {
      i += start;
      var st = o.status || 'sent';
      var vendorName = vendorNames[o.vendorId] || '-';
      var badge = '<span class="badge-pp ' + (st === 'received' ? 'badge-green' : 'badge-amber') + '">' + esc(st.toUpperCase()) + '</span>';
      var actions = '';
      if (st !== 'received') {
        actions = '<button type="button" class="icon-btn opo-receive" data-id="' + esc(o.id) + '" title="Mark Received"><i class="fa-solid fa-check"></i></button>';
      }
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono">' + esc(o.id) + '</td>' +
        '<td>' + esc(vendorName) + '</td>' +
        '<td>' + esc(o.item || '') + '</td>' +
        '<td class="mono">' + esc(o.qtySentKg || 0) + ' Kg</td>' +
        '<td class="mono">' + esc(o.qtyReceivedKg || 0) + ' Kg</td>' +
        '<td>' + esc(fmtDate(o.sentDate || '')) + '</td>' +
        '<td>' + (o.receivedDate ? esc(fmtDate(o.receivedDate)) : '-') + '</td>' +
        '<td>' + badge + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' + actions + '</td>';
      tbody.appendChild(tr);
    });
  }

  function load() {
    fetch(BASE + '/api/outsourcepo.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.outsourcePOs) pager.setData(data.outsourcePOs);
      })
      .catch(function () {
        tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load outsource POs.</div></td></tr>';
      });
  }

  tbody.addEventListener('click', function (e) {
    var recvBtn = e.target.closest('.opo-receive');
    if (recvBtn) {
      e.stopPropagation();
      var form = document.createElement('form');
      form.method = 'post'; form.action = BASE + '/pages/outsourcepo.php';
      form.innerHTML = '<input type="hidden" name="csrf" value="' + esc(csrf) + '"><input type="hidden" name="action" value="receive"><input type="hidden" name="id" value="' + esc(recvBtn.dataset.id) + '">';
      document.body.appendChild(form);
      form.requestSubmit();
    }
  });

  load();
})();
</script>
<?php layout_end();
