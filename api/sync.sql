USE barnesps_staging;
ALTER TABLE change_log ADD COLUMN request_digest BINARY(32), ADD COLUMN staff_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin;
ALTER TABLE api_staff ADD COLUMN can_write BOOLEAN NOT NULL DEFAULT FALSE;
CREATE TABLE sync_lock (singleton TINYINT PRIMARY KEY CHECK(singleton=1)) ENGINE=InnoDB;
INSERT INTO sync_lock VALUES (1);
