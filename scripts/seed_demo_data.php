<?php
/**
 * One-off demo-data seeder for Turbo Hi-Tech Forge (company C1).
 *
 * Adds ~20 new, interlinked records to every business collection, ON TOP of whatever already
 * exists. Never deletes or mutates existing rows (other than the natural side effects of real
 * module functions like receiving goods against a PO, which only touch the records this script
 * itself creates). Run with:
 *
 *   php scripts/seed_demo_data.php
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php'; // pulls sales.php + purchasing.php (+ billing.php + accounts.php)
require_once __DIR__ . '/../includes/modules/hrms.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';
require_once __DIR__ . '/../includes/modules/stock.php';

// ---- fake "logged in, company C1 active" session so db_scoped()/current_company() work from the CLI ----
$_SESSION['userId'] = 'SEED-SCRIPT';
$_SESSION['userName'] = 'Seed Script';
$_SESSION['role'] = 'admin';
$_SESSION['companyIds'] = ['C1'];
$_SESSION['companyId'] = 'C1';

$co = current_company();
if (($co['id'] ?? '') !== 'C1') { fwrite(STDERR, "Could not activate company C1\n"); exit(1); }

echo "Seeding demo data for {$co['name']} ({$co['id']})...\n";

/* ========================================================================
 * Small helpers
 * ======================================================================*/

function rpick(array $a) { return $a[array_rand($a)]; }
function rint(int $min, int $max): int { return random_int($min, $max); }
function rfloat(float $min, float $max, int $dec = 2): float { return round($min + mt_rand() / mt_getrandmax() * ($max - $min), $dec); }

/** Random date between 2026-08-01 and 2026-11-20, as Y-m-d. */
function rdate(): string {
    $start = strtotime('2026-08-01');
    $end = strtotime('2026-11-20');
    return date('Y-m-d', rint($start, $end));
}
/** Random date after $after (Y-m-d), within a few days, capped at 2026-11-21. */
function rdate_after(string $after, int $maxDays = 20): string {
    $t = strtotime($after) + rint(1, $maxDays) * 86400;
    $cap = strtotime('2026-11-21');
    return date('Y-m-d', min($t, $cap));
}

function rgstin(string $state = '33'): string {
    $letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $pan = '';
    for ($i = 0; $i < 5; $i++) $pan .= $letters[rint(0, 25)];
    $pan .= (string)rint(1000, 9999);
    $pan .= $letters[rint(0, 25)];
    return $state . $pan . '1Z' . rint(1, 9);
}
function rpan(string $gstin): string { return substr($gstin, 2, 10); }
function rphone(): string { return (string)rint(70000, 99999) . (string)rint(10000, 99999); }
function rpincode(): string { return (string)rint(600001, 643001); }

$usedNames = [];
/** Unique-ish name from a pool: appends a roman-ish suffix once the pool is exhausted. */
function uname(array $pool, array &$used): string {
    foreach ($pool as $p) if (empty($used[$p])) { $used[$p] = true; return $p; }
    $n = rpick($pool) . ' ' . rint(2, 99);
    $used[$n] = true;
    return $n;
}

/* ========================================================================
 * Name / content pools (Indian forging-manufacturing context)
 * ======================================================================*/

$cities = [
    ['Coimbatore', 'Tamil Nadu', '641006'], ['Chennai', 'Tamil Nadu', '600058'], ['Tiruppur', 'Tamil Nadu', '641604'],
    ['Salem', 'Tamil Nadu', '636004'], ['Erode', 'Tamil Nadu', '638052'], ['Hosur', 'Tamil Nadu', '635126'],
    ['Madurai', 'Tamil Nadu', '625002'], ['Tiruchirappalli', 'Tamil Nadu', '620001'], ['Bengaluru', 'Karnataka', '560058'],
    ['Vellore', 'Tamil Nadu', '632004'], ['Pollachi', 'Tamil Nadu', '642001'], ['Karur', 'Tamil Nadu', '639002'],
];
$firstNames = ['Arun', 'Vijay', 'Karthik', 'Suresh', 'Ramesh', 'Prakash', 'Senthil', 'Mohan', 'Dinesh', 'Naveen',
    'Vignesh', 'Hari', 'Manikandan', 'Praveen', 'Gopal', 'Bala', 'Saravanan', 'Elango', 'Raghu', 'Kannan',
    'Lakshmi', 'Priya', 'Divya', 'Kavitha', 'Meena', 'Revathi', 'Shanthi', 'Deepa'];
$lastNames = ['Kumar', 'Raj', 'Murugan', 'Pandian', 'Moorthy', 'Chandran', 'Subramaniam', 'Venkatesh', 'Rajan', 'Krishnan'];
$companySuffix = ['Industries', 'Engineering Works', 'Forge Pvt Ltd', 'Metal Works', 'Auto Components', 'Fabricators',
    'Precision Industries', 'Steels Pvt Ltd', 'Enterprises', 'Industrial Corporation', 'Manufacturing Co', 'Tech Forge'];
$companyPrefix = ['Sri Lakshmi', 'Jaya', 'Vinayaga', 'Shree Karthik', 'Anand', 'Bharat', 'National', 'Supreme', 'Elite',
    'Modern', 'Universal', 'Classic', 'Prime', 'Royal', 'Southern', 'Global', 'Star', 'Metro', 'Apex', 'Crown'];

function company_name(array $prefix, array $suffix): string { return rpick($prefix) . ' ' . rpick($suffix); }

$rawMaterialNames = ['Mild Steel Round Bar', 'Stainless Steel Coil', 'Aluminium Square Rod', 'Brass Hex Rod',
    'High Carbon Steel Rod', 'Galvanized Iron Sheet', 'Stainless Steel Pipe', 'Aluminium Flat Bar', 'Copper Plate',
    'EN8 Steel Bar', 'EN19 Alloy Steel Rod', 'Spring Steel Strip', 'Nickel Alloy Rod', 'Titanium Rod',
    'Tool Steel Flat', 'Bronze Rod', 'Cast Iron Billet', 'Forging Quality Steel Billet', 'Alloy Steel Round Bar',
    'Carbon Steel Wire Rod', 'Chrome Steel Bar', 'Die Steel Block'];

$finishedItemNames = ['Forged Flange', 'Precision Shaft', 'Gear Blank', 'Bearing Hub', 'Hex Bolt Assembly',
    'Forged Nut', 'Bearing Housing', 'Rear Axle', 'Shaft Coupling', 'Drive Sprocket', 'Transmission Pinion',
    'Steering Yoke', 'Machined Spindle', 'Mounting Bracket', 'V-Belt Pulley', 'Connecting Rod', 'Crankshaft Blank',
    'Hydraulic Valve Body', 'Bush Sleeve', 'Shaft Collar', 'Gearbox Housing', 'CNC Machine Bracket'];

$units = ['Kg', 'pcs', 'Nos', 'Set'];
$departments = ['Production', 'Quality', 'Stores', 'Accounts', 'HR', 'Admin', 'Dispatch', 'Maintenance'];
$designations = ['Machine Operator', 'Forging Supervisor', 'Quality Inspector', 'Store Keeper', 'Accounts Executive',
    'HR Executive', 'Admin Assistant', 'Dispatch Coordinator', 'Maintenance Technician', 'Production Manager',
    'Shift Supervisor', 'CNC Operator', 'Welder', 'Fitter', 'Helper', 'Security Guard', 'Driver', 'Electrician',
    'Store Assistant', 'Safety Officer'];

$counts = []; // collection => count added, for the final report

/* ========================================================================
 * 1. customers (20)
 * ======================================================================*/
