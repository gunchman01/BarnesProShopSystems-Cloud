-- Apply to barnesps_management. Independent add-on, no pricing or license changes.
CREATE TABLE IF NOT EXISTS smart_scan_policy (
 shop INT UNSIGNED NOT NULL PRIMARY KEY,
 enabled TINYINT(1) NOT NULL DEFAULT 0,
 daily_limit INT UNSIGNED NOT NULL DEFAULT 0,
 monthly_limit INT UNSIGNED NOT NULL DEFAULT 0,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 updated_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
