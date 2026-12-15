<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create land_sale_payments table (advance/balance/installment collection against a land sale)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS land_sale_payments (
            id VARCHAR(36) PRIMARY KEY,
            land_sale_id VARCHAR(36) NOT NULL,
            payment_type VARCHAR(30) NOT NULL,
            amount BIGINT NOT NULL,
            payment_date VARCHAR(10) NOT NULL,
            payment_method VARCHAR(30) NOT NULL,
            narration VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (land_sale_id) REFERENCES land_sales(id) ON DELETE CASCADE
        ){$options}");
    },
];