$maxCu = 0;
foreach (db_all('customers') as $c) if (preg_match('/^CU-THT-(\d+)$/', (string)$c['id'], $m)) $maxCu = max($maxCu, (int)$m[1]);
$newCustomers = [];
for ($i = 0; $i < 20; $i++) {
    $maxCu++;
    [$city, $state, $pin] = rpick($cities);
    $name = company_name($companyPrefix, $companySuffix);
    $gstin = rgstin();
    $cp = rpick($firstNames) . ' ' . rpick($lastNames);
    $rec = [
        'id' => 'CU-THT-' . $maxCu, 'companyId' => 'C1', 'name' => $name, 'type' => rpick(['Company', 'Individual']),
        'contactPerson' => $cp, 'email' => strtolower(str_replace(' ', '', $cp)) . '@' . strtolower(str_replace([' ', '.'], '', $name)) . '.in',
        'phone' => rphone(), 'altPhone' => rphone(), 'gstin' => $gstin, 'pan' => rpan($gstin),
        'address' => rint(1, 99) . ', Industrial Estate, ' . $city, 'city' => $city, 'state' => $state, 'pincode' => $pin,
        'shippingAddress' => rint(1, 99) . ', SIDCO Industrial Estate, ' . $city, 'shippingCity' => $city,
        'shippingState' => $state, 'shippingPincode' => $pin, 'sameShip' => 1,
        'creditLimit' => rpick([200000, 350000, 500000, 750000, 900000]), 'creditPeriod' => rpick([15, 30, 45, 60, 90]),
        'paymentTerms' => rpick(['Net 30', 'Net 45', 'Net 60', 'Net 90 Days']),
        'notes' => 'Forged components and industrial parts customer.',
        'outstanding' => 0, 'openingBalance' => rpick([0, 5000, 12000, 25000]), 'createdDate' => rdate(),
    ];
    db_save('customers', $rec);
    $newCustomers[] = $rec;
}
$counts['customers'] = count($newCustomers);
echo "customers: " . count($newCustomers) . "\n";

/* ========================================================================
 * 2. vendors (20)
 * ======================================================================*/
$vendorSuffix = ['Steel & Alloy Corporation', 'Metal Traders', 'Industrial Supplies', 'Raw Materials Co',
    'Steel Suppliers', 'Trading Company', 'Metals Pvt Ltd', 'Alloys & Metals', 'Steel Corporation', 'Industrial Traders'];
$newVendors = [];
for ($i = 0; $i < 20; $i++) {
    [$city, $state, $pin] = rpick($cities);
    $name = rpick($companyPrefix) . ' ' . rpick($vendorSuffix);
    $gstin = rgstin();
    $cp = rpick($firstNames) . ' ' . rpick($lastNames);
    $rec = [
        'id' => uid('V'), 'companyId' => 'C1', 'name' => $name, 'contactPerson' => $cp,
        'email' => strtolower(str_replace(' ', '', $cp)) . '@' . strtolower(substr(str_replace([' ', '.'], '', $name), 0, 15)) . '.in',
        'phone' => rphone(), 'altPhone' => rphone(),
        'address' => rint(1, 99) . ', Industrial Estate, ' . $city, 'city' => $city, 'state' => $state, 'pincode' => $pin,
        'shippingAddress' => rint(1, 99) . ', SIDCO Industrial Park, ' . $city, 'shippingCity' => $city,
        'shippingState' => $state, 'shippingPincode' => $pin, 'sameShip' => 0, 'gstin' => $gstin, 'pan' => rpan($gstin),
        'termsConditions' => "Payment within 30 days of invoice submission.\nMaterial quality must match approved specifications.\nDelivery within 7 working days after order confirmation.",
        'openingBalance' => $ob = rpick([0, 25000, 50000, 75000]), 'outstanding' => $ob, 'createdDate' => rdate(),
    ];
    db_save('vendors', $rec);
    $newVendors[] = $rec;
}
$counts['vendors'] = count($newVendors);
echo "vendors: " . count($newVendors) . "\n";

/* ========================================================================
 * 3. rawMaterials (20)
 * ======================================================================*/
$rmUsed = [];
$newRawMaterials = [];
for ($i = 0; $i < 20; $i++) {
    $name = uname($rawMaterialNames, $rmUsed);
    $rec = [
        'id' => uid('RM'), 'companyId' => 'C1', 'name' => $name, 'unit' => 'Kg',
        'currentStock' => 0, 'reorderLevel' => rpick([50, 100, 150, 200]), 'highStockLevel' => rpick([500, 800, 1000, 1500]),
        'dailyAvg' => rint(5, 40),
    ];
    db_save('rawMaterials', $rec);
    $newRawMaterials[] = $rec;
}
$counts['rawMaterials'] = count($newRawMaterials);
echo "rawMaterials: " . count($newRawMaterials) . "\n";

/* ========================================================================
 * 4. vendorMaterials (20) - which vendors supply which raw materials, at what rate
 * ======================================================================*/
$newVendorMaterials = [];
for ($i = 0; $i < 20; $i++) {
    $v = rpick($newVendors);
    $rm = rpick($newRawMaterials);
    $rec = [
        'id' => uid('VM'), 'companyId' => 'C1', 'vendorId' => $v['id'], 'materialId' => $rm['id'],
        'qty' => rint(10, 100), 'rate' => rint(80, 850), 'gstPct' => rpick([0, 5, 12, 18, 28]),
        'createdDate' => rdate(),
    ];
    db_save('vendorMaterials', $rec);
    $newVendorMaterials[] = $rec;
}
$counts['vendorMaterials'] = count($newVendorMaterials);
echo "vendorMaterials: " . count($newVendorMaterials) . "\n";

/* ========================================================================
 * 5. accountHeads (20 new, distinct names)
 * ======================================================================*/
$headDefs = [
    ['Factory Rent', 'expense'], ['Electricity Charges', 'expense'], ['Freight Outward', 'expense'],
    ['Repairs & Maintenance', 'expense'], ['Printing & Stationery', 'expense'], ['Telephone & Internet', 'expense'],
    ['Insurance Charges', 'expense'], ['Transport Charges', 'expense'], ['Bank Charges', 'expense'],
    ['Staff Welfare Expenses', 'expense'], ['Vehicle Maintenance', 'expense'], ['Office Expenses', 'expense'],
    ['Legal & Professional Charges', 'expense'], ['Audit Fees', 'expense'], ['Director Remuneration', 'expense'],
    ['Depreciation', 'expense'], ['Salary Payable', 'liability'], ['TDS Payable', 'liability'],
    ['Interest Income', 'income'], ['Scrap Sales Income', 'income'],
];
$newAccountHeads = [];
foreach ($headDefs as [$name, $type]) {
    $rec = [
        'id' => uid('ACC'), 'companyId' => 'C1', 'name' => $name, 'type' => $type,
        'openingBalance' => 0, 'openingBalanceType' => ($type === 'income' || $type === 'liability') ? 'credit' : 'debit',
    ];
    db_save('accountHeads', $rec);
    $newAccountHeads[] = $rec;
}
$counts['accountHeads'] = count($newAccountHeads);
echo "accountHeads: " . count($newAccountHeads) . "\n";

/* ========================================================================
 * 6. machines (20)
 * ======================================================================*/
$machineTypes = ['Cutting', 'Forging', 'Machining'];
$machineNameByType = [
    'Cutting' => ['Bar Cutting Machine', 'Shearing Machine', 'Bandsaw Cutter', 'Billet Cutter'],
    'Forging' => ['Hydraulic Forging Press', 'Hammer Forging Unit', 'Upsetter Machine', 'Induction Heating Forge'],
    'Machining' => ['CNC Lathe', 'VMC Machining Center', 'CNC Turning Center', 'Drilling Machine'],
];
$newMachines = [];
for ($i = 0; $i < 20; $i++) {
    $type = rpick($machineTypes);
    $rec = [
        'id' => uid('MC'), 'companyId' => 'C1', 'name' => rpick($machineNameByType[$type]) . ' #' . ($i + 1),
        'type' => $type, 'status' => rpick(['running', 'running', 'running', 'idle', 'maintenance']), 'defaultOperationNo' => null,
    ];
    db_save('machines', $rec);
    $newMachines[] = $rec;
}
$counts['machines'] = count($newMachines);
echo "machines: " . count($newMachines) . "\n";

/* ========================================================================
 * 7. finishedInventory (20)
 * ======================================================================*/
$fiUsed = [];
$newFinishedInventory = [];
for ($i = 0; $i < 20; $i++) {
    $name = uname($finishedItemNames, $fiUsed);
    $rec = [
        'id' => uid('FI'), 'companyId' => 'C1', 'name' => $name, 'unit' => 'pcs',
        'currentStock' => rint(0, 150), 'lowStockLevel' => rpick([10, 20, 30]), 'highStockLevel' => rpick([200, 300, 500]),
    ];
    db_save('finishedInventory', $rec);
    $newFinishedInventory[] = $rec;
}
$counts['finishedInventory'] = count($newFinishedInventory);
echo "finishedInventory: " . count($newFinishedInventory) . "\n";

