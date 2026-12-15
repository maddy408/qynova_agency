<?php

declare(strict_types=1);

return [
    'description' => 'Create license_customers table (the businesses who bought the product - distinct from end-user logins inside their app)',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_customers (
            id VARCHAR(36) PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            email VARCHAR(150),
            phone VARCHAR(20),
            address VARCHAR(255),
            notes TEXT,
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
