<?php
/**
 * One-time backfill: creates a `grn` row (and a `stockTransactions` IN row for any receipt already
 * marked stockAdded) for every receipt that already exists inside purchaseOrders.receipts, from
 * before the GRN module existed. Safe to re-run - skips any receipt that already has a `grn` row.
 * Run once after applying database/grn_migration.sql: php database/grn_backfill.php
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$created = 0;
$txCreated = 0;
foreach (db_all('purchaseOrders') as $po) {
    $receipts = is_array($po['receipts'] ?? null) ? $po['receipts'] : [];
    foreach ($receipts as $rc) {
        $grnId = (string)($rc['id'] ?? '');
        if ($grnId === '' || db_find('grn', $grnId)) continue;
        $materialId = (string)($rc['rawMaterialId'] ?? '');
        if ($materialId === '') continue;
        $stocked = !empty($rc['stockAdded']);
        db_save('grn', [
            'id' => $grnId, 'companyId' => $po['companyId'], 'poId' => $po['id'], 'vendorId' => $rc['vendorId'] ?? ($po['vendorId'] ?? ''),
            'materialId' => $materialId, 'date' => $rc['date'] ?? ($po['orderDate'] ?? today()), 'qty' => $rc['qty'] ?? 0,
            'returnedQty' => 0, 'status' => $stocked ? 'stocked' : 'pending_stock',
            'item' => $rc['item'] ?? ($rc['rawMaterialName'] ?? ''), 'rate' => $rc['rate'] ?? 0, 'gstPct' => $rc['gstPct'] ?? 0,
            'amount' => $rc['amount'] ?? 0, 'invoiceNo' => $rc['invoiceNo'] ?? '', 'remarks' => $rc['remarks'] ?? '',
            'receivedBy' => $rc['receivedBy'] ?? '', 'createdAt' => $rc['createdAt'] ?? ($rc['date'] ?? ''),
        ]);
        $created++;
        if ($stocked) {
            db_save('stockTransactions', [
                'id' => uid('STX'), 'companyId' => $po['companyId'], 'materialId' => $materialId,
                'date' => $rc['date'] ?? today(), 'qty' => $rc['qty'] ?? 0, 'type' => 'in',
                'vendorId' => $rc['vendorId'] ?? ($po['vendorId'] ?? ''), 'grnId' => $grnId, 'poId' => $po['id'],
                'item' => $rc['item'] ?? '',
            ]);
            $txCreated++;
        }
    }
}
echo "Backfilled $created GRN record(s) and $txCreated stock transaction(s).\n";
