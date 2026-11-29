-- Migration: Support dynamic pricing types on invoices and per-item custom pricing type prices
CREATE TABLE IF NOT EXISTS pricing_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  code VARCHAR(100) NOT NULL UNIQUE,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO pricing_types (name, code, is_default) VALUES
('Normal', 'normal', 1),
('Retail', 'retail', 0),
('Wholesale', 'wholesale', 0);

ALTER TABLE customers MODIFY COLUMN pricing_type VARCHAR(100) NOT NULL DEFAULT 'normal';

ALTER TABLE invoices MODIFY COLUMN price_type VARCHAR(100) NOT NULL DEFAULT 'normal';

CREATE TABLE IF NOT EXISTS item_pricing_type_prices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  item_id INT UNSIGNED NOT NULL,
  pricing_type_code VARCHAR(100) NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_item_pricing_type (item_id, pricing_type_code),
  KEY idx_pricing_type_code (pricing_type_code),
  CONSTRAINT fk_item_pt_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sync any existing customer pricing_type values into pricing_types
INSERT IGNORE INTO pricing_types (name, code, is_default)
SELECT DISTINCT
  CONCAT(UPPER(LEFT(REPLACE(TRIM(pricing_type), '_', ' '), 1)), SUBSTRING(REPLACE(TRIM(pricing_type), '_', ' '), 2)),
  LOWER(TRIM(pricing_type)),
  0
FROM customers
WHERE pricing_type IS NOT NULL AND TRIM(pricing_type) <> '';
