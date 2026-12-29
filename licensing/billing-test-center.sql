-- Isolated synthetic Stripe sandbox records. No references to customers, shops,
-- invoices, subscriptions, renewals, stock or production payment tables.
USE barnesps_management;
CREATE TABLE IF NOT EXISTS bps_billing_test_runs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 nonce CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 kind ENUM('link','card') NOT NULL,
 amount_cents INT UNSIGNED NOT NULL DEFAULT 100,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 link_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
 checkout_id VARCHAR(180) CHARACTER SET ascii COLLATE ascii_bin NULL,
 checkout_url VARCHAR(2048) NULL,
 customer_id VARCHAR(100) NULL,
 method_id VARCHAR(100) NULL,
 intent_id VARCHAR(100) NULL,
 outcome VARCHAR(32) NOT NULL DEFAULT 'new',
 paid_at DATETIME NULL,
 mail_state ENUM('none','attempted','accepted','uncertain') NOT NULL DEFAULT 'none'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
