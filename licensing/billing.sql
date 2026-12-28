USE barnesps_management;
-- Independent billing ledger: preserve issued invoices even after shop deletion.
CREATE TABLE IF NOT EXISTS bps_billing_profiles (
 shop INT UNSIGNED PRIMARY KEY,
 email VARCHAR(254) NOT NULL,
 next_date DATE NOT NULL,
 anchor_day TINYINT UNSIGNED NOT NULL,
 terms_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
 enabled TINYINT NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_invoices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 shop INT UNSIGNED NOT NULL,
 shop_name VARCHAR(120) NOT NULL,
 email VARCHAR(254) NOT NULL,
 package_name VARCHAR(24) NOT NULL,
 cycle VARCHAR(16) NOT NULL,
 period_start DATE NOT NULL,
 period_end DATE NOT NULL,
 created_at DATETIME NOT NULL,
 due_date DATE NOT NULL,
 amount_cents INT UNSIGNED NOT NULL,
 payment_url VARCHAR(2048) NOT NULL DEFAULT '',
 status ENUM('draft','sending','sent','uncertain','paid','void') NOT NULL DEFAULT 'draft',
 attempted_at DATETIME NULL,
 sent_at DATETIME NULL,
 paid_at DATETIME NULL,
 payment_reference VARCHAR(160) NULL,
 voided_at DATETIME NULL,
 UNIQUE KEY shop_period (shop,period_start),
 KEY shop_end (shop,period_end),
 KEY status_due (status,due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 invoice BIGINT UNSIGNED NOT NULL,
 event VARCHAR(40) NOT NULL,
 occurred DATETIME NOT NULL,
 FOREIGN KEY (invoice) REFERENCES bps_billing_invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