/* ========================================================================
 * 8. tools (20)
 * ======================================================================*/
$toolCategories = STOCK_TOOL_CATEGORIES; // Insert, Drill, Endmill, Tap, Reamer, Boring Bar, Other
$toolNames = ['Carbide Insert', 'HSS Drill Bit', 'Solid Carbide Endmill', 'Tap Set', 'Reamer Tool', 'Boring Bar',
    'Face Mill Cutter', 'Center Drill', 'Parting Tool', 'Thread Mill'];
$newTools = [];
for ($i = 0; $i < 20; $i++) {
    $cat = rpick($toolCategories);
    $rated = rint(80, 300);
    $rec = [
        'id' => uid('TL'), 'companyId' => 'C1', 'status' => 'active', 'name' => rpick($toolNames) . ' ' . ($i + 1),
        'category' => $cat, 'machineType' => rpick(['VMC', 'CNC Lathe', 'Drilling', 'Milling']), 'unit' => 'Pcs',
        'currentStock' => rint(5, 50), 'lowStockLevel' => rint(5, 15), 'highStockLevel' => rint(40, 80),
        'ratedLifeHours' => $rated, 'usedLifeHours' => rint(0, $rated),
    ];
    db_save('tools', $rec);
    $newTools[] = $rec;
}
$counts['tools'] = count($newTools);
echo "tools: " . count($newTools) . "\n";

/* ========================================================================
 * 9. processTypes (20)
 * ======================================================================*/
$processNames = ['CNC Turning', 'CNC Milling', 'Drilling Operation', 'Facing Operation', 'Threading Operation',
    'Grinding Operation', 'Broaching', 'Hot Forging', 'Cold Forging', 'Heat Treatment', 'Shot Blasting',
    'Surface Finishing', 'Deburring', 'Induction Hardening', 'Phosphating', 'Zinc Plating', 'Powder Coating',
    'Final Machining', 'Rough Turning', 'Slotting Operation'];
$ptUsed = [];
$newProcessTypes = [];
for ($i = 0; $i < 20; $i++) {
    $name = uname($processNames, $ptUsed);
    $rec = ['id' => uid('PT'), 'companyId' => 'C1', 'name' => $name, 'expectedPerHour' => rint(5, 60)];
    db_save('processTypes', $rec);
    $newProcessTypes[] = $rec;
}
$counts['processTypes'] = count($newProcessTypes);
echo "processTypes: " . count($newProcessTypes) . "\n";

/* ========================================================================
 * 10. components (20) - linked to customers
 * ======================================================================*/
$newComponents = [];
for ($i = 0; $i < 20; $i++) {
    $cust = rpick($newCustomers);
    $item = rpick($finishedItemNames);
    $rec = [
        'id' => uid('CMP'), 'companyId' => 'C1', 'name' => $item, 'customerId' => $cust['id'],
        'drawingNo' => 'DWG-' . strtoupper(substr(str_replace(' ', '', $item), 0, 3)) . '-' . rint(100, 999),
        'material' => rpick($rawMaterialNames), 'diameter' => rfloat(10, 120, 1), 'length' => rfloat(20, 300, 1),
        'weight' => rfloat(0.2, 15, 2), 'tolerance' => '±0.0' . rint(2, 9) . ' mm', 'remarks' => 'As per approved drawing revision.',
    ];
    db_save('components', $rec);
    $newComponents[] = $rec;
}
$counts['components'] = count($newComponents);
echo "components: " . count($newComponents) . "\n";

/* ========================================================================
 * 11. saleOrders (20) - each with 2-3 "company" lines (+ a "customer" supplied-material
 *     line on half of them, to drive materialSupplies/jobCards realistically)
 * ======================================================================*/
$newSaleOrders = [];
for ($i = 0; $i < 20; $i++) {
    $cust = rpick($newCustomers);
    $orderDate = rdate();
    $lineCount = rint(2, 3);
    $lines = [];
    for ($l = 0; $l < $lineCount; $l++) {
        $item = rpick($finishedItemNames);
        $lines[] = [
            'type' => 'company', 'item' => $item, 'hsn' => rpick(['84834000', '73251000', '72199090', '84139190', '73079190']),
            'revisionNo' => 'REV-0' . rint(1, 3), 'drawingNo' => 'DWG-' . strtoupper(substr(str_replace(' ', '', $item), 0, 3)) . '-' . rint(100, 999),
            'qty' => rint(10, 60), 'unit' => rpick(['Kg', 'pcs']), 'rate' => rint(500, 15000), 'gstPct' => rpick([5, 12, 18]),
        ];
    }
    $hasCustLine = ($i % 2 === 0);
    if ($hasCustLine) {
        $lines[] = [
            'type' => 'customer', 'item' => rpick($rawMaterialNames), 'hsn' => '72149190',
            'revisionNo' => '', 'drawingNo' => '', 'qty' => rint(20, 80), 'unit' => 'Kg', 'rate' => 0, 'gstPct' => 0,
        ];
    }
    $subtotal = 0; foreach ($lines as $l) if ($l['type'] === 'company') $subtotal += $l['qty'] * $l['rate'];
    $gstPct = rpick([5, 12, 18]);
    $id = sales_next_so_id();
    $rec = [
        'id' => $id, 'companyId' => 'C1', 'customerId' => $cust['id'], 'clientPO' => strtoupper(substr($cust['name'], 0, 3)) . '/PO/2026/' . rint(1000, 9999),
        'lineItems' => $lines, 'item' => implode(', ', array_column($lines, 'item')),
        'hsn' => $lines[0]['hsn'], 'revisionNo' => $lines[0]['revisionNo'], 'drawingNo' => $lines[0]['drawingNo'],
        'qty' => array_sum(array_column($lines, 'qty')), 'rate' => 0, 'subtotal' => $subtotal,
        'cgstPct' => $gstPct / 2, 'sgstPct' => $gstPct / 2, 'gstPct' => $gstPct,
        'advanceReceived' => rpick([0, 10000, 25000, 50000]), 'orderDate' => $orderDate, 'dueDate' => rdate_after($orderDate, 30),
        'priority' => rpick(['low', 'medium', 'high']), 'paymentTerms' => $cust['paymentTerms'] ?: 'Net 45',
        'deliveryTerms' => rpick(['FOR Destination', 'Ex-Works']),
        'instructions' => 'Manufacture all components as per approved drawings. Complete dimensional inspection before dispatch.',
        'billCopies' => [], 'billCopy' => null, 'status' => rpick(['in-progress', 'in-progress', 'completed']),
    ];
    db_save('saleOrders', $rec);
    $newSaleOrders[] = $rec;
}
$counts['saleOrders'] = count($newSaleOrders);
echo "saleOrders: " . count($newSaleOrders) . "\n";

/* ========================================================================
 * 12. purchaseOrders (20) against new vendors/rawMaterials, each fully received
 *     via the real purchasing_po_receive_goods() -> also produces grn + stockTransactions
 *     + journalEntries/accountHeads (realistic double-entry postings).
 * ======================================================================*/
