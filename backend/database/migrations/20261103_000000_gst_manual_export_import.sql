-- Migration: GST Compliance — manual E-Invoice / E-Way Bill JSON export &
-- response import workflow (replaces the disabled direct-API columns' old
-- purpose with manual-workflow fields; the irn/ack_no/ack_date/
-- einvoice_status/einvoice_qr_code/eway_bill_* columns added by
-- 20261010_133403_add_gst_einvoice_ewaybill.sql are reused as-is).

ALTER TABLE invoices
  ADD COLUMN einvoice_signed_invoice LONGTEXT NULL AFTER einvoice_raw_response,
  ADD COLUMN place_of_supply_state_code VARCHAR(2) NULL AFTER einvoice_signed_invoice,
  ADD COLUMN eway_supply_type VARCHAR(1) NOT NULL DEFAULT 'O' AFTER vehicle_no,
  ADD COLUMN eway_sub_supply_type VARCHAR(10) NULL AFTER eway_supply_type,
  ADD COLUMN transport_mode VARCHAR(1) NULL AFTER eway_sub_supply_type,
  ADD COLUMN vehicle_type VARCHAR(1) NULL AFTER transport_mode,
  ADD COLUMN transport_doc_no VARCHAR(15) NULL AFTER vehicle_type,
  ADD COLUMN transport_doc_date DATE NULL AFTER transport_doc_no;

-- A real IRN / E-Way Bill number is globally unique by law — guard against
-- two invoices (even across branches) ever being stamped with the same one
-- by an import mistake. MySQL unique indexes allow unlimited NULLs, so this
-- never blocks ordinary not-yet-generated invoices.
ALTER TABLE invoices
  ADD UNIQUE KEY uq_invoices_irn (irn),
  ADD UNIQUE KEY uq_invoices_eway_bill_no (eway_bill_no);

-- The e-invoice/e-way bill schema requires the buyer's pincode (BuyerDtls.Pin
-- / toPincode) and customers has no such field today — add the one column
-- needed rather than inventing data at export time.
ALTER TABLE customers ADD COLUMN pincode VARCHAR(10) NULL AFTER address;

-- UQC (Unit Quantity Code) per the GST-notified list — Item.Unit on the
-- e-invoice schema must be one of these codes, not an arbitrary short code.
-- Left NULL for anything not confidently mappable; export validation blocks
-- (never silently guesses) a line whose unit has no uqc_code set.
ALTER TABLE stock_units ADD COLUMN uqc_code VARCHAR(10) NULL;

UPDATE stock_units SET uqc_code = 'NOS' WHERE LOWER(short_code) IN ('pcs','pc','nos','no','unit','units','each','ea');
UPDATE stock_units SET uqc_code = 'KGS' WHERE LOWER(short_code) IN ('kg','kgs','kilogram');
UPDATE stock_units SET uqc_code = 'GMS' WHERE LOWER(short_code) IN ('g','gm','gms','gram','grams');
UPDATE stock_units SET uqc_code = 'LTR' WHERE LOWER(short_code) IN ('l','ltr','ltrs','liter','litre','litres');
UPDATE stock_units SET uqc_code = 'MLT' WHERE LOWER(short_code) IN ('ml','mlt');
UPDATE stock_units SET uqc_code = 'MTR' WHERE LOWER(short_code) IN ('m','mtr','meter','metre');
UPDATE stock_units SET uqc_code = 'BOX' WHERE LOWER(short_code) IN ('box','bx');
UPDATE stock_units SET uqc_code = 'BAG' WHERE LOWER(short_code) IN ('bag','bags');
UPDATE stock_units SET uqc_code = 'BTL' WHERE LOWER(short_code) IN ('btl','bottle','bottles');
UPDATE stock_units SET uqc_code = 'CTN' WHERE LOWER(short_code) IN ('ctn','carton','cartons');
UPDATE stock_units SET uqc_code = 'DOZ' WHERE LOWER(short_code) IN ('doz','dozen');
UPDATE stock_units SET uqc_code = 'PAC' WHERE LOWER(short_code) IN ('pac','pack','packs','pkt','packet');
UPDATE stock_units SET uqc_code = 'SET' WHERE LOWER(short_code) IN ('set','sets');
UPDATE stock_units SET uqc_code = 'PRS' WHERE LOWER(short_code) IN ('prs','pair','pairs');
UPDATE stock_units SET uqc_code = 'ROL' WHERE LOWER(short_code) IN ('rol','roll','rolls');
UPDATE stock_units SET uqc_code = 'TON' WHERE LOWER(short_code) IN ('ton','tons','tonne');
UPDATE stock_units SET uqc_code = 'SQM' WHERE LOWER(short_code) IN ('sqm','sq.m');
UPDATE stock_units SET uqc_code = 'SQF' WHERE LOWER(short_code) IN ('sqf','sq.ft','sqft');

CREATE TABLE IF NOT EXISTS gst_json_export_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shop_id INT UNSIGNED NOT NULL,
  export_type ENUM('einvoice','ewaybill') NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  file_path VARCHAR(500) NOT NULL,
  invoice_ids JSON NOT NULL,
  invoice_count INT UNSIGNED NOT NULL DEFAULT 0,
  success_count INT UNSIGNED NOT NULL DEFAULT 0,
  failed_count INT UNSIGNED NOT NULL DEFAULT 0,
  export_status ENUM('success','partial','failed') NOT NULL,
  error_report JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_gst_export_logs_branch FOREIGN KEY (shop_id) REFERENCES branches(id),
  CONSTRAINT fk_gst_export_logs_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  KEY idx_gst_export_logs_shop_type (shop_id, export_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS gst_response_import_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shop_id INT UNSIGNED NOT NULL,
  import_type ENUM('einvoice','ewaybill') NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  total_records INT UNSIGNED NOT NULL DEFAULT 0,
  success_count INT UNSIGNED NOT NULL DEFAULT 0,
  failed_count INT UNSIGNED NOT NULL DEFAULT 0,
  duplicate_count INT UNSIGNED NOT NULL DEFAULT 0,
  import_status ENUM('success','partial','failed') NOT NULL,
  error_report JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_gst_import_logs_branch FOREIGN KEY (shop_id) REFERENCES branches(id),
  CONSTRAINT fk_gst_import_logs_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  KEY idx_gst_import_logs_shop_type (shop_id, import_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
