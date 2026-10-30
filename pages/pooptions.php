<?php
// JSON endpoint behind editable "add new" dropdowns across the app (add / rename / delete). POST only.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

header('Content-Type: application/json');
function po_out(array $j, int $code = 200): void { http_response_code($code); echo json_encode($j); exit; }

if (!is_post()) po_out(['error' => 'POST only'], 405);
if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) po_out(['error' => 'Session expired, refresh the page.'], 400);

$key = post('key');
$action = post('action');
$value = trim(preg_replace('/\s+/u', ' ', post('value')));
$old = post('old');
$id = post('id');
$co = current_company();
$same = fn($a, $b) => mb_strtolower($a) === mb_strtolower($b);

if (in_array($action, ['add', 'rename'], true)) {
    if ($value === '') po_out(['error' => 'Value cannot be empty'], 422);
    if (mb_strlen($value) > 150) po_out(['error' => 'Keep it under 150 characters'], 422);
}

if ($key === 'vendor') {
    $vendors = db_scoped('vendors');
    $dup = fn($skipId = null) => (bool)array_filter($vendors, fn($v) => $v['id'] !== $skipId && $same((string)($v['name'] ?? ''), $value));
    $newValue = $id;
    if ($action === 'add') {
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('V');
        db_save('vendors', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'phone' => '', 'material' => '', 'gstin' => '',
            'openingBalance' => 0, 'address' => '', 'termsConditions' => '']);
    } elseif ($action === 'rename') {
        $v = purchasing_company_vendor($id);
        if (!$v) po_out(['error' => 'Vendor not found'], 404);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('vendors', array_merge($v, ['name' => $value]));
    } elseif ($action === 'delete') {
        $v = purchasing_company_vendor($id);
        if (!$v) po_out(['error' => 'Vendor not found'], 404);
        if (purchasing_po_count($v['id']) > 0 || db_where('outsourcePOs', 'vendorId', $v['id']) || db_where('returns', 'vendorId', $v['id']))
            po_out(['error' => 'This vendor has purchase orders, returns or outsource POs linked to it'], 422);
        db_delete('vendors', $v['id']);
    } else po_out(['error' => 'Unknown action'], 400);
    $list = db_scoped('vendors');
    usort($list, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($v) => ['v' => $v['id'], 't' => (string)($v['name'] ?? '')], $list)]);
}

if ($key === 'shift') {
    // Quick-add from pages/empform.php's Shift dropdown only ever captures a name (the full Start/End
    // Time + Duration fields live on pages/shiftform.php) - a new shift this way gets the same sensible
    // default times as that form's own blank "Add Shift Pattern" (08:00-20:00, 12 hrs), editable later
    // from Shift Master. Rename only ever touches the name, same as every other key here.
    $shifts = db_scoped('shiftPatterns');
    $dup = fn($skipId = null) => (bool)array_filter($shifts, fn($s) => $s['id'] !== $skipId && $same((string)($s['name'] ?? ''), $value));
    $find = function ($sid) use ($shifts) { foreach ($shifts as $s) if ($s['id'] === $sid) return $s; return null; };
    $newValue = $id;
    if ($action === 'add') {
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('SH');
        db_save('shiftPatterns', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'startTime' => '08:00', 'endTime' => '20:00', 'hours' => 12]);
    } elseif ($action === 'rename') {
        $s = $find($id);
        if (!$s) po_out(['error' => 'Shift not found'], 404);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('shiftPatterns', array_merge($s, ['name' => $value]));
    } elseif ($action === 'delete') {
        $s = $find($id);
        if (!$s) po_out(['error' => 'Shift not found'], 404);
        $inUse = false;
        foreach (db_scoped('employees') as $emp) if (($emp['shiftId'] ?? '') === $s['id']) { $inUse = true; break; }
        if ($inUse) po_out(['error' => 'This shift is assigned to one or more employees'], 422);
        db_delete('shiftPatterns', $s['id']);
    } else po_out(['error' => 'Unknown action'], 400);
    $list = db_scoped('shiftPatterns');
    usort($list, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($s) => ['v' => $s['id'], 't' => (string)($s['name'] ?? '') . ' (' . ($s['startTime'] ?? '') . '-' . ($s['endTime'] ?? '') . ')'], $list)]);
}

