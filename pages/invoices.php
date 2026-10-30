<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_login();

$co = current_company();

// Delete. Legacy left the customer's outstanding inflated; here the unpaid balance is removed from it.
// An invoice that has payment receipts cannot be deleted (delete the receipts first, which reverses them).
function billing_invoice_receipts(string $invId): array { return db_where('paymentReceipts', 'invoiceId', $invId); }

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $inv = db_find('invoices', post('id'));
    if (!$inv || ($inv['companyId'] ?? '') !== $co['id']) {
        flash_error('Invoice not found.');
    } elseif (billing_invoice_receipts($inv['id'])) {
        flash_error('Invoice ' . $inv['id'] . ' has payment receipts. Delete those payments first.');
    } else {
        db_tx(function () use ($inv) {
            $cust = billing_customer($inv['customerId'] ?? null);
            if ($cust) {
                $bal = max(0, billing_money(billing_payable($inv) - ($inv['paidAmount'] ?? 0)));
                $cust['outstanding'] = max(0, billing_money(($cust['outstanding'] ?? 0) - $bal));
                db_save('customers', $cust);
            }
            accounts_remove_entries('invoice', $inv['id']);
            db_delete('invoices', $inv['id']);
        });
        flash_success('Invoice deleted');
    }
    redirect(url('invoices'));
}

$all = db_scoped('invoices');

