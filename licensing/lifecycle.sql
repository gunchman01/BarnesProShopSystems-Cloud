USE barnesps_management;
-- Retain the identifiers needed to recover old backups after a registration is removed.
CREATE TABLE IF NOT EXISTS pilot_archive (
 shop INT UNSIGNED PRIMARY KEY,
 archived_utc DATETIME NOT NULL,
 confirmation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 deleted_utc DATETIME NULL,
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 database_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin UNIQUE,
 founder_number TINYINT UNSIGNED UNIQUE
) ENGINE=InnoDB;
