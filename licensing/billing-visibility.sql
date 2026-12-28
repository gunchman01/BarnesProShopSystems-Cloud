USE barnesps_management;
-- Reversible removal only. Invoice numbers, Stripe data and all audit rows remain.
CREATE TABLE IF NOT EXISTS bps_billing_hidden (
 invoice BIGINT UNSIGNED PRIMARY KEY,
 kind ENUM('deleted','archived') NOT NULL,
 hidden_at DATETIME NOT NULL,
 FOREIGN KEY(invoice) REFERENCES bps_billing_invoices(id),
 KEY kind_hidden(kind,hidden_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
