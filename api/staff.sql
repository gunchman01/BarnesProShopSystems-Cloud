USE barnesps_staging;
CREATE TABLE api_staff (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    expires_utc DATETIME NOT NULL,
    enabled BOOLEAN NOT NULL DEFAULT FALSE,
    FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;
