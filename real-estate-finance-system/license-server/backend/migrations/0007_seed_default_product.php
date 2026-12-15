<?php

declare(strict_types=1);

use LicenseServer\Support\Uuid;

return [
    // No default admin is seeded - the admin panel has its own first-time
    // setup (mirrors the customer app's Phase 5: no universal password).
    'description' => 'Seed the default product',
    'up' => function (PDO $pdo): void {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $pdo->prepare('INSERT INTO license_products (id, name, code, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([Uuid::v4(), 'Real Estate & Finance Management System', 'realestate-finance', $now, $now]);
    },
];
