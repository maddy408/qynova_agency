<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create permissions table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS permissions (
            id VARCHAR(36) PRIMARY KEY,
            code VARCHAR(100) NOT NULL,
            description VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            UNIQUE (code)
        ){$options}");
    },
];
