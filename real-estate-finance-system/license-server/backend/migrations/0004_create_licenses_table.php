<?php

declare(strict_types=1);

return [
    // license_key_hash is a SHA-256 digest, not the plaintext key - see
    // Support\LicenseKey. license_key_last4 is just the last group (e.g.
    // "5678") so admin screens can show *something* recognizable in a list
    // without ever re-displaying or storing the full plaintext key.
    'description' => 'Create licenses table',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS licenses (
            id VARCHAR(36) PRIMARY KEY,
            customer_id VARCHAR(36) NOT NULL,
            product_id VARCHAR(36) NOT NULL,
            license_key_hash CHAR(64) NOT NULL,
            license_key_last4 VARCHAR(4) NOT NULL,
            license_type VARCHAR(20) NOT NULL DEFAULT 'perpetual',
            max_devices INT NOT NULL DEFAULT 3,
            expiry_date VARCHAR(10),
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (license_key_hash),
            FOREIGN KEY (customer_id) REFERENCES license_customers(id) ON DELETE RESTRICT,
            FOREIGN KEY (product_id) REFERENCES license_products(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
