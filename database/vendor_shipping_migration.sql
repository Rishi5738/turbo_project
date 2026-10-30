-- Adds a shipping/dispatch address to vendors, separate from their billing address
-- (mirrors customers.shippingAddress/shippingCity/shippingState/shippingPincode/sameShip).
ALTER TABLE `vendors`
  ADD COLUMN `shippingAddress` text DEFAULT NULL AFTER `pincode`,
  ADD COLUMN `shippingCity` varchar(60) DEFAULT '' AFTER `shippingAddress`,
  ADD COLUMN `shippingState` varchar(60) DEFAULT '' AFTER `shippingCity`,
  ADD COLUMN `shippingPincode` varchar(10) DEFAULT '' AFTER `shippingState`,
  ADD COLUMN `sameShip` tinyint(1) DEFAULT 0 AFTER `shippingPincode`;
