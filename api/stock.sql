USE barnesps_staging;
CREATE TABLE IF NOT EXISTS stock_snapshots (
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 location_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reported_utc DATETIME NOT NULL,
 quantities JSON NOT NULL,
 PRIMARY KEY(business_id,location_id),
 FOREIGN KEY (business_id,location_id) REFERENCES locations(business_id,id)
) ENGINE=InnoDB;
