-- Adds Accounts Payable tracking for vendors: an `outstanding` balance on vendors (mirrors
-- customers.outstanding) plus a vendorpayments table (mirrors paymentreceipts) for money paid out
-- against a vendor's opening balance. Backfills outstanding = openingBalance for existing vendors.

ALTER TABLE vendors ADD COLUMN outstanding DECIMAL(12,2) DEFAULT 0 AFTER openingBalance;
UPDATE vendors SET outstanding = openingBalance;

CREATE TABLE IF NOT EXISTS vendorpayments (
  id VARCHAR(40) NOT NULL PRIMARY KEY,
  companyId VARCHAR(20) NOT NULL,
  vendorId VARCHAR(30) NOT NULL,
  date DATE NULL,
  amount DECIMAL(14,2) DEFAULT 0,
  mode VARCHAR(20) NULL,
  data LONGTEXT NULL,
  KEY idx_company (companyId),
  KEY idx_vendor (vendorId)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
