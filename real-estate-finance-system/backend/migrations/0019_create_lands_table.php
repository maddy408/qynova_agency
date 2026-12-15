<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    // area_hundredths: cent measurement stored as integer 1/100-cent units
    // (same fixed-point strategy as Money, to keep total_land_value exact).
    'description' => 'Create lands table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS lands (
            id VARCHAR(36) PRIMARY KEY,
            land_name VARCHAR(150) NOT NULL,
            location VARCHAR(255),
            survey_number VARCHAR(50),
            patta_number VARCHAR(50),
            owner_name VARCHAR(150),
            owner_mobile VARCHAR(20),
            total_cent_hundredths BIGINT NOT NULL,
            rate_per_cent BIGINT NOT NULL,
            total_land_value BIGINT NOT NULL,
            notes TEXT,
            status VARCHAR(30) NOT NULL DEFAULT 'available',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            deleted_at VARCHAR(30)
        ){$options}");
    },
];
