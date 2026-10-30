-- Vendor Master: adds Qty/Rate/GST% columns to the Item/Material Supply List table, mirroring the
-- Purchase Order item table's layout. Run this once against an existing database (fresh installs get
-- it from turbo.sql instead).
ALTER TABLE `vendormaterials`
  ADD COLUMN IF NOT EXISTS `qty` decimal(12,3) DEFAULT 0.000 AFTER `materialId`,
  ADD COLUMN IF NOT EXISTS `rate` decimal(12,2) DEFAULT 0.00 AFTER `qty`,
  ADD COLUMN IF NOT EXISTS `gstPct` decimal(5,2) DEFAULT 0.00 AFTER `rate`;
