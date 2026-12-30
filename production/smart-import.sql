-- Import into barnesps_management. Idempotent. No tenant data is changed.
CREATE TABLE IF NOT EXISTS smart_scan_upload (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 token_hash BINARY(32) NOT NULL UNIQUE,
 shop INT UNSIGNED NOT NULL, device INT UNSIGNED NOT NULL,
 staff_id CHAR(32) NOT NULL, business_id CHAR(36) NOT NULL,
 expires DATETIME NOT NULL, photo MEDIUMBLOB NULL,
 INDEX(expires), INDEX(shop,device,staff_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS smart_scan_usage (
 shop INT UNSIGNED NOT NULL, day_utc DATE NOT NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 measured INT UNSIGNED NOT NULL DEFAULT 0,
 input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
 cached_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
 output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(shop,day_utc)
) ENGINE=InnoDB;
