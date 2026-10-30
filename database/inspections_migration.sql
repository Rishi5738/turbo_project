-- Inspection Sheet module: each "Save Inspection" on a GRN's Inspection screen now inserts its own
-- row here instead of overwriting fields on the `grn` record, so every inspection raised against a
-- GRN is kept as its own permanent, separately-listed record.
-- Run this once against an existing database (fresh installs get it from turbo.sql instead).

-- `grnId` holds either a `grn` row id (Purchase Order GRNs) or an `msGrn` row id (Material Supply
-- GRNs, see pages/msgrninspection.php) depending on each row's own `source` field - so it can no
-- longer carry a single-table foreign key. Cleanup on delete is instead explicit: see
-- purchasing_grn_delete() and ms_delete_linked_records() in includes/modules/purchasing.php.
CREATE TABLE IF NOT EXISTS `inspections` (
  `id` varchar(50) NOT NULL,
  `companyId` varchar(20) NOT NULL,
  `grnId` varchar(50) DEFAULT NULL,
  `poId` varchar(30) DEFAULT NULL,
  `materialId` varchar(30) DEFAULT NULL,
  `date` date DEFAULT NULL,
  `result` varchar(20) DEFAULT NULL,
  `data` longtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_insp_company` (`companyId`),
  KEY `fk_insp_grn` (`grnId`),
  CONSTRAINT `fk_insp_company` FOREIGN KEY (`companyId`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Run against an existing database that already has the old fk_insp_grn constraint (fresh installs
-- never create it, see above):
-- ALTER TABLE `inspections` DROP FOREIGN KEY `fk_insp_grn`;
