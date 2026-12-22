USE barnesps_management;
CREATE TABLE IF NOT EXISTS pilot_plans (
 shop INT UNSIGNED PRIMARY KEY,
 package_name VARCHAR(24) NOT NULL,
 cycle VARCHAR(16) NOT NULL,
 trial_end DATE NULL,
 founder_number TINYINT UNSIGNED UNIQUE,
 founder_end DATE NULL,
 FOREIGN KEY (shop) REFERENCES pilot_shops(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS pilot_plan_lock (id INT PRIMARY KEY) ENGINE=InnoDB;
INSERT IGNORE INTO pilot_plan_lock VALUES (1);