if ($key === 'machining') {
    require_once __DIR__ . '/../includes/modules/production.php';
    $all = db_scoped('machines');
    // 'all' scope (Final Inspection / Dispatch pickers) sees and refreshes every machine type;
    // the default 'machining' scope (the Machining-stage picker) stays limited to type=Machining.
    $scope = post('scope') === 'all' ? 'all' : 'machining';
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($m) => $m['id'] !== $skipId && $same((string)($m['name'] ?? ''), $value));
    $find = function ($mid) use ($all) { foreach ($all as $m) if ($m['id'] === $mid) return $m; return null; };
    $newValue = $id;
    if ($action === 'add') {
        $group = post('group');
        if (!in_array($group, ['CNC', 'VMC', 'Other'], true)) po_out(['error' => 'Unknown group'], 400);
        // keep the machine in its column: "13" -> "CNC-13" ('Other' has no naming convention to enforce)
        if ($group !== 'Other' && stripos($value, $group) !== 0) $value = $group . '-' . $value;
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('MC');
        db_save('machines', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'type' => 'Machining', 'status' => 'running', 'defaultOperationNo' => null]);
    } elseif ($action === 'rename') {
        $m = $find($id);
        if (!$m) po_out(['error' => 'Machine not found'], 404);
        if (production_machine_group((string)$m['name']) !== 'Other' && production_machine_group($value) !== production_machine_group((string)$m['name']))
            po_out(['error' => 'Name must start with ' . production_machine_group((string)$m['name']) . ' to stay in this column'], 422);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('machines', array_merge($m, ['name' => $value]));
    } elseif ($action === 'delete') {
        $m = $find($id);
        if (!$m) po_out(['error' => 'Machine not found'], 404);
        foreach (db_scoped('jobCards') as $j) foreach (($j['stages'] ?? []) as $st) foreach (($st['entries'] ?? []) as $en)
            if (in_array($id, array_map('trim', explode(',', (string)($en['machineId'] ?? ''))), true) || ($en['machineSelect'] ?? null) === $id)
                po_out(['error' => 'This machine is used in logged job card entries'], 422);
        db_delete('machines', $id);
    } else po_out(['error' => 'Unknown action'], 400);
    // re-fetch after the write above ($all was a pre-mutation snapshot, only valid for the dup/find checks
    $respMachines = $scope === 'all' ? db_scoped('machines') : production_stage_machines('Machining');
    po_out(['ok' => true, 'value' => $newValue, 'options' => production_machine_pick_options($respMachines)]);
}

if ($key === 'machine') {
    require_once __DIR__ . '/../includes/modules/production.php';
    $type = post('type');
    if (!in_array($type, ['Cutting', 'Forging', 'Machining'], true)) po_out(['error' => 'Unknown machine type'], 400);
    $all = db_scoped('machines');
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($m) => $m['id'] !== $skipId && $same((string)($m['name'] ?? ''), $value));
    $find = function ($mid) use ($all) { foreach ($all as $m) if ($m['id'] === $mid) return $m; return null; };
    $newValue = $id;
    if ($action === 'add') {
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('MC');
        db_save('machines', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'type' => $type, 'status' => 'running', 'defaultOperationNo' => null]);
    } elseif ($action === 'rename') {
        $m = $find($id);
        if (!$m) po_out(['error' => 'Machine not found'], 404);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('machines', array_merge($m, ['name' => $value]));
    } elseif ($action === 'delete') {
        $m = $find($id);
        if (!$m) po_out(['error' => 'Machine not found'], 404);
        foreach (db_scoped('jobCards') as $j) foreach (($j['stages'] ?? []) as $st) foreach (($st['entries'] ?? []) as $en)
            if (in_array($id, array_map('trim', explode(',', (string)($en['machineId'] ?? ''))), true))
                po_out(['error' => 'This machine is used in logged job card entries'], 422);
        db_delete('machines', $id);
    } else po_out(['error' => 'Unknown action'], 400);
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($m) => ['v' => $m['id'], 't' => (string)($m['name'] ?? '')], production_stage_machines($type))]);
}

