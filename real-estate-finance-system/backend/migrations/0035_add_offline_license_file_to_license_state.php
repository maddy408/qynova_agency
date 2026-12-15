<?php

declare(strict_types=1);

return [
    // raw_license_file: the exact {payload_b64, signature} JSON of an
    // imported offline license file (see LicenseFileImportService),
    // re-verified from scratch on every check the same way signed_license
    // already is for the network-activated path - this is a SEPARATE,
    // additive activation method (no system PHP/network reachability
    // required to the License Server), not a replacement of the existing
    // one. A row has either signed_license (network-activated) or
    // raw_license_file (offline file import) populated, never neither.
    'description' => 'Add raw_license_file column to license_state for offline file-based activation',
    'up' => function (PDO $pdo, string $driver): void {
        $pdo->exec('ALTER TABLE license_state ADD COLUMN raw_license_file TEXT');
    },
];
