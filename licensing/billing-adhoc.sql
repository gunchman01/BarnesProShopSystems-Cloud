USE barnesps_management;
-- Requires billing.sql. Existing invoices remain subscriptions.
-- Apply before the new PHP files, after backing up the management DB.
SET @bps_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bps_billing_invoices' AND COLUMN_NAME='invoice_kind'), 'SELECT 1', 'ALTER TABLE bps_billing_invoices ADD COLUMN invoice_kind ENUM(''subscription'',''adhoc'') NOT NULL DEFAULT ''subscription'', ADD COLUMN description VARCHAR(255) NULL, ADD COLUMN adhoc_request CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, ADD COLUMN subscription_period_start DATE GENERATED ALWAYS AS (CASE WHEN invoice_kind=''subscription'' THEN period_start ELSE NULL END) STORED, ADD UNIQUE KEY shop_subscription_period (shop,subscription_period_start), ADD UNIQUE KEY adhoc_request (adhoc_request)');
PREPARE bps_stmt FROM @bps_ddl;
EXECUTE bps_stmt;
DEALLOCATE PREPARE bps_stmt;
-- Only remove the old constraint after the replacement exists.
SET @bps_ddl = IF(EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bps_billing_invoices' AND INDEX_NAME='shop_period') AND EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bps_billing_invoices' AND INDEX_NAME='shop_subscription_period'), 'ALTER TABLE bps_billing_invoices DROP INDEX shop_period', 'SELECT 1');
PREPARE bps_stmt FROM @bps_ddl;
EXECUTE bps_stmt;
DEALLOCATE PREPARE bps_stmt;
