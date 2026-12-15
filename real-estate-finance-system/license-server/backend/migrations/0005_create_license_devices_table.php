<?php

declare(strict_types=1);

return [
    // Populated by the Phase 8 activation endpoint (not yet built) - the
    // table exists now so licenses/devices/activations can all be modeled
    // together and the admin panel's "View Devices" screen has somewhere
    // real to query, even though it's empty until a customer activates.
    'description' => 'Create license_devices table',
    'up' => function (PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_devices (
            id VARCHAR(36) PRIMARY KEY,
            license_id VARCHAR(36) NOT NULL,
            device_id VARCHAR(191) NOT NULL,
            device_name VARCHAR(150),
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            activated_at VARCHAR(30) NOT NULL,
            deactivated_at VARCHAR(30),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            UNIQUE (license_id, device_id),
            FOREIGN KEY (license_id) REFERENCES licenses(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    },
];
