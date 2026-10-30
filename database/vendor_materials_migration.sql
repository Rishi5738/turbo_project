-- Vendor Master: multi-item "Item / Material Supply List".
-- Run this once against an existing database (fresh installs get it from turbo.sql instead).
CREATE TABLE IF NOT EXISTS `vendormaterials` (
  `id` varchar(30) NOT NULL,
  `companyId` varchar(20) NOT NULL,
  `vendorId` varchar(30) NOT NULL,
  `materialId` varchar(30) NOT NULL,
  `createdDate` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_vendormaterials_company` (`companyId`),
  KEY `fk_vendormaterials_vendor` (`vendorId`),
  KEY `fk_vendormaterials_material` (`materialId`),
  CONSTRAINT `fk_vendormaterials_company` FOREIGN KEY (`companyId`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vendormaterials_vendor` FOREIGN KEY (`vendorId`) REFERENCES `vendors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_vendormaterials_material` FOREIGN KEY (`materialId`) REFERENCES `rawmaterials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
