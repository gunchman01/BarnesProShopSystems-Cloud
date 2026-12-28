USE barnesps_management;
-- Sandbox authorization and payment history. No card numbers, CVCs or client secrets.
CREATE TABLE IF NOT EXISTS bps_billing_card_mandates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 shop INT UNSIGNED NOT NULL,
 email VARCHAR(254) NOT NULL,
 package_name VARCHAR(24) NOT NULL,
 cycle VARCHAR(16) NOT NULL,
 amount_cents INT UNSIGNED NOT NULL,
 nonce CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 status ENUM('pending','active','revoked') NOT NULL DEFAULT 'pending',
 created_at DATETIME NOT NULL,
 activated_at DATETIME NULL,
 revoked_at DATETIME NULL,
 customer_id VARCHAR(100) NULL,
 session_id VARCHAR(180) NULL UNIQUE,
 payment_method VARCHAR(100) NULL,
 setup_intent VARCHAR(100) NULL,
 active_shop INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status IN ('pending','active') THEN shop ELSE NULL END) STORED,
 UNIQUE KEY one_active(active_shop)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_card_charges (
 invoice BIGINT UNSIGNED PRIMARY KEY,
 mandate BIGINT UNSIGNED NOT NULL,
 nonce CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 amount_cents INT UNSIGNED NOT NULL,
 intent_id VARCHAR(100) NULL UNIQUE,
 status ENUM('reserved','ready','submitted','processing','review','succeeded','canceled') NOT NULL DEFAULT 'reserved',
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 paid_at DATETIME NULL,
 FOREIGN KEY(invoice) REFERENCES bps_billing_invoices(id),
 FOREIGN KEY(mandate) REFERENCES bps_billing_card_mandates(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
