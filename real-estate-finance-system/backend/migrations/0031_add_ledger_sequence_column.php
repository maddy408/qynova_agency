<?php

declare(strict_types=1);

return [
    // Running-balance correctness depends on strict insertion order per
    // (ledger_type, reference_id). created_at alone isn't reliable - two
    // entries posted in the same request (e.g. a collection posts
    // customer+principal+profit+bank rows together) can share the same
    // second. SQLite already has an implicit, monotonically increasing
    // rowid for ordinary tables, so this column is only needed - and only
    // populated/ordered by - on MySQL, which has no equivalent exposed in
    // SQL. LedgerRepository picks the right ORDER BY column per driver.
    'description' => 'Add an auto-increment sequence column to ledger_entries for MySQL ordering',
    'up' => function (PDO $pdo, string $driver): void {
        if ($driver === 'mysql') {
            $pdo->exec('ALTER TABLE ledger_entries ADD COLUMN seq_id BIGINT AUTO_INCREMENT UNIQUE');
        }
    },
];
