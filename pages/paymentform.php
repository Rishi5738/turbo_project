<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_file_size_label() for the Payment Proof upload
require_login();

$co = current_company();
$editId = get('id');
$edit = $editId !== '' ? billing_require('paymentReceipts', $editId, 'payments') : null;
$oldAmt = $edit ? billing_money($edit['amount'] ?? 0) : 0;
$proofFiles = billing_proof_files($edit ?? []);

$reqInvId = get('invoiceId');
$reqCustId = get('customerId');
$reqTarget = get('target');
$reqAmt = get('amount');

// When editing, the invoice's balance excludes this payment (it is reversed first), so the invoice stays selectable.
$pendingInvoices = [];
foreach (db_scoped('invoices') as $i) {
    if ($edit && $i['id'] === ($edit['invoiceId'] ?? '')) {
        $i['paidAmount'] = max(0, billing_money(($i['paidAmount'] ?? 0) - $oldAmt));
        $pendingInvoices[] = $i;
        continue;
    }
    $bal = billing_money(billing_payable($i) - ($i['paidAmount'] ?? 0));
    if (($i['status'] ?? '') !== 'paid' && $bal > 0.005) {
        $pendingInvoices[] = $i;
    }
}

// Customers of active company with dues or opening balances
$customerDues = [];
foreach (db_scoped('customers') as $c) {
    $out = billing_money($c['outstanding'] ?? 0);
    $open = billing_money($c['openingBalance'] ?? 0);
    if ($out > 0.005 || $open > 0.005) {
        $customerDues[$c['id']] = $c;
    }
}

$targetOptions = [];
$dataMap = [];

// 1. Pending Invoices
foreach ($pendingInvoices as $i) {
    $cust = billing_customer($i['customerId'] ?? null);
    $custName = $cust ? $cust['name'] : 'Unknown Customer';
    $invBal = billing_money(billing_payable($i) - ($i['paidAmount'] ?? 0));
    $custOpen = $cust ? billing_money($cust['openingBalance'] ?? 0) : 0.0;
    $custOut = $cust ? billing_money($cust['outstanding'] ?? 0) : $invBal;

    $amounts = [];
    $amounts[] = [
        'label' => 'Pending Invoice (' . $i['id'] . ') Balance — ' . inr($invBal),
        'value' => (string)$invBal,
        'type' => 'invoice'
    ];
    if ($custOpen > 0.005) {
        $amounts[] = [
            'label' => 'Customer Opening Balance — ' . inr($custOpen),
            'value' => (string)$custOpen,
            'type' => 'opening'
        ];
    }
    if ($custOut > 0.005 && abs($custOut - $invBal) > 0.005 && abs($custOut - $custOpen) > 0.005) {
        $amounts[] = [
            'label' => 'Total Customer Outstanding — ' . inr($custOut),
            'value' => (string)$custOut,
            'type' => 'total'
        ];
    }
    // Also include any other pending invoices for this customer
    foreach ($pendingInvoices as $otherInv) {
        if ($otherInv['id'] !== $i['id'] && ($otherInv['customerId'] ?? '') === ($i['customerId'] ?? '')) {
            $otherBal = billing_money(billing_payable($otherInv) - ($otherInv['paidAmount'] ?? 0));
            $amounts[] = [
                'label' => 'Pending Invoice (' . $otherInv['id'] . ') Balance — ' . inr($otherBal),
                'value' => (string)$otherBal,
                'type' => 'other_invoice'
            ];
        }
    }

    $item = [
        'id' => $i['id'],
        'type' => 'invoice',
        'invoiceId' => $i['id'],
        'customerId' => $i['customerId'] ?? '',
        'customerName' => $custName,
        'label' => $i['id'] . ' — ' . $custName . ' — Balance ' . inr($invBal),
        'invBalance' => $invBal,
        'openingBalance' => $custOpen,
        'custOutstanding' => $custOut,
        'defaultAmount' => $invBal,
        'amounts' => $amounts
    ];
    $targetOptions[] = $item;
    $dataMap[$i['id']] = $item;
}

