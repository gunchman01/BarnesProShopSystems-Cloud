USE barnesps_management;
-- Additive: keep invoices, Stripe links, shop licenses and legacy key untouched.
CREATE TABLE IF NOT EXISTS bps_admin_auth (
 singleton TINYINT UNSIGNED PRIMARY KEY,
 password_hash VARCHAR(255) NULL,
 failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 locked_until DATETIME NULL,
 changed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO bps_admin_auth(singleton) VALUES(1);
CREATE TABLE IF NOT EXISTS bps_billing_notices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 invoice BIGINT UNSIGNED NOT NULL,
 kind ENUM('receipt','reminder','resend') NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 status ENUM('reserved','accepted','uncertain') NOT NULL DEFAULT 'reserved',
 attempted_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 UNIQUE KEY invoice_notice_request(invoice,kind,request_key),
 KEY invoice_notice(invoice,kind),
 FOREIGN KEY(invoice) REFERENCES bps_billing_invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
