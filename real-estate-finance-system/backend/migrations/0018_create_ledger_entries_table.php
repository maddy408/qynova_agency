<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    // ledger_entries is a derived/append-only record built FROM other
    // transaction tables (collections, account_transactions, cash_transactions,
    // income_entries, expense_entries, ...) by the ledger service — it is
    // never hand-edited directly. reference_type/reference_id point back to
    // the originating row.
    'description' => 'Create ledger_entries table (derived consolidated ledger)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS ledger_entries (
            id VARCHAR(36) PRIMARY KEY,
            entry_date VARCHAR(10) NOT NULL,
            ledger_type VARCHAR(30) NOT NULL,
            reference_type VARCHAR(50) NOT NULL,
            reference_id VARCHAR(36) NOT NULL,
            description VARCHAR(255),
            debit_amount BIGINT NOT NULL DEFAULT 0,
            credit_amount BIGINT NOT NULL DEFAULT 0,
            running_balance BIGINT NOT NULL DEFAULT 0,
            payment_method VARCHAR(30),
            narration VARCHAR(255),
            created_at VARCHAR(30) NOT NULL
        ){$options}");
    },
];
