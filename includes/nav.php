<?php
/** Sidebar navigation per role. onlyForge / onlyPlastic hide an item for the other plant type. */
function nav_for_role(?string $role): array {
    static $nav = [
        'admin' => [
            ['section' => 'Overview', 'items' => [
                ['id' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high'],
                ['id' => 'reportmaster', 'label' => 'Report Master', 'icon' => 'fa-chart-column'],
            ]],
            ['section' => 'Sales & Purchase', 'items' => [
                ['id' => 'customers', 'label' => 'Customers', 'icon' => 'fa-address-book'],
                ['id' => 'saleorders', 'label' => 'Sale Orders', 'icon' => 'fa-file-signature'],
                ['id' => 'remindermaster', 'label' => 'Reminder Master', 'icon' => 'fa-bell'],
                ['id' => 'materials', 'label' => 'Material Master', 'icon' => 'fa-boxes-packing'],
                ['id' => 'vendors', 'label' => 'Vendors', 'icon' => 'fa-truck-field'],
                ['id' => 'purchaseorders', 'label' => 'Purchase Orders', 'icon' => 'fa-cart-shopping'],
            ]],
            ['section' => 'Production', 'items' => [
                ['id' => 'materialsupply', 'label' => 'Material Supply', 'icon' => 'fa-dolly'],
                ['id' => 'jobcards', 'label' => 'Job Cards', 'icon' => 'fa-diagram-project', 'onlyForge' => true],
                ['id' => 'plasticprod', 'label' => 'Plastic Production', 'icon' => 'fa-industry', 'onlyPlastic' => true],
                ['id' => 'machinemaster', 'label' => 'Process Master', 'icon' => 'fa-gears', 'onlyForge' => true],
                ['id' => 'rework', 'label' => 'Rework History', 'icon' => 'fa-arrows-rotate'],
                ['id' => 'outsourcepo', 'label' => 'Outsource Recycle PO', 'icon' => 'fa-recycle', 'onlyPlastic' => true],
            ]],
            ['section' => 'Inventory & Scrap', 'items' => [
                ['id' => 'grn', 'label' => 'GRN', 'icon' => 'fa-truck-ramp-box'],
                ['id' => 'inspectionsheet', 'label' => 'Inspection Sheet', 'icon' => 'fa-clipboard-check'],
                ['id' => 'returns', 'label' => 'Returns', 'icon' => 'fa-rotate-left'],
                ['id' => 'inventory', 'label' => 'Inventory / Stock', 'icon' => 'fa-boxes-stacked'],
                ['id' => 'scrap', 'label' => 'Scrap Management', 'icon' => 'fa-trash-can'],
                ['id' => 'assets', 'label' => 'Asset Management', 'icon' => 'fa-toolbox'],
            ]],
            ['section' => 'Accounts', 'items' => [
                ['id' => 'invoices', 'label' => 'Invoices', 'icon' => 'fa-file-invoice'],
                ['id' => 'dc', 'label' => 'Delivery Challan', 'icon' => 'fa-truck-fast'],
                ['id' => 'ewaybill', 'label' => 'E-Way Bill', 'icon' => 'fa-road'],
                ['id' => 'payments', 'label' => 'Payment Receipts', 'icon' => 'fa-money-check-dollar'],
                ['id' => 'vendorpayments', 'label' => 'Vendor Payments', 'icon' => 'fa-hand-holding-dollar'],
                ['id' => 'outstanding', 'label' => 'Outstanding', 'icon' => 'fa-scale-unbalanced'],
                ['id' => 'ledger', 'label' => 'Accounts Ledger', 'icon' => 'fa-book'],
                ['id' => 'expenses', 'label' => 'Expenses', 'icon' => 'fa-receipt'],
            ]],
            ['section' => 'HRMS', 'items' => [
                ['id' => 'employees', 'label' => 'Employees', 'icon' => 'fa-id-badge'],
                ['id' => 'shifts', 'label' => 'Shift & OT Config', 'icon' => 'fa-business-time'],
                ['id' => 'attendance', 'label' => 'Attendance', 'icon' => 'fa-map-location-dot'],
                ['id' => 'salary', 'label' => 'Salary Slips', 'icon' => 'fa-money-bill-wave'],
            ]],
            ['section' => 'System', 'items' => [
                ['id' => 'settings', 'label' => 'Company Settings', 'icon' => 'fa-gears'],
            ]],
        ],
        'supervisor' => [
            ['section' => 'Overview', 'items' => [
                ['id' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high'],
                ['id' => 'reportmaster', 'label' => 'Report Master', 'icon' => 'fa-chart-column'],
            ]],
            ['section' => 'Production', 'items' => [
                ['id' => 'materialsupply', 'label' => 'Material Supply', 'icon' => 'fa-dolly'],
                ['id' => 'jobcards', 'label' => 'Job Cards', 'icon' => 'fa-diagram-project', 'onlyForge' => true],
                ['id' => 'plasticprod', 'label' => 'Plastic Production', 'icon' => 'fa-industry', 'onlyPlastic' => true],
                ['id' => 'machinemaster', 'label' => 'Process Master', 'icon' => 'fa-gears', 'onlyForge' => true],
                ['id' => 'rework', 'label' => 'Rework History', 'icon' => 'fa-arrows-rotate'],
                ['id' => 'outsourcepo', 'label' => 'Outsource Recycle PO', 'icon' => 'fa-recycle', 'onlyPlastic' => true],
            ]],
            ['section' => 'Inventory', 'items' => [
                ['id' => 'grn', 'label' => 'GRN', 'icon' => 'fa-truck-ramp-box'],
                ['id' => 'inspectionsheet', 'label' => 'Inspection Sheet', 'icon' => 'fa-clipboard-check'],
                ['id' => 'returns', 'label' => 'Returns', 'icon' => 'fa-rotate-left'],
                ['id' => 'inventory', 'label' => 'Inventory / Stock', 'icon' => 'fa-boxes-stacked'],
                ['id' => 'scrap', 'label' => 'Scrap Management', 'icon' => 'fa-trash-can'],
                ['id' => 'assets', 'label' => 'Asset Management', 'icon' => 'fa-toolbox'],
            ]],
        ],
        'accounts' => [
            ['section' => 'Overview', 'items' => [
                ['id' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high'],
            ]],
            ['section' => 'Sales', 'items' => [
                ['id' => 'customers', 'label' => 'Customers', 'icon' => 'fa-address-book'],
                ['id' => 'saleorders', 'label' => 'Sale Orders', 'icon' => 'fa-file-signature'],
                ['id' => 'remindermaster', 'label' => 'Reminder Master', 'icon' => 'fa-bell'],
                ['id' => 'materials', 'label' => 'Material Master', 'icon' => 'fa-boxes-packing'],
                ['id' => 'vendors', 'label' => 'Vendors', 'icon' => 'fa-truck-field'],
                ['id' => 'purchaseorders', 'label' => 'Purchase Orders', 'icon' => 'fa-cart-shopping'],
                ['id' => 'grn', 'label' => 'GRN', 'icon' => 'fa-truck-ramp-box'],
            ]],
            ['section' => 'Accounts', 'items' => [
                ['id' => 'invoices', 'label' => 'Invoices', 'icon' => 'fa-file-invoice'],
                ['id' => 'dc', 'label' => 'Delivery Challan', 'icon' => 'fa-truck-fast'],
                ['id' => 'ewaybill', 'label' => 'E-Way Bill', 'icon' => 'fa-road'],
                ['id' => 'payments', 'label' => 'Payment Receipts', 'icon' => 'fa-money-check-dollar'],
                ['id' => 'returns', 'label' => 'Returns', 'icon' => 'fa-rotate-left'],
                ['id' => 'vendorpayments', 'label' => 'Vendor Payments', 'icon' => 'fa-hand-holding-dollar'],
                ['id' => 'outstanding', 'label' => 'Outstanding', 'icon' => 'fa-scale-unbalanced'],
                ['id' => 'ledger', 'label' => 'Accounts Ledger', 'icon' => 'fa-book'],
                ['id' => 'expenses', 'label' => 'Expenses', 'icon' => 'fa-receipt'],
            ]],
        ],
        'hr' => [
            ['section' => 'Overview', 'items' => [
                ['id' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high'],
            ]],
            ['section' => 'HRMS', 'items' => [
                ['id' => 'employees', 'label' => 'Employees', 'icon' => 'fa-id-badge'],
                ['id' => 'shifts', 'label' => 'Shift & OT Config', 'icon' => 'fa-business-time'],
                ['id' => 'attendance', 'label' => 'Attendance', 'icon' => 'fa-map-location-dot'],
                ['id' => 'salary', 'label' => 'Salary Slips', 'icon' => 'fa-money-bill-wave'],
            ]],
        ],
    ];
    return $nav[$role] ?? $nav['admin'];
}
