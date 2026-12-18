-- Migration: Add gst_api_settings table for in-app E-Invoice / E-Way Bill API configuration
CREATE TABLE IF NOT EXISTS gst_api_settings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  branch_id INT UNSIGNED NOT NULL UNIQUE,
  provider ENUM('none','sandbox_co_in','local_simulator') NOT NULL DEFAULT 'none',
  environment ENUM('sandbox','production') NOT NULL DEFAULT 'sandbox',
  api_key VARCHAR(255) NULL,
  api_secret VARCHAR(255) NULL,
  gst_username VARCHAR(100) NULL,
  gst_password VARCHAR(255) NULL,
  auto_generate_einvoice TINYINT(1) NOT NULL DEFAULT 0,
  auto_generate_ewaybill TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_gst_api_settings_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
