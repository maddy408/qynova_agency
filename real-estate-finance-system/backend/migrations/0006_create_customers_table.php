<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create customers table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
            id VARCHAR(36) PRIMARY KEY,
            customer_code VARCHAR(50),
            name VARCHAR(150) NOT NULL,
            mobile VARCHAR(20),
            alternate_mobile VARCHAR(20),
            address VARCHAR(255),
            city VARCHAR(100),
            notes TEXT,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            deleted_at VARCHAR(30),
            UNIQUE (customer_code)
        ){$options}");
    },
];
