<?php
/**
 * Notification bell: persisted per-company notifications (table `notifications`, see
 * database/notifications_migration.sql) with real read/unread state that survives logins and
 * page reloads.
 *
 * notifications_sweep() is the generator: called once per bell render (first paint in
 * includes/navbar.php, and every poll in api/notifications.php) it scans live records and
 * upserts a row per alert, keyed by a stable `dedupeKey` so the same event is never duplicated.
 * "New record" events (customer/sale order/purchase order/invoice/payment) are inserted once and
 * never touched again. Due-date-style alerts (warranty, stock, SO reminders, PO overdue, pending
 * payments, and the logged Payment/Purchase Reminders from the Payment & Purchase Reminders page)
 * are refreshed every sweep and pruned once resolved, so a cleared alert disappears and can re-fire
 * later without manual cleanup.
 */
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/stock.php';
require_once __DIR__ . '/billing.php';

/** Insert-once event notification (new customer/SO/PO/invoice/payment). No-op if it already exists. */
function notifications_emit_once(string $companyId, string $type, string $title, string $message, string $link, string $dedupeKey): void {
    $pdo = get_pdo();
    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, createdAt)
         VALUES (?, ?, ?, ?, ?, ?, 0, NOW())'
    );
    $stmt->execute([$companyId, $type, $title, $message, $link, $dedupeKey]);
}

/** Refreshable alert notification: content is kept current, read state is left alone. */
function notifications_emit_live(string $companyId, string $type, string $title, string $message, string $link, string $dedupeKey): void {
    $pdo = get_pdo();
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, createdAt)
         VALUES (?, ?, ?, ?, ?, ?, 0, NOW())
         ON DUPLICATE KEY UPDATE title = VALUES(title), message = VALUES(message), link = VALUES(link), type = VALUES(type)'
    );
    $stmt->execute([$companyId, $type, $title, $message, $link, $dedupeKey]);
}

/** Remove live alerts of $type whose dedupeKey is no longer in $validKeys (the alert resolved). */
function notifications_prune(string $companyId, string $type, array $validKeys): void {
    $pdo = get_pdo();
    if (!$validKeys) {
        $stmt = $pdo->prepare('DELETE FROM notifications WHERE companyId = ? AND type = ?');
        $stmt->execute([$companyId, $type]);
        return;
    }
    $placeholders = implode(',', array_fill(0, count($validKeys), '?'));
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE companyId = ? AND type = ? AND dedupeKey NOT IN ($placeholders)");
    $stmt->execute(array_merge([$companyId, $type], $validKeys));
}

/**
 * Scan live records for the active company and keep the `notifications` table in sync:
 * new-record events are inserted once; due-date/stock-style alerts are refreshed and pruned.
 */
