<?php

declare(strict_types=1);

return [
    // Finance documents originally modeled one implicit loan type
    // (document/property-backed, with patta/survey number fields). This
    // adds an explicit loan_type so Gold Loan and Interest Loan can share
    // the same table, same collection workflow, same ledger - only the
    // type-specific fields differ. Existing rows default to 'document'
    // (the only type that existed before this migration), so nothing
    // already created needs to change.
    'description' => 'Add loan_type and gold-loan-specific fields to finance_documents',
    'up' => function (PDO $pdo, string $driver): void {
        $pdo->exec("ALTER TABLE finance_documents ADD COLUMN loan_type VARCHAR(20) NOT NULL DEFAULT 'document'");
        $pdo->exec('ALTER TABLE finance_documents ADD COLUMN gold_item_description VARCHAR(255)');
        // Grams stored as integer 1/100-gram units (same fixed-point
        // strategy as Money/LandValue) so weight math never touches a
        // float - see App\Support\Weight.
        $pdo->exec('ALTER TABLE finance_documents ADD COLUMN gold_weight_hundredths BIGINT');
        $pdo->exec('ALTER TABLE finance_documents ADD COLUMN gold_purity VARCHAR(10)');
    },
];
