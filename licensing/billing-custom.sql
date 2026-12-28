USE barnesps_management;
-- Additive custom billing terms for existing custom/manual subscriptions.
CREATE TABLE IF NOT EXISTS bps_billing_custom_rates (
 shop INT UNSIGNED PRIMARY KEY,
 cycle ENUM('monthly','annual') NOT NULL,
 amount_cents INT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
