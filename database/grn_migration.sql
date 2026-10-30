-- GRN (Goods Receipt Note) module: a queryable, first-class mirror of each Purchase Order receipt
-- line (previously only readable by digging through purchaseorders.data->receipts[]), plus a stock
-- movement ledger (IN from GRNs stored to inventory, OUT from returns against a specific GRN).
-- Run this once against an existing database (fresh installs get it from turbo.sql instead).

CREATE TABLE IF NOT EXISTS `grn` (
  `id` varchar(50) NOT NULL,
  `companyId` varchar(20) NOT NULL,
  `poId` varchar(30) NOT NULL,
  `vendorId` varchar(30) NOT NULL,
  `materialId` varchar(30) NOT NULL,
  `date` date DEFAULT NULL,
  `qty` decimal(12,3) DEFAULT 0.000,
  `returnedQty` decimal(12,3) DEFAULT 0.000,
  `status` varchar(20) DEFAULT 'pending_stock',
  `data` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_grn_company` (`companyId`),
  KEY `fk_grn_po` (`poId`),
  KEY `fk_grn_vendor` (`vendorId`),
  KEY `fk_grn_material` (`materialId`),
  CONSTRAINT `fk_grn_company` FOREIGN KEY (`companyId`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_grn_po` FOREIGN KEY (`poId`) REFERENCES `purchaseorders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_grn_vendor` FOREIGN KEY (`vendorId`) REFERENCES `vendors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_grn_material` FOREIGN KEY (`materialId`) REFERENCES `rawmaterials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `stocktransactions` (
  `id` varchar(40) NOT NULL,
  `companyId` varchar(20) NOT NULL,
  `materialId` varchar(30) NOT NULL,
  `date` date DEFAULT NULL,
  `qty` decimal(12,3) DEFAULT 0.000,
  `type` varchar(10) NOT NULL,
  `vendorId` varchar(30) DEFAULT NULL,
  `grnId` varchar(50) DEFAULT NULL,
  `poId` varchar(30) DEFAULT NULL,
  `data` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_stx_company` (`companyId`),
  KEY `fk_stx_material` (`materialId`),
  CONSTRAINT `fk_stx_company` FOREIGN KEY (`companyId`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_stx_material` FOREIGN KEY (`materialId`) REFERENCES `rawmaterials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Optional link from an existing return to the specific GRN it was raised against (nullable - legacy
-- returns and any return not raised against a specific GRN keep working exactly as before).
ALTER TABLE `returns` ADD COLUMN IF NOT EXISTS `grnId` varchar(50) DEFAULT NULL AFTER `date`;
