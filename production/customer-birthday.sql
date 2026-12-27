-- Run once in each verified, backed-up shop database (never management).
-- Check SHOW COLUMNS FROM customers LIKE 'birthday' first; skip if present.
ALTER TABLE customers ADD COLUMN birthday VARCHAR(5) NOT NULL DEFAULT '';
