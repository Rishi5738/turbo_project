<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('readyfordispatch');

$co = current_company();
$jcId = get('dispatchJcId') ?: (get('id') ?: post('dispatchJcId'));
$j = production_jobcard($jcId);
if (!$j) {
    flash_error('Job Card not found');
    redirect(url('readyfordispatch'));
}
if (($j['stages']['Dispatch']['status'] ?? '') === 'done') {
    flash_error($jcId . ' has already been dispatched');
    redirect(url('readyfordispatch'));
}
if (($j['stages']['Final Inspection']['status'] ?? '') !== 'done') {
    flash_error($jcId . ' has not cleared Final Inspection yet');
    redirect(url('readyfordispatch'));
}
$so = !empty($j['soId']) ? db_find('saleOrders', $j['soId']) : null;
$comp = production_component_for($j, $so);
$fiEntries = $j['stages']['Final Inspection']['entries'] ?? [];
$lastFi = $fiEntries ? end($fiEntries) : [];
// Same cap as the Job Card Dispatch tab: never more than actually passed QC, and never more than the
// customer's own ordered Qty, even if surplus stock exists from overproduction at Machining.
$avail = production_dispatch_remaining($j);
$defCustomer = production_customer_name($so);
$defProduct = $so['item'] ?? ($j['item'] ?? '');
$defDrawing = ($so['drawingNo'] ?? '') ?: (($comp['drawingNo'] ?? '') ?: ($lastFi['drawingNumber'] ?? ''));

if (is_post()) {
    csrf_verify();
    $vehicle = post('rdVehicle');
    $errs = production_check_numbers(['rdQty' => ['Quantity dispatched', true]]);
    $errs = array_merge($errs, production_check_text(['rdPartName' => 'Part name', 'rdVehicle' => 'Vehicle number', 'rdDriver' => 'Driver name'], 100));
    if ($vehicle === '') $errs[] = 'Vehicle number is required';
    if (post('rdDate') !== '' && !production_valid_date(post('rdDate'))) $errs[] = 'Please enter a valid dispatch date';
    if (!in_array(post('rdMachine'), array_merge([''], production_logged_machines()), true)) $errs[] = 'Selected machine is not valid';
    if (!$errs && post_num('rdQty') <= 0) $errs[] = 'Quantity dispatched must be greater than zero';
    // Same ceiling as the Job Card Dispatch tab: can't dispatch more than has actually passed Final
    // Inspection, and never more than the customer's own ordered Qty even if surplus stock exists.
    if (!$errs && post_num('rdQty') > $avail + 0.0001) $errs[] = 'Quantity dispatched cannot exceed the customer\'s ordered quantity still to dispatch (' . round($avail, 2) . ' Pcs)';
    if ($errs) {
        foreach ($errs as $m) flash_error($m);
    } else {
        db_tx(function () use ($jcId, $vehicle, $defCustomer, $defProduct, $defDrawing) {
            $j = production_jobcard($jcId);
            $j['stages']['Dispatch']['entries'] = $j['stages']['Dispatch']['entries'] ?? [];
            $j['stages']['Dispatch']['entries'][] = ['id' => uid('E'), 'date' => post('rdDate') ?: today(), 'customerName' => $defCustomer,
                'productName' => $defProduct, 'drawingNumber' => $defDrawing, 'partName' => post('rdPartName'),
                'machineSelect' => post('rdMachine'), 'qtyProduced' => post_num('rdQty'), 'vehicleNo' => $vehicle, 'driverName' => post('rdDriver')];
            if (($j['stages']['Dispatch']['status'] ?? 'pending') === 'pending') $j['stages']['Dispatch']['status'] = 'in-progress';
            production_complete_stage($j, 'Dispatch');
            db_save('jobCards', $j);
            // A dispatch draws down Finished Goods stock (Final Inspection's PASSED qty is what adds to it) - it never adds.
            production_deduct_finished_stock($defProduct, post_num('rdQty'));
        });
        flash_success($jcId . ' marked as dispatched');
        redirect(url('readyfordispatch'));
    }
}

$v = fn($k, $d) => is_post() ? post($k) : $d;
layout_start('readyfordispatch');
?>
    <div class="page-head"><div><h3>Record Dispatch — <?= h($jcId) ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?><input type="hidden" name="dispatchJcId" value="<?= h($jcId) ?>">
      <div class="row g-3">
        <div class="col-6"><label class="form-label">CUSTOMER NAME</label><input class="form-control" name="rdCustomerName_view" value="<?= h($defCustomer) ?>" readonly></div>
        <div class="col-6"><label class="form-label">PRODUCT NAME</label><input class="form-control" name="rdProductName_view" value="<?= h($defProduct) ?>" readonly></div>
        <div class="col-6"><label class="form-label">DRAWING NUMBER</label><input class="form-control" name="rdDrawingNo_view" value="<?= h($defDrawing) ?>" readonly></div>
        <div class="col-6"><label class="form-label">PART NAME</label><input class="form-control" name="rdPartName" placeholder="Part name" value="<?= h($v('rdPartName', ($comp['name'] ?? '') ?: ($lastFi['partName'] ?? ''))) ?>"></div>
        <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="rdDate" value="<?= h($v('rdDate', today())) ?>"></div>
        <div class="col-6"><label class="form-label">MACHINE</label><?= production_logged_machine_select('rdMachine', is_post() ? post('rdMachine') : '') ?></div>
        <div class="col-4"><label class="form-label">QTY DISPATCHED</label><input type="number" step="any" min="0" class="form-control" name="rdQty" value="<?= h($v('rdQty', $avail)) ?>"></div>
        <div class="col-4"><label class="form-label">VEHICLE NO. *</label><input class="form-control" name="rdVehicle" placeholder="TN-38-AB-1234" value="<?= h($v('rdVehicle', '')) ?>"></div>
        <div class="col-4"><label class="form-label">DRIVER NAME</label><input class="form-control" name="rdDriver" placeholder="Driver name" value="<?= h($v('rdDriver', '')) ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Mark Dispatched</button>
        <a class="btn-soft" href="<?= h(url('readyfordispatch')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
<?php layout_end();
