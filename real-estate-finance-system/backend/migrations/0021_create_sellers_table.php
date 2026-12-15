<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create sellers table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS sellers (
            id VARCHAR(36) PRIMARY KEY,
            land_id VARCHAR(36) NOT NULL,
            seller_name VARCHAR(150) NOT NULL,
            contact VARCHAR(20),
            address VARCHAR(255),
            expected_amount BIGINT NOT NULL DEFAULT 0,
            purchase_rate BIGINT NOT NULL DEFAULT 0,
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (land_id) REFERENCES lands(id) ON DELETE RESTRICT
        ){$options}");
    },
];
