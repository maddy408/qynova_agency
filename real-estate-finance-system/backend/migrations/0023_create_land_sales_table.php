<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    // Confirmed sale from the Land Sale Workflow (Part 11.13). A land_sales
    // row is never deleted once created, even after the land moves to
    // status=sold - it is the permanent sale history.
    'description' => 'Create land_sales table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS land_sales (
            id VARCHAR(36) PRIMARY KEY,
            land_id VARCHAR(36) NOT NULL,
            seller_id VARCHAR(36),
            buyer_id VARCHAR(36) NOT NULL,
            purchase_rate BIGINT NOT NULL DEFAULT 0,
            sale_amount BIGINT NOT NULL,
            advance_amount BIGINT NOT NULL DEFAULT 0,
            balance_amount BIGINT NOT NULL DEFAULT 0,
            profit_amount BIGINT NOT NULL DEFAULT 0,
            sale_date VARCHAR(10) NOT NULL,
            agreement_details TEXT,
            status VARCHAR(30) NOT NULL DEFAULT 'confirmed',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (land_id) REFERENCES lands(id) ON DELETE RESTRICT,
            FOREIGN KEY (seller_id) REFERENCES sellers(id) ON DELETE RESTRICT,
            FOREIGN KEY (buyer_id) REFERENCES buyers(id) ON DELETE RESTRICT
        ){$options}");
    },
];
