USE barnesps_management;
-- Owner-approved shop-level access, single-use sign-in links, and renewal audit.
CREATE TABLE IF NOT EXISTS bps_billing_portal_access (
 shop INT UNSIGNED PRIMARY KEY,
 email VARCHAR(254) NOT NULL,
 enabled TINYINT NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL,
 KEY email_enabled(email,enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_portal_tokens (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 email VARCHAR(254) NOT NULL,
 expires_at DATETIME NOT NULL,
 consumed_at DATETIME NULL,
 KEY email_expiry(email,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_portal_rate (
 rate_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 attempts SMALLINT UNSIGNED NOT NULL,
 expires_at DATETIME NOT NULL,
 KEY expires_at(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_renewals (
 invoice BIGINT UNSIGNED PRIMARY KEY,
 shop INT UNSIGNED NOT NULL,
 previous_expiry DATE NOT NULL,
 new_expiry DATE NOT NULL,
 approved_at DATETIME NOT NULL,
 FOREIGN KEY(invoice) REFERENCES bps_billing_invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_upgrade_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 shop INT UNSIGNED NOT NULL,
 requested_by VARCHAR(254) NOT NULL,
 from_package VARCHAR(24) NOT NULL,
 from_cycle VARCHAR(16) NOT NULL,
 requested_package ENUM('professional','complete','core') NOT NULL,
 requested_cycle ENUM('monthly','annual') NOT NULL,
 status ENUM('pending','handled','declined') NOT NULL DEFAULT 'pending',
 created_at DATETIME NOT NULL,
 reviewed_at DATETIME NULL,
 pending_shop INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='pending' THEN shop ELSE NULL END) STORED,
 UNIQUE KEY one_pending(pending_shop),
 KEY shop_requests(shop,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