// 2. Opening Balances / Direct dues for customers
foreach ($customerDues as $c) {
    $custOpen = billing_money($c['openingBalance'] ?? 0);
    $custOut = billing_money($c['outstanding'] ?? 0);
    $key = 'opening:' . $c['id'];

    if ($custOpen > 0.005) {
        $amounts = [];
        $amounts[] = [
            'label' => 'Customer Opening Balance — ' . inr($custOpen),
            'value' => (string)$custOpen,
            'type' => 'opening'
        ];
        // Check if customer has any pending invoices
        $custInvs = array_filter($pendingInvoices, fn($pi) => ($pi['customerId'] ?? '') === $c['id']);
        foreach ($custInvs as $ci) {
            $ciBal = billing_money(billing_payable($ci) - ($ci['paidAmount'] ?? 0));
            $amounts[] = [
                'label' => 'Pending Invoice (' . $ci['id'] . ') Balance — ' . inr($ciBal),
                'value' => (string)$ciBal,
                'type' => 'invoice'
            ];
        }
        if ($custOut > 0.005 && abs($custOut - $custOpen) > 0.005) {
            $amounts[] = [
                'label' => 'Total Customer Outstanding — ' . inr($custOut),
                'value' => (string)$custOut,
                'type' => 'total'
            ];
        }

        $item = [
            'id' => $key,
            'type' => 'opening',
            'invoiceId' => '',
            'customerId' => $c['id'],
            'customerName' => $c['name'],
            'label' => '[Opening Balance] ' . $c['name'] . ' — Balance ' . inr($custOpen),
            'invBalance' => 0.0,
            'openingBalance' => $custOpen,
            'custOutstanding' => $custOut,
            'defaultAmount' => $custOpen,
            'amounts' => $amounts
        ];
        $targetOptions[] = $item;
        $dataMap[$key] = $item;
    }
}

// Resolve initial selection
$selectedKey = '';
if ($edit) {
    $selectedKey = !empty($edit['invoiceId']) ? $edit['invoiceId'] : ('opening:' . ($edit['customerId'] ?? ''));
} elseif ($reqTarget && isset($dataMap[$reqTarget])) {
    $selectedKey = $reqTarget;
} elseif ($reqInvId && isset($dataMap[$reqInvId])) {
    $selectedKey = $reqInvId;
} elseif ($reqCustId) {
    // Check if target for this customer exists (invoice first, then closing)
    foreach ($targetOptions as $to) {
        if ($to['customerId'] === $reqCustId) {
            $selectedKey = $to['id'];
            break;
        }
    }
}

if ($selectedKey === '' && !empty($targetOptions)) {
    $selectedKey = $targetOptions[0]['id'];
}

$activeItem = $dataMap[$selectedKey] ?? null;

$defaultAmt = '';
if ($edit) {
    $defaultAmt = (string)$oldAmt;
} elseif ($reqAmt !== null && $reqAmt !== '') {
    $defaultAmt = (string)billing_money((float)$reqAmt);
} elseif ($activeItem) {
    $defaultAmt = (string)$activeItem['defaultAmount'];
}

$f = [
    'targetId' => $selectedKey,
    'invoiceId' => $activeItem['invoiceId'] ?? '',
    'customerId' => $activeItem['customerId'] ?? '',
    'amount' => $defaultAmt,
    'tdsPercent' => $edit['tdsPercent'] ?? 0,
    'mode' => $edit['mode'] ?? 'NEFT',
    'refNo' => $edit['refNo'] ?? ''
];

layout_start('payments');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Payment Receipt' : 'Record Payment Receipt' ?></h3><div class="desc"><?= h($edit ? $edit['id'] : $co['name']) ?></div></div></div>
    <div class="card-pp">
      <div id="payFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <form method="post" id="payForm">
<?php if ($edit): ?>        <input type="hidden" name="id" value="<?= h($edit['id']) ?>">
<?php endif; ?>
        <div class="row g-3">
          <div class="col-12"><label class="form-label">SELECT INVOICE / OUTSTANDING *</label>
            <select class="form-select" name="targetId" id="invSelect">
<?php foreach ($targetOptions as $to): ?>
              <option value="<?= h($to['id']) ?>"<?= $to['id'] === $f['targetId'] ? ' selected' : '' ?>><?= h($to['label']) ?></option>
<?php endforeach; if (!$targetOptions): ?>
              <option value="">No pending invoices or outstanding balances available for receipt</option>
<?php endif; ?>
            </select>
          </div>
          <div class="col-md-6 col-12">
            <label class="form-label">SELECT OUTSTANDING AMOUNT *</label>
            <select class="form-select" id="amtDropdown">
