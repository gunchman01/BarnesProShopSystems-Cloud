CREATE TABLE IF NOT EXISTS pickup_receipts (
 shop INT UNSIGNED NOT NULL,
 request_id CHAR(36) CHARACTER SET ascii NOT NULL,
 customer VARCHAR(64) NOT NULL,
 created DATETIME NOT NULL,
 accepted DATETIME NULL,
 PRIMARY KEY(shop,request_id),
 INDEX recent(shop,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
