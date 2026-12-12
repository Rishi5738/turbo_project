<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

// legacy STATE.invTab
if (get('tab') === '' && get('invTab') !== '') $_GET['tab'] = get('invTab');
$tab = in_array(get('tab'), ['raw', 'finished', 'tools'], true) ? get('tab') : 'raw';
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';
$co = current_company();

$listUrl = url('inventory', ['tab' => $tab]);
$coll = ['raw' => 'rawMaterials', 'finished' => 'finishedInventory', 'tools' => 'tools'][$tab];
$detailPage = ['raw' => 'rawmaterialdetail', 'finished' => 'finisheditemdetail', 'tools' => 'tooldetail'][$tab];
$formPage = ['raw' => 'materialform', 'finished' => 'finishedform', 'tools' => 'toolform'][$tab];

// ---- data ----
$raw = db_scoped('rawMaterials');
$fin = db_scoped('finishedInventory');
$tools = db_scoped('tools');
$current = ['raw' => $raw, 'finished' => $fin, 'tools' => $tools][$tab];

function inv_state_badge(string $state): string {
    $cls = ['low' => 'badge-red', 'high' => 'badge-amber', 'life' => 'badge-red'][$state] ?? 'badge-green';
    return '<span class="badge-pp ' . $cls . '">' . h(stock_state_text($state)) . '</span>';
}

