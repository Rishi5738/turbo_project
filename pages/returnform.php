<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$id = purchasing_id('returnEditId');
$r = $id !== '' ? purchasing_require('returns', $id, 'returns', 'Return') : null;
$pos = db_scoped('purchaseOrders');
$materials = purchasing_raw_materials($co['id']);
$materialUnitsForReturn = [];
foreach ($materials as $mu) $materialUnitsForReturn[(string)$mu['id']] = $mu['unit'] ?? 'Kg';
// Per-PO, per-line-item data: a multi-item PO can have several different materials, each with its
// own item name, received (Recv) quantity and rate - every map below is keyed [poId][materialId] (or
// a parallel per-PO list of lines), never a single PO-wide blended value, so each item can be shown
// and returned separately instead of silently collapsing to just one of them.
$poMaterialMap = [];
$poLinesMap = []; // poId -> [{materialId, item, recv, rate}, ...], in PO order
// poId -> materialId -> [{id, remaining}, ...] - the GRN module's own receipt lines with qty still
// available to return (qty - already returned), for the optional "Select GRN" dropdown below. Picking
// one restricts the return to that exact receipt instead of the PO+material's blended Recv total.
$poGrnsMap = [];
foreach ($pos as $p) {
    $ids = [];
    $lines = [];
    foreach (purchasing_po_lines($p) as $line) {
        $materialId = (string)($line['materialId'] ?? '');
        if ($materialId === '') {
            $rm = purchasing_match_raw_material($co['id'], (string)($line['item'] ?? ''), null);
            $materialId = $rm['id'] ?? '';
        }
        if ($materialId === '') continue;
        if (!in_array($materialId, $ids, true)) $ids[] = $materialId;
        $recv = purchasing_po_line_unstocked_qty($p, $materialId);
        $rate = (float)($line['rate'] ?? 0);
        $lines[] = ['materialId' => $materialId, 'item' => (string)($line['item'] ?? ''), 'recv' => $recv, 'rate' => $rate, 'unit' => $materialUnitsForReturn[$materialId] ?? 'Kg'];
    }
    $poMaterialMap[$p['id']] = $ids;
    $poLinesMap[$p['id']] = $lines;

    $grnByMaterial = [];
    foreach (db_where('grn', 'poId', $p['id']) as $g) {
        if (($g['kind'] ?? '') === 'return') continue; // a return's own row isn't a receipt to pick
        $remaining = round((float)($g['qty'] ?? 0) - purchasing_grn_total_returned((string)$g['id']), 3);
        if ($remaining <= 0.0001) continue;
        $grnByMaterial[(string)$g['materialId']][] = ['id' => (string)$g['id'], 'remaining' => $remaining];
    }
    $poGrnsMap[$p['id']] = $grnByMaterial;
}

$form = [
    'poId' => $r['poId'] ?? get('poId'),
    'materialId' => $r['materialId'] ?? '',
    'qty' => $r ? ($r['qty'] ?? '') : '0',
    'amount' => $r ? ($r['debitAmount'] ?? '') : '',
    'reason' => $r['reason'] ?? '',
    'grnId' => $r['grnId'] ?? '',
];

