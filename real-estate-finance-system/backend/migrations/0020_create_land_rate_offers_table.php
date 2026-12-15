<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create land_rate_offers table (person-wise rate comparison)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS land_rate_offers (
            id VARCHAR(36) PRIMARY KEY,
            land_id VARCHAR(36) NOT NULL,
            person_name VARCHAR(150) NOT NULL,
            mobile VARCHAR(20),
            cent_hundredths BIGINT NOT NULL,
            rate_per_cent BIGINT NOT NULL,
            total_value BIGINT NOT NULL,
            profit_interest BIGINT,
            remarks VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (land_id) REFERENCES lands(id) ON DELETE RESTRICT
        ){$options}");
    },
];
