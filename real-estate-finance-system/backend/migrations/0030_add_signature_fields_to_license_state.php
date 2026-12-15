<?php

declare(strict_types=1);

return [
    // signed_license: the raw token from the License Server, re-verified
    // on every check rather than trusted once and cached as "valid" -
    // revalidation_grace_days/last_online_check_at implement the
    // "Periodic Online Revalidation" policy from Part 9; clock_ratchet_at
    // is this install's own high-water-mark timestamp, used to detect a
    // rolled-back system clock being used to dodge expiry/revalidation.
    'description' => 'Add signature and revalidation-policy fields to license_state',
    'up' => function (PDO $pdo, string $driver): void {
        $pdo->exec('ALTER TABLE license_state ADD COLUMN signed_license TEXT');
        $pdo->exec('ALTER TABLE license_state ADD COLUMN revalidation_grace_days INTEGER');
        $pdo->exec('ALTER TABLE license_state ADD COLUMN last_online_check_at VARCHAR(30)');
        $pdo->exec('ALTER TABLE license_state ADD COLUMN clock_ratchet_at VARCHAR(30)');
    },
];
