USE barnesps_management;
CREATE TABLE IF NOT EXISTS cloud_shops(
 shop INT UNSIGNED PRIMARY KEY,
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 online BOOLEAN NOT NULL DEFAULT 0,
 FOREIGN KEY(shop) REFERENCES pilot_shops(id),
 FOREIGN KEY(business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS cloud_access(
 device INT UNSIGNED PRIMARY KEY,
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 location_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 staff_id CHAR(32) NOT NULL UNIQUE,
 staff_name VARCHAR(100) NOT NULL,
 staff_hash BINARY(32) NOT NULL UNIQUE,
 expires DATETIME NOT NULL,
 FOREIGN KEY(device) REFERENCES pilot_devices(id),
 FOREIGN KEY(business_id,location_id) REFERENCES locations(business_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
