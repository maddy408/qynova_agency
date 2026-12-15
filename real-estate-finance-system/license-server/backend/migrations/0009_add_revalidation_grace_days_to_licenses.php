<?php

declare(strict_types=1);

return [
    // NULL = no periodic check-in required (the "Perpetual Offline License"
    // and "Subscription License" policies from Part 9 - offline operation
    // is unlimited, subject only to expiry_date). A positive integer = the
    // "Periodic Online Revalidation" policy: the installed app must
    // successfully call /api/activate again at least this often or it
    // stops trusting its cached signed license (enforced client-side by
    // LicenseGuardService, not here).
    'description' => 'Add revalidation_grace_days to licenses',
    'up' => function (PDO $pdo): void {
        $pdo->exec('ALTER TABLE licenses ADD COLUMN revalidation_grace_days INT DEFAULT NULL');
    },
];
