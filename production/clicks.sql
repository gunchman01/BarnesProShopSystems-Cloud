CREATE TABLE IF NOT EXISTS campaign_test_links (
 token_hash BINARY(32) PRIMARY KEY, shop INT UNSIGNED NOT NULL,
 draft CHAR(32) NOT NULL, revision INT UNSIGNED NOT NULL,
 message_id CHAR(32) NOT NULL, label VARCHAR(60) NOT NULL,
 destination VARCHAR(500) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created DATETIME NOT NULL, accepted TINYINT NOT NULL DEFAULT 0,
 clicks INT UNSIGNED NOT NULL DEFAULT 0, last_click DATETIME NULL,
 INDEX(shop,draft,created), INDEX(shop,message_id), INDEX(created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
