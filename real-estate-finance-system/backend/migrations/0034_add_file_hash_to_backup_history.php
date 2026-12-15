<?php

declare(strict_types=1);

return [
    'description' => 'Add file_hash to backup_history, so an uploaded ZIP that was already imported before can be detected and reused instead of silently duplicated',
    'up' => function (PDO $pdo, string $driver): void {
        $pdo->exec('ALTER TABLE backup_history ADD COLUMN file_hash VARCHAR(64)');
    },
];