layout_start('returns');
?>
    <div class="page-head"><div><h3><?= $r ? 'Edit Return / Debit Note' : 'New Return / Debit Note' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" id="rtnForm" class="card-pp">
      <?= csrf_field() ?>
      <div id="rtnFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">PURCHASE ORDER</label>
          <select class="form-select" name="rtnPO" id="rtnPO">
            <?php if (!$pos): ?><option value="">No purchase orders available</option><?php endif; ?>
            <?php foreach ($pos as $p): ?><option value="<?= h($p['id']) ?>" <?= $form['poId'] === $p['id'] ? 'selected' : '' ?>><?= h($p['id']) ?> &mdash; <?= h($p['item'] ?? '') ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php if ($r): ?>
        <!-- Editing an existing return is inherently a single record - Raw Material stays a normal,
             interactive dropdown scoped to this PO's own items, each with its own received qty/rate. -->
        <div class="col-12"><label class="form-label">RAW MATERIAL</label>
          <select class="form-select" name="rtnMaterial" id="rtnMaterial">
            <?php if (!$materials): ?><option value="">No raw materials available</option><?php endif; ?>
            <?php foreach ($materials as $m): ?><option value="<?= h($m['id']) ?>" data-name="<?= h($m['name']) ?>" data-unit="<?= h($m['unit'] ?? '') ?>" <?= $form['materialId'] === $m['id'] ? 'selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?>
          </select>
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px">Pre-selected from the selected purchase order - a PO with several items can be returned against any one of them. Quantity reflects the received (Recv) amount for the chosen item, not current stock.</div>
        </div>
        <div class="col-12"><label class="form-label">SELECT GRN (OPTIONAL)</label>
          <select class="form-select" name="rtnGrn" id="rtnGrn">
            <option value="">All receipts (blended Recv total)</option>
          </select>
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px">Pick a specific Goods Receipt Note to restrict and trace this return to that exact receipt, instead of the item's blended Recv total.</div>
        </div>
        <div class="col-6"><label class="form-label">QTY RETURNED (<span id="rtnQtyUnit">Kg</span>) *</label><input type="number" step="any" min="0" class="form-control" name="rtnQty" id="rtnQty" value="<?= h($form['qty']) ?>" placeholder="e.g. 20">
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px" id="rtnQtyHint"></div>
        </div>
        <div class="col-6"><label class="form-label">DEBIT AMOUNT (₹) *</label><input type="number" step="any" min="0" class="form-control" name="rtnAmount" value="<?= h($form['amount']) ?>" placeholder="e.g. 2000"></div>
        <div class="col-12"><label class="form-label">REASON</label><input class="form-control" name="rtnReason" value="<?= h($form['reason']) ?>" placeholder="e.g. Dia out of tolerance"></div>
        <?php else: ?>
        <!-- Creating a new return: every item on the selected PO gets its own card, two per row on
             wide screens (Bootstrap col-md-6, stacking to one column on small screens), each with its
             own Qty Returned, Debit Amount and Reason - items are never blended into one combined
             field. Leaving a card's Qty Returned at 0 simply skips that item; any mix of cards can be
             submitted together. -->
        <div class="col-12">
          <label class="form-label">RAW MATERIAL</label>
          <div class="row g-3" id="rtnItemsRow"></div>
        </div>
        <?php endif; ?>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $r ? 'Save Changes' : 'Raise Return &amp; Generate Debit Note' ?></button>
        <a class="btn-soft" href="<?= h(url('returns')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('rtnForm');
      var errBox = document.getElementById('rtnFormError');
      var isEdit = <?= json_encode((bool)$r) ?>;
      var rtnId = <?= json_encode($r['id'] ?? '') ?>;
      var poMaterialMap = <?= json_encode($poMaterialMap) ?>;
      var poLinesMap = <?= json_encode($poLinesMap) ?>;
      var poGrnsMap = <?= json_encode($poGrnsMap) ?>;

      var poSelect = document.getElementById('rtnPO');

      function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      function postJson(url, method, payload) {
        return fetch(url, {
          method: method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        }).then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); });
      }

      var materialUnitsJs = <?= json_encode($materialUnitsForReturn) ?>;

      <?php if ($r): ?>
      // ---- Edit mode: single record, Raw Material is a normal interactive dropdown ----
      var editOriginalPoId = <?= json_encode($r['poId'] ?? '') ?>;
      var editOriginalMaterialId = <?= json_encode($r['materialId'] ?? '') ?>;
      var editOriginalQty = <?= json_encode((float)($r['qty'] ?? 0)) ?>;
      var editOriginalGrnId = <?= json_encode($r['grnId'] ?? '') ?>;

      var materialSelect = document.getElementById('rtnMaterial');
      var grnSelect = document.getElementById('rtnGrn');
      var qtyInput = form.querySelector('[name="rtnQty"]');
      var qtyHint = document.getElementById('rtnQtyHint');
      var amountInput = form.querySelector('[name="rtnAmount"]');
      var materialOptions = Array.prototype.slice.call(materialSelect.options);

      function lineFor(poId, materialId) {
        var lines = poLinesMap[poId] || [];
        for (var i = 0; i < lines.length; i++) if (lines[i].materialId === materialId) return lines[i];
        return null;
      }

      function currentMaterialUnit() {
        var opt = materialSelect.options[materialSelect.selectedIndex];
        return (opt && opt.dataset.unit) || 'Kg';
      }

      // Repopulates the GRN dropdown for the current PO+material, preserving the original return's
      // own GRN selection (plus its own qty added back) so editing never looks like it lost availability.
      function syncGrnOptions() {
        var grns = (poGrnsMap[poSelect.value] && poGrnsMap[poSelect.value][materialSelect.value]) || [];
        var html = '<option value="">All receipts (blended Recv total)</option>';
        var sameAsOriginal = poSelect.value === editOriginalPoId && materialSelect.value === editOriginalMaterialId;
        grns.forEach(function (g) {
          var remaining = parseFloat(g.remaining) || 0;
          if (sameAsOriginal && g.id === editOriginalGrnId) remaining += editOriginalQty;
          html += '<option value="' + escapeHtml(g.id) + '">' + escapeHtml(g.id) + ' &mdash; ' + remaining + ' ' + currentMaterialUnit() + ' available</option>';
        });
        grnSelect.innerHTML = html;
        if (sameAsOriginal && editOriginalGrnId) grnSelect.value = editOriginalGrnId;
      }

      function currentRecvQty() {
        if (grnSelect.value) {
          var grns = (poGrnsMap[poSelect.value] && poGrnsMap[poSelect.value][materialSelect.value]) || [];
          var g = grns.find(function (x) { return x.id === grnSelect.value; });
          var remaining = g ? (parseFloat(g.remaining) || 0) : 0;
          if (poSelect.value === editOriginalPoId && materialSelect.value === editOriginalMaterialId && grnSelect.value === editOriginalGrnId) remaining += editOriginalQty;
          return remaining;
        }
        var line = lineFor(poSelect.value, materialSelect.value);
        var recv = line ? (parseFloat(line.recv) || 0) : 0;
        if (isEdit && poSelect.value === editOriginalPoId && materialSelect.value === editOriginalMaterialId && !editOriginalGrnId) recv += editOriginalQty;
        return recv;
      }

      function syncMaterialDisplay() {
        var allowed = currentRecvQty();
        var unit = currentMaterialUnit();
        qtyInput.max = allowed > 0 ? allowed : 0;
        document.getElementById('rtnQtyUnit').textContent = unit;
        qtyHint.textContent = allowed > 0 ? ('Allowed: up to ' + allowed + ' ' + unit + ' (received quantity for this item)') : 'No received quantity available to return for this item on this purchase order';
      }

      function filterMaterialsForPO(forceSelect) {
        var allowedIds = poMaterialMap[poSelect.value] || [];
        var visibleOptions = materialOptions.filter(function (o) { return allowedIds.indexOf(o.value) !== -1; });
        var hasMatch = visibleOptions.length > 0;
        materialOptions.forEach(function (o) {
          if (!o.value) return;
          o.hidden = hasMatch && allowedIds.indexOf(o.value) === -1;
        });
        if (hasMatch) {
          var current = materialOptions.find(function (o) { return o.value === materialSelect.value; });
          if (forceSelect || !current || current.hidden) materialSelect.value = visibleOptions[0].value;
        }
        syncGrnOptions();
        syncMaterialDisplay();
      }

      function recalcAmount() {
        var line = lineFor(poSelect.value, materialSelect.value);
        var rate = line ? parseFloat(line.rate) : NaN;
        var qty = parseFloat(qtyInput.value);
        if (!isFinite(rate) || !isFinite(qty) || qty <= 0) return;
        amountInput.value = Math.round(rate * qty * 100) / 100;
      }

      poSelect.addEventListener('change', function () { filterMaterialsForPO(true); recalcAmount(); });
      materialSelect.addEventListener('change', function () { syncGrnOptions(); syncMaterialDisplay(); recalcAmount(); });
      grnSelect.addEventListener('change', function () { syncMaterialDisplay(); });
      qtyInput.addEventListener('input', recalcAmount);
      filterMaterialsForPO(false);

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var recvQty = currentRecvQty();
        var qtyVal = parseFloat(qtyInput.value);
        if (recvQty <= 0) {
          showError('No received quantity (Recv) is available to return for this item on this purchase order.');
          return;
        }
        if (!isFinite(qtyVal) || qtyVal <= 0) {
          showError('Returned quantity must be greater than 0 ' + currentMaterialUnit() + '.');
          return;
        }
        if (qtyVal > recvQty) {
          showError('Returned quantity cannot exceed the received quantity for this item (' + recvQty + ' ' + currentMaterialUnit() + ').');
          return;
        }

        var fd = new FormData(form);
        var payload = {
          poId: fd.get('rtnPO') || '',
          materialId: fd.get('rtnMaterial') || '',
          qty: fd.get('rtnQty') || '',
          amount: fd.get('rtnAmount') || '',
          reason: fd.get('rtnReason') || '',
          grnId: grnSelect.value || ''
        };

        postJson(BASE + '/api/returns.php?id=' + encodeURIComponent(rtnId), 'PUT', payload)
          .then(function (res) {
            if (res.ok) { window.location.href = '<?= url('returns') ?>'; }
            else { showError(res.data.error || 'Could not save the return.'); }
          })
          .catch(function () { showError('Could not save the return. Please check your connection and try again.'); });
      });
      <?php else: ?>
      // ---- Create mode: one card per PO line item (2 per row on wide screens), each with its own
      // Qty Returned, Debit Amount and Reason ----
      var itemsRow = document.getElementById('rtnItemsRow');

      function cardHtml(l) {
        var recv = parseFloat(l.recv) || 0;
        var unit = l.unit || 'Kg';
        var disabled = recv <= 0 ? ' disabled' : '';
        var hint = recv > 0
          ? ('Allowed: up to ' + recv + ' ' + unit + ' (received quantity for this item)')
          : 'No received quantity available to return for this item';
        var grns = poGrnsMap[poSelect.value] && poGrnsMap[poSelect.value][l.materialId] || [];
        var grnOptionsHtml = '<option value="">All receipts (blended Recv total)</option>' + grns.map(function (g) {
          return '<option value="' + escapeHtml(g.id) + '">' + escapeHtml(g.id) + ' &mdash; ' + g.remaining + ' ' + unit + ' available</option>';
        }).join('');
        return '<div class="col-md-6"><div class="card-pp" style="padding:16px;border:1px solid var(--pp-stone-200,#e2e8f0)" data-material="' + escapeHtml(l.materialId) + '" data-rate="' + (parseFloat(l.rate) || 0) + '" data-recv="' + recv + '">' +
          '<div style="font-weight:600;margin-bottom:2px">' + escapeHtml(l.item) + '</div>' +
          '<div style="font-size:11.5px;color:var(--pp-stone-500);margin-bottom:12px">' + recv + ' ' + unit + ' received</div>' +
          (grns.length ? ('<label class="form-label">SELECT GRN (OPTIONAL)</label><select class="form-select rtn-line-grn mb-2">' + grnOptionsHtml + '</select>') : '') +
          '<label class="form-label">QTY RETURNED (' + unit + ') *</label>' +
          '<input type="number" step="any" min="0" max="' + recv + '" class="form-control rtn-line-qty" value="0"' + disabled + '>' +
          '<div style="font-size:11px;color:var(--pp-stone-400);margin-top:3px" class="rtn-line-hint">' + hint + '</div>' +
          '<label class="form-label mt-2">DEBIT AMOUNT (₹) *</label>' +
          '<input type="number" step="any" min="0" class="form-control rtn-line-amount" value="0"' + disabled + '>' +
          '<label class="form-label mt-2">REASON</label>' +
          '<input class="form-control rtn-line-reason" placeholder="e.g. Dia out of tolerance"' + disabled + '>' +
          '</div></div>';
      }

      function renderItems() {
        var lines = poLinesMap[poSelect.value] || [];
        if (!lines.length) {
          itemsRow.innerHTML = '<div class="col-12" style="color:var(--pp-stone-500);font-size:13px">No items with a received quantity on this purchase order.</div>';
          return;
        }
        itemsRow.innerHTML = lines.map(cardHtml).join('');
      }

      function recalcCardAmount(card) {
        var qtyInput = card.querySelector('.rtn-line-qty');
        var amtInput = card.querySelector('.rtn-line-amount');
        var rate = parseFloat(card.dataset.rate);
        var qty = parseFloat(qtyInput.value);
        if (!isFinite(rate) || !isFinite(qty) || qty <= 0) return;
        amtInput.value = Math.round(rate * qty * 100) / 100;
      }

      // Picking a specific GRN restricts that card's own cap to the GRN's own remaining qty instead
      // of the item's blended Recv total across all its receipts.
      function syncCardGrnCap(card) {
        var grnSelectEl = card.querySelector('.rtn-line-grn');
        var qtyInputEl = card.querySelector('.rtn-line-qty');
        var baseRecv = parseFloat(card.dataset.recv) || 0;
        if (!grnSelectEl || !grnSelectEl.value) {
          qtyInputEl.max = baseRecv;
          return;
        }
        var grns = (poGrnsMap[poSelect.value] && poGrnsMap[poSelect.value][card.dataset.material]) || [];
        var g = grns.find(function (x) { return x.id === grnSelectEl.value; });
        qtyInputEl.max = g ? (parseFloat(g.remaining) || 0) : 0;
      }

      poSelect.addEventListener('change', renderItems);
      itemsRow.addEventListener('input', function (e) {
        if (e.target.classList.contains('rtn-line-qty')) recalcCardAmount(e.target.closest('[data-material]'));
      });
      itemsRow.addEventListener('change', function (e) {
        if (e.target.classList.contains('rtn-line-grn')) syncCardGrnCap(e.target.closest('[data-material]'));
      });
      renderItems();

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var lines = [];
        var cards = Array.prototype.slice.call(itemsRow.querySelectorAll('[data-material]'));
        for (var i = 0; i < cards.length; i++) {
          var card = cards[i];
          var qtyVal = parseFloat(card.querySelector('.rtn-line-qty').value);
          if (!isFinite(qtyVal) || qtyVal <= 0) continue;
          var grnSelectEl = card.querySelector('.rtn-line-grn');
          var grnIdVal = grnSelectEl ? grnSelectEl.value : '';
          var recv = parseFloat(card.querySelector('.rtn-line-qty').max) || (parseFloat(card.dataset.recv) || 0);
          var itemName = card.querySelector('div').textContent.trim();
          var cardUnit = materialUnitsJs[card.dataset.material] || 'Kg';
          if (qtyVal <= 0) { showError(itemName + ': returned quantity must be greater than 0 ' + cardUnit + '.'); return; }
          if (recv <= 0) { showError(itemName + ': no received quantity available to return.'); return; }
          if (qtyVal > recv) { showError(itemName + ': returned quantity cannot exceed the available quantity (' + recv + ' ' + cardUnit + ').'); return; }
          var amtVal = parseFloat(card.querySelector('.rtn-line-amount').value);
          if (!isFinite(amtVal) || amtVal < 0) { showError(itemName + ': enter a valid debit amount.'); return; }
          var reasonVal = card.querySelector('.rtn-line-reason').value || '';
          lines.push({ materialId: card.dataset.material, qty: qtyVal, amount: amtVal, reason: reasonVal, grnId: grnIdVal });
        }
        if (!lines.length) {
          showError('Enter a returned quantity for at least one item.');
          return;
        }

        var fd = new FormData(form);
        var payload = {
          poId: fd.get('rtnPO') || '',
          lines: lines
        };

        postJson(BASE + '/api/returns.php', 'POST', payload)
          .then(function (res) {
            if (res.ok) { window.location.href = '<?= url('returns') ?>'; }
            else { showError(res.data.error || 'Could not save the return.'); }
          })
          .catch(function () { showError('Could not save the return. Please check your connection and try again.'); });
      });
      <?php endif; ?>
    })();
    </script>
<?php layout_end();