// ---- exports ----
$export = get('export');
if ($export === 'csv' || $export === 'print') {
    if ($tab === 'raw') {
        $headers = ['Raw Material Code', 'Material Name', 'Current Stock', 'Unit', 'Low Stock Level', 'Cost / Unit (₹)', 'Total Value (₹)', 'Status'];
        $rows = [];
        foreach ($raw as $r) {
            $stock = (float)($r['currentStock'] ?? 0);
            $cost = (float)($r['costPerUnit'] ?? ($r['cost'] ?? 0));
            $rows[] = [
                $r['id'] ?? '',
                $r['name'] ?? '',
                $stock,
                $r['unit'] ?? '',
                $r['reorderLevel'] ?? 0,
                $cost,
                $stock * $cost,
                stock_state_text(stock_raw_state($r))
            ];
        }
        $file = $co['code'] . '_RawMaterialStock.csv';
        $pTitle = 'Raw Material Stock List';
        $pHeaders = ['#', 'Material', 'Current Stock', 'Low Stock Level', 'Status'];
        $pRows = [];
        foreach ($raw as $i => $r) {
            $u = $r['unit'] ?? '';
            $pRows[] = [$i + 1, h($r['name']), h(stock_in($r['currentStock'] ?? 0) . ' ' . $u), h(stock_in($r['reorderLevel'] ?? 0) . ' ' . $u),
                stock_state_text(stock_raw_state($r))];
        }
    } elseif ($tab === 'finished') {
        $headers = ['Item Code', 'Product Name', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Cost / Unit (₹)', 'Total Value (₹)', 'Status'];
        $rows = [];
        foreach ($fin as $f) {
            $stock = (float)($f['currentStock'] ?? 0);
            $cost = (float)($f['costPerUnit'] ?? ($f['rate'] ?? ($f['cost'] ?? 0)));
            $rows[] = [
                $f['id'] ?? '',
                $f['name'] ?? '',
                $stock,
                $f['unit'] ?? '',
                $f['lowStockLevel'] ?? '-',
                $f['highStockLevel'] ?? '-',
                $cost,
                $stock * $cost,
                stock_state_text(stock_fin_state($f))
            ];
        }
        $file = $co['code'] . '_FinishedGoodsStock.csv';
        $pTitle = 'Finished Goods Stock List';
        $pHeaders = ['#', 'Product', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Status'];
        $pRows = [];
        foreach ($fin as $i => $f) {
            $u = $f['unit'] ?? '';
            $hasLow = isset($f['lowStockLevel']) && $f['lowStockLevel'] !== '';
            $hasHigh = isset($f['highStockLevel']) && $f['highStockLevel'] !== '';
            $pRows[] = [$i + 1, h($f['name']), h(stock_in($f['currentStock'] ?? 0)), h($u),
                $hasLow ? h(stock_n($f['lowStockLevel'])) : '-', $hasHigh ? h(stock_n($f['highStockLevel'])) : '-',
                stock_state_text(stock_fin_state($f))];
        }
    } else {
        $headers = ['Tool Code', 'Tool Name', 'Category', 'Machine Type', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Rated Life (Hrs)', 'Used Life (Hrs)', 'Life Used %', 'Cost / Unit (₹)', 'Status'];
        $rows = [];
        foreach ($tools as $t) {
            $p = stock_life_pct($t);
            $cost = (float)($t['cost'] ?? ($t['rate'] ?? 0));
            $rows[] = [
                $t['id'] ?? '',
                $t['name'] ?? '',
                ($t['category'] ?? '') ?: '-',
                ($t['machineType'] ?? '') ?: '-',
                $t['currentStock'] ?? 0,
                ($t['unit'] ?? '') ?: 'Pcs',
                $t['lowStockLevel'] ?? 0,
                stock_truthy($t['highStockLevel'] ?? null) ? $t['highStockLevel'] : '-',
                $t['ratedLifeHours'] ?? ($t['ratedLife'] ?? '-'),
                $t['usedLifeHours'] ?? ($t['usedLife'] ?? '-'),
                $p !== null ? $p . '%' : '-',
                $cost,
                stock_state_text(stock_tool_state($t))
            ];
        }
        $file = $co['code'] . '_ToolsInventory.csv';
        $pTitle = 'Tools Inventory List';
        $pHeaders = ['#', 'Tool', 'Category', 'Machine Type', 'Current Stock', 'Low Stock', 'High Stock', 'Life Used', 'Status'];
        $pRows = [];
        foreach ($tools as $i => $t) {
            $p = stock_life_pct($t);
            $pRows[] = [$i + 1, h($t['name']), h(($t['category'] ?? '') ?: '-'), h(($t['machineType'] ?? '') ?: '-'),
                h(stock_n($t['currentStock'] ?? 0) . ' ' . (($t['unit'] ?? '') ?: 'Pcs')),
                h(stock_n($t['lowStockLevel'] ?? 0)),
                stock_truthy($t['highStockLevel'] ?? null) ? h(stock_n($t['highStockLevel'])) : '-',
                $p !== null ? $p . '%' : '-', stock_state_text(stock_tool_state($t))];
        }
    }
    if ($export === 'csv') csv_download($file, $headers, $rows);
    print_document($pTitle, $pHeaders, $pRows);
}

$addBtn = ['raw' => null, 'finished' => ['Add Finished Product', 'finishedform'], 'tools' => ['Add Tool', 'toolform']][$tab];

layout_start('inventory');

$statusOptions = ['' => 'All Status', 'low' => 'Low Stock', 'high' => 'High Stock', 'ok' => 'OK'];
if ($tab === 'tools') $statusOptions = ['' => 'All Status', 'low' => 'Low Stock', 'high' => 'High Stock', 'life' => 'Life End', 'ok' => 'OK'];
?>
    <div class="page-head">
      <div><h3>Inventory / Stock</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material, finished goods &amp; tool stock</div></div>
      <div class="page-head-right d-flex gap-2">
        <?php if ($source === 'po'): ?>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <?php if ($tab === 'raw'): ?>
        <a class="btn-soft" href="<?= h(url('materials')) ?>" style="text-decoration:none"><i class="fa-solid fa-boxes-packing me-1"></i>Manage in Material Master</a>
        <?php else: ?>
        <a class="btn btn-pp" href="<?= h(url($addBtn[1])) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i><?= h($addBtn[0]) ?></a>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - Inventory', 'ms' => 'Material Supply - Inventory'], 'source', $source) ?>

<?php if ($source === 'po'): ?>
    <?= tabs_html(['raw' => 'Raw Material', 'finished' => 'Finished Goods', 'tools' => 'Tools'], 'tab', $tab) ?>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="invSearch" class="list-search-box" placeholder="Search by name or code…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Status</label>
        <select class="form-select form-select-sm" id="invStatusFilter">
          <?php foreach ($statusOptions as $val => $label): ?>
          <option value="<?= h($val) ?>"><?= h($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div></div>

    <div id="invTabContent" class="card-pp card-flush">
      <div class="table-responsive">
      <table class="pp-table" id="invTable">
        <thead id="invThead"></thead>
        <tbody id="invTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="invPager"></div>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var TAB = <?= json_encode($tab) ?>;
      var thead = document.getElementById('invThead');
      var tbody = document.getElementById('invTbody');
      var pager = ppClientPaginate(document.getElementById('invPager'), function (items, start) { render(items, start); }, { perPage: 10 });
      var allRows = [];
      var searchInput = document.getElementById('invSearch');
      var statusFilter = document.getElementById('invStatusFilter');

      function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
      function num(n) { n = Math.round((Number(n) || 0) * 1000) / 1000; return String(n); }
      function badge(state) {
        var cls = { low: 'badge-red', high: 'badge-amber', life: 'badge-red' }[state] || 'badge-green';
        var text = { low: 'Low Stock', high: 'High Stock', life: 'Life End', ok: 'OK' }[state] || 'OK';
        return '<span class="badge-pp ' + cls + '">' + text + '</span>';
      }
      function truthy(v) { return v !== null && v !== undefined && v !== '' && Number(v) !== 0; }
      function lifePctOf(t) {
        if (!truthy(t.ratedLifeHours)) return null;
        return Math.min(100, Math.round(((Number(t.usedLifeHours) || 0) / Number(t.ratedLifeHours)) * 100));
      }
      function stateOf(item) {
        if (TAB === 'raw') {
          if (item.currentStock <= (Number(item.reorderLevel) || 0)) return 'low';
          if (truthy(item.highStockLevel) && item.currentStock >= Number(item.highStockLevel)) return 'high';
          return 'ok';
        }
        if (TAB === 'finished') {
          var hasLow = item.lowStockLevel !== null && item.lowStockLevel !== undefined && item.lowStockLevel !== '';
          if (hasLow && item.currentStock <= Number(item.lowStockLevel)) return 'low';
          if (truthy(item.highStockLevel) && item.currentStock >= Number(item.highStockLevel)) return 'high';
          return 'ok';
        }
        // tools: low, then high, then life (mirrors stock_tool_state() exactly)
        if (item.currentStock <= (Number(item.lowStockLevel) || 0)) return 'low';
        if (truthy(item.highStockLevel) && item.currentStock >= Number(item.highStockLevel)) return 'high';
        var lifePct = lifePctOf(item);
        if (lifePct !== null && lifePct >= 90) return 'life';
        return 'ok';
      }

      function renderHead() {
        if (TAB === 'raw') {
          thead.innerHTML = '<tr><th style="width:45px">S.No</th><th style="min-width:180px">Material</th><th style="white-space:nowrap">Current Stock</th><th style="white-space:nowrap">Low Stock Level</th><th style="width:125px;text-align:center;white-space:nowrap">Status</th><th style="width:85px;text-align:right;white-space:nowrap">Actions</th></tr>';
        } else if (TAB === 'finished') {
          thead.innerHTML = '<tr><th style="width:45px">S.No</th><th style="min-width:180px">Product</th><th style="white-space:nowrap">Current Stock</th><th style="white-space:nowrap">Unit</th><th style="white-space:nowrap">Low Stock Level</th><th style="white-space:nowrap">High Stock Level</th><th style="width:125px;text-align:center;white-space:nowrap">Status</th><th style="width:85px;text-align:right;white-space:nowrap">Actions</th></tr>';
        } else {
          thead.innerHTML = '<tr><th style="width:45px">S.No</th><th style="min-width:180px">Tool</th><th style="white-space:nowrap">Category</th><th style="white-space:nowrap">Machine Type</th><th style="white-space:nowrap">Current Stock</th><th style="white-space:nowrap">Low Stock</th><th style="white-space:nowrap">High Stock</th><th style="white-space:nowrap">Life Used</th><th style="width:125px;text-align:center;white-space:nowrap">Status</th><th style="width:85px;text-align:right;white-space:nowrap">Actions</th></tr>';
        }
      }

      function render(list, start) {
        var colspan = TAB === 'raw' ? 6 : (TAB === 'finished' ? 8 : 10);
        if (!list.length) {
          var noun = TAB === 'raw' ? 'raw materials' : (TAB === 'finished' ? 'finished goods' : 'tools');
          var msg = allRows.length ? ('No ' + noun + ' match your search') : ('No ' + noun + ' tracked' + (TAB === 'tools' ? ' yet' : ''));
          tbody.innerHTML = '<tr><td colspan="' + colspan + '"><div class="empty-state">' + msg + '</div></td></tr>';
          return;
        }
        tbody.innerHTML = list.map(function (item, idx) {
          var st = stateOf(item);
          var rowAttr = st === 'low' ? ' class="low-stock-row"' : '';
          var sno = '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>';
          if (TAB === 'raw') {
            var view = BASE + '/pages/rawmaterialdetail.php?id=' + encodeURIComponent(item.id);
            var incoming = Number(item.incomingQty) || 0;
            return '<tr data-href="' + esc(view) + '"' + rowAttr + '>' + sno +
              '<td><a href="' + esc(view) + '" style="color:inherit;text-decoration:none">' + esc(item.name) + '</a></td>' +
              '<td><span class="mono">' + num(item.currentStock) + ' ' + esc(item.unit) + '</span>' +
              (incoming > 0 ? ('<div style="font-size:10.5px;color:var(--pp-blue);font-weight:600">+' + num(incoming) + ' on order</div>') : '') + '</td>' +
              '<td class="mono">' + num(item.reorderLevel) + ' ' + esc(item.unit) + '</td>' +
              '<td style="text-align:center;white-space:nowrap">' + badge(st) + '</td>' +
              '<td style="white-space:nowrap;text-align:right;width:85px">' +
                '<a class="icon-btn" title="View" href="' + esc(view) + '"><i class="fa-solid fa-eye"></i></a> ' +
                '<a class="icon-btn raw-delete" title="Delete" data-id="' + esc(item.id) + '" data-name="' + esc(item.name) + '" href="javascript:void(0)"><i class="fa-solid fa-trash"></i></a>' +
              '</td></tr>';
          }
          if (TAB === 'finished') {
            var fview = BASE + '/pages/finisheditemdetail.php?id=' + encodeURIComponent(item.id);
            var hasLow = item.lowStockLevel !== null && item.lowStockLevel !== undefined && item.lowStockLevel !== '';
            var hasHigh = item.highStockLevel !== null && item.highStockLevel !== undefined && item.highStockLevel !== '';
            return '<tr data-href="' + esc(fview) + '"' + rowAttr + '>' + sno +
              '<td><a href="' + esc(fview) + '" style="color:inherit;text-decoration:none">' + esc(item.name) + '</a></td>' +
              '<td class="mono">' + num(item.currentStock) + '</td><td>' + esc(item.unit) + '</td>' +
              '<td class="mono">' + (hasLow ? num(item.lowStockLevel) : '-') + '</td>' +
              '<td class="mono">' + (hasHigh ? num(item.highStockLevel) : '-') + '</td>' +
              '<td style="text-align:center;white-space:nowrap">' + badge(st) + '</td>' +
              '<td style="white-space:nowrap;text-align:right;width:85px">' +
                '<a class="icon-btn" title="View" href="' + esc(fview) + '"><i class="fa-solid fa-eye"></i></a> ' +
                '<a class="icon-btn" title="Edit" href="' + BASE + '/pages/finishedform.php?id=' + encodeURIComponent(item.id) + '"><i class="fa-solid fa-pen"></i></a> ' +
                '<a class="icon-btn fin-delete" title="Delete" data-id="' + esc(item.id) + '" data-name="' + esc(item.name) + '" href="javascript:void(0)"><i class="fa-solid fa-trash"></i></a>' +
              '</td></tr>';
          }
          var tview = BASE + '/pages/tooldetail.php?id=' + encodeURIComponent(item.id);
          var lp = lifePctOf(item);
          var hasHighT = item.highStockLevel !== null && item.highStockLevel !== undefined && item.highStockLevel !== '' && Number(item.highStockLevel) > 0;
          return '<tr data-href="' + esc(tview) + '"' + rowAttr + '>' + sno +
            '<td><a href="' + esc(tview) + '" style="color:inherit;text-decoration:none">' + esc(item.name) + '</a></td>' +
            '<td>' + esc(item.category || '-') + '</td><td>' + esc(item.machineType || '-') + '</td>' +
            '<td class="mono">' + num(item.currentStock) + ' ' + esc(item.unit || 'Pcs') + '</td>' +
            '<td class="mono">' + num(item.lowStockLevel) + '</td>' +
            '<td class="mono">' + (hasHighT ? num(item.highStockLevel) : '-') + '</td>' +
            '<td class="mono">' + (lp !== null ? lp + '%' : '-') + '</td>' +
            '<td style="text-align:center;white-space:nowrap">' + badge(st) + '</td>' +
            '<td style="white-space:nowrap;text-align:right;width:85px">' +
              '<a class="icon-btn" title="View" href="' + esc(tview) + '"><i class="fa-solid fa-eye"></i></a> ' +
              '<a class="icon-btn" title="Edit" href="' + BASE + '/pages/toolform.php?id=' + encodeURIComponent(item.id) + '"><i class="fa-solid fa-pen"></i></a> ' +
              '<a class="icon-btn tool-delete" title="Delete" data-id="' + esc(item.id) + '" data-name="' + esc(item.name) + '" href="javascript:void(0)"><i class="fa-solid fa-trash"></i></a>' +
            '</td></tr>';
        }).join('');
      }

      function applyFilters() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var status = statusFilter.value;
        var filtered = allRows.filter(function (item) {
          if (status && stateOf(item) !== status) return false;
          if (!q) return true;
          var hay = ((item.name || '') + ' ' + (item.id || '')).toLowerCase();
          return hay.indexOf(q) !== -1;
        });
        pager.setData(filtered);
      }

      function apiUrlFor(tab) {
        return { raw: '/api/rawmaterials.php', finished: '/api/finishedinventory.php', tools: '/api/tools.php' }[tab];
      }

      function load() {
        renderHead();
        fetch(BASE + apiUrlFor(TAB), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            allRows = data.rawMaterials || data.finishedInventory || data.tools || [];
            applyFilters();
          })
          .catch(function () { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load inventory.</div></td></tr>'; });
      }

      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.raw-delete, .fin-delete, .tool-delete');
        if (!btn) return;
        e.preventDefault(); e.stopPropagation();
        var id = btn.dataset.id, name = btn.dataset.name;
        var api = btn.classList.contains('raw-delete') ? '/api/rawmaterials.php' : (btn.classList.contains('fin-delete') ? '/api/finishedinventory.php' : '/api/tools.php');
        ppConfirm('Delete "' + name + '"? This cannot be undone.', { title: 'Delete Record?', label: 'Delete' }).then(function (ok) {
          if (!ok) return;
          fetch(BASE + api + '?id=' + encodeURIComponent(id), {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': window.CSRF_TOKEN || '' }
          }).then(function (r) { return r.json().then(function (d) { return { ok: r.ok, body: d }; }); })
            .then(function (res) {
              if (!res.ok) { alert(res.body.error || 'Delete failed.'); return; }
              load();
            })
            .catch(function () { alert('Delete failed.'); });
        });
      });

      [searchInput, statusFilter].forEach(function (el) {
        el.addEventListener('input', applyFilters);
        el.addEventListener('change', applyFilters);
      });

      load();
    })();
    </script>
