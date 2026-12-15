<?php

declare(strict_types=1);

return [
    'description' => 'Create license_admins table (the software provider\'s own staff, not customer users)',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_admins (
            id VARCHAR(36) PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(150) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_login_at VARCHAR(30),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