<?php
// Grouped (not just listed flat) so "Total Customer Outstanding" / "Customer Opening Balance" read as
// clearly separate from a specific pending invoice's own balance, instead of blending into one list -
// bucketed by type rather than relying on array order, since 'total' and 'other_invoice' entries don't
// actually arrive in that same grouped order (see the amounts-building loop above).
$amountGroupLabels = ['invoice' => 'Invoice', 'other_invoice' => 'Invoice', 'opening' => 'Opening Balance', 'total' => 'Outstanding'];
if ($activeItem && !empty($activeItem['amounts'])):
    $curAmt = (float)$f['amount'];
    $hasMatched = false;
    $amountGroups = [];
    foreach ($activeItem['amounts'] as $opt) {
        $amountGroups[$amountGroupLabels[$opt['type']] ?? 'Other'][] = $opt;
    }
    foreach ($amountGroups as $groupLabel => $groupOpts):
?>
              <optgroup label="<?= h($groupLabel) ?>">
<?php
        foreach ($groupOpts as $opt):
            $isSel = false;
            if ($opt['value'] !== 'custom' && abs((float)$opt['value'] - $curAmt) < 0.01 && !$hasMatched) {
                $isSel = true;
                $hasMatched = true;
            }
?>
                <option value="<?= h($opt['value']) ?>"<?= $isSel ? ' selected' : '' ?>><?= h($opt['label']) ?></option>
<?php
        endforeach;
?>
              </optgroup>
<?php
    endforeach;
endif;
?>
            </select>
          </div>
          <div class="col-md-6 col-12">
            <label class="form-label">AMOUNT (₹) *</label>
            <input type="number" class="form-control" name="amount" id="payAmount" value="<?= h($f['amount']) ?>" step="any" placeholder="Enter or select amount">
            <div class="mt-1" style="font-size:11.5px;color:var(--pp-stone-400)">Invoice / Outstanding Amount: <span class="mono" id="payInvoiceAmountLbl">₹0</span></div>
          </div>
          <div class="col-md-6 col-12">
            <label class="form-label">TDS PERCENTAGE (%)</label>
            <input type="number" class="form-control" name="tdsPercent" id="payTdsPercent" list="tdsPercentOptions" value="<?= h($f['tdsPercent']) ?>" step="any" min="0" max="100" placeholder="e.g. 2">
            <datalist id="tdsPercentOptions">
              <option value="0"></option>
              <option value="1"></option>
              <option value="2"></option>
              <option value="5"></option>
              <option value="10"></option>
            </datalist>
            <!-- TDS Amount is never its own field to fill in - it's always just TDS % of Amount,
                 computed server-side too (billing_tds_amount()) - shown here as plain text, not a
                 second input box, right under the percentage it's derived from. -->
            <div class="mt-1" style="font-size:11.5px;color:var(--pp-stone-400)">TDS Amount: <span class="mono" id="payTdsAmount">₹0</span></div>
          </div>
          <div class="col-md-6 col-12">
            <label class="form-label">AMOUNT RECEIVED (₹)</label>
            <input type="text" class="form-control" id="payReceivedAmount" readonly value="₹0">
          </div>
          <div class="col-md-6 col-12">
            <label class="form-label">BALANCE OUTSTANDING AFTER THIS RECEIPT (₹)</label>
            <input type="text" class="form-control" id="payBalanceAfter" readonly value="₹0">
          </div>
          <div class="col-md-6 col-12"><label class="form-label">MODE</label><select class="form-select" name="mode"><?= options_html(['NEFT', 'UPI', 'Cash', 'Cheque'], $f['mode']) ?></select></div>
          <div class="col-md-6 col-12"><label class="form-label">REFERENCE NO.</label><input class="form-control" name="refNo" value="<?= h($f['refNo']) ?>" placeholder="Transaction reference"></div>
          <div class="col-12 mt-2" id="payProofHeading"><div class="nav-section" style="margin:0 0 4px">Payment Proof</div></div>
          <div class="col-12" id="payProofSection">
            <input type="file" class="form-control" name="payProof" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt,.ppt,.pptx,.zip" multiple data-filepicker data-max-bytes="2097152">
            <div class="mt-2" style="font-size:11.5px;color:var(--pp-stone-400)" id="payProofExisting">