if (get('export') === 'csv') {
    // One row per line item (matching the invoice form's Line Items table). Invoice-level fields
    // (Bill No., Customer, dates, totals, etc.) are shown only on that invoice's first line row
    // and left blank on the rest, so they're not repeated for every item of a multi-item invoice.
    $rows = [];
    foreach ($all as $inv) {
        $cust = billing_customer($inv['customerId'] ?? null);
        $total = (float)($inv['total'] ?? 0);
        $paid = (float)($inv['paidAmount'] ?? 0);
        $balance = billing_payable($inv) - $paid;
        $invFields = [
            ($inv['billNo'] ?? '') ?: $inv['id'],
            $inv['id'],
            fmt_date($inv['date'] ?? ''),
            $cust ? $cust['name'] : '',
            $cust['gstin'] ?? '',
            $cust['phone'] ?? '',
            $inv['poNo'] ?? '',
            $inv['dcId'] ?? '',
            $inv['paymentTerms'] ?? '',
            fmt_date($inv['dueDate'] ?? '')
        ];
        $trailFields = [
            $total,
            $inv['materialAmount'] ?? 0,
            billing_payable($inv),
            $paid,
            $balance,
            $inv['vehicleNo'] ?? '',
            $inv['status'] ?? ''
        ];
        $blankInvFields = array_fill(0, count($invFields), '');
        $blankTrailFields = array_fill(0, count($trailFields), '');
        $lines = (!empty($inv['lineItems']) && is_array($inv['lineItems'])) ? array_values($inv['lineItems']) : [[
            'item' => $inv['item'] ?? '', 'hsn' => $inv['hsn'] ?? '', 'qty' => $inv['qty'] ?? 0,
            'rate' => $inv['rate'] ?? 0, 'gstPct' => 0, 'amount' => $inv['amount'] ?? 0,
        ]];
        $first = true;
        foreach ($lines as $l) {
            $qty = (float)($l['qty'] ?? 0);
            $rate = (float)($l['rate'] ?? 0);
            $amount = isset($l['amount']) ? (float)$l['amount'] : round($qty * $rate, 2);
            $rows[] = array_merge($first ? $invFields : $blankInvFields, [
                $l['item'] ?? '',
                $l['hsn'] ?? '',
                $qty,
                $rate,
                (float)($l['gstPct'] ?? 0),
                $amount
            ], $first ? $trailFields : $blankTrailFields);
            $first = false;
        }
    }
    csv_download($co['code'] . '_Invoices.csv', [
        'Bill / Invoice No.', 'System Ref ID', 'Invoice Date', 'Customer', 'Customer GSTIN',
        'Customer Phone', 'Client PO Ref', 'Delivery Challan Ref', 'Payment Terms', 'Due Date',
        'Item Description', 'HSN Code', 'Qty', 'Rate (₹)', 'GST %', 'Line Amount (₹)',
        'Total Amount (₹)', 'Material Cost (₹)', 'Payable Amount (₹)', 'Paid Amount (₹)',
        'Balance Due (₹)', 'Vehicle No.', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $inv) {
        $cust = billing_customer($inv['customerId'] ?? null);
        $rows[] = [$i + 1, h(($inv['billNo'] ?? '') ?: $inv['id']), h($cust ? $cust['name'] : '-'), h($inv['item'] ?? '-'), h($inv['qty'] ?? 0), h(inr($inv['amount'] ?? 0)), h(inr($inv['gst'] ?? 0)), h(inr($inv['total'] ?? 0)), h(inr($inv['paidAmount'] ?? 0)), h(billing_status_label($inv['status'] ?? '-'))];
    }
    print_document('Invoice List', ['#', 'Bill No.', 'Customer', 'Item', 'Qty', 'Amount', 'GST', 'Total', 'Paid', 'Status'], $rows);
}

// Customer invoice bill — pick a customer, then print all their invoices
if (get('export') === 'custbill') {
    $custId = get('custId');
    if ($custId) {
        // Print all invoices for this customer — each as a full Tax Invoice on its own A4 page
        $custName = billing_customer($custId)['name'] ?? 'Customer';
        $invList = array_values(array_filter($all, fn($inv) => ($inv['customerId'] ?? '') === $custId));
        $body = !$invList
            ? '<div style="text-align:center;padding:40px;font-size:14px;color:#666;">No invoices found for this customer.</div>'
            : implode('', array_map(fn($inv) => billing_invoice_sheet_html($inv, $co), $invList));
        pdf_stream('Invoices - ' . $custName, $body, billing_invoice_css());
    }

    // Show customer picker
    $customers = db_scoped('customers');
    // Group invoices by customerId for counts and totals
    $custStats = [];
    foreach ($all as $inv) {
        $cid = $inv['customerId'] ?? '';
        if (!$cid) continue;
        if (!isset($custStats[$cid])) $custStats[$cid] = ['count' => 0, 'total' => 0, 'payable' => 0, 'paid' => 0];
        $custStats[$cid]['count']++;
        $custStats[$cid]['total'] += (float)($inv['total'] ?? 0);
        $custStats[$cid]['payable'] += billing_payable($inv);
        $custStats[$cid]['paid']  += (float)($inv['paidAmount'] ?? 0);
    }
    // Only show customers who have invoices
    $custWithInv = array_filter($customers, fn($c) => isset($custStats[$c['id']]));
    usort($custWithInv, fn($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invoice Bill — Select Customer</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
  *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:'Inter',-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:#1a1a2e;background:#f3f4f8;min-height:100vh;-webkit-font-smoothing:antialiased;}
  /* ── Topbar ── */
  .topbar{height:58px;padding:0 32px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;gap:0;background:#fff;position:sticky;top:0;z-index:20;box-shadow:0 1px 4px rgba(0,0,0,.06);}
  .topbar-back{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border:1.5px solid #d1d5db;border-radius:8px;color:#374151;text-decoration:none;font-size:12px;font-weight:600;transition:all .15s;white-space:nowrap;}
  .topbar-back:hover{background:#fff5f5;border-color:#c0392b;color:#c0392b;}
  .topbar-divider{width:1px;height:24px;background:#e5e7eb;margin:0 20px;}
  .topbar-icon{width:32px;height:32px;background:linear-gradient(135deg,#c0392b,#e74c3c);border-radius:8px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:13px;margin-right:10px;flex-shrink:0;box-shadow:0 2px 6px rgba(192,57,43,.3);}
  .topbar-info{display:flex;flex-direction:column;}
  .topbar-title{font-size:14.5px;font-weight:700;color:#111;line-height:1.2;}
  .topbar-sub{font-size:11.5px;color:#4b5563;line-height:1.3;margin-top:2px;font-weight:500;}
  .topbar-company{margin-left:auto;font-size:12px;font-weight:600;color:#374151;background:#f9fafb;border:1px solid #d1d5db;border-radius:6px;padding:4px 10px;white-space:nowrap;}
  /* ── Page body ── */
  .page-body{padding:20px 24px;max-width:1400px;margin:0 auto;}
  /* ── Summary strip ── */
  .summary-strip{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:20px;}
  .summary-card{background:#fff;border-radius:10px;padding:14px 18px;border:1.5px solid #e5e7eb;display:flex;align-items:center;gap:12px;box-shadow:0 1px 3px rgba(0,0,0,.04);}
  .summary-card-icon{width:40px;height:40px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
  .sc-blue .summary-card-icon{background:#eff6ff;color:#2563eb;}
  .sc-green .summary-card-icon{background:#f0fdf4;color:#16a34a;}
  .sc-amber .summary-card-icon{background:#fffbeb;color:#d97706;}
  .sc-red .summary-card-icon{background:#fef2f2;color:#dc2626;}
  .summary-card-lbl{font-size:10.5px;color:#475569;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;font-weight:700;}
  .summary-card-val{font-size:19px;font-weight:800;color:#0f172a;line-height:1;letter-spacing:-.3px;font-variant-numeric:tabular-nums;}
  /* ── Toolbar row ── */
  .toolbar-row{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;gap:10px;}
  .section-title{font-size:14.5px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:8px;}
  .count-pill{background:#f1f5f9;color:#334155;border-radius:99px;padding:2px 10px;font-size:11px;font-weight:700;border:1px solid #cbd5e1;}
  /* ── Search ── */
  .search-wrap{position:relative;flex:1;max-width:320px;}
  .search-wrap i{position:absolute;left:10px;top:50%;transform:translateY(-50%);color:#6b7280;font-size:13px;pointer-events:none;}
  .search-box{width:100%;padding:7px 10px 7px 32px;border:1.5px solid #d1d5db;border-radius:8px;font-size:12px;font-family:inherit;outline:none;background:#fff;transition:border-color .15s,box-shadow .15s;color:#111827;font-weight:500;}
  .search-box:focus{border-color:#c0392b;box-shadow:0 0 0 3px rgba(192,57,43,.12);}
  .search-box::placeholder{color:#6b7280;opacity:1;}
  /* ── Grid ── */
  .cust-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;}
  /* ── Customer Card ── */
  .cust-card{background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:0;text-decoration:none;color:#1a1a2e;display:flex;flex-direction:column;overflow:hidden;transition:border-color .2s,box-shadow .2s,transform .15s;box-shadow:0 1px 3px rgba(0,0,0,.04);}
  .cust-card:hover{border-color:#e05046;box-shadow:0 8px 24px rgba(192,57,43,.13);transform:translateY(-2px);}
  .card-accent{height:3px;background:linear-gradient(90deg,#c0392b,#e74c3c);}
  .card-accent.paid{background:linear-gradient(90deg,#16a34a,#22c55e);}
  .card-inner{padding:14px 16px;display:flex;flex-direction:column;gap:12px;flex:1;}
  .card-hd{display:flex;align-items:flex-start;gap:10px;}
  .card-avatar{width:40px;height:40px;border-radius:9px;background:#fde8e6;color:#c0392b;display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:800;flex-shrink:0;letter-spacing:-.5px;}
  .card-avatar.paid{background:#dcfce7;color:#16a34a;}
  .card-name-wrap{flex:1;min-width:0}
  .card-name{font-weight:800;font-size:13.5px;line-height:1.3;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
  .card-gstin{font-size:11px;color:#475569;margin-top:2px;font-family:monospace;font-weight:600;letter-spacing:.3px;}
  .card-city{font-size:11.5px;color:#475569;margin-top:2px;display:flex;align-items:center;gap:4px;font-weight:500;}
  .card-stats{display:grid;grid-template-columns:1fr 1fr 1fr;gap:6px;}
  .stat{background:#f8fafc;border-radius:7px;padding:7px 8px;border:1px solid #e2e8f0;}
  .stat-lbl{font-size:9.5px;text-transform:uppercase;letter-spacing:.05em;color:#475569;margin-bottom:3px;font-weight:700;}
  .stat-val{font-size:13px;font-weight:800;color:#0f172a;line-height:1;letter-spacing:-.2px;font-variant-numeric:tabular-nums;}
  .stat-val.red{color:#dc2626;}
  .stat-val.green{color:#16a34a;}
  .card-ft{display:flex;align-items:center;justify-content:space-between;padding-top:10px;border-top:1px solid #e2e8f0;}
  .inv-badge{display:inline-flex;align-items:center;gap:5px;background:#fef2f2;color:#c0392b;border-radius:99px;padding:3px 9px;font-size:11px;font-weight:700;border:1px solid #fecaca;}
  .inv-badge.paid-badge{background:#f0fdf4;color:#16a34a;border-color:#bbf7d0;}
  .view-btn{display:inline-flex;align-items:center;gap:5px;background:#c0392b;color:#fff;border-radius:7px;padding:6px 12px;font-size:11.5px;font-weight:700;transition:background .15s;letter-spacing:.1px;box-shadow:0 1px 3px rgba(192,57,43,.3);}
  .cust-card:hover .view-btn{background:#a93226;box-shadow:0 2px 6px rgba(192,57,43,.4);}
  .empty{grid-column:1/-1;text-align:center;padding:50px 20px;color:#94a3b8;}
  .empty i{font-size:36px;display:block;margin-bottom:12px;color:#cbd5e1;}
  .empty p{font-size:13.5px;color:#475569;font-weight:600;}
  @media print{body{display:none}}
</style></head>
<body>
  <div class="topbar">
    <a class="topbar-back" href="<?= h(url('invoices')) ?>"><i class="fa-solid fa-arrow-left"></i> Back to Invoices</a>
    <div class="topbar-divider"></div>
    <div class="topbar-icon"><i class="fa-solid fa-file-invoice"></i></div>
    <div class="topbar-info">
      <span class="topbar-title">Invoice Bill</span>
      <span class="topbar-sub">Select a customer to view &amp; print all their invoices</span>
    </div>
    <span class="topbar-company"><i class="fa-solid fa-building" style="margin-right:5px;opacity:.6"></i><?= h($co['name'] ?? '') ?></span>
  </div>

  <div class="page-body">
    <?php
      $totalCusts = count($custWithInv);
      $grandAllTotal = array_sum(array_column($custStats, 'total'));
      $grandAllPayable = array_sum(array_column($custStats, 'payable'));
      $grandAllPaid  = array_sum(array_column($custStats, 'paid'));
      $grandAllBal   = $grandAllPayable - $grandAllPaid;
    ?>
    <!-- Summary strip -->
    <div class="summary-strip">
      <div class="summary-card sc-blue">
        <div class="summary-card-icon"><i class="fa-solid fa-users"></i></div>
        <div class="summary-card-info">
          <div class="summary-card-lbl">Customers</div>
          <div class="summary-card-val"><?= $totalCusts ?></div>
        </div>
      </div>
      <div class="summary-card sc-green">
        <div class="summary-card-icon"><i class="fa-solid fa-indian-rupee-sign"></i></div>
        <div class="summary-card-info">
          <div class="summary-card-lbl">Total Billed</div>
          <div class="summary-card-val">₹<?= h(indian_number($grandAllTotal)) ?></div>
        </div>
      </div>
      <div class="summary-card sc-amber">
        <div class="summary-card-icon"><i class="fa-solid fa-circle-check"></i></div>
        <div class="summary-card-info">
          <div class="summary-card-lbl">Total Received</div>
          <div class="summary-card-val" style="color:#d97706">₹<?= h(indian_number($grandAllPaid)) ?></div>
        </div>
      </div>
      <div class="summary-card sc-red">
        <div class="summary-card-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
        <div class="summary-card-info">
          <div class="summary-card-lbl">Balance Due</div>
          <div class="summary-card-val" style="color:<?= $grandAllBal > 0 ? '#dc2626' : '#16a34a' ?>">₹<?= h(indian_number($grandAllBal)) ?></div>
        </div>
      </div>
    </div>

    <!-- Toolbar row -->
    <div class="toolbar-row">
      <div class="section-title">
        <i class="fa-solid fa-address-card" style="color:#c0392b;font-size:15px"></i>
        Customers
        <span class="count-pill" id="custCount"><?= $totalCusts ?></span>
      </div>
      <div class="search-wrap">
        <i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" class="search-box" id="custSearch" placeholder="Search by customer name…" autocomplete="off">
      </div>
    </div>

    <!-- Customer grid -->
    <div class="cust-grid" id="custGrid">
      <?php foreach ($custWithInv as $c):
        $cid = $c['id'];
        $stats = $custStats[$cid];
        $balance = $stats['payable'] - $stats['paid'];
        $isPaid = $balance <= 0;
        $billUrl = self_url(['export' => 'custbill', 'custId' => $cid]);
        $initials = strtoupper(substr(trim($c['name'] ?? 'C'), 0, 1));
      ?>
      <a class="cust-card" href="<?= h($billUrl) ?>" data-name="<?= h(strtolower($c['name'] ?? '')) ?>">
        <div class="card-accent<?= $isPaid ? ' paid' : '' ?>"></div>
        <div class="card-inner">
          <div class="card-hd">
            <div class="card-avatar<?= $isPaid ? ' paid' : '' ?>"><?= h($initials) ?></div>
            <div class="card-name-wrap">
              <div class="card-name"><?= h($c['name'] ?? '-') ?></div>
              <?php if (!empty($c['gstin'])): ?><div class="card-gstin"><?= h($c['gstin']) ?></div><?php endif; ?>
              <?php if (!empty($c['city'])): ?><div class="card-city"><i class="fa-solid fa-location-dot" style="font-size:10px;color:#ccc"></i> <?= h($c['city']) ?></div><?php endif; ?>
            </div>
          </div>
          <div class="card-stats">
            <div class="stat">
              <div class="stat-lbl">Invoices</div>
              <div class="stat-val"><?= $stats['count'] ?></div>
            </div>
            <div class="stat">
              <div class="stat-lbl">Total Billed</div>
              <div class="stat-val">₹<?= h(indian_number($stats['total'])) ?></div>
            </div>
            <div class="stat">
              <div class="stat-lbl">Balance Due</div>
              <div class="stat-val <?= $isPaid ? 'green' : 'red' ?>">₹<?= h(indian_number($balance)) ?></div>
            </div>
          </div>
          <div class="card-ft">
            <span class="inv-badge<?= $isPaid ? ' paid-badge' : '' ?>"><i class="fa-solid fa-file-invoice"></i> <?= $stats['count'] ?> invoice<?= $stats['count'] !== 1 ? 's' : '' ?></span>
            <span class="view-btn"><i class="fa-solid fa-print"></i> View &amp; Print</span>
          </div>
        </div>
      </a>
      <?php endforeach; ?>
      <?php if (!$custWithInv): ?>
      <div class="empty">
        <i class="fa-solid fa-users-slash"></i>
        <p>No customers with invoices found.</p>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <script>
    var allCards = document.querySelectorAll('.cust-card');
    var countEl = document.getElementById('custCount');
    document.getElementById('custSearch').addEventListener('input', function() {
      var q = this.value.toLowerCase().trim();
      var vis = 0;
      allCards.forEach(function(card) {
        var show = !q || card.dataset.name.includes(q);
        card.style.display = show ? '' : 'none';
        if (show) vis++;
      });
      countEl.textContent = vis;
    });
  </script>
</body></html>
    <?php exit;
}

layout_start('invoices');

// ---- Search + Status + Invoice Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$dateFrom = (string)get('invFrom', '');
$dateTo = (string)get('invTo', '');
$custNames = [];
foreach (db_scoped('customers') as $c) $custNames[$c['id']] = $c['name'] ?? '';

$filtered = array_values(array_filter($all, function ($inv) use ($q, $status, $dateFrom, $dateTo, $custNames) {
    $st = $inv['status'] ?? 'unpaid';
    if ($status !== '' && $st !== $status) return false;
    $id = (string)($inv['date'] ?? '');
    if ($dateFrom !== '' && ($id === '' || $id < $dateFrom)) return false;
    if ($dateTo !== '' && ($id === '' || $id > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower((($inv['billNo'] ?? '') ?: ($inv['id'] ?? '')) . ' ' . ($custNames[$inv['customerId'] ?? ''] ?? '') . ' ' . ($inv['item'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Invoices</h3><div class="desc"><?= h($co['name']) ?> &middot; GSTIN: <?= h($co['gstin'] ?? '') ?></div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'custbill'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-invoice me-1" style="color:var(--pp-amber)"></i>Invoice Bill</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('invoiceform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Generate Invoice</a>
      </div>
    </div>

    <?= filter_bar_html('Search by bill no., customer or item…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'unpaid' => 'Unpaid', 'partial-paid' => 'Partial Paid', 'paid' => 'Paid']],
    ], 'q', [], [
        ['param' => 'inv', 'label' => 'Invoice Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Bill No.</th><th>Customer</th><th>Item</th><th>Qty</th><th style="text-align:right">Amount</th><th style="text-align:right">GST</th><th style="text-align:right">Total</th><th style="text-align:right">Paid</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $inv):
            $status2 = $inv['status'] ?? 'unpaid';
            $badgeCls = ['paid' => 'badge-green', 'partial-paid' => 'badge-amber', 'unpaid' => 'badge-red'];
            $detail = url('invoicedetail', ['id' => $inv['id'], 'detailBackView' => 'invoices']);
            $editBillNo = url('editbillnoform', ['editBillNoInvId' => $inv['id'], 'detailBackView' => 'invoices']);
            $ewbUrl = url('ewaybillform', ['invoiceId' => $inv['id']]);
            $printUrl = url('invoicedetail', ['id' => $inv['id'], 'export' => 'print']);
        ?>
          <tr data-href="<?= h($detail) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none"><?= h(($inv['billNo'] ?? '') ?: $inv['id']) ?></a></td>
            <td><strong><?= h($custNames[$inv['customerId'] ?? ''] ?? '-') ?></strong></td>
            <td><?= h($inv['item'] ?? '') ?></td>
            <td class="mono"><?= h($inv['qty'] ?? 0) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($inv['amount'] ?? 0)) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($inv['gst'] ?? 0)) ?></td>
            <td class="mono" style="text-align:right;font-weight:700"><?= h(inr($inv['total'] ?? 0)) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($inv['paidAmount'] ?? 0)) ?></td>
            <td><span class="badge-pp <?= h($badgeCls[$status2] ?? 'badge-stone') ?>"><?= h(billing_status_label($status2)) ?></span></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => $editBillNo],
                  ['label' => 'E-Way Bill', 'icon' => 'fa-road', 'href' => $ewbUrl],
                  ['label' => 'Invoice', 'icon' => 'fa-file-invoice', 'href' => $printUrl],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('invoices'), 'fields' => ['action' => 'delete_confirmed', 'id' => $inv['id']], 'confirm' => 'Delete invoice "' . (($inv['billNo'] ?? '') ?: $inv['id']) . '"? This cannot be undone. The unpaid balance will also be removed from the customer\'s outstanding.', 'confirmTitle' => 'Delete Invoice?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="11"><?= empty_state($q !== '' || $status !== '' ? 'No invoices match your search' : 'No invoices generated yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