if ($key === 'expcat') {
    require_once __DIR__ . '/../includes/modules/accounts.php';
    $all = array_values(array_filter(accounts_heads(), fn($h) => ($h['type'] ?? '') === 'expense'));
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($h) => $h['id'] !== $skipId && $same((string)($h['name'] ?? ''), $value));
    $newValue = $id;
    if ($action === 'add') {
        if (mb_strlen($value) > 150) po_out(['error' => 'Keep it under 150 characters'], 422);
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('AH');
        db_save('accountHeads', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'type' => 'expense', 'openingBalance' => 0, 'openingBalanceType' => 'debit']);
    } elseif ($action === 'rename') {
        $h = accounts_company_head($id, ['expense']);
        if (!$h) po_out(['error' => 'Category not found'], 404);
        if (mb_strlen($value) > 150) po_out(['error' => 'Keep it under 150 characters'], 422);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('accountHeads', array_merge($h, ['name' => $value]));
    } elseif ($action === 'delete') {
        $h = accounts_company_head($id, ['expense']);
        if (!$h) po_out(['error' => 'Category not found'], 404);
        if (db_where('expenses', 'categoryAccountId', $id) || db_where('journalEntries', 'accountId', $id))
            po_out(['error' => 'This category has expenses or journal entries linked to it'], 422);
        db_delete('accountHeads', $id);
    } else po_out(['error' => 'Unknown action'], 400);
    $list = array_values(array_filter(accounts_heads(), fn($h) => ($h['type'] ?? '') === 'expense'));
    usort($list, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($h) => ['v' => $h['id'], 't' => (string)($h['name'] ?? '')], $list)]);
}

if ($key === 'assetcat') {
    $all = db_all('assetCategories');
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($c) => $c['id'] !== $skipId && $same((string)($c['name'] ?? ''), $value));
    $find = function ($cid) use ($all) { foreach ($all as $c) if ($c['id'] === $cid) return $c; return null; };
    $newValue = $id;
    if ($action === 'add') {
        if (mb_strlen($value) > 100) po_out(['error' => 'Keep it under 100 characters'], 422);
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('AC');
        db_save('assetCategories', ['id' => $newValue, 'name' => $value]);
    } elseif ($action === 'rename') {
        $c = $find($id);
        if (!$c) po_out(['error' => 'Category not found'], 404);
        if (mb_strlen($value) > 100) po_out(['error' => 'Keep it under 100 characters'], 422);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('assetCategories', array_merge($c, ['name' => $value]));
    } elseif ($action === 'delete') {
        $c = $find($id);
        if (!$c) po_out(['error' => 'Category not found'], 404);
        $n = count(db_where('assets', 'categoryId', $id));
        if ($n) po_out(['error' => $n . ' asset(s) use this category'], 422);
        db_delete('assetCategories', $id);
    } else po_out(['error' => 'Unknown action'], 400);
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($c) => ['v' => $c['id'], 't' => (string)($c['name'] ?? '')], db_all('assetCategories'))]);
}

