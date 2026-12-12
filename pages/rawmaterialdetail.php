<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$listUrl = url('inventory', ['tab' => 'raw']);
$r = stock_own('rawMaterials', stock_req_id('rawDetailId'));
if (!$r) {
    flash_error('Material not found');
    redirect($listUrl);
}
$co = current_company();
$u = $r['unit'] ?? '';
$st = stock_raw_state($r);
$low = $st === 'low';
$high = $st === 'high';
$cs = $r['currentStock'] ?? 0;

$poList = purchasing_material_po_history($co['id'], $r['id']);
$receiptHistory = purchasing_material_receipt_history($co['id'], $r['id']);
$poPg = paginate($poList, 10, 'po');
$rcPg = paginate($receiptHistory, 10, 'rc');
$incomingQty = purchasing_material_incoming_qty($co['id'], $r['id']);

layout_start('rawmaterialdetail');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Raw Material — <?= h($r['name']) ?></h3><div class="desc"><?= h($r['id']) ?> &middot; <?= h($co['name']) ?></div></div>
      </div>
      <div class="page-head-right d-flex gap-2">
        <a class="btn-soft" href="<?= h(url('purchaseorders')) ?>" style="text-decoration:none"><i class="fa-solid fa-cart-shopping me-1"></i>Purchase Orders</a>
        <a class="btn btn-pp" href="<?= h(url('grn', ['source' => 'po', 'q' => $r['name'] ?? ''])) ?>" style="text-decoration:none" title="Fix a wrong received quantity here, on its own GRN line - not by overwriting Current Stock directly"><i class="fa-solid fa-pen me-1"></i>Correct a Receipt (GRN)</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card <?= $low ? 'red' : ($high ? 'amber' : 'green') ?>">
        <div class="lbl">Available Stock (On Hand)</div>
        <div class="val"><?= h(stock_in($cs)) ?> <?= h($u) ?></div>
        <div class="sub"><?= $low ? 'Low Stock Warning' : ($high ? 'High Stock Level' : 'Normal Stock') ?></div>
      </div>
      <div class="kpi-card blue">
        <div class="lbl">Incoming On Order</div>
        <div class="val"><?= h(stock_in($incomingQty)) ?> <?= h($u) ?></div>
        <div class="sub"><?= $incomingQty > 0 ? count(array_filter($poList, fn($p) => ($p['status'] ?? '') !== 'received')) . ' pending PO(s)' : 'No pending orders' ?></div>
      </div>
      <div class="kpi-card purple">
        <div class="lbl">Reorder Level</div>
        <div class="val"><?= h(stock_in($r['reorderLevel'] ?? 0)) ?> <?= h($u) ?></div>
        <div class="sub">minimum threshold</div>
      </div>
    </div>

    <!-- Material Specification -->
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-boxes-stacked" style="color:var(--pp-blue)"></i> Material Specification
      </h5>
      <?= stock_detail_grid([
          ['Material ID', h($r['id'])],
          ['Material Name', h($r['name'])],
          ['Unit', h($u)],
          ['Available Stock (On Hand)', '<span class="mono" style="font-weight:700;color:var(--pp-green-dark,#15803d)">' . h(stock_in($cs) . ' ' . $u) . '</span>'],
          ['Incoming (On Order)', '<span class="mono" style="font-weight:600;color:var(--pp-blue)">' . h(stock_in($incomingQty) . ' ' . $u) . '</span>'],
          ['Low Stock Level', '<span class="mono">' . h(stock_in($r['reorderLevel'] ?? 0) . ' ' . $u) . '</span>'],
          ['Stock Status', stock_state_badge($st)],
      ]) ?>
    </div>

    <!-- Stock Inward & Goods Receipt History (GRN) -->
    <div class="card-pp mt-3">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 style="margin-bottom:0"><i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-green)"></i> Stock Inward &amp; Goods Receipt History (GRN)</h6>
        <span class="badge-pp badge-stone"><?= count($receiptHistory) ?> Inward(s) Logged</span>
      </div>
      <div style="font-size:12px;color:var(--pp-stone-500);margin-bottom:10px">
        Log of goods received from suppliers. Each receipt increments this material's available stock in real-time.
      </div>
      <div class="table-responsive">
        <table class="pp-table">
          <thead>
            <tr>
              <th style="width:36px;text-align:center">#</th>
              <th>Receipt / GRN No.</th>
              <th>Date</th>
              <th>PO Reference</th>
              <th>Supplier / Vendor</th>
              <th style="text-align:right">Qty Inward</th>
              <th style="text-align:right">Rate (₹)</th>
              <th style="text-align:right">Total (₹)</th>
              <th>Supplier Inv / DC</th>
              <th>Received By</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$receiptHistory): ?>
            <tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No stock inward receipts logged for this material yet.</div></td></tr>
            <?php else: ?>
            <?php foreach ($rcPg['rows'] as $i => $rc): $i += $rcPg['start']; ?>
            <tr>
              <td class="mono" style="text-align:center;color:var(--pp-stone-400)"><?= $i + 1 ?></td>
              <td class="mono" style="font-weight:600"><?= h($rc['id'] ?? '') ?></td>
              <td><?= h(fmt_date($rc['date'] ?? '')) ?></td>
              <td class="mono"><a href="<?= h(url('purchaseorderdetail', ['id' => $rc['poId']])) ?>" style="text-decoration:none;font-weight:600"><?= h($rc['poId']) ?></a></td>
              <td><?= h($rc['vendorName'] ?? '-') ?></td>
              <td class="mono text-success" style="text-align:right;font-weight:700">+<?= h(stock_in($rc['qty'] ?? 0)) ?> <?= h($u) ?></td>
              <td class="mono" style="text-align:right"><?= h(inr($rc['rate'] ?? 0)) ?></td>
              <td class="mono" style="text-align:right"><?= h(inr($rc['amount'] ?? ((float)($rc['qty'] ?? 0) * (float)($rc['rate'] ?? 0)))) ?></td>
              <td class="mono"><?= h(($rc['invoiceNo'] ?? '') ?: '-') ?></td>
              <td><?= h(($rc['receivedBy'] ?? '') ?: 'Stores') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
        <?= $receiptHistory ? pager_html($rcPg) : '' ?>
      </div>
    </div>

    <!-- Linked Purchase Orders -->
    <div class="card-pp mt-3">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 style="margin-bottom:0"><i class="fa-solid fa-cart-shopping" style="color:var(--pp-blue)"></i> Linked Purchase Orders</h6>
        <a class="btn btn-pp" href="<?= h(url('purchaseorderform')) ?>" style="padding:4px 10px;font-size:11.5px;text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Purchase Order</a>
      </div>
      <div style="font-size:12px;color:var(--pp-stone-500);margin-bottom:10px">
        Orders raised to vendors for purchasing this raw material.
      </div>
      <div class="table-responsive">
        <table class="pp-table">
          <thead>
            <tr>
              <th style="width:36px;text-align:center">#</th>
              <th>PO No.</th>
              <th>Vendor</th>
              <th>Order Date</th>
              <th style="text-align:right">Ordered Qty</th>
              <th style="text-align:right">Received Qty</th>
              <th style="text-align:right">Pending Qty</th>
              <th>Status</th>
              <th style="text-align:right">View</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$poList): ?>
            <tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No purchase orders raised for this raw material yet.</div></td></tr>
            <?php else: ?>
            <?php foreach ($poPg['rows'] as $i => $p): $i += $poPg['start'];
                $st = $p['status'] ?? 'sent';
                $badgeCls = ['received' => 'badge-green', 'partial' => 'badge-amber', 'sent' => 'badge-blue'][$st] ?? 'badge-stone';
            ?>
            <tr>
              <td class="mono" style="text-align:center;color:var(--pp-stone-400)"><?= $i + 1 ?></td>
              <td class="mono"><a href="<?= h(url('purchaseorderdetail', ['id' => $p['id']])) ?>" style="font-weight:600;text-decoration:none"><?= h($p['id']) ?></a></td>
              <td><?= h($p['vendorName'] ?? '-') ?></td>
              <td><?= h(fmt_date($p['orderDate'] ?? '')) ?></td>
              <td class="mono" style="text-align:right"><?= h(stock_in($p['orderedQty'])) ?> <?= h($u) ?></td>
              <td class="mono text-success" style="text-align:right;font-weight:600"><?= h(stock_in($p['receivedQty'])) ?> <?= h($u) ?></td>
              <td class="mono" style="text-align:right;color:<?= $p['pendingQty'] > 0 ? 'var(--pp-amber-dark)' : 'var(--pp-stone-400)' ?>"><?= h(stock_in($p['pendingQty'])) ?> <?= h($u) ?></td>
              <td><span class="badge-pp <?= h($badgeCls) ?>"><?= h(upper($st)) ?></span></td>
              <td style="text-align:right">
                <a href="<?= h(url('purchaseorderdetail', ['id' => $p['id']])) ?>" class="btn-soft" style="padding:2px 8px;font-size:11px;text-decoration:none"><i class="fa-solid fa-eye me-1"></i>View</a>
              </td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
        <?= $poList ? pager_html($poPg) : '' ?>
      </div>
    </div>
<?php layout_end();
