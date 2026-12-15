<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Part 15's canonical list of Excel export modules, independent of (and
 * intentionally not shared with) BackupService's own module map from Part
 * 14 - these two features have different purposes (a restorable backup vs.
 * a human-readable spreadsheet) and evolving one must never risk silently
 * changing the other.
 */
final class DataTransferModules
{
    public const MODULES = [
        'customers' => 'Customers',
        'finance' => 'Finance',
        'collections' => 'Collections',
        'principal' => 'Principal',
        'profit' => 'Profit',
        'bank' => 'Bank',
        'cash' => 'Cash',
        'income' => 'Income',
        'expenses' => 'Expenses',
        'ledger' => 'Ledger',
        'land' => 'Land',
        'buyers' => 'Buyers',
        'sellers' => 'Sellers',
        'land_sales' => 'Land Sales',
        'complete' => 'Complete Business Data',
    ];

    /** Modules Import currently supports - a representative slice (simple master data + transactional-with-business-rules) rather than all 15; see ExcelImportService's docblock. */
    public const IMPORTABLE_MODULES = [
        'customers' => 'Customers',
        'land' => 'Land',
        'income' => 'Income',
        'expenses' => 'Expenses',
    ];
}
