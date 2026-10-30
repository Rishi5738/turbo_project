<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/sales.php'; // sales_line_items() for ms_so_item_name()
require_login();

$co = current_company();

/** The specific Sale Order line item this entry's material was supplied against (falls back to the
 *  order's blended item summary for legacy entries saved before a per-line link existed). */
function ms_so_item_name(array $m): string {
    if (empty($m['soId'])) return '-';
    $so = db_find('saleOrders', $m['soId']);
    if (!$so) return '-';
    $lines = sales_line_items($so);
    $idx = (int)($m['soLineIndex'] ?? 0);
    if (isset($lines[$idx]['item']) && $lines[$idx]['item'] !== '') return $lines[$idx]['item'];
    return ($so['item'] ?? '') ?: '-';
}

function ms_party_name(array $m): string {
    if (!empty($m['soId'])) {
        $so = db_find('saleOrders', $m['soId']);
        if ($so) { $c = purchasing_customer($so['customerId'] ?? ''); if ($c) return $c['name'] ?? '-'; }
    }
    $party = ($m['source'] ?? '') === 'Customer' ? purchasing_customer($m['partyId'] ?? '') : purchasing_vendor($m['partyId'] ?? '');
    return $party['name'] ?? '-';
}

/** The customer id this entry's party resolves to (via its linked Sale Order when there is one,
 *  otherwise its own partyId for a direct Customer-sourced entry) - drives the Customer filter below,
 *  the same way ms_party_name() drives its displayed name. */
function ms_party_id(array $m): string {
    if (!empty($m['soId'])) {
        $so = db_find('saleOrders', $m['soId']);
        if ($so) return (string)($so['customerId'] ?? '');
    }
    return ($m['source'] ?? '') === 'Customer' ? (string)($m['partyId'] ?? '') : '';
}

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $m = db_find('materialSupplies', post('id'));
    if (!$m) {
        flash_error('Material supply entry not found.');
    } else {
        ms_delete_linked_records($m['id']);
        db_delete('materialSupplies', $m['id']);
        flash_success('Material supply entry deleted');
    }
    redirect(url('materialsupply'));
}
if (is_post() && post('action') === 'ms_receive_goods') {
    csrf_verify();
    $m = db_find('materialSupplies', post('id'));
    if (!$m) {
        flash_error('Material supply entry not found.');
    } else {
        $quantities = is_array($_POST['recvQty'] ?? null) ? array_map('floatval', $_POST['recvQty']) : [];
        try {
            $res = ms_receive_goods($m['id'], $quantities, (string)post('date'), (string)post('invoiceNo'), (string)post('remarks'), (string)post('receivedBy'));
            flash_success('Goods received successfully! Received Quantity: ' . purchasing_num($res['receivedQty']) . ' Kg.');
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
    }
    redirect(url('materialsupply'));
}
$all = db_scoped('materialSupplies');
usort($all, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? '') ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $m) {
        $y = purchasing_yield($m);
        $pn = ms_party_name($m);
        $supplied = (float)($m['suppliedQty'] ?? 0);
        $cost = (float)($m['cost'] ?? 0);
        $totalVal = ms_total_cost($m);
        $rows[] = [
            $m['id'] ?? '',
            fmt_date($m['date'] ?? ''),
            $pn === '-' ? '' : $pn,
            $m['partyType'] ?? '',
            $m['soId'] ?? '',
            $m['material'] ?? '',
            $m['unit'] ?? '',
            $supplied,
            (float)($m['productQty'] ?? 0),
            (float)($m['finishedQty'] ?? 0),
            $y !== null ? $y . '%' : '',
            $cost,
            $totalVal,
            $m['jobCardId'] ?? '',
            $m['notes'] ?? ''
        ];
    }
    csv_download($co['code'] . '_MaterialSupply.csv', [
        'Supply ID', 'Date', 'Party', 'Party Type', 'Sale Order', 'Material Description', 'Unit',
        'Supply Qty', 'Product Qty', 'Finished Qty', 'Yield %', 'Cost / Unit (₹)',
        'Total Value (₹)', 'Linked Job Card', 'Notes'
    ], $rows);
}
if (get('export') === 'print') {
    $msBadgeTextCls = ['received' => '#16a34a', 'partial' => '#d97706', 'pending' => '#6b7280'];
    $rows = [];
    foreach ($all as $i => $m) {
        $items = [];
        $ordered = 0.0; $received = 0.0;
        foreach (ms_line_items($m) as $li => $l) {
            $lineQty = (float)($l['qty'] ?? 0);
            $lineRecv = ms_line_received_qty($m, $li);
            $ordered += $lineQty;
            $received += $lineRecv;
            $items[] = ($l['material'] ?? '') . ' (' . purchasing_num($lineQty) . ' ' . ($l['unit'] ?? '') . ')';
        }
        $status = ms_entry_status($m);
        $rows[] = [
            $i + 1,
            h($m['id'] ?? ''),
            h(($m['soId'] ?? '') ?: '-'),
            h(ms_party_name($m)),
            h(fmt_date($m['date'] ?? '')),
            h($items ? implode(', ', $items) : ($m['material'] ?? '-')),
            h(purchasing_num($ordered)) . ' / Recv: ' . h(purchasing_num($received)),
            '<span style="color:' . ($msBadgeTextCls[$status] ?? '#6b7280') . '">' . h(strtoupper($status)) . '</span>',
        ];
    }
    print_document('Material Supply List', ['#', 'MS No.', 'SO No.', 'Customer', 'Date', 'Item', 'Qty (Ordered / Received)', 'Status'], $rows);
}

