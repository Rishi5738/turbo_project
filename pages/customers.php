<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();

// Delete (confirmed via POST)
if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $c = sales_find_scoped('customers', post('id'));
    if (!$c) {
        flash_error('Customer not found.');
    } elseif ($deps = sales_customer_deps($c['id'])) {
        flash_error('Cannot delete "' . ($c['name'] ?? $c['id']) . '": it still has ' . implode(', ', $deps) . '. Delete or reassign those first.');
    } else {
        db_delete('customers', $c['id']);
        flash_success('Customer deleted');
    }
    redirect(url('customers'));
}

$all = db_scoped('customers');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $c) {
        $rows[] = [
            $c['id'] ?? '',
            $c['name'] ?? '',
            $c['type'] ?? 'Company',
            $c['contactPerson'] ?? '',
            $c['phone'] ?? '',
            $c['altPhone'] ?? '',
            $c['email'] ?? '',
            $c['gstin'] ?? '',
            $c['pan'] ?? '',
            $c['address'] ?? '',
            $c['city'] ?? '',
            $c['state'] ?? '',
            $c['pincode'] ?? '',
            $c['shippingAddress'] ?? '',
            $c['shippingCity'] ?? '',
            $c['shippingState'] ?? '',
            $c['shippingPincode'] ?? '',
            $c['creditLimit'] ?? 0,
            $c['creditPeriod'] ?? 0,
            $c['paymentTerms'] ?? '',
            $c['openingBalance'] ?? 0,
            $c['closingBalance'] ?? 0,
            $c['outstanding'] ?? 0,
            $c['notes'] ?? '',
            $c['createdDate'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Customers.csv', [
        'Customer ID', 'Customer Name', 'Type', 'Contact Person', 'Phone', 'Alternate Phone',
        'Email', 'GSTIN', 'PAN', 'Billing Address', 'City', 'State', 'Pincode',
        'Shipping Address', 'Shipping City', 'Shipping State', 'Shipping Pincode',
        'Credit Limit (₹)', 'Credit Period (Days)', 'Payment Terms', 'Opening Balance (₹)',
        'Closing Balance (₹)', 'Outstanding (₹)', 'Notes', 'Created Date'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $c) {
        $out = sales_num($c['outstanding'] ?? 0);
        $rows[] = [
            h($i + 1),
            h(!empty($c['createdDate']) ? fmt_date($c['createdDate']) : '-'),
            h(($c['name'] ?? '') ?: '-'),
            h(($c['type'] ?? '') ?: 'Company'),
            h(($c['contactPerson'] ?? '') ?: '-'),
            h(($c['phone'] ?? '') ?: '-'),
            h(($c['city'] ?? '') ?: '-'),
            '<span style="color:' . ($out > 0 ? '#dc2626' : '#16a34a') . '">' . h(inr($out)) . '</span>'
        ];
    }
    print_document('Customer List', ['#', 'Date', 'Name', 'Type', 'Contact Person', 'Phone', 'City', 'Outstanding'], $rows, '', $co);
}

layout_start('customers');

// ---- Search + Type + Created Date filter ----
$q = trim((string)get('q', ''));
$typeFilter = (string)get('type', '');
$dateFrom = (string)get('createdFrom', '');
$dateTo = (string)get('createdTo', '');
$filtered = array_values(array_filter($all, function ($c) use ($q, $typeFilter, $dateFrom, $dateTo) {
    if ($typeFilter !== '' && ($c['type'] ?? 'Company') !== $typeFilter) return false;
    $created = (string)($c['createdDate'] ?? '');
    if ($dateFrom !== '' && ($created === '' || $created < $dateFrom)) return false;
    if ($dateTo !== '' && ($created === '' || $created > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($c['name'] ?? '') . ' ' . ($c['phone'] ?? '') . ' ' . ($c['altPhone'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Customers</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= count($all) ?> customers</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-pdf me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('customerform')) ?>"><i class="fa-solid fa-plus me-1"></i>Add Customer</a>
      </div>
    </div>

    <?php
    // Pull the filter's Type options from whatever types are actually in use (plus the configured
    // managed list), so a custom type like "Manufacturer" added via the form also shows up here.
    $typeFilterOpts = ['' => 'All Types'];
    foreach (sales_customer_type_options() as $t) $typeFilterOpts[$t] = $t;
    foreach ($all as $c) { $t = ($c['type'] ?? '') ?: 'Company'; if (!isset($typeFilterOpts[$t])) $typeFilterOpts[$t] = $t; }
    ?>
    <?= filter_bar_html('Search by name or mobile…', [
        ['param' => 'type', 'label' => 'Type', 'options' => $typeFilterOpts],
    ], 'q', [], [
        ['param' => 'created', 'label' => 'Created Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <table class="pp-table" style="table-layout:fixed">
        <thead><tr>
          <th style="width:4%">S.No</th>
          <th style="width:14%">Date</th>
          <th style="width:17%">Name</th><th style="width:9%">Type</th><th style="width:15%">Contact Person</th>
          <th style="width:11%">Phone</th><th style="width:10%">City</th>
          <th style="width:11%;text-align:right">Outstanding</th>
          <th style="width:9%;text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $c):
            $out = (float)($c['outstanding'] ?? 0);
            $detail = url('customerdetail', ['id' => $c['id']]);
        ?>
          <tr data-href="<?= h($detail) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td><?= h(!empty($c['createdDate']) ? fmt_date($c['createdDate']) : '-') ?></td>
            <td style="font-weight:700"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none"><?= h($c['name'] ?? '') ?></a></td>
            <?php $ctype = ($c['type'] ?? '') ?: 'Company'; $typeBadgeCls = $ctype === 'Individual' ? 'badge-blue' : ($ctype === 'Company' ? 'badge-green' : 'badge-stone'); ?>
            <td><span class="badge-pp <?= $typeBadgeCls ?>"><?= h($ctype) ?></span></td>
            <td><?= h(($c['contactPerson'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= h(($c['phone'] ?? '') ?: '-') ?></td>
            <td><?= h(($c['city'] ?? '') ?: '-') ?></td>
            <td class="mono" style="text-align:right;color:<?= $out > 0 ? 'var(--pp-red)' : 'var(--pp-green)' ?>;font-weight:700"><?= h(inr($out)) ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('customerform', ['id' => $c['id']])],
                  ['label' => 'Pending Payment', 'icon' => 'fa-triangle-exclamation', 'href' => url('customeroutstanding', ['id' => $c['id']])],
                  ['label' => 'Payment Detail', 'icon' => 'fa-money-check-dollar', 'href' => url('customerpaymentdetail', ['id' => $c['id']])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('customers'), 'fields' => ['action' => 'delete_confirmed', 'id' => $c['id']], 'confirm' => 'Delete "' . ($c['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Customer?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="9"><?= empty_state($q !== '' || $typeFilter !== '' ? 'No customers match your search' : 'No customers added yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
