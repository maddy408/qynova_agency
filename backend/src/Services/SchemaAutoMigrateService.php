<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Additive, idempotent schema auto-sync on backend boot.
 *
 * Ensures newly deployed columns/tables (dynamic pricing types, per-item
 * tier prices, stock_units.is_active, etc.) are created automatically on
 * first API request after deployment — zero manual SQL steps required,
 * and strictly additive (never drops, truncates, or deletes data).
 */
class SchemaAutoMigrateService
{
    private const CURRENT_VERSION = '20261214_200500_v3';
    private static bool $checkedInProcess = false;

    public static function ensure(PDO $pdo): void
    {
        if (self::$checkedInProcess) {
            return;
        }
        self::$checkedInProcess = true;

        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(100) PRIMARY KEY,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );

            $stmt = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = :v LIMIT 1');
            $stmt->execute(['v' => self::CURRENT_VERSION]);
            if ($stmt->fetchColumn()) {
                return;
            }

            self::applyAdditiveMigrations($pdo);

            $ins = $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (:v)');
            $ins->execute(['v' => self::CURRENT_VERSION]);
        } catch (\Throwable) {
            // Never crash an API call if schema check hits a transient error
        }
    }

    private static function hasTable(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1');
        $stmt->execute(['t' => $table]);
        return (bool) $stmt->fetchColumn();
    }

    private static function getColumn(PDO $pdo, string $table, string $column): ?array
    {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME AS Field, COLUMN_TYPE AS Type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c LIMIT 1');
        $stmt->execute(['t' => $table, 'c' => $column]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function hasIndex(PDO $pdo, string $table, string $indexName): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k LIMIT 1');
        $stmt->execute(['t' => $table, 'k' => $indexName]);
        return (bool) $stmt->fetchColumn();
    }

    private static function safeExec(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
        } catch (\Throwable) {
        }
    }

    private static function applyAdditiveMigrations(PDO $pdo): void
    {
        // 1. pricing_types table + defaults
        self::safeExec($pdo, '
            CREATE TABLE IF NOT EXISTS pricing_types (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              name VARCHAR(100) NOT NULL,
              code VARCHAR(100) NOT NULL UNIQUE,
              is_default TINYINT(1) NOT NULL DEFAULT 0,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
        self::safeExec($pdo, "
            INSERT IGNORE INTO pricing_types (name, code, is_default) VALUES
            ('Normal', 'normal', 1),
            ('Retail', 'retail', 0),
            ('Wholesale', 'wholesale', 0)
        ");

        // 2. customers.pricing_type -> VARCHAR(100) & customers.pincode
        if (self::hasTable($pdo, 'customers')) {
            $ptCol = self::getColumn($pdo, 'customers', 'pricing_type');
            if (!$ptCol) {
                self::safeExec($pdo, "ALTER TABLE customers ADD COLUMN pricing_type VARCHAR(100) NOT NULL DEFAULT 'normal'");
            } elseif (!str_contains(strtolower((string) $ptCol['Type']), 'varchar(100)')) {
                self::safeExec($pdo, "ALTER TABLE customers MODIFY COLUMN pricing_type VARCHAR(100) NOT NULL DEFAULT 'normal'");
            }

            if (!self::getColumn($pdo, 'customers', 'pincode')) {
                self::safeExec($pdo, 'ALTER TABLE customers ADD COLUMN pincode VARCHAR(10) NULL AFTER address');
            }

            // Backfill any existing customer pricing_types
            self::safeExec($pdo, "
                INSERT IGNORE INTO pricing_types (name, code, is_default)
                SELECT DISTINCT
                  CONCAT(UPPER(LEFT(REPLACE(TRIM(pricing_type), '_', ' '), 1)), SUBSTRING(REPLACE(TRIM(pricing_type), '_', ' '), 2)),
                  LOWER(TRIM(pricing_type)),
                  0
                FROM customers
                WHERE pricing_type IS NOT NULL AND TRIM(pricing_type) <> ''
            ");
        }

        // 3. invoices.price_type -> VARCHAR(100) + GST export columns
        if (self::hasTable($pdo, 'invoices')) {
            $invPtCol = self::getColumn($pdo, 'invoices', 'price_type');
            if (!$invPtCol) {
                self::safeExec($pdo, "ALTER TABLE invoices ADD COLUMN price_type VARCHAR(100) NOT NULL DEFAULT 'normal' AFTER bill_type");
            } elseif (!str_contains(strtolower((string) $invPtCol['Type']), 'varchar(100)')) {
                self::safeExec($pdo, "ALTER TABLE invoices MODIFY COLUMN price_type VARCHAR(100) NOT NULL DEFAULT 'normal'");
            }

            $gstCols = [
                'einvoice_signed_invoice' => 'LONGTEXT NULL AFTER einvoice_raw_response',
                'place_of_supply_state_code' => 'VARCHAR(2) NULL AFTER einvoice_signed_invoice',
                'eway_supply_type' => "VARCHAR(1) NOT NULL DEFAULT 'O' AFTER vehicle_no",
                'eway_sub_supply_type' => 'VARCHAR(10) NULL AFTER eway_supply_type',
                'transport_mode' => 'VARCHAR(1) NULL AFTER eway_sub_supply_type',
                'vehicle_type' => 'VARCHAR(1) NULL AFTER transport_mode',
                'transport_doc_no' => 'VARCHAR(15) NULL AFTER vehicle_type',
                'transport_doc_date' => 'DATE NULL AFTER transport_doc_no',
            ];
            foreach ($gstCols as $col => $def) {
                if (!self::getColumn($pdo, 'invoices', $col)) {
                    self::safeExec($pdo, "ALTER TABLE invoices ADD COLUMN {$col} {$def}");
                }
            }
            if (!self::hasIndex($pdo, 'invoices', 'uq_invoices_irn')) {
                self::safeExec($pdo, 'ALTER TABLE invoices ADD UNIQUE KEY uq_invoices_irn (irn)');
            }
            if (!self::hasIndex($pdo, 'invoices', 'uq_invoices_eway_bill_no')) {
                self::safeExec($pdo, 'ALTER TABLE invoices ADD UNIQUE KEY uq_invoices_eway_bill_no (eway_bill_no)');
            }
        }

        // 4. item_pricing_type_prices table (per-product prices for custom tiers)
        self::safeExec($pdo, '
            CREATE TABLE IF NOT EXISTS item_pricing_type_prices (
              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              item_id INT UNSIGNED NOT NULL,
              pricing_type_code VARCHAR(100) NOT NULL,
              price DECIMAL(12,2) NOT NULL,
              updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_item_pricing_type (item_id, pricing_type_code),
              KEY idx_pricing_type_code (pricing_type_code),
              CONSTRAINT fk_item_pt_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');

        // 5. stock_units.is_active & uqc_code
        if (self::hasTable($pdo, 'stock_units')) {
            if (!self::getColumn($pdo, 'stock_units', 'is_active')) {
                self::safeExec($pdo, 'ALTER TABLE stock_units ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER is_decimal');
            }
            if (!self::getColumn($pdo, 'stock_units', 'uqc_code')) {
                self::safeExec($pdo, 'ALTER TABLE stock_units ADD COLUMN uqc_code VARCHAR(10) NULL');
                $uqcUpdates = [
                    "UPDATE stock_units SET uqc_code = 'NOS' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('pcs','pc','nos','no','unit','units','each','ea')",
                    "UPDATE stock_units SET uqc_code = 'KGS' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('kg','kgs','kilogram')",
                    "UPDATE stock_units SET uqc_code = 'GMS' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('g','gm','gms','gram','grams')",
                    "UPDATE stock_units SET uqc_code = 'LTR' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('l','ltr','ltrs','liter','litre','litres')",
                    "UPDATE stock_units SET uqc_code = 'MLT' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('ml','mlt')",
                    "UPDATE stock_units SET uqc_code = 'MTR' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('m','mtr','meter','metre')",
                    "UPDATE stock_units SET uqc_code = 'BOX' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('box','bx')",
                    "UPDATE stock_units SET uqc_code = 'BAG' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('bag','bags')",
                    "UPDATE stock_units SET uqc_code = 'BTL' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('btl','bottle','bottles')",
                    "UPDATE stock_units SET uqc_code = 'CTN' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('ctn','carton','cartons')",
                    "UPDATE stock_units SET uqc_code = 'DOZ' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('doz','dozen')",
                    "UPDATE stock_units SET uqc_code = 'PAC' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('pac','pack','packs','pkt','packet')",
                    "UPDATE stock_units SET uqc_code = 'SET' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('set','sets')",
                    "UPDATE stock_units SET uqc_code = 'PRS' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('prs','pair','pairs')",
                    "UPDATE stock_units SET uqc_code = 'ROL' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('rol','roll','rolls')",
                    "UPDATE stock_units SET uqc_code = 'TON' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('ton','tons','tonne')",
                    "UPDATE stock_units SET uqc_code = 'SQM' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('sqm','sq.m')",
                    "UPDATE stock_units SET uqc_code = 'SQF' WHERE uqc_code IS NULL AND LOWER(short_code) IN ('sqf','sq.ft','sqft')",
                ];
                foreach ($uqcUpdates as $q) {
                    self::safeExec($pdo, $q);
                }
            }
        }

        // 6. Order items issued_qty
        if (self::hasTable($pdo, 'customer_prebooking_items') && !self::getColumn($pdo, 'customer_prebooking_items', 'issued_qty')) {
            self::safeExec($pdo, 'ALTER TABLE customer_prebooking_items ADD COLUMN issued_qty DECIMAL(12,3) NOT NULL DEFAULT 0.000 AFTER qty');
        }
        if (self::hasTable($pdo, 'purchase_request_items') && !self::getColumn($pdo, 'purchase_request_items', 'issued_qty')) {
            self::safeExec($pdo, 'ALTER TABLE purchase_request_items ADD COLUMN issued_qty DECIMAL(12,3) NOT NULL DEFAULT 0.000 AFTER qty');
        }

        // 7. GST compliance export/import logs
        if (self::hasTable($pdo, 'branches')) {
            self::safeExec($pdo, "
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            self::safeExec($pdo, "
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            self::safeExec($pdo, "
                CREATE TABLE IF NOT EXISTS gst_api_settings (
                  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                  branch_id INT UNSIGNED NOT NULL UNIQUE,
                  provider VARCHAR(50) NOT NULL DEFAULT 'none',
                  environment ENUM('sandbox','production') NOT NULL DEFAULT 'sandbox',
                  api_key VARCHAR(255) NULL,
                  api_secret VARCHAR(255) NULL,
                  gst_username VARCHAR(100) NULL,
                  gst_password VARCHAR(255) NULL,
                  auto_generate_einvoice TINYINT(1) NOT NULL DEFAULT 0,
                  auto_generate_ewaybill TINYINT(1) NOT NULL DEFAULT 0,
                  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  CONSTRAINT fk_gst_api_settings_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            self::safeExec($pdo, "ALTER TABLE gst_api_settings MODIFY COLUMN provider VARCHAR(50) NOT NULL DEFAULT 'none'");
        }
    }
}
