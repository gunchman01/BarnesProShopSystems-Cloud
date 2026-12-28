USE barnesps_management;
-- Append-only conversation history; shop name snapshot survives shop archival.
CREATE TABLE IF NOT EXISTS bps_support_tickets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 shop INT UNSIGNED NOT NULL,
 shop_name VARCHAR(120) NOT NULL,
 subject VARCHAR(160) NOT NULL,
 category ENUM('support','bug','enhancement') NOT NULL,
 status ENUM('open','in_progress','waiting_customer','resolved','closed') NOT NULL DEFAULT 'open',
 priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
 created_by ENUM('shop','admin') NOT NULL,
 creator_email VARCHAR(254) NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 last_public_actor ENUM('shop','admin') NOT NULL,
 KEY shop_status(shop,status,updated_at),
 KEY queue(status,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bps_support_messages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket BIGINT UNSIGNED NOT NULL,
 actor ENUM('shop','admin') NOT NULL,
 kind ENUM('public','internal','status') NOT NULL DEFAULT 'public',
 body TEXT NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 created_at DATETIME NOT NULL,
 FOREIGN KEY(ticket) REFERENCES bps_support_tickets(id),
 KEY ticket_history(ticket,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
