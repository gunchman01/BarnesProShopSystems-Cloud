-- Import once into empty barnesps_xframes only.
USE `barnesps_xframes`;
CREATE TABLE business_identity (
 singleton TINYINT PRIMARY KEY CHECK (singleton=1),
 business_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 environment_name VARCHAR(20) NOT NULL DEFAULT 'production' CHECK (environment_name='production'),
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
INSERT INTO business_identity(singleton,business_id) VALUES (1,'xframes');