function notifications_sweep(array $co): void {
    $companyId = (string)($co['id'] ?? '');
    if ($companyId === '') return;
    $today = today();

    // 1) One-time "new record" events.
    foreach (db_scoped('customers') as $c) {
        notifications_emit_once($companyId, 'customer_new', 'New customer added',
            ($c['name'] ?? $c['id']) . ' was added as a customer.', url('customerdetail', ['id' => $c['id']]), 'customer_new_' . $c['id']);
    }
    foreach (db_scoped('saleOrders') as $s) {
        $cust = db_find('customers', $s['customerId'] ?? '');
        notifications_emit_once($companyId, 'so_new', 'New sale order',
            'Sale order ' . $s['id'] . ' created for ' . (($cust['name'] ?? '') ?: 'a customer') . '.',
            url('saleorderdetail', ['id' => $s['id']]), 'so_new_' . $s['id']);
    }
    foreach (db_scoped('purchaseOrders') as $p) {
        $v = db_find('vendors', $p['vendorId'] ?? '');
        notifications_emit_once($companyId, 'po_new', 'New purchase order',
            'Purchase order ' . $p['id'] . ' created for ' . (($v['name'] ?? '') ?: 'a vendor') . '.',
            url('purchaseorderdetail', ['id' => $p['id']]), 'po_new_' . $p['id']);
    }
    foreach (db_scoped('invoices') as $i) {
        $cust = db_find('customers', $i['customerId'] ?? '');
        notifications_emit_once($companyId, 'invoice_new', 'New invoice raised',
            'Invoice ' . $i['id'] . ' (' . inr($i['total'] ?? 0) . ') raised for ' . (($cust['name'] ?? '') ?: 'a customer') . '.',
            url('invoicedetail', ['id' => $i['id']]), 'invoice_new_' . $i['id']);
    }
    foreach (db_scoped('paymentReceipts') as $pr) {
        $cust = db_find('customers', $pr['customerId'] ?? '');
        notifications_emit_once($companyId, 'payment_new', 'Payment received',
            inr($pr['amount'] ?? 0) . ' received from ' . (($cust['name'] ?? '') ?: 'a customer') . ' (' . ($pr['mode'] ?? '') . ').',
            url('paymentdetail', ['id' => $pr['id']]), 'payment_new_' . $pr['id']);
    }

    // 2) Warranty expiring within 15 days.
    $validKeys = [];
    foreach (stock_assets_expiring_soon(15) as $a) {
        $days = $a['daysLeft'];
        $key = 'warranty_' . $a['id'];
        $validKeys[] = $key;
        $sub = $days < 0
            ? 'Warranty expired ' . abs($days) . ' day(s) ago on ' . fmt_date($a['warrantyExpiry']) . ' — renew or replace this asset now.'
            : ($days === 0 ? 'Warranty expires today (' . fmt_date($a['warrantyExpiry']) . ').'
                           : 'Warranty expires in ' . $days . ' day(s) on ' . fmt_date($a['warrantyExpiry']) . '.');
        notifications_emit_live($companyId, 'warranty', 'Warranty expiring: ' . (($a['name'] ?? '') ?: $a['id']), $sub,
            url('assetdetail', ['id' => $a['id']]), $key);
    }
    notifications_prune($companyId, 'warranty', $validKeys);

    // 3) Low stock / tool life.
    $validKeys = [];
    foreach (db_scoped('rawMaterials') as $r) {
        if (stock_raw_state($r) === 'low') {
            $key = 'stock_rm_' . $r['id'];
            $validKeys[] = $key;
            $u = $r['unit'] ?? '';
            notifications_emit_live($companyId, 'stock', 'Low stock: ' . (($r['name'] ?? '') ?: $r['id']),
                'Raw material: ' . core_num($r['currentStock'] ?? 0) . ' ' . $u . ' left (reorder level ' . core_num($r['reorderLevel'] ?? 0) . ' ' . $u . ').',
                url('rawmaterialdetail', ['id' => $r['id']]), $key);
        }
    }
    foreach (db_scoped('finishedInventory') as $f) {
        if (stock_fin_state($f) === 'low') {
            $key = 'stock_fin_' . $f['id'];
            $validKeys[] = $key;
            $u = $f['unit'] ?? '';
            notifications_emit_live($companyId, 'stock', 'Low stock: ' . (($f['name'] ?? '') ?: $f['id']),
                'Finished goods: ' . core_num($f['currentStock'] ?? 0) . ' ' . $u . ' left (low stock level ' . core_num($f['lowStockLevel'] ?? 0) . ' ' . $u . ').',
                url('finisheditemdetail', ['id' => $f['id']]), $key);
        }
    }
    foreach (db_scoped('tools') as $t) {
        $st = stock_tool_state($t);
        if ($st === 'low' || $st === 'life') {
            $key = 'stock_tool_' . $t['id'];
            $validKeys[] = $key;
            $sub = $st === 'life'
                ? ('Tool life used ' . (stock_life_pct($t) ?? 0) . '% of rated life — plan a replacement.')
                : ('Tool stock: ' . core_num($t['currentStock'] ?? 0) . ' left (low stock level ' . core_num($t['lowStockLevel'] ?? 0) . ').');
            notifications_emit_live($companyId, 'stock', ($st === 'life' ? 'Tool life ending: ' : 'Low stock: ') . (($t['name'] ?? '') ?: $t['id']), $sub,
                url('tooldetail', ['id' => $t['id']]), $key);
        }
    }
    notifications_prune($companyId, 'stock', $validKeys);

    // 4) Sale order delivery alerts (active orders only). Threshold configured on the Reminder Master
    // page (pages/remindermaster.php) - "days before Delivery Due Date" - so this sweep and that page's
    // own live list always agree on the exact same window.
    $soReminderDays = (int)setting_get('soReminderDays', 15);
    $validKeys = [];
    foreach (db_scoped('saleOrders') as $s) {
        if (($s['status'] ?? '') === 'completed') continue;
        $dueDate = $s['dueDate'] ?? '';
        $cust = db_find('customers', $s['customerId'] ?? '');
        $custName = ($cust['name'] ?? '') ?: 'Customer';

        $daysToDelivery = ($dueDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate))
            ? (int)round((strtotime($dueDate) - strtotime($today)) / 86400) : null;

        if ($daysToDelivery === null || $daysToDelivery > $soReminderDays) continue;

        $parts = [];
        if ($daysToDelivery < 0) {
            $parts[] = 'Delivery was due on ' . fmt_date($dueDate) . ' (' . abs($daysToDelivery) . 'd ago).';
        } elseif ($daysToDelivery === 0) {
            $parts[] = 'Delivery is scheduled for today (' . fmt_date($dueDate) . ').';
        } else {
            $parts[] = 'Delivery due in ' . $daysToDelivery . ' day(s) on ' . fmt_date($dueDate) . '.';
        }
        $sub = implode(' ', $parts);

        $key = 'so_due_' . $s['id'];
        $validKeys[] = $key;
        notifications_emit_live($companyId, 'so_due', $s['id'] . ' — ' . $custName, $sub, url('saleorderdetail', ['id' => $s['id']]), $key);
    }
    notifications_prune($companyId, 'so_due', $validKeys);

    // 5) Purchase orders overdue (not yet received, expected date already passed).
    $validKeys = [];
    foreach (db_scoped('purchaseOrders') as $p) {
        if (($p['status'] ?? '') !== 'received' && !empty($p['expectedDate']) && $p['expectedDate'] < $today) {
            $key = 'po_overdue_' . $p['id'];
            $validKeys[] = $key;
            $v = db_find('vendors', $p['vendorId'] ?? '');
            notifications_emit_live($companyId, 'po_overdue', $p['id'] . ' — ' . (($v['name'] ?? '') ?: 'Vendor'),
                'Expected on ' . fmt_date($p['expectedDate']) . ' — still not received.',
                url('purchaseorderdetail', ['id' => $p['id']]), $key);
        }
    }
    notifications_prune($companyId, 'po_overdue', $validKeys);

    // 6) Pending / overdue customer payments.
    $validKeys = [];
    foreach (db_scoped('invoices') as $i) {
        $bal = billing_money(billing_payable($i) - ($i['paidAmount'] ?? 0));
        if (($i['status'] ?? '') === 'paid' || $bal <= 0.005) continue;
        $key = 'invoice_pending_' . $i['id'];
        $validKeys[] = $key;
        $cust = db_find('customers', $i['customerId'] ?? '');
        notifications_emit_live($companyId, 'invoice_pending', 'Pending payment: ' . $i['id'],
            inr($bal) . ' outstanding from ' . (($cust['name'] ?? '') ?: 'customer') . ' (invoiced ' . fmt_date($i['date'] ?? '') . ').',
            url('invoicedetail', ['id' => $i['id']]), $key);
    }
    notifications_prune($companyId, 'invoice_pending', $validKeys);

    // 7) Payment Reminders (debtor, Payment & Purchase Reminders page): due/overdue reminders logged
    // against a customer who still has an outstanding balance. One notification per customer, keyed to
    // the specific latest reminder's own id (not the customer id) - so logging a brand new reminder
    // always creates a fresh, genuinely-unread notification instead of silently refreshing the text of
    // one the user may have already read, and the superseded reminder's old notification is pruned away.
    $validKeys = [];
    foreach (billing_debtors() as $c) {
        $rems = billing_reminders_for('debtor', $c['id']);
        if (!$rems) continue;
        $latest = $rems[0];
        $remDate = $latest['reminderDate'] ?? '';
        if ($remDate === '' || $remDate > $today) continue;
        $days = (int)round((strtotime($today) - strtotime($remDate)) / 86400);
        $key = 'payment_reminder_' . $latest['id'];
        $validKeys[] = $key;
        $sub = ($days === 0 ? 'Reminder date is today' : 'Reminder was set for ' . fmt_date($remDate) . ' (' . $days . 'd ago)')
            . ' — ' . inr($c['outstanding']) . ' outstanding.'
            . (!empty($latest['note']) ? ' Note: ' . $latest['note'] . '.' : '');
        notifications_emit_live($companyId, 'payment_reminder', 'Payment reminder: ' . (($c['name'] ?? '') ?: $c['id']), $sub,
            url('reminders', ['tab' => 'payment']), $key);
    }
    notifications_prune($companyId, 'payment_reminder', $validKeys);

    // 8) Purchase Reminders (creditor, Payment & Purchase Reminders page): due/overdue reminders logged
    // against a vendor who still has a purchase order not yet received. Keyed by reminder id, same
    // reasoning as the payment reminders above.
    $validKeys = [];
    $pendingVendorIds = [];
    foreach (db_scoped('purchaseOrders') as $p) {
        if (($p['status'] ?? '') !== 'received') $pendingVendorIds[(string)($p['vendorId'] ?? '')] = true;
    }
    foreach (array_keys($pendingVendorIds) as $vendorId) {
        if ($vendorId === '') continue;
        $rems = billing_reminders_for('creditor', $vendorId);
        if (!$rems) continue;
        $latest = $rems[0];
        $remDate = $latest['reminderDate'] ?? '';
        if ($remDate === '' || $remDate > $today) continue;
        $days = (int)round((strtotime($today) - strtotime($remDate)) / 86400);
        $v = db_find('vendors', $vendorId);
        $key = 'purchase_reminder_' . $latest['id'];
        $validKeys[] = $key;
        $sub = ($days === 0 ? 'Reminder date is today' : 'Reminder was set for ' . fmt_date($remDate) . ' (' . $days . 'd ago)')
            . ' — ' . inr($latest['amount'] ?? 0) . ' follow-up.'
            . (!empty($latest['note']) ? ' Note: ' . $latest['note'] . '.' : '');
        notifications_emit_live($companyId, 'purchase_reminder', 'Purchase reminder: ' . (($v['name'] ?? '') ?: $vendorId), $sub,
            url('reminders', ['tab' => 'purchase']), $key);
    }
    notifications_prune($companyId, 'purchase_reminder', $validKeys);
}

