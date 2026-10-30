-- Notification bell: persisted, per-company notifications with real read/unread state.
-- Run this once (phpMyAdmin > SQL tab, or `mysql -u root turboproject2 < notifications_migration.sql`).

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `companyId` VARCHAR(20) NOT NULL,
  `type` VARCHAR(30) NOT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `message` VARCHAR(500) NOT NULL DEFAULT '',
  `link` VARCHAR(255) NOT NULL DEFAULT '',
  `dedupeKey` VARCHAR(191) NOT NULL,
  `isRead` TINYINT(1) NOT NULL DEFAULT 0,
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `readAt` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_company_dedupe` (`companyId`, `dedupeKey`),
  KEY `idx_company_read` (`companyId`, `isRead`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Seed: mark every pre-existing record as already-notified (read), so the live sweep in
-- includes/modules/notifications.php only ever raises a "new ..." notification for a record
-- created after this migration runs, instead of flooding the bell with the entire history.
INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, readAt)
SELECT companyId, 'customer_new', '', '', '', CONCAT('customer_new_', id), 1, NOW()
FROM customers WHERE companyId IS NOT NULL AND companyId <> '';

INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, readAt)
SELECT companyId, 'so_new', '', '', '', CONCAT('so_new_', id), 1, NOW()
FROM saleorders WHERE companyId IS NOT NULL AND companyId <> '';

INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, readAt)
SELECT companyId, 'po_new', '', '', '', CONCAT('po_new_', id), 1, NOW()
FROM purchaseorders WHERE companyId IS NOT NULL AND companyId <> '';

INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, readAt)
SELECT companyId, 'invoice_new', '', '', '', CONCAT('invoice_new_', id), 1, NOW()
FROM invoices WHERE companyId IS NOT NULL AND companyId <> '';

INSERT IGNORE INTO notifications (companyId, type, title, message, link, dedupeKey, isRead, readAt)
SELECT companyId, 'payment_new', '', '', '', CONCAT('payment_new_', id), 1, NOW()
FROM paymentreceipts WHERE companyId IS NOT NULL AND companyId <> '';
