<?php

declare(strict_types=1);

return [
    'description' => 'Add desired_cent_hundredths and desired_rate_per_cent to buyers for independent matchmaking',
    'up' => function (PDO $pdo, string $driver): void {
        $pdo->exec('ALTER TABLE buyers ADD COLUMN desired_cent_hundredths BIGINT NULL');
        $pdo->exec('ALTER TABLE buyers ADD COLUMN desired_rate_per_cent BIGINT NULL');
    },
];