$newPurchaseOrders = [];
foreach (range(0, 19) as $i) {
    $vendor = rpick($newVendors);
    $orderDate = rdate();
    $lineCount = rint(2, 4);
    $lines = [];
    $usedRm = [];
    for ($l = 0; $l < $lineCount; $l++) {
        $rm = rpick($newRawMaterials);
        if (isset($usedRm[$rm['id']])) continue;
        $usedRm[$rm['id']] = true;
        $qty = rint(10, 80);
        $rate = rint(80, 850);
        $lines[] = ['item' => $rm['name'], 'qty' => $qty, 'rate' => $rate, 'amount' => $qty * $rate, 'materialId' => $rm['id'], 'gstPct' => rpick([5, 12, 18, 28])];
    }
    if (!$lines) continue;
    $subtotal = array_sum(array_column($lines, 'amount'));
    $gstPct = rpick([5, 12, 18]);
    $tax = round($subtotal * $gstPct / 100, 2);
    $id = 'PO-' . $co['code'] . '-' . (500 + counter_next('po'));
    $rec = [
        'vendorId' => $vendor['id'], 'item' => implode(', ', array_column($lines, 'item')), 'lineItems' => $lines,
        'qty' => array_sum(array_column($lines, 'qty')), 'rate' => round($subtotal / max(1, array_sum(array_column($lines, 'qty'))), 4),
        'cgstRate' => $gstPct / 2, 'sgstRate' => $gstPct / 2, 'subtotal' => $subtotal,
        'cgstAmount' => round($tax / 2, 2), 'sgstAmount' => round($tax / 2, 2), 'grandTotal' => round($subtotal + $tax, 2),
        'advanceAmount' => rpick([0, 5000, 10000]), 'orderDate' => $orderDate, 'expectedDate' => rdate_after($orderDate, 25),
        'termsConditions' => "Payment within 30 days from invoice date.\nAll materials must meet approved specifications.\nDelivery within 10-12 working days.",
        'status' => 'sent', 'paymentTerms' => 'Net 30', 'referenceNo' => '', 'otherReferences' => '',
        'dispatchedThrough' => rpick(['TCI Express', 'VRL Logistics', 'Own Vehicle', 'Professional Couriers']),
        'destination' => $co['name'] . ', ' . $co['code'], 'companyId' => 'C1', 'id' => $id,
        'rawMaterialId' => $lines[0]['materialId'], 'receivedQty' => 0, 'pendingQty' => array_sum(array_column($lines, 'qty')), 'receipts' => [],
    ];
    db_save('purchaseOrders', $rec);
    $newPurchaseOrders[] = $rec;
    purchasing_po_sync_vendor_outstanding('', 0, $vendor['id'], purchasing_po_balance($rec));

    // Receive most POs fully (some partially, for variety), into stock, using the real business function.
    $receivePct = rpick([1.0, 1.0, 1.0, 0.6, 0.8]);
    $quantities = [];
    foreach ($lines as $l) $quantities[$l['materialId']] = round($l['qty'] * $receivePct, 2);
    try {
        purchasing_po_receive_goods($id, $quantities, rdate_after($orderDate, 5), 'VINV-' . rint(10000, 99999), 'Received in good condition', 'Suresh Kumar (Store Manager)', true);
    } catch (Throwable $e) {
        echo "  (PO receive skipped for $id: " . $e->getMessage() . ")\n";
    }
}
$counts['purchaseOrders'] = count($newPurchaseOrders);
echo "purchaseOrders: " . count($newPurchaseOrders) . " (received via purchasing_po_receive_goods -> grn/stockTransactions/journalEntries)\n";
$counts['grn'] = count(array_filter(db_scoped('grn'), fn($g) => in_array($g['poId'] ?? '', array_column($newPurchaseOrders, 'id'), true)));
echo "grn (from new POs): " . $counts['grn'] . "\n";

/* ========================================================================
 * 13. materialSupplies (20) - customer-supplied raw material against the new sale orders'
 *     "customer"-type lines, received via ms_receive_goods()/ms_grn_apply_received() -> msGrn.
 * ======================================================================*/
$newMaterialSupplies = [];
$msgrnCountBefore = count(db_all('msGrn'));
for ($i = 0; $i < 20; $i++) {
    $so = $newSaleOrders[$i % count($newSaleOrders)];
    $custLineIndex = null;
    foreach ($so['lineItems'] as $idx => $l) if (($l['type'] ?? '') === 'customer') { $custLineIndex = $idx; break; }
    if ($custLineIndex === null) $custLineIndex = 0; // fall back: still a valid demo row even without a dedicated "customer" line
    $line = $so['lineItems'][$custLineIndex];
    $qty = rint(15, 60);
    $lineItems = [['material' => $line['item'], 'unit' => $line['unit'] ?? 'Kg', 'qty' => $qty, 'cost' => 0]];
    $rec = [
        'id' => uid('MS'), 'companyId' => 'C1', 'productQty' => 0.0, 'finishedQty' => 0.0,
        'source' => 'Customer', 'partyId' => $so['customerId'], 'soId' => $so['id'], 'soLineIndex' => $custLineIndex,
        'lineItems' => $lineItems, 'material' => $line['item'], 'unit' => $line['unit'] ?? 'Kg', 'suppliedQty' => $qty,
        'cost' => 0, 'materialCost' => 0, 'date' => rdate_after($so['orderDate'], 10),
        'remarks' => 'Supplied ' . $qty . ' ' . ($line['unit'] ?? 'Kg') . ' of ' . $line['item'] . ' against the sale order.',
        'jobCardId' => '',
    ];
    db_save('materialSupplies', $rec);
    $newMaterialSupplies[] = $rec;
    try {
        ms_receive_goods($rec['id'], [0 => $qty], $rec['date'], '', '', 'Stores');
        // Store most of it into inventory straight away (variety: leave a couple pending).
        if ($i % 5 !== 0) {
            foreach (db_where('msGrn', 'materialSupplyId', $rec['id']) as $g) {
                try { ms_grn_apply_received($g['id']); } catch (Throwable $e) {}
            }
        }
    } catch (Throwable $e) {
        echo "  (MS receive skipped for {$rec['id']}: " . $e->getMessage() . ")\n";
    }
}
$counts['materialSupplies'] = count($newMaterialSupplies);
echo "materialSupplies: " . count($newMaterialSupplies) . "\n";
$counts['msGrn'] = count(db_all('msGrn')) - $msgrnCountBefore;
echo "msGrn (from new material supplies): " . $counts['msGrn'] . "\n";

/* ========================================================================
 * 14. msReturns (20) - a portion of material supply returned to the customer
 * ======================================================================*/
$newMsReturns = [];
$msGrnRows = array_values(array_filter(db_all('msGrn'), fn($g) => in_array($g['materialSupplyId'] ?? '', array_column($newMaterialSupplies, 'id'), true)));
for ($i = 0; $i < 20; $i++) {
    if (!$msGrnRows) break;
    $g = $msGrnRows[$i % count($msGrnRows)];
    $ms = db_find('materialSupplies', $g['materialSupplyId']);
    if (!$ms) continue;
    $qty = min((float)($g['qty'] ?? 1), rfloat(1, 5, 1));
    $rec = [
        'id' => uid('MSR'), 'companyId' => 'C1', 'materialSupplyId' => $ms['id'], 'soId' => $ms['soId'] ?? '',
        'lineIndex' => $ms['soLineIndex'] ?? 0, 'grnId' => $g['id'], 'item' => $g['item'] ?? '', 'unit' => $g['unit'] ?? 'Kg',
        'qty' => $qty, 'reason' => rpick(['Excess material', 'Not required for this batch', 'Quality rejection', '']),
        'date' => rdate_after($g['date'] ?? rdate(), 5),
    ];
    db_save('msReturns', $rec);
    $newMsReturns[] = $rec;
}
$counts['msReturns'] = count($newMsReturns);
echo "msReturns: " . count($newMsReturns) . "\n";

/* ========================================================================
 * 15. jobCards (20) - one per new sale order's first "company" line
 * ======================================================================*/
$newJobCards = [];
foreach ($newSaleOrders as $so) {
    $lineIndex = null;
    foreach ($so['lineItems'] as $idx => $l) if (($l['type'] ?? 'company') === 'company') { $lineIndex = $idx; break; }
    if ($lineIndex === null) continue;
    try {
        $jc = production_create_jobcard_for_so_line($co, $so, $lineIndex, $so['lineItems'][$lineIndex], '');
        $newJobCards[] = $jc;
    } catch (Throwable $e) {
        echo "  (job card skipped for {$so['id']}: " . $e->getMessage() . ")\n";
    }
    if (count($newJobCards) >= 20) break;
}
// Progress most job cards through a few stages with simple entries, for realism.
foreach ($newJobCards as $jc) {
    if (rint(1, 10) <= 7) { // ~70% show some progress
        $jc = db_find('jobCards', $jc['id']);
        $machine = rpick($newMachines);
        $stageNames = array_keys($jc['stages']);
        $progressTo = rint(1, count($stageNames) - 1);
        for ($s = 0; $s <= $progressTo; $s++) {
            $name = $stageNames[$s];
            $jc['stages'][$name]['status'] = ($s < $progressTo) ? 'done' : 'in-progress';
            $jc['stages'][$name]['entries'] = [[
                'id' => uid('E'), 'date' => $jc['createdDate'], 'machineId' => $machine['id'],
                'hour' => '08:00Am to 06:00Pm', 'qtyProduced' => rint(5, (int)$jc['qty']), 'operator' => rpick($firstNames) . ' ' . rpick($lastNames),
            ]];
        }
        $jc['currentStage'] = $progressTo;
        $jc['stageStatus'] = ($progressTo === count($stageNames) - 1) ? 'completed' : 'in-progress';
        db_save('jobCards', $jc);
    }
}
$counts['jobCards'] = count($newJobCards);
echo "jobCards: " . count($newJobCards) . "\n";