if ($key === 'msource') {
    $custom = ms_custom_sources();
    $reserved = ['vendor', 'customer'];
    $taken = fn($x, $skip = null) => in_array(mb_strtolower($x), $reserved, true) || (bool)array_filter($custom, fn($c) => $c !== $skip && $same($c, $x));
    if ($action === 'add') {
        if ($taken($value)) po_out(['error' => '"' . $value . '" already exists'], 422);
        $custom[] = $value;
    } elseif ($action === 'rename') {
        if (!in_array($id, $custom, true)) po_out(['error' => 'Built-in sources cannot be renamed'], 422);
        if ($taken($value, $id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        $custom = array_map(fn($c) => $c === $id ? $value : $c, $custom);
    } elseif ($action === 'delete') {
        if (!in_array($id, $custom, true)) po_out(['error' => 'Built-in sources cannot be deleted'], 422);
        $custom = array_values(array_filter($custom, fn($c) => $c !== $id));
    } else po_out(['error' => 'Unknown action'], 400);
    setting_set('materialSources', array_values($custom));
    po_out(['ok' => true, 'value' => $value, 'options' => ms_source_options()]);
}

if ($key === 'customer') {
    $all = db_scoped('customers');
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($c) => $c['id'] !== $skipId && $same((string)($c['name'] ?? ''), $value));
    $newValue = $id;
    if ($action === 'add') {
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_tx(function () use ($co, $value, &$newValue) {
            $newValue = sales_next_customer_id();
            if (db_find('customers', $newValue)) throw new RuntimeException('Customer id clash, please retry');
            db_save('customers', ['id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'contactPerson' => '', 'email' => '', 'phone' => '', 'altPhone' => '',
                'gstin' => '', 'pan' => '', 'address' => '', 'city' => '', 'state' => '', 'pincode' => '', 'shippingAddress' => '', 'creditLimit' => 0,
                'creditPeriod' => 0, 'paymentTerms' => '', 'openingBalance' => 0, 'notes' => '', 'outstanding' => 0, 'createdDate' => today()]);
        });
    } elseif ($action === 'rename') {
        $c = purchasing_company_customer($id);
        if (!$c) po_out(['error' => 'Customer not found'], 404);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('customers', array_merge($c, ['name' => $value]));
    } elseif ($action === 'delete') {
        $c = purchasing_company_customer($id);
        if (!$c) po_out(['error' => 'Customer not found'], 404);
        if ($deps = sales_customer_deps($c['id'])) po_out(['error' => 'This customer has ' . implode(', ', $deps) . ' linked to it'], 422);
        db_delete('customers', $c['id']);
    } else po_out(['error' => 'Unknown action'], 400);
    $list = db_scoped('customers');
    usort($list, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($c) => ['v' => $c['id'], 't' => (string)($c['name'] ?? '')], $list)]);
}

if ($key === 'material') {
    // Add / rename / delete Material Master straight from the dropdown (used by both the Vendor form's
    // own Supply List select and the Purchase Order line select - the latter posts the currently
    // selected 'vendor', so a newly added material is also linked into that vendor's Item / Material
    // Supply List, mirroring purchasing_link_vendor_material()'s auto-link on PO save). No dependency
    // check on delete, matching this app's existing Material Master delete (pages/inventory.php's raw
    // tab has none either).
    $all = db_scoped('rawMaterials');
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($m) => $m['id'] !== $skipId && $same((string)($m['name'] ?? ''), $value));
    $newValue = $id;
    if ($action === 'add') {
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newValue = uid('RM');
        db_save('rawMaterials', [
            'id' => $newValue, 'companyId' => $co['id'], 'name' => $value, 'unit' => 'Kg',
            'currentStock' => 0, 'reorderLevel' => 0, 'highStockLevel' => 0, 'dailyAvg' => 0,
        ]);
        $vendorId = trim((string)post('vendor'));
        if ($vendorId !== '' && purchasing_company_vendor($vendorId)) {
            purchasing_link_vendor_material($co['id'], $vendorId, $newValue);
        }
    } elseif ($action === 'rename') {
        $m = purchasing_company_material($id);
        if (!$m) po_out(['error' => 'Material not found'], 404);
        if ($dup($id)) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('rawMaterials', array_merge($m, ['name' => $value]));
    } elseif ($action === 'delete') {
        $m = purchasing_company_material($id);
        if (!$m) po_out(['error' => 'Material not found'], 404);
        db_delete('rawMaterials', $m['id']);
        $newValue = '';
    } else po_out(['error' => 'Unknown action'], 400);
    $list = db_scoped('rawMaterials');
    usort($list, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($m) => ['v' => $m['id'], 't' => (string)($m['name'] ?? ''), 'u' => (string)($m['unit'] ?? '')], $list)]);
}

