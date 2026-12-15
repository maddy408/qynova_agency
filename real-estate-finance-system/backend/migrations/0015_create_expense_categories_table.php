<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create expense_categories table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS expense_categories (
            id VARCHAR(36) PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (name)
        ){$options}");
    },
];
