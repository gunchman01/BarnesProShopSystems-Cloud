-- Import once into empty barnesps_staging only.
USE `barnesps_staging`;
CREATE TABLE bps_registry (
 singleton TINYINT PRIMARY KEY CHECK (singleton=1),
 environment_name VARCHAR(20) NOT NULL DEFAULT 'staging' CHECK (environment_name='staging'),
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
CREATE TABLE business_identity (
 singleton TINYINT PRIMARY KEY CHECK (singleton=1),
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 environment_name VARCHAR(20) NOT NULL DEFAULT 'staging' CHECK (environment_name='staging'),
 schema_version INT NOT NULL DEFAULT 1
) ENGINE=InnoDB;
CREATE TABLE customers (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 source_id VARCHAR(80) UNIQUE,
 full_name VARCHAR(200) NOT NULL,
 phone VARCHAR(48), email VARCHAR(254), notes TEXT,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 deleted_utc DATETIME NULL,
 INDEX (full_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE balls (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 source_id VARCHAR(80) UNIQUE,
 vendor VARCHAR(120), model_name VARCHAR(180) NOT NULL,
 serial_number VARCHAR(100), weight_label VARCHAR(40), notes TEXT,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 deleted_utc DATETIME NULL,
 FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE drill_layouts (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 ball_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 hand ENUM('left','right') NOT NULL,
 measurements JSON NOT NULL,
 revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
 deleted_utc DATETIME NULL,
 FOREIGN KEY (ball_id) REFERENCES balls(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE change_log (
 seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 mutation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 device_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 entity ENUM('customer','ball','layout') NOT NULL,
 record_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision BIGINT UNSIGNED NOT NULL,
 operation ENUM('upsert','delete') NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(entity,record_id,revision)
) ENGINE=InnoDB;
START TRANSACTION;
INSERT INTO businesses(id,business_name,database_key,enabled) VALUES ('demo','XFrames Demo','barnesps_staging',0);
INSERT INTO locations(business_id,id,location_name) VALUES
('demo','sheridan','Sheridan Lanes'),
('demo','broken-arrow','Broken Arrow Lanes');
COMMIT;
INSERT INTO business_identity(singleton,business_id) VALUES (1,'demo');
