-- Import once into empty barnesps_management only.
USE `barnesps_management`;
CREATE TABLE bps_registry (
 singleton TINYINT PRIMARY KEY CHECK (singleton=1),
 environment_name VARCHAR(20) NOT NULL DEFAULT 'production' CHECK (environment_name='production'),
 schema_version INT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
INSERT INTO bps_registry(singleton) VALUES (1);

CREATE TABLE businesses (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 business_name VARCHAR(150) NOT NULL,
 database_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 enabled BOOLEAN NOT NULL DEFAULT FALSE,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE locations (
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 location_name VARCHAR(150) NOT NULL,
 enabled BOOLEAN NOT NULL DEFAULT TRUE,
 PRIMARY KEY (business_id,id),
 UNIQUE (business_id,location_name),
 FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE licenses (
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 plan_name VARCHAR(64) NOT NULL,
 expires_utc DATETIME NOT NULL,
 enabled BOOLEAN NOT NULL DEFAULT FALSE,
 FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE devices (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 location_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 label VARCHAR(100) NOT NULL,
 token_hash BINARY(32) NOT NULL UNIQUE,
 revoked_utc DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (business_id,location_id) REFERENCES locations(business_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
START TRANSACTION;
INSERT INTO businesses(id,business_name,database_key,enabled) VALUES ('xframes','XFrames','barnesps_xframes',0);
INSERT INTO locations(business_id,id,location_name) VALUES
('xframes','sheridan','Sheridan Lanes'),
('xframes','broken-arrow','Broken Arrow Lanes');
COMMIT;
