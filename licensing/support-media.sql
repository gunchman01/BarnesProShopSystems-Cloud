USE barnesps_management;
-- Private screenshots and notification reservations. Safe to import twice.
CREATE TABLE IF NOT EXISTS bps_support_attachments (
 message BIGINT UNSIGNED PRIMARY KEY,
 image MEDIUMBLOB NOT NULL,
 digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 FOREIGN KEY(message) REFERENCES bps_support_messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_support_notifications (
 message BIGINT UNSIGNED PRIMARY KEY,
 status ENUM('reserved','accepted','uncertain') NOT NULL,
 created_at DATETIME NOT NULL,
 FOREIGN KEY(message) REFERENCES bps_support_messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
