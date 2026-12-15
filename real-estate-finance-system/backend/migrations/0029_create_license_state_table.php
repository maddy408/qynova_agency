<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    // Singleton table (always id='current') caching the last known result
    // of an /api/activate call against the License Server, so the app can
    // show its own license status purely from the local database with no
    // network call. The plaintext license key is never stored here either
    // - only its last-4 tail, same as the license server itself.
    'description' => 'Create license_state table (local cache of this install\'s activation status)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_state (
            id VARCHAR(20) PRIMARY KEY,
            device_id VARCHAR(191) NOT NULL,
            license_key_last4 VARCHAR(4),
            license_type VARCHAR(20),
            status VARCHAR(20) NOT NULL DEFAULT 'not_activated',
            max_devices INTEGER,
            active_device_count INTEGER,
            expiry_date VARCHAR(10),
            last_activated_at VARCHAR(30),
            last_checked_at VARCHAR(30),
            last_error VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL
        ){$options}");
    },
];
