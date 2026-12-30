-- Import into barnesps_management. Does not alter existing delivery unless a shop saves settings.
CREATE TABLE IF NOT EXISTS shop_mail_settings (
 shop INT UNSIGNED PRIMARY KEY,
 business_id VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 config_json TEXT NOT NULL,
 secret VARBINARY(4096) NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 verified_revision INT UNSIGNED NULL,
 updated_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(shop) REFERENCES pilot_shops(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS shop_mail_tests (
 shop INT UNSIGNED NOT NULL,
 day_utc DATE NOT NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(shop,day_utc),
 FOREIGN KEY(shop) REFERENCES pilot_shops(id) ON DELETE CASCADE
) ENGINE=InnoDB;