/* ========================================================================
 * 16. outsourcePOs (20) - recycle/regrind processing sent to vendors
 * ======================================================================*/
$newOutsourcePOs = [];
for ($i = 0; $i < 20; $i++) {
    $vendor = rpick($newVendors);
    $qty = rfloat(50, 500, 1);
    $sentDate = rdate();
    do { $id = 'OPO-' . $co['code'] . '-' . purchasing_pad(counter_next('opo')); } while (db_find('outsourcePOs', $id));
    $received = rint(1, 10) <= 6;
    $rec = [
        'id' => $id, 'vendorId' => $vendor['id'], 'item' => 'Waste Plastic Regrind Processing',
        'qtySentKg' => $qty, 'qtyReceivedKg' => $received ? round($qty * rfloat(0.85, 0.98, 2), 2) : 0,
        'sentDate' => $sentDate, 'receivedDate' => $received ? rdate_after($sentDate, 10) : null,
        'rate' => rint(10, 40), 'status' => $received ? 'received' : 'sent', 'companyId' => 'C1',
    ];
    db_save('outsourcePOs', $rec);
    $newOutsourcePOs[] = $rec;
}
$counts['outsourcePOs'] = count($newOutsourcePOs);
echo "outsourcePOs: " . count($newOutsourcePOs) . "\n";

/* ========================================================================
 * 17. returns (20) + debitNotes (20) - rejected/excess material sent back to a vendor
 *     against a received GRN line on one of the new purchase orders.
 * ======================================================================*/
$newReturns = [];
$newDebitNotes = [];
$grnCandidates = array_values(array_filter(db_scoped('grn'), fn($g) => in_array($g['poId'] ?? '', array_column($newPurchaseOrders, 'id'), true) && (float)($g['qty'] ?? 0) > 0));
for ($i = 0; $i < 20; $i++) {
    if (!$grnCandidates) break;
    $g = $grnCandidates[$i % count($grnCandidates)];
    $qty = round(min((float)$g['qty'], rfloat(1, 10, 1)), 2);
    $amount = round($qty * (float)($g['rate'] ?? 0), 2);
    $rtnId = 'RTN-' . $co['code'] . '-' . counter_next('rtn');
    $dnId = 'DN-' . $co['code'] . '-' . counter_next('dn');
    $date = rdate_after($g['date'] ?? rdate(), 5);
    $rtn = [
        'id' => $rtnId, 'companyId' => 'C1', 'poId' => $g['poId'], 'vendorId' => $g['vendorId'], 'item' => $g['item'],
        'materialId' => $g['materialId'], 'qty' => $qty, 'reason' => rpick(['Quality rejection', 'Dimensional mismatch', 'Excess supply', '']),
        'date' => $date, 'debitNoteId' => $dnId, 'debitAmount' => $amount, 'returnDCNo' => 'RDC-' . $co['code'] . '-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
        'recvQtyAdjusted' => $qty, 'stockQtyAdjusted' => 0, 'grnId' => $g['id'], 'grnStockPath' => 'pending_stock', 'returnGrnRowId' => $g['id'] . '-RTN' . ($i + 1),
    ];
    db_save('returns', $rtn);
    $newReturns[] = $rtn;
    $dn = ['id' => $dnId, 'companyId' => 'C1', 'vendorId' => $g['vendorId'], 'returnId' => $rtnId, 'amount' => $amount, 'date' => $date, 'reason' => $rtn['reason'], 'status' => 'issued'];
    db_save('debitNotes', $dn);
    $newDebitNotes[] = $dn;
    accounts_sync_entries('debitnote', $dnId, $date, "Debit Note $dnId - {$g['item']}", [
        ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => $amount],
        ['accountName' => 'Purchases', 'accountType' => 'expense', 'drCr' => 'credit', 'amount' => $amount],
    ]);
}
$counts['returns'] = count($newReturns);
$counts['debitNotes'] = count($newDebitNotes);
echo "returns: " . count($newReturns) . "\n";
echo "debitNotes: " . count($newDebitNotes) . "\n";

/* ========================================================================
 * 18. scrapEntries (20) + 19. reworkEntries (20) - tied to the new job cards
 * ======================================================================*/
$newScrap = [];
$newRework = [];
for ($i = 0; $i < 20; $i++) {
    $jc = $newJobCards[$i % max(1, count($newJobCards))] ?? null;
    if (!$jc) break;
    $so = db_find('saleOrders', $jc['soId'] ?? '');
    $cust = $so ? db_find('customers', $so['customerId'] ?? '') : null;
    $date = $jc['createdDate'] ?? rdate();
    $qty = rint(2, 15);
    $scId = uid('SC');
    db_save('scrapEntries', [
        'customerName' => $cust['name'] ?? '', 'productName' => $jc['item'] ?? '', 'drawingNumber' => '',
        'partName' => $jc['item'] ?? '', 'id' => $scId, 'companyId' => 'C1', 'jobCardId' => $jc['id'],
        'fiEntryId' => '', 'stage' => 'Final Inspection', 'date' => $date, 'type' => rpick(['Rejected Pcs', 'Process Scrap']),
        'qtyPcs' => $qty, 'weightKg' => round($qty * rfloat(1.5, 4, 2), 2), 'disposedStatus' => rpick(['sent-recycle', 'in-store', 'sold']),
        'soldTo' => '', 'amount' => 0, 'remarks' => '', 'value' => round($qty * rfloat(50, 200, 2), 2),
    ]);
    $newScrap[] = $scId;

    $rwId = uid('RW');
    $recovered = rint(0, $qty);
    db_save('reworkEntries', [
        'customerName' => $cust['name'] ?? '', 'productName' => $jc['item'] ?? '', 'drawingNumber' => '',
        'partName' => $jc['item'] ?? '', 'id' => $rwId, 'companyId' => 'C1', 'jobCardId' => $jc['id'],
        'fiEntryId' => '', 'stage' => 'Final Inspection', 'date' => $date, 'qty' => $qty,
        'reason' => 'Rejected at Final Inspection', 'action' => rpick(['Re-machining', 'Re-forging', 'Surface rework']),
        'reworkedBy' => rpick($firstNames) . ' ' . rpick($lastNames), 'status' => $recovered >= $qty ? 'completed' : 'in-progress',
        'addedToProduction' => false, 'recoveredQty' => $recovered, 'scrappedQty' => $qty - $recovered, 'completions' => [],
        'completionDate' => $recovered >= $qty ? rdate_after($date, 2) : null, 'completionNotes' => '',
    ]);
    $newRework[] = $rwId;
}
$counts['scrapEntries'] = count($newScrap);
$counts['reworkEntries'] = count($newRework);
echo "scrapEntries: " . count($newScrap) . "\n";
echo "reworkEntries: " . count($newRework) . "\n";

/* ========================================================================
 * 20. assetCategories (20)
 * ======================================================================*/
$categoryNames = ['Machinery', 'Tools & Dies', 'Vehicles', 'Office Equipment', 'Furniture & Fixtures',
    'Electrical Installations', 'Computers & IT Equipment', 'Plant & Machinery - Forging', 'Material Handling Equipment',
    'Safety Equipment', 'Lab & Testing Equipment', 'Molds & Dies', 'Packaging Equipment', 'Compressors', 'Generators',
    'Weighing Scales', 'Fire Safety Equipment', 'Air Conditioners', 'CCTV & Security Systems', 'Software Licenses'];
$newAssetCategories = [];
foreach ($categoryNames as $name) {
    $rec = ['id' => uid('AC'), 'name' => $name];
    db_save('assetCategories', $rec);
    $newAssetCategories[] = $rec;
}
$counts['assetCategories'] = count($newAssetCategories);
echo "assetCategories: " . count($newAssetCategories) . "\n";