<?php if ($proofFiles): foreach ($proofFiles as $idx => $pf): ?>
              <div class="d-flex justify-content-between align-items-center py-1" style="border-bottom:1px solid var(--pp-stone-100)">
                <div style="font-size:12px"><i class="fa-solid fa-file-invoice me-1" style="color:var(--pp-stone-400)"></i><?php if ($edit): $pvU = url('paymentdetail', ['id' => $edit['id'], 'proof' => 1, 'proofIdx' => $idx, 'mode' => 'preview']); ?><a href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h(url('paymentdetail', ['id' => $edit['id'], 'proof' => 1, 'proofIdx' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($pf['name'] ?? '') ?>" style="color:inherit"><?= h($pf['name'] ?? '') ?></a><?php else: ?><?= h($pf['name'] ?? '') ?><?php endif; ?> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($pf['size'] ?? 0)) ?>)</span></div>
                <label style="font-size:12px;cursor:pointer"><input type="checkbox" class="pay-proof-remove" name="removeProof[]" value="<?= (int)$idx ?>"> Remove</label>
              </div>
<?php endforeach; endif; ?>
              <div class="mt-1">PDF, JPG, PNG or other common document formats. Max 2 MB per file.</div>
            </div>
          </div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit" id="submitBtn"<?= (!$targetOptions && !$edit) ? ' disabled' : '' ?>><?= $edit ? 'Save Changes' : 'Record Payment' ?></button>
          <a class="btn-soft" href="<?= h(url('payments')) ?>" data-cancel onclick="if (window.history.length > 1) { window.history.back(); return false; }" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('payForm');
      var errBox = document.getElementById('payFormError');
      var editId = <?= json_encode($edit ? $edit['id'] : null) ?>;
      var proofFileCount = <?= json_encode(count($proofFiles)) ?>;
      var DATA_MAP = <?= json_encode($dataMap) ?>;
      var invSelect = document.getElementById('invSelect');
      var amtDropdown = document.getElementById('amtDropdown');
      var amtInput = document.getElementById('payAmount');
      var tdsPercentInput = document.getElementById('payTdsPercent');
      var tdsAmountBox = document.getElementById('payTdsAmount');
      var receivedAmountBox = document.getElementById('payReceivedAmount');
      var balanceAfterBox = document.getElementById('payBalanceAfter');
      var invoiceAmountLbl = document.getElementById('payInvoiceAmountLbl');

      function inrFmt(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }

      // Whatever's actually picked in "Select Outstanding Amount" (a specific invoice's own balance,
      // the customer's total outstanding, etc.) - not always the single largest figure across the
      // whole item, which used to make "Invoice / Outstanding Amount" and "Balance Outstanding After
      // This Receipt" show the same number regardless of which option was actually selected.
      function currentOutstanding() {
        if (amtDropdown && amtDropdown.value !== '') {
          var selected = parseFloat(amtDropdown.value);
          if (!isNaN(selected)) return selected;
        }
        var item = DATA_MAP[invSelect ? invSelect.value : ''];
        if (!item) return 0;
        return Math.max(item.invBalance || 0, item.custOutstanding || 0);
      }

      function recalcTds() {
        var amt = parseFloat(amtInput.value) || 0;
        var pct = parseFloat(tdsPercentInput.value) || 0;
        if (pct < 0) pct = 0;
        if (pct > 100) pct = 100;
        var tdsAmt = Math.round((amt * pct / 100) * 100) / 100;
        var received = Math.round((amt - tdsAmt) * 100) / 100;
        var outstanding = currentOutstanding();
        var balanceAfter = Math.max(0, Math.round((outstanding - amt) * 100) / 100);

        invoiceAmountLbl.textContent = inrFmt(outstanding);
        tdsAmountBox.textContent = inrFmt(tdsAmt);
        receivedAmountBox.value = inrFmt(received);
        balanceAfterBox.value = inrFmt(balanceAfter);
      }

      if (tdsPercentInput) tdsPercentInput.addEventListener('input', recalcTds);

      function updateAmountDropdown() {
        if (!invSelect || !amtDropdown) return;
        var item = DATA_MAP[invSelect.value];
        amtDropdown.innerHTML = '';
        if (!item || !item.amounts || !item.amounts.length) {
          amtDropdown.innerHTML = '<option value="">No amounts available</option>';
          return;
        }

        var currentAmt = parseFloat(amtInput.value) || 0;
        var matchedOption = false;

        // Same grouping the server-rendered dropdown uses (see paymentform.php's own $amountGroupLabels) -
        // bucketed by type, not array order, so "Total Customer Outstanding" / "Customer Opening Balance"
        // still read as clearly separate from a specific invoice's own balance after a live re-render.
        var AMOUNT_GROUP_LABELS = { invoice: 'Invoice', other_invoice: 'Invoice', opening: 'Opening Balance', total: 'Outstanding' };
        var groups = {};
        var groupOrder = [];
        item.amounts.forEach(function (opt) {
          var label = AMOUNT_GROUP_LABELS[opt.type] || 'Other';
          if (!groups[label]) { groups[label] = []; groupOrder.push(label); }
          groups[label].push(opt);
        });
        groupOrder.forEach(function (groupLabel) {
          var og = document.createElement('optgroup');
          og.label = groupLabel;
          groups[groupLabel].forEach(function (opt) {
            var op = document.createElement('option');
            op.value = opt.value;
            op.textContent = opt.label;
            if (Math.abs(parseFloat(opt.value) - currentAmt) < 0.01 && !matchedOption) {
              op.selected = true;
              op.defaultSelected = true;
              matchedOption = true;
            }
            og.appendChild(op);
          });
          amtDropdown.appendChild(og);
        });

        if (!matchedOption) {
          if (amtDropdown.options.length > 0) {
            amtDropdown.selectedIndex = 0;
            amtDropdown.options[0].selected = true;
            amtDropdown.options[0].defaultSelected = true;
            amtInput.value = amtDropdown.options[0].value;
          }
        }
        amtDropdown.dispatchEvent(new Event('change', { bubbles: true }));
      }

      if (amtDropdown) {
        amtDropdown.addEventListener('change', function () {
          if (this.value !== '') {
            amtInput.value = this.value;
          }
          recalcTds();
        });
      }

      if (amtInput) {
        amtInput.addEventListener('input', function () {
          var val = parseFloat(this.value) || 0;
          var item = DATA_MAP[invSelect ? invSelect.value : ''];
          if (item && item.amounts) {
            for (var i = 0; i < amtDropdown.options.length; i++) {
              var opVal = parseFloat(amtDropdown.options[i].value);
              if (!isNaN(opVal) && Math.abs(opVal - val) < 0.01) {
                amtDropdown.selectedIndex = i;
                break;
              }
            }
          }
          recalcTds();
        });
      }

      if (invSelect) {
        invSelect.addEventListener('change', function () {
          var item = DATA_MAP[this.value];
          if (item) {
            amtInput.value = item.defaultAmount;
          }
          updateAmountDropdown();
          recalcTds();
        });
      }

      updateAmountDropdown();
      recalcTds();

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      function readFileAsDataUrl(file) {
        return new Promise(function (resolve, reject) {
          var reader = new FileReader();
          reader.onload = function () { resolve(reader.result); };
          reader.onerror = function () { reject(new Error('Could not read file "' + file.name + '"')); };
          reader.readAsDataURL(file);
        });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var item = DATA_MAP[invSelect ? invSelect.value : ''];

        var payload = {
          invoiceId: item ? (item.invoiceId || '') : '',
          customerId: item ? (item.customerId || '') : '',
          targetId: invSelect ? invSelect.value : '',
          amount: fd.get('amount') || '',
          tdsPercent: fd.get('tdsPercent') || '0',
          mode: fd.get('mode') || '',
          refNo: fd.get('refNo') || ''
        };

        var proofInput = form.querySelector('input[name="payProof"]');
        var proofFiles = proofInput && proofInput.files ? Array.prototype.slice.call(proofInput.files) : [];
        var keepProofs = [];
        for (var pi = 0; pi < proofFileCount; pi++) keepProofs.push(pi);
        form.querySelectorAll('.pay-proof-remove:checked').forEach(function (cb) {
          var v = parseInt(cb.value, 10);
          keepProofs = keepProofs.filter(function (x) { return x !== v; });
        });
        payload.keepProofFiles = keepProofs;

        var submitBtn = form.querySelector('button[type=submit]');
        submitBtn.disabled = true;

        Promise.all(proofFiles.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl };
          });
        })).then(function (newProofFiles) {
          payload.newProofFiles = newProofFiles;
        }).then(function () {
          var url = BASE + '/api/payments.php' + (editId ? '?id=' + encodeURIComponent(editId) : '');
          return fetch(url, {
            method: editId ? 'PUT' : 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
            body: JSON.stringify(payload)
          })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (res) {
              if (res.ok) {
                window.location.href = '<?= url('payments') ?>';
              } else {
                submitBtn.disabled = false;
                showError(res.data.error || 'Could not save the payment.');
              }
            });
        }).catch(function (err) {
          submitBtn.disabled = false;
          showError((err && err.message) || 'Could not save the payment. Please check your connection and try again.');
        });
      });
    })();
    </script>
<?php layout_end();