layout_start('materialsupply');

// ---- Search + Status + Customer + Date filter ----
$q = trim((string)get('q', ''));
$statusFilter = (string)get('status', '');
$customerFilter = (string)get('customer', '');
$dateFrom = (string)get('supplyFrom', '');
$dateTo = (string)get('supplyTo', '');
$msCustomerNamesFilter = [];
foreach (db_scoped('customers') as $c) $msCustomerNamesFilter[$c['id']] = $c['name'] ?? '';
asort($msCustomerNamesFilter, SORT_NATURAL | SORT_FLAG_CASE);
$filtered = array_values(array_filter($all, function ($m) use ($q, $statusFilter, $customerFilter, $dateFrom, $dateTo) {
    if ($statusFilter !== '' && ms_entry_status($m) !== $statusFilter) return false;
    if ($customerFilter !== '' && ms_party_id($m) !== $customerFilter) return false;
    $md = (string)($m['date'] ?? '');
    if ($dateFrom !== '' && ($md === '' || $md < $dateFrom)) return false;
    if ($dateTo !== '' && ($md === '' || $md > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(ms_party_name($m) . ' ' . ($m['material'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Material Supply</h3><div class="desc"><?= h($co['name']) ?> &middot; Material Supply &rarr; Product &rarr; Finished Goods, incl. raw material supplied by customers for job-work</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('materialsupplyform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Entry</a>
      </div>
    </div>

    <?= filter_bar_html('Search by party or material…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'pending' => 'Pending', 'partial' => 'Partial', 'received' => 'Received']],
        ['param' => 'customer', 'label' => 'Customer', 'options' => ['' => 'All Customers'] + $msCustomerNamesFilter],
    ], 'q', [], [
        ['param' => 'supply', 'label' => 'Supply Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>MS No.</th><th>SO No.</th><th>Customer</th><th>Date</th><th>Item</th><th>Qty (Ordered / Received)</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="msTbody">
        <?php
        foreach ($p['rows'] as $i => $m):
            $detail = url('materialsupplydetail', ['id' => $m['id'], 'detailBackView' => 'materialsupply']);
            $isCustomerSourced = ($m['source'] ?? '') === 'Customer';
            // Per-line Receive/Return data, mirroring the Purchase Order GRN flow's own per-item
            // approach, so a multi-material entry's items are never blended into one combined figure.
            // Shared with the detail page via ms_line_data() so the figures never drift between the two.
            $msLineData = ms_line_data($m);
            $msStatus = ms_entry_status($m);
            // Only the first 2 materials render up front; the rest are only ever added to the DOM (by
            // JS, on "+N more") rather than rendered hidden - a rowspan'd cell over a display:none row
            // renders inconsistently across browsers and breaks the table's layout for every row after
            // it (same fix as the Purchase Orders list).
            $msRowCount = max(1, count($msLineData));
            $msVisibleRowCount = min($msRowCount, 2);
            $msExtraLines = array_slice($msLineData, 2);
            $msExtraRowsJson = array_map(fn($x) => ['item' => $x['item'], 'unit' => $x['unit'], 'qty' => $x['qty'], 'received' => $x['received']], $msExtraLines);
        ?>
          <?php for ($li = 0; $li < $msVisibleRowCount; $li++): $ld = $msLineData[$li] ?? null; ?>
          <tr data-href="<?= h($detail) ?>" data-ms-group="<?= h($m['id']) ?>" class="<?= $li === 0 ? 'po-group-start' : 'po-group-cont' ?>">
            <?php if ($li === 0): ?>
            <td class="mono" style="color:var(--pp-stone-600);font-weight:600" rowspan="<?= $msVisibleRowCount ?>"><?= $p['start'] + $i + 1 ?></td>
            <td class="mono" rowspan="<?= $msVisibleRowCount ?>"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none;font-weight:600"><?= h($m['id'] ?? '') ?></a></td>
            <td class="mono" rowspan="<?= $msVisibleRowCount ?>"><?= h($m['soId'] ?? '') ?: '-' ?></td>
            <td rowspan="<?= $msVisibleRowCount ?>"><?= h(ms_party_name($m)) ?></td>
            <td rowspan="<?= $msVisibleRowCount ?>"><?= h(fmt_date($m['date'] ?? '')) ?></td>
            <?php endif; ?>
            <td><?= $ld ? h($ld['item']) : '-' ?><?php if ($li === $msVisibleRowCount - 1 && $msExtraRowsJson): ?> <button type="button" class="badge-pp badge-stone ms-more-toggle" data-ms-group="<?= h($m['id']) ?>" data-lines="<?= h(json_encode($msExtraRowsJson)) ?>">+<?= count($msExtraRowsJson) ?> more</button><?php endif; ?></td>
            <td class="mono"><?php if ($ld): ?><span class="qty-ordered-recv"><span class="qor-ordered"><?= h(purchasing_num($ld['qty'])) ?> <?= h($ld['unit']) ?></span><span class="qor-sep">/</span><span class="qor-recv" style="color:<?= $ld['received'] > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit' ?>;font-weight:600">Recv: <?= h(purchasing_num($ld['received'])) ?> <?= h($ld['unit']) ?></span></span><?php else: ?>-<?php endif; ?></td>
            <?php if ($li === 0): ?>
            <td rowspan="<?= $msVisibleRowCount ?>"><span class="badge-pp <?= h(ms_badge($msStatus)) ?>"><?= h(strtoupper($msStatus)) ?></span></td>
            <td style="white-space:nowrap;text-align:right" rowspan="<?= $msVisibleRowCount ?>">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('materialsupplyform', ['id' => $m['id']])],
                  ['label' => 'Receipt', 'icon' => 'fa-receipt', 'href' => url('materialsupplydetail', ['id' => $m['id'], 'export' => 'receipt']), 'target' => '_blank'],
                  $isCustomerSourced && $msStatus !== 'received' ? ['label' => 'Receive Goods', 'icon' => 'fa-truck-ramp-box', 'href' => '#', 'class' => 'ms-receive', 'data' => ['id' => $m['id'], 'party' => ms_party_name($m), 'lines' => json_encode($msLineData)]] : null,
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('materialsupply'), 'fields' => ['action' => 'delete_confirmed', 'id' => $m['id']], 'confirm' => 'Delete "' . ($m['material'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Material Supply Entry?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
            <?php endif; ?>
          </tr>
          <?php endfor; ?>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <?php $msHasFilter = $q !== '' || $statusFilter !== '' || $customerFilter !== '' || $dateFrom !== '' || $dateTo !== ''; ?>
          <tr><td colspan="9"><?= empty_state($msHasFilter ? 'No entries match your search' : 'No material supply entries yet', $msHasFilter ? 'fa-inbox' : 'fa-check-circle') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>

    <!-- Receive Goods Modal -->
    <div id="msReceiveModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-blue)"></i> Receive Goods
          </h5>
          <button type="button" class="icon-btn" id="msCloseReceiveModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;line-height:1.6;">
          <div><b>MS No:</b> <span id="msReceiveId" class="mono" style="font-weight:700"></span></div>
          <div><b>Customer:</b> <span id="msReceiveParty"></span></div>
        </div>
        <form method="post" action="<?= h(url('materialsupply')) ?>" id="msReceiveForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="ms_receive_goods">
          <input type="hidden" name="id" id="msReceiveInputId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QUANTITY RECEIVED — per item *</label>
            <div id="msReceiveLinesBody"></div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIPT DATE *</label>
              <input type="date" class="form-control" name="date" id="msReceiveInputDate" value="<?= h(today()) ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">INVOICE / DC NO.</label>
              <input type="text" class="form-control" name="invoiceNo" placeholder="e.g. DC-2026/01">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIVED BY</label>
              <input type="text" class="form-control" name="receivedBy" value="Stores" placeholder="Person / Department">
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">REMARKS / INSPECTION</label>
              <input type="text" class="form-control" name="remarks" placeholder="Condition / Gate Entry">
            </div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="msCancelReceiveModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Receive Goods</button>
          </div>
        </form>
      </div>
    </div>

<script>
(function () {
  var tbody = document.getElementById('msTbody');

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // "+N more" toggle: same fix as the Purchase Orders list - extra material lines are only ever
  // inserted into / removed from the DOM here (with the entry's rowspan'd cells adjusted to match),
  // never just hidden in place, since a rowspan over a display:none row breaks the table's layout.
  tbody.addEventListener('click', function (e) {
    var toggle = e.target.closest('.ms-more-toggle');
    if (!toggle) return;
    var group = toggle.dataset.msGroup;
    var startRow = tbody.querySelector('tr.po-group-start[data-ms-group="' + CSS.escape(group) + '"]');
    if (!startRow) return;
    var spanCells = startRow.querySelectorAll('td[rowspan]');
    var existingExtra = tbody.querySelectorAll('tr.ms-line-extra[data-ms-group="' + CSS.escape(group) + '"]');
    if (!toggle._homeCell) toggle._homeCell = toggle.parentNode;
    if (existingExtra.length) {
      var n = existingExtra.length;
      existingExtra.forEach(function (r) { r.remove(); });
      spanCells.forEach(function (c) { c.rowSpan = c.rowSpan - n; });
      toggle._homeCell.appendChild(toggle);
      toggle.textContent = '+' + n + ' more';
      return;
    }
    var lines = [];
    try { lines = JSON.parse(toggle.dataset.lines || '[]'); } catch (err) { lines = []; }
    if (!lines.length) return;
    var afterRow = toggle.closest('tr');
    var lastItemCell = null;
    lines.forEach(function (l) {
      var tr = document.createElement('tr');
      tr.className = 'po-group-cont ms-line-extra';
      tr.dataset.msGroup = group;
      tr.dataset.href = startRow.dataset.href || '';
      var recvColor = (parseFloat(l.received) || 0) > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit';
      tr.innerHTML = '<td>' + escapeHtml(l.item) + '</td>' +
        '<td class="mono"><span class="qty-ordered-recv"><span class="qor-ordered">' + escapeHtml(l.qty) + ' ' + escapeHtml(l.unit) + '</span><span class="qor-sep">/</span><span class="qor-recv" style="color:' + recvColor + ';font-weight:600">Recv: ' + escapeHtml(l.received) + ' ' + escapeHtml(l.unit) + '</span></span></td>';
      afterRow.insertAdjacentElement('afterend', tr);
      afterRow = tr;
      lastItemCell = tr.firstElementChild;
    });
    spanCells.forEach(function (c) { c.rowSpan = Number(c.rowSpan) + lines.length; });
    if (lastItemCell) { lastItemCell.appendChild(document.createTextNode(' ')); lastItemCell.appendChild(toggle); }
    toggle.textContent = 'Show less';
  });

  // ---- Receive Goods ----
  var receiveModal = document.getElementById('msReceiveModal');
  var receiveLinesBody = document.getElementById('msReceiveLinesBody');
  function openReceiveModal(id, party, lines) {
    document.getElementById('msReceiveId').textContent = id;
    document.getElementById('msReceiveParty').textContent = party;
    document.getElementById('msReceiveInputId').value = id;
    receiveLinesBody.innerHTML = lines.filter(function (l) { return l.pending > 0; }).map(function (l, idx) {
      return '<div style="border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:8px 10px;margin-top:' + (idx > 0 ? '8px' : '0') + '">' +
        '<div style="font-size:12px;font-weight:600;margin-bottom:4px">' + escapeHtml(l.item) + '</div>' +
        '<div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:6px">Received so far: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.received + '</span> ' + escapeHtml(l.unit) + ' &nbsp;|&nbsp; Remaining pending: <span class="mono" style="color:var(--pp-blue);font-weight:700">' + l.pending + '</span> ' + escapeHtml(l.unit) + '</div>' +
        '<input type="number" step="any" min="0" max="' + l.pending + '" class="form-control" name="recvQty[' + l.lineIndex + ']" value="' + l.pending + '" placeholder="0">' +
        '</div>';
    }).join('') || '<div style="font-size:12px;color:var(--pp-stone-500)">Nothing left to receive on this entry.</div>';
    receiveModal.style.display = 'flex';
    var firstInput = receiveLinesBody.querySelector('input');
    if (firstInput) firstInput.focus();
  }
  function closeReceiveModal() { receiveModal.style.display = 'none'; }
  document.getElementById('msCloseReceiveModalBtn').addEventListener('click', closeReceiveModal);
  document.getElementById('msCancelReceiveModalBtn').addEventListener('click', closeReceiveModal);
  receiveModal.addEventListener('click', function (e) { if (e.target === receiveModal) closeReceiveModal(); });
  document.getElementById('msReceiveForm').addEventListener('submit', function (e) {
    var hasQty = Array.prototype.some.call(receiveLinesBody.querySelectorAll('input[name^="recvQty"]'), function (inp) {
      return (parseFloat(inp.value) || 0) > 0;
    });
    if (!hasQty) { e.preventDefault(); alert('Enter a received quantity for at least one item.'); }
  });

  tbody.addEventListener('click', function (e) {
    var receiveBtn = e.target.closest('.ms-receive');
    if (receiveBtn) {
      e.preventDefault(); e.stopPropagation();
      var lines = [];
      try { lines = JSON.parse(receiveBtn.dataset.lines || '[]'); } catch (err) { lines = []; }
      openReceiveModal(receiveBtn.dataset.id, receiveBtn.dataset.party, lines);
    }
  });
})();
</script>
<?php layout_end();