if ($key === 'opno') {
    require_once __DIR__ . '/../includes/modules/production.php';
    $nums = production_op_numbers();
    $n = (int)$value;
    if (in_array($action, ['add', 'rename'], true) && (!ctype_digit($value) || $n < 1 || $n > 999)) po_out(['error' => 'Enter a whole number from 1 to 999'], 422);
    $newValue = (string)$n;
    if ($action === 'add') {
        if (in_array($n, $nums, true)) po_out(['error' => production_ordinal($n) . ' Operation already exists'], 422);
        $nums[] = $n;
    } elseif ($action === 'rename') {
        $o = (int)$id;
        if (!in_array($o, $nums, true)) po_out(['error' => 'Option not found'], 404);
        if ($n !== $o && in_array($n, $nums, true)) po_out(['error' => production_ordinal($n) . ' Operation already exists'], 422);
        $nums = array_map(fn($x) => $x === $o ? $n : $x, $nums);
    } elseif ($action === 'delete') {
        $o = (int)$id;
        if (!in_array($o, $nums, true)) po_out(['error' => 'Option not found'], 404);
        if (count($nums) <= 1) po_out(['error' => 'At least one operation must remain'], 422);
        $nums = array_values(array_filter($nums, fn($x) => $x !== $o));
    } else po_out(['error' => 'Unknown action'], 400);
    $nums = array_values(array_unique($nums)); sort($nums);
    setting_set('operationNos', $nums);
    po_out(['ok' => true, 'value' => $newValue, 'options' => array_map(fn($x) => ['v' => (string)$x, 't' => production_ordinal($x) . ' Operation'], $nums)]);
}

if ($key === 'processtype') {
    require_once __DIR__ . '/../includes/modules/production.php';
    $all = db_scoped('processTypes');
    $dup = fn($skipId = null) => (bool)array_filter($all, fn($m) => $m['id'] !== $skipId && $same((string)($m['name'] ?? ''), $value));
    $find = function ($idOrName) use ($all) {
        foreach ($all as $m) if (($m['id'] ?? '') === $idOrName || ($m['name'] ?? '') === $idOrName) return $m;
        return null;
    };
    $pickValue = $value;
    if ($action === 'add') {
        $group = post('group');
        if ($group && in_array($group, ['CNC', 'VMC', 'Other'], true)) {
            if ($group !== 'Other' && stripos($value, $group) !== 0) {
                $value = $group . ' ' . ltrim($value, '- ');
            }
        }
        if ($dup()) po_out(['error' => '"' . $value . '" already exists'], 422);
        $newId = uid('PT');
        db_save('processTypes', ['id' => $newId, 'companyId' => $co['id'], 'name' => $value, 'expectedPerHour' => 0]);
        $pickValue = $value;
    } elseif ($action === 'rename') {
        $m = $find($id ?: $old);
        if (!$m) po_out(['error' => 'Process type not found'], 404);
        if ($dup($m['id'])) po_out(['error' => '"' . $value . '" already exists'], 422);
        db_save('processTypes', array_merge($m, ['name' => $value]));
        $pickValue = $value;
    } elseif ($action === 'delete') {
        $m = $find($id ?: $old);
        if (!$m) po_out(['error' => 'Process type not found'], 404);
        db_delete('processTypes', $m['id']);
        $pickValue = '';
    } else po_out(['error' => 'Unknown action'], 400);
    $list = db_scoped('processTypes');
    po_out(['ok' => true, 'value' => $pickValue, 'options' => production_process_type_pick_options($list)]);
}

if ($key === 'saleitem') {
    $opts = sales_item_options();
    $custom = array_values((array)setting_get('customItemOptions', []));
    $hidden = array_values((array)setting_get('saleItemHidden', []));
    $exists = fn($x, $skip = null) => (bool)array_filter($opts, fn($o) => $o !== $skip && $same($o, $x));
    $unhide = function ($x) use (&$hidden, $same) { $hidden = array_values(array_filter($hidden, fn($h) => !$same($h, $x))); };
    if ($action === 'add') {
        if ($exists($value)) po_out(['error' => '"' . $value . '" already exists'], 422);
        $custom[] = $value; $unhide($value);
    } elseif ($action === 'rename') {
        if (!in_array($old, $opts, true)) po_out(['error' => 'Option not found'], 404);
        if ($exists($value, $old)) po_out(['error' => '"' . $value . '" already exists'], 422);
        $hidden[] = $old; $custom[] = $value; $unhide($value);
    } elseif ($action === 'delete') {
        if (!in_array($old, $opts, true)) po_out(['error' => 'Option not found'], 404);
        $hidden[] = $old;
    } else po_out(['error' => 'Unknown action'], 400);
    setting_set('customItemOptions', array_values(array_unique($custom)));
    setting_set('saleItemHidden', array_values(array_unique($hidden)));
    po_out(['ok' => true, 'value' => $value, 'options' => array_map(fn($o) => ['v' => $o, 't' => $o], sales_item_options())]);
}

po_out(['error' => 'Unknown list'], 400);