/* ========================================================================
 * 21. shiftPatterns (20)
 * ======================================================================*/
$shiftDefs = [
    ['General Shift', '09:00', '18:00', 9], ['Morning Shift A', '06:00', '14:00', 8], ['Afternoon Shift B', '14:00', '22:00', 8],
    ['Night Shift C', '22:00', '06:00', 8], ['12-Hour Day Shift', '08:00', '20:00', 12], ['12-Hour Night Shift', '20:00', '08:00', 12],
];
$newShiftPatterns = [];
for ($i = 0; $i < 20; $i++) {
    [$name, $start, $end, $hrs] = $shiftDefs[$i % count($shiftDefs)];
    $rec = [
        'id' => uid('SH'), 'companyId' => 'C1', 'name' => $name . ($i >= count($shiftDefs) ? ' ' . (intdiv($i, count($shiftDefs)) + 1) : ''),
        'startTime' => $start, 'endTime' => $end, 'hours' => $hrs, 'otMultiplier' => rpick([0, 1.5, 2]),
    ];
    db_save('shiftPatterns', $rec);
    $newShiftPatterns[] = $rec;
}
$counts['shiftPatterns'] = count($newShiftPatterns);
echo "shiftPatterns: " . count($newShiftPatterns) . "\n";

/* ========================================================================
 * 22. employees (20)
 * ======================================================================*/
$newEmployees = [];
$empN = count(db_all('employees')) + 1;
for ($i = 0; $i < 20; $i++) {
    while (db_find('employees', 'EMP' . str_pad((string)$empN, 3, '0', STR_PAD_LEFT))) $empN++;
    $id = 'EMP' . str_pad((string)$empN, 3, '0', STR_PAD_LEFT);
    $empN++;
    [$city, $state, $pin] = rpick($cities);
    $name = rpick($firstNames) . ' ' . rpick($lastNames);
    $shift = rpick($newShiftPatterns);
    $rec = [
        'id' => $id, 'companyId' => 'C1', 'name' => $name, 'dept' => rpick($departments), 'designation' => rpick($designations),
        'shiftId' => $shift['id'], 'phone' => rphone(), 'doj' => rdate(), 'salary' => rpick([12000, 15000, 18000, 22000, 28000, 35000, 45000]),
        'status' => 'active', 'geoLock' => true, 'address' => rint(1, 99) . ', ' . rpick(['Gandhi Street', 'Anna Nagar', 'Periyar Nagar', 'Nehru Street']) . ', ' . $city,
        'city' => $city, 'state' => $state, 'pincode' => $pin, 'bankName' => rpick(['State Bank of India', 'Indian Bank', 'Canara Bank', 'HDFC Bank', 'ICICI Bank']),
        'bankBranch' => $city, 'bankAccountNo' => (string)rint(100000000, 999999999), 'bankIfsc' => rpick(['SBIN0001234', 'IDIB0001234', 'CNRB0001234', 'HDFC0001234', 'ICIC0001234']),
        'bankAccountHolder' => $name, 'bioId' => '', 'attachments' => [],
    ];
    db_save('employees', $rec);
    $newEmployees[] = $rec;
}
$counts['employees'] = count($newEmployees);
echo "employees: " . count($newEmployees) . "\n";

/* ========================================================================
 * 23. assets (20) - linked to assetCategories, some assigned to the new employees
 * ======================================================================*/
$assetNames = ['Hydraulic Forging Press', 'CNC Lathe Machine', 'Air Compressor', 'Diesel Generator', 'Fork Lift',
    'Overhead Crane', 'Office Desktop Computer', 'Laser Printer', 'Weighing Scale', 'Fire Extinguisher Set',
    'CCTV Camera System', 'Office Chair Set', 'Delivery Van', 'Induction Heating Furnace', 'Shot Blasting Machine'];
$newAssets = [];
$assetSeq = count(db_scoped('assets')) + 1;
$existingAssetCodes = array_column(db_all('assets'), 'code');
for ($i = 0; $i < 20; $i++) {
    do { $code = $co['code'] . '-AST-' . str_pad((string)$assetSeq, 3, '0', STR_PAD_LEFT); $assetSeq++; } while (in_array($code, $existingAssetCodes, true));
    $existingAssetCodes[] = $code;
    $cat = rpick($newAssetCategories);
    $assignTo = rint(1, 10) <= 6 ? rpick($newEmployees) : null;
    $purchaseDate = rdate();
    $rec = [
        'id' => uid('AS'), 'companyId' => 'C1', 'code' => $code, 'categoryId' => $cat['id'], 'name' => rpick($assetNames) . ' ' . ($i + 1),
        'shop' => rpick(stock_asset_shops()), 'location' => rpick(['Shop Floor', 'Stores', 'Office', 'Tool Room']),
        'value' => rint(15000, 2500000), 'status' => rpick(['active', 'active', 'active', 'maintenance']),
        'assignedTo' => $assignTo ? $assignTo['id'] : null, 'assignedDate' => $assignTo ? $purchaseDate : null,
        'purchaseDate' => $purchaseDate, 'warrantyExpiry' => rdate_after($purchaseDate, 365), 'amcDueDate' => rdate_after($purchaseDate, 180),
        'attachments' => [],
    ];
    db_save('assets', $rec);
    $newAssets[] = $rec;
}
$counts['assets'] = count($newAssets);
echo "assets: " . count($newAssets) . "\n";

/* ========================================================================
 * 24. attendance (20) - a handful of days per employee
 * ======================================================================*/
$newAttendance = [];
for ($i = 0; $i < 20; $i++) {
    $emp = $newEmployees[$i % count($newEmployees)];
    $date = rdate();
    $present = rint(1, 10) <= 8;
    $inTime = $present ? sprintf('%02d:%02d', rint(7, 9), rint(0, 59)) : null;
    $outTime = $present ? sprintf('%02d:%02d', rint(17, 20), rint(0, 59)) : null;
    $hours = ($inTime && $outTime) ? round((strtotime($date . ' ' . $outTime) - strtotime($date . ' ' . $inTime)) / 3600, 2) : 0;
    $ot = $hours > 8 ? round($hours - 8, 2) : 0;
    $rec = [
        'id' => uid('ATT'), 'empId' => $emp['id'], 'companyId' => 'C1', 'date' => $date,
        'inTime' => $inTime, 'outTime' => $outTime, 'hoursWorked' => $hours, 'otHours' => $ot,
        'status' => $present ? 'present' : 'absent', 'geoVerified' => $present, 'source' => 'manual',
    ];
    db_save('attendance', $rec);
    $newAttendance[] = $rec;
}
$counts['attendance'] = count($newAttendance);
echo "attendance: " . count($newAttendance) . "\n";

/* ========================================================================
 * 25. salarySlips (20)
 * ======================================================================*/
$newSalarySlips = [];
$months = ['2026-08', '2026-09', '2026-10'];
for ($i = 0; $i < 20; $i++) {
    $emp = $newEmployees[$i % count($newEmployees)];
    $month = $months[$i % count($months)];
    if (db_where('salarySlips', 'empId', $emp['id']) && in_array($month, array_column(db_where('salarySlips', 'empId', $emp['id']), 'month'), true)) continue;
    $salary = (float)$emp['salary'];
    $presentDays = rint(22, 28);
    $otHours = rint(0, 20);
    $basic = (int)round($salary / 30 * $presentDays);
    $otAmount = (int)round($salary / 30 / 8 * $otHours * 1.5);
    $deductions = (int)round($basic * 0.05);
    $netPay = max(0, $basic + $otAmount - $deductions);
    $rec = [
        'id' => uid('SAL'), 'empId' => $emp['id'], 'companyId' => 'C1', 'month' => $month,
        'basic' => $basic, 'otAmount' => $otAmount, 'deductions' => $deductions, 'netPay' => $netPay,
        'presentDays' => $presentDays, 'absentDays' => 30 - $presentDays, 'otHours' => $otHours,
        'advanceDeducted' => 0, 'advanceRepayments' => [], 'generatedDate' => rdate_after($month . '-28', 3), 'status' => 'paid',
    ];
    db_save('salarySlips', $rec);
    $newSalarySlips[] = $rec;
}
$counts['salarySlips'] = count($newSalarySlips);
echo "salarySlips: " . count($newSalarySlips) . "\n";

