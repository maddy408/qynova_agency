<?php

declare(strict_types=1);

return [
    'description' => 'Create license_products table',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_products (
            id VARCHAR(36) PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            code VARCHAR(50) NOT NULL,
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