/** Unread count for the active company (drives the bell badge). */
function notifications_unread_count(string $companyId): int {
    $stmt = get_pdo()->prepare('SELECT COUNT(*) FROM notifications WHERE companyId = ? AND isRead = 0');
    $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

/** "2m ago" / "3h ago" / "5d ago" / an actual date beyond a week, for a notification's createdAt. */
function notifications_time_ago(string $createdAt): string {
    $diff = time() - strtotime($createdAt);
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 7 * 86400) return floor($diff / 86400) . 'd ago';
    return fmt_date(substr($createdAt, 0, 10));
}

/** Notifications for the bell panel: unread first, newest first within each group. Read ones kept for history. */
function notifications_list(string $companyId, int $limit = 40): array {
    // title = '' marks a migration seed placeholder (pre-existing record backfilled as already-read
    // history, never shown) rather than a real event — exclude those from the panel.
    $stmt = get_pdo()->prepare(
        "SELECT id, type, title, message, link, isRead, createdAt FROM notifications
         WHERE companyId = ? AND title <> '' ORDER BY isRead ASC, createdAt DESC LIMIT " . (int)$limit
    );
    $stmt->execute([$companyId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) $row['timeAgo'] = notifications_time_ago($row['createdAt']);
    return $rows;
}

/** Mark one notification as read (scoped to the active company). Returns true if a row changed. */
function notifications_mark_read(string $companyId, int $id): bool {
    $stmt = get_pdo()->prepare('UPDATE notifications SET isRead = 1, readAt = NOW() WHERE id = ? AND companyId = ? AND isRead = 0');
    $stmt->execute([$id, $companyId]);
    return $stmt->rowCount() > 0;
}

/** Mark every notification for the active company as read. */
function notifications_mark_all_read(string $companyId): void {
    $stmt = get_pdo()->prepare('UPDATE notifications SET isRead = 1, readAt = NOW() WHERE companyId = ? AND isRead = 0');
    $stmt->execute([$companyId]);
}