/* ========================================================================
 * 26. advances (20)
 * ======================================================================*/
$newAdvances = [];
for ($i = 0; $i < 20; $i++) {
    $emp = $newEmployees[$i % count($newEmployees)];
    $amount = rpick([1000, 2000, 3000, 5000, 7500, 10000]);
    $rec = [
        'id' => uid('ADV'), 'companyId' => 'C1', 'empId' => $emp['id'], 'date' => rdate(),
        'amount' => $amount, 'reason' => rpick(['Medical emergency', 'Festival advance', 'Family function', 'Personal emergency', '']),
        'status' => 'pending', 'repaidAmount' => 0,
    ];
    db_save('advances', $rec);
    $newAdvances[] = $rec;
}
$counts['advances'] = count($newAdvances);
echo "advances: " . count($newAdvances) . "\n";

/* ========================================================================
 * 27. invoices (20) - one per new sale order, billing its "company" lines
 * ======================================================================*/
$newInvoices = [];
foreach ($newSaleOrders as $so) {
    $lines = [];
    $cgstAmt = 0; $sgstAmt = 0;
    foreach ($so['lineItems'] as $l) {
        if (($l['type'] ?? 'company') !== 'company') continue;
        $lineTotal = $l['qty'] * $l['rate'];
        $half = $l['gstPct'] / 2;
        $cgstAmt += $lineTotal * $half / 100;
        $sgstAmt += $lineTotal * $half / 100;
        $lines[] = ['item' => $l['item'], 'hsn' => $l['hsn'], 'drawingNo' => $l['drawingNo'], 'qty' => $l['qty'], 'unit' => $l['unit'], 'rate' => $l['rate'], 'gstPct' => $l['gstPct'], 'amount' => round($lineTotal, 2)];
    }
    if (!$lines) continue;
    $itemAmount = round(array_sum(array_column($lines, 'amount')), 2);
    $cgstAmt = round($cgstAmt, 2); $sgstAmt = round($sgstAmt, 2);
    $cgstPct = $itemAmount > 0 ? round($cgstAmt / $itemAmount * 100, 4) : 0;
    $sgstPct = $itemAmount > 0 ? round($sgstAmt / $itemAmount * 100, 4) : 0;
    $gst = (int)round($cgstAmt + $sgstAmt);
    $total = round($itemAmount + $gst, 2);
    $materialAmount = production_so_material_cost($so['id']);
    $payableAmount = max(0, round($total - $materialAmount, 2));
    $date = rdate_after($so['orderDate'], 15);
    $id = 'INV-' . $co['code'] . '-' . counter_next('inv');
    $rec = [
        'id' => $id, 'billNo' => $id, 'companyId' => 'C1', 'soId' => $so['id'], 'customerId' => $so['customerId'],
        'date' => $date, 'lineItems' => $lines, 'item' => implode(', ', array_column($lines, 'item')), 'qty' => array_sum(array_column($lines, 'qty')),
        'rate' => count($lines) === 1 ? $lines[0]['rate'] : 0, 'itemAmount' => $itemAmount, 'materialAmount' => $materialAmount,
        'advanceAmount' => (float)($so['advanceReceived'] ?? 0), 'cgstAmt' => $cgstAmt, 'sgstAmt' => $sgstAmt, 'cgstPct' => $cgstPct, 'sgstPct' => $sgstPct,
        'amount' => $itemAmount, 'gst' => $gst, 'total' => $total, 'payableAmount' => $payableAmount, 'status' => 'unpaid', 'paidAmount' => 0,
    ];
    db_save('invoices', $rec);
    $newInvoices[] = $rec;

    $cust = db_find('customers', $so['customerId']);
    if ($cust) { $cust['outstanding'] = round(($cust['outstanding'] ?? 0) + $payableAmount, 2); db_save('customers', $cust); }
    $netSales = max(0, round($itemAmount - $materialAmount, 2));
    accounts_sync_entries('invoice', $id, $date, "Invoice $id - " . implode(', ', array_column($lines, 'item')), [
        ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $payableAmount],
        ['accountName' => 'Sales', 'accountType' => 'income', 'drCr' => 'credit', 'amount' => $netSales],
        ['accountName' => 'GST Payable', 'accountType' => 'liability', 'drCr' => 'credit', 'amount' => $gst],
    ]);
    if (count($newInvoices) >= 20) break;
}
$counts['invoices'] = count($newInvoices);
echo "invoices: " . count($newInvoices) . "\n";

/* ========================================================================
 * 28. deliveryChallans (20) - one per new invoice
 * ======================================================================*/
$newDCs = [];
foreach ($newInvoices as $inv) {
    $distinctHsn = array_values(array_unique(array_column($inv['lineItems'], 'hsn')));
    $hsn = count($distinctHsn) > 1 ? 'Multiple' : ($distinctHsn[0] ?? '');
    $id = 'DC-' . $co['code'] . '-' . counter_next('dc');
    $rec = [
        'id' => $id, 'companyId' => 'C1', 'invoiceId' => $inv['id'], 'date' => rdate_after($inv['date'], 2),
        'item' => $inv['item'], 'qty' => $inv['qty'], 'itemAmount' => $inv['itemAmount'], 'hsn' => $hsn,
        'vehicleNo' => strtoupper(rpick(['TN', 'KA'])) . rint(10, 69) . rpick(['AB', 'CD', 'EF', 'GH']) . rint(1000, 9999),
        'driverName' => rpick($firstNames) . ' ' . rpick($lastNames),
    ];
    db_save('deliveryChallans', $rec);
    $newDCs[] = $rec;
    if (count($newDCs) >= 20) break;
}
$counts['deliveryChallans'] = count($newDCs);
echo "deliveryChallans: " . count($newDCs) . "\n";

/* ========================================================================
 * 29. paymentReceipts (20) - partial/full payments against the new invoices
 * ======================================================================*/
$newPaymentReceipts = [];
foreach ($newInvoices as $inv) {
    $payable = (float)$inv['payableAmount'];
    if ($payable <= 0) continue;
    $pct = rpick([0.3, 0.5, 0.7, 1.0]);
    $amt = round($payable * $pct, 2);
    if ($amt <= 0) continue;
    $tdsPercent = rpick([0, 0, 2, 10]);
    $tdsAmt = round($amt * $tdsPercent / 100, 2);
    $receivedAmt = round($amt - $tdsAmt, 2);
    $id = 'PR-' . $co['code'] . '-' . str_pad((string)counter_next('pr'), 3, '0', STR_PAD_LEFT);
    $date = rdate_after($inv['date'], 10);
    $rec = [
        'id' => $id, 'companyId' => 'C1', 'customerId' => $inv['customerId'], 'invoiceId' => $inv['id'],
        'date' => $date, 'amount' => $amt, 'tdsPercent' => $tdsPercent, 'tdsAmount' => $tdsAmt, 'receivedAmount' => $receivedAmt,
        'mode' => rpick(['NEFT', 'UPI', 'Cash', 'Cheque']), 'refNo' => 'TXN' . rint(100000, 999999), 'proofFiles' => [],
    ];
    db_save('paymentReceipts', $rec);
    $newPaymentReceipts[] = $rec;

    $invRow = db_find('invoices', $inv['id']);
    $invRow['paidAmount'] = round(($invRow['paidAmount'] ?? 0) + $amt, 2);
    $invRow['status'] = $invRow['paidAmount'] >= ($invRow['payableAmount'] ?? 0) - 0.01 ? 'paid' : 'partial';
    db_save('invoices', $invRow);

    $cashBank = strcasecmp($rec['mode'], 'Cash') === 0 ? 'Cash' : 'Bank';
    accounts_sync_entries('payment', $id, $date, "Payment Receipt $id against Invoice {$inv['id']}", [
        ['accountName' => $cashBank, 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $receivedAmt],
        ['accountName' => 'TDS Receivable', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $tdsAmt],
        ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
    ]);
    if (count($newPaymentReceipts) >= 20) break;
}
$counts['paymentReceipts'] = count($newPaymentReceipts);
echo "paymentReceipts: " . count($newPaymentReceipts) . "\n";

/* ========================================================================
 * 30. vendorPayments (20) - against the new vendors' outstanding (from PO receipts)
 * ======================================================================*/
