<?php

declare(strict_types=1);

return [
    // Reusing the activation endpoint itself as a lightweight "check-in" -
    // calling it again with an already-active device_id just updates this
    // column rather than erroring or consuming another device slot. Full
    // periodic revalidation policy (offline grace periods, etc.) is Phase 9.
    'description' => 'Add last_seen_at to license_devices',
    'up' => function (PDO $pdo): void {
        $columnExists = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'license_devices' AND COLUMN_NAME = 'last_seen_at'"
        )->fetchColumn();

        if ((int) $columnExists === 0) {
            $pdo->exec('ALTER TABLE license_devices ADD COLUMN last_seen_at VARCHAR(30) AFTER activated_at');
        }
    },
];
