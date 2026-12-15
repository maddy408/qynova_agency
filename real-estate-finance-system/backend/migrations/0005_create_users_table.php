<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create users table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id VARCHAR(36) PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(150) NOT NULL,
            role_id VARCHAR(36) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_login_at VARCHAR(30),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (username),
            FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT
        ){$options}");
    },
];