$newVendorPayments = [];
$i = 0;
foreach ($newVendors as $vendor) {
    $v = db_find('vendors', $vendor['id']);
    $due = (float)($v['outstanding'] ?? 0);
    if ($due <= 0) continue;
    $amt = round($due * rpick([0.3, 0.5, 0.8, 1.0]), 2);
    if ($amt <= 0) continue;
    $mode = rpick(['NEFT', 'UPI', 'Cash', 'Cheque']);
    $id = 'VP-' . $co['code'] . '-' . str_pad((string)counter_next('vp'), 3, '0', STR_PAD_LEFT);
    $date = rdate();
    $rec = ['id' => $id, 'companyId' => 'C1', 'vendorId' => $v['id'], 'date' => $date, 'amount' => $amt, 'mode' => $mode, 'refNo' => 'TXN' . rint(100000, 999999), 'proofFiles' => []];
    db_save('vendorPayments', $rec);
    $newVendorPayments[] = $rec;
    $v['outstanding'] = max(0, round($due - $amt, 2));
    db_save('vendors', $v);
    $cashBank = strcasecmp($mode, 'Cash') === 0 ? 'Cash' : 'Bank';
    accounts_sync_entries('vendorpayment', $id, $date, "Vendor Payment $id to {$v['name']}", [
        ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => $amt],
        ['accountName' => $cashBank, 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
    ]);
    $i++;
    if ($i >= 20) break;
}
$counts['vendorPayments'] = count($newVendorPayments);
echo "vendorPayments: " . count($newVendorPayments) . "\n";

/* ========================================================================
 * 31. ewayBills (20) - pending e-way bills against the new invoices
 * ======================================================================*/
$newEwayBills = [];
foreach ($newInvoices as $inv) {
    $d = ewb_prefill($inv, $co);
    $t = ewb_taxes($d);
    $d['cgst'] = $t['cgst']; $d['sgst'] = $t['sgst']; $d['igst'] = $t['igst']; $d['invoiceValue'] = $t['total'];
    $d['vehicleNo'] = strtoupper(rpick(['TN', 'KA'])) . rint(10, 69) . rpick(['AB', 'CD', 'EF']) . rint(1000, 9999);
    $d['distance'] = (string)rint(5, 400);
    $d['transporterName'] = rpick(['TCI Express', 'VRL Logistics', 'Professional Couriers', '']);
    $e = array_merge(['id' => ewb_next_id($co), 'companyId' => 'C1', 'status' => 'pending', 'ewbNo' => '', 'createdAt' => date('Y-m-d H:i:s')], $d);
    db_save('ewayBills', $e);
    $newEwayBills[] = $e;
    if (count($newEwayBills) >= 20) break;
}
$counts['ewayBills'] = count($newEwayBills);
echo "ewayBills: " . count($newEwayBills) . "\n";

/* ========================================================================
 * 32. inspections (20) - inward inspection against the new GRNs
 * ======================================================================*/
$newInspections = [];
$inspectors = ['Suresh Kumar', 'Praveen Kumar', 'Dinesh Kumar', 'Naveen Chandran', ''];
$grnForInspection = array_values(array_filter(db_scoped('grn'), fn($g) => in_array($g['poId'] ?? '', array_column($newPurchaseOrders, 'id'), true)));
for ($i = 0; $i < 20; $i++) {
    if (!$grnForInspection) break;
    $g = $grnForInspection[$i % count($grnForInspection)];
    $received = (float)($g['qty'] ?? 0);
    $inspected = $received > 0 ? round($received * rfloat(0.8, 1.0, 2), 2) : rint(1, 20);
    $rec = [
        'id' => uid('INSP'), 'companyId' => 'C1', 'grnId' => $g['id'], 'poId' => $g['poId'] ?? '', 'materialId' => $g['materialId'] ?? '',
        'date' => $g['date'] ?? rdate(), 'result' => rpick(['passed', 'passed', 'partial', '']), 'item' => $g['item'] ?? '',
        'inspector' => rpick($inspectors), 'remarks' => rpick(['', 'All parameters within tolerance', 'Minor surface rust noted']),
        'receivedQty' => $received, 'inspectedQty' => $inspected, 'storedQty' => round($inspected * rfloat(0.5, 1.0, 2), 2),
        'reportFiles' => [], 'returnId' => '',
    ];
    db_save('inspections', $rec);
    $newInspections[] = $rec;
}
$counts['inspections'] = count($newInspections);
echo "inspections: " . count($newInspections) . "\n";

/* ========================================================================
 * 33. reminders (20) - follow-ups against the new customers/vendors
 * ======================================================================*/
$newReminders = [];
for ($i = 0; $i < 20; $i++) {
    $isCustomer = $i % 2 === 0;
    $party = $isCustomer ? rpick($newCustomers) : rpick($newVendors);
    $rec = [
        'id' => uid('REM'), 'companyId' => 'C1', 'type' => $isCustomer ? 'customer' : 'vendor', 'partyId' => $party['id'],
        'partyName' => $party['name'], 'title' => $isCustomer ? 'Payment follow-up' : 'Vendor payment due',
        'reminderDate' => rdate_after('2026-08-01', 110), 'note' => $isCustomer ? 'Follow up on pending outstanding balance.' : 'Schedule payment for outstanding vendor dues.',
        'status' => rpick(['pending', 'pending', 'done']), 'createdDate' => rdate(),
    ];
    db_save('reminders', $rec);
    $newReminders[] = $rec;
}
$counts['reminders'] = count($newReminders);
echo "reminders: " . count($newReminders) . "\n";

/* ========================================================================
 * 34. expenses (20) - also produces matching journalEntries pairs
 * ======================================================================*/
$expenseHeads = array_values(array_filter($newAccountHeads, fn($h) => $h['type'] === 'expense'));
$cashBankHead = null;
foreach (accounts_heads() as $h) if (strcasecmp($h['name'], 'Cash in Hand') === 0 || strcasecmp($h['name'], 'Bank') === 0) { $cashBankHead = $h; break; }
if (!$cashBankHead) $cashBankHead = accounts_find_or_create_head('Cash in Hand', 'asset');
$newExpenses = [];
for ($i = 0; $i < 20; $i++) {
    $cat = $expenseHeads[$i % count($expenseHeads)];
    $amount = rint(500, 45000);
    $date = rdate();
    $id = uid('EXP');
    $rec = ['id' => $id, 'companyId' => 'C1', 'date' => $date, 'categoryAccountId' => $cat['id'], 'amount' => $amount, 'paidFromAccountId' => $cashBankHead['id'], 'narration' => $cat['name'] . ' for ' . date('F Y', strtotime($date))];
    db_save('expenses', $rec);
    db_save('journalEntries', ['id' => uid('JE'), 'companyId' => 'C1', 'date' => $date, 'accountId' => $cat['id'], 'drCr' => 'debit', 'amount' => $amount, 'narration' => $rec['narration'], 'refType' => 'expense', 'refId' => $id]);
    db_save('journalEntries', ['id' => uid('JE'), 'companyId' => 'C1', 'date' => $date, 'accountId' => $cashBankHead['id'], 'drCr' => 'credit', 'amount' => $amount, 'narration' => $rec['narration'], 'refType' => 'expense', 'refId' => $id]);
    $newExpenses[] = $rec;
}
$counts['expenses'] = count($newExpenses);
echo "expenses: " . count($newExpenses) . " (+ " . (count($newExpenses) * 2) . " journalEntries)\n";

/* ========================================================================
 * 35. a few standalone manual journalEntries (on top of the many auto-posted ones above)
 * ======================================================================*/
$newManualJE = [];
for ($i = 0; $i < 10; $i++) {
    $head = rpick($newAccountHeads);
    $amount = rint(1000, 20000);
    $drcr = rpick(['debit', 'credit']);
    $rec = ['id' => uid('JE'), 'companyId' => 'C1', 'date' => rdate(), 'accountId' => $head['id'], 'drCr' => $drcr, 'amount' => $amount, 'narration' => 'Manual adjustment entry - ' . $head['name']];
    db_save('journalEntries', $rec);
    $newManualJE[] = $rec;
}
echo "journalEntries: " . (count($newManualJE)) . " standalone manual entries added (plus many more auto-posted by invoices/payments/expenses/GRNs/debit notes above)\n";

echo "\nDone.\n";
