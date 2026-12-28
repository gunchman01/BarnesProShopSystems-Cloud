USE barnesps_management;
-- Requires billing.sql. No existing billing rows or license records are modified.
CREATE TABLE IF NOT EXISTS bps_billing_stripe (
 invoice BIGINT UNSIGNED NOT NULL,
 mode ENUM('test','live') NOT NULL,
 nonce CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reserved_at DATETIME NOT NULL,
 price_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
 link_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
 link_url VARCHAR(2048) NULL,
 session_id VARCHAR(180) CHARACTER SET ascii COLLATE ascii_bin NULL,
 payment_intent VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
 paid_at DATETIME NULL,
 issue VARCHAR(120) NULL,
 PRIMARY KEY(invoice,mode),
 UNIQUE KEY nonce (nonce),
 UNIQUE KEY link_id (link_id),
 UNIQUE KEY session_id (session_id),
 UNIQUE KEY payment_intent (payment_intent),
 FOREIGN KEY (invoice) REFERENCES bps_billing_invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_billing_stripe_events (
 event_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 invoice BIGINT UNSIGNED NOT NULL,
 mode ENUM('test','live') NOT NULL,
 result VARCHAR(32) NOT NULL,
 received_at DATETIME NOT NULL,
 FOREIGN KEY (invoice,mode) REFERENCES bps_billing_stripe(invoice,mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