<?php else: ?>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="invMsSearch" class="list-search-box" placeholder="Search by SO No., customer or material…" autocomplete="off"></div>
      </div>
    </div></div>
    <div class="card-pp card-flush">
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr>
          <th style="width:45px">S.No</th><th>SO No.</th><th>Customer</th><th style="min-width:180px">Material</th>
          <th style="white-space:nowrap">On Hand</th><th style="white-space:nowrap">Current Stock</th><th style="width:100px;text-align:right">Actions</th>
        </tr></thead>
        <tbody id="invMsTbody"><tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="invMsPager"></div>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var tbody = document.getElementById('invMsTbody');
      var pager = ppClientPaginate(document.getElementById('invMsPager'), function (items, start) { render(items, start); }, { perPage: 10 });
      var allRows = [];
      var searchInput = document.getElementById('invMsSearch');

      function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
      function num(n) { n = Math.round((Number(n) || 0) * 1000) / 1000; return String(n); }

      function render(list, start) {
        if (!list.length) {
          var msg = allRows.length ? 'No customer-supplied material matches your search' : 'No customer-supplied material currently in stores &mdash; use Store Inventory on a Material Supply entry once it\'s received';
          tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">' + msg + '</div></td></tr>';
          return;
        }
        tbody.innerHTML = list.map(function (o, idx) {
          var soLink = o.soId ? ('<a href="' + BASE + '/pages/saleorderdetail.php?id=' + encodeURIComponent(o.soId) + '" style="color:inherit;text-decoration:none">' + esc(o.soId) + '</a>') : '-';
          var grnUrl = BASE + '/pages/grn.php?tab=grn&source=ms&q=' + encodeURIComponent(o.soId);
          return '<tr>' +
            '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
            '<td class="mono">' + soLink + '</td>' +
            '<td>' + esc(o.customerName || '-') + '</td>' +
            '<td>' + esc(o.item) + '</td>' +
            '<td class="mono">' + num(o.qty) + ' ' + esc(o.unit) +
              (o.incoming > 0 ? ('<div style="font-size:10.5px;color:var(--pp-blue);font-weight:600">+' + num(o.incoming) + ' on order</div>') : '') + '</td>' +
            '<td class="mono" style="font-weight:700">' + num(o.currentStock) + ' ' + esc(o.unit) + '</td>' +
            '<td style="text-align:right"><a class="btn-soft" href="' + esc(grnUrl) + '" style="text-decoration:none;font-size:11px">View GRNs</a></td>' +
            '</tr>';
        }).join('');
      }

      function applyFilters() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var filtered = !q ? allRows : allRows.filter(function (o) {
          var hay = ((o.soId || '') + ' ' + (o.item || '') + ' ' + (o.customerName || '')).toLowerCase();
          return hay.indexOf(q) !== -1;
        });
        pager.setData(filtered);
      }

      function load() {
        fetch(BASE + '/api/inventory.php?source=ms', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) { allRows = data.onHand || []; applyFilters(); })
          .catch(function () { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">Could not load inventory.</div></td></tr>'; });
      }

      searchInput.addEventListener('input', applyFilters);

      load();
    })();
    </script>
<?php endif; ?>
<?php layout_end();
