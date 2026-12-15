<?php

declare(strict_types=1);

return [
    // One combined audit trail for every license lifecycle event (admin
    // actions now: generated/activated/suspended/revoked; Phase 8 adds
    // device_activated/device_deactivated/validation_failed etc.) rather
    // than a separate validation-log table - simpler to query "everything
    // that happened to license X" from one place.
    'description' => 'Create license_activations table (full history of admin and device actions on a license)',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_activations (
            id VARCHAR(36) PRIMARY KEY,
            license_id VARCHAR(36) NOT NULL,
            action VARCHAR(50) NOT NULL,
            device_id VARCHAR(191),
            performed_by VARCHAR(36),
            notes VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (license_id) REFERENCES licenses(id) ON DELETE RESTRICT,
            FOREIGN KEY (performed_by) REFERENCES license_admins(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
