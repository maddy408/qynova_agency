#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 9: business logic audit for Distribution/Collection/Pending -
 * actually exercises the exact scenario the spec gives as its own
 * example (10000 payable, 2000 then 3000 collected, 5000 remaining
 * pending), plus the specific things it explicitly warns against: a
 * transaction must not be marked settled until the ACTUAL due amount
 * is settled, and profit must never be derived from the collection
 * amount as a whole.
 *
 * Nothing here was assumed from reading the code alone - every
 * assertion re-fetches the finance document after each step and checks
 * its actual persisted state.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\CollectionRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BusinessException;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\FinanceService;

$dbPath = sys_get_temp_dir() . '/rfms_phase19_audit_' . bin2hex(random_bytes(4)) . '.sqlite';
$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$users = new UserRepository($connection);
$auth = new AuthService($users, 'test-secret');
$admin = $auth->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');
$performedBy = $admin['id'];

$customerRepo = new CustomerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$financeRepo = new FinanceDocumentRepository($connection);
$collectionRepo = new CollectionRepository($connection);
$ledgerRepo = new LedgerRepository($connection);

$customers = new CustomerService($customerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);

$customer = $customers->create('Selvam', '9000000005', null, 'Salem', 'TN', null);

// =====================================================================
// The spec's own literal example: payable 10000, collect 2000, then
// 3000, remaining pending 5000 - never marked fully paid in between.
// =====================================================================
$doc = $finance->create($customer['id'], null, null, '10000', '0', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null);
assertTrue($doc['status'] === 'active', 'A brand-new document starts active');

$collections->record($doc['id'], '2026-01-05', '2000', '0', 'cash', null, null, null, $performedBy, 'First installment');
$afterFirst = $finance->findByIdOrFail($doc['id']);
assertTrue($afterFirst['principal_collected'] === '2000.00', 'After first collection: 2000 collected');
assertTrue(((float) $afterFirst['principal_amount'] - (float) $afterFirst['principal_collected']) === 8000.0, 'After first collection: 8000 still pending (10000 - 2000)');
assertTrue($afterFirst['status'] === 'active', 'After a PARTIAL payment, status is still active - not prematurely marked settled');

$collections->record($doc['id'], '2026-01-10', '3000', '0', 'cash', null, null, null, $performedBy, 'Second installment');
$afterSecond = $finance->findByIdOrFail($doc['id']);
assertTrue($afterSecond['principal_collected'] === '5000.00', 'After second collection: 5000 total collected (2000 + 3000)');
assertTrue(((float) $afterSecond['principal_amount'] - (float) $afterSecond['principal_collected']) === 5000.0, 'The spec\'s own worked example: exactly 5000 remains pending after 2000 + 3000 against 10000');
assertTrue($afterSecond['status'] === 'active', 'Still only partially paid (5000 of 10000) - status correctly still active');

// --- settle the remaining 5000 exactly, and ONLY then expect closed ---
$collections->record($doc['id'], '2026-01-15', '5000', '0', 'cash', null, null, null, $performedBy, 'Final installment');
$afterFinal = $finance->findByIdOrFail($doc['id']);
assertTrue($afterFinal['principal_collected'] === '10000.00', 'Fully collected: 10000 of 10000');
assertTrue($afterFinal['status'] === 'closed', 'Only now, with the ACTUAL due amount fully settled, is the document marked closed');

// A further collection attempt against an already-settled document must
// still be rejected by the normal over-collection guard - closing a
// document doesn't bypass or weaken that check.
try {
    $collections->record($doc['id'], '2026-01-20', '1', '0', 'cash', null, null, null, $performedBy, 'Should be rejected');
    assertTrue(false, 'A collection attempt against an already-fully-settled document is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A collection attempt against an already-fully-settled document is rejected');
}

// =====================================================================
// "Must not mark settled until BOTH principal and profit are settled" -
// a document where principal is fully collected but profit is NOT must
// stay active, not flip to closed just because one of the two is done.
// =====================================================================
$docBothRequired = $finance->create($customer['id'], null, null, '20000', '4000', 'manual', '2026-02-01', null, 'cash', null, null, null, null, null);
$collections->record($docBothRequired['id'], '2026-02-05', '20000', '1000', 'cash', null, null, null, $performedBy, 'Principal fully paid, profit only partially');
$partial = $finance->findByIdOrFail($docBothRequired['id']);
assertTrue($partial['principal_collected'] === '20000.00' && $partial['profit_collected'] === '1000.00', 'Principal fully collected (20000), profit only partially (1000 of 4000)');
assertTrue($partial['status'] === 'active', 'Principal alone being fully settled does NOT close the document - profit still outstanding (3000 of 4000)');

$collections->record($docBothRequired['id'], '2026-02-10', '0', '3000', 'cash', null, null, null, $performedBy, 'Remaining profit');
$bothDone = $finance->findByIdOrFail($docBothRequired['id']);
assertTrue($bothDone['status'] === 'closed', 'Only once BOTH principal and profit are fully collected does the document close');

// =====================================================================
// Profit must never be derived from the collection amount as a whole -
// collecting ONLY principal must never silently attribute any of it to
// profit, and profit_outstanding must remain the full original amount.
// =====================================================================
$docProfitIsolation = $finance->create($customer['id'], null, null, '15000', '3000', 'manual', '2026-03-01', null, 'cash', null, null, null, null, null);
$collections->record($docProfitIsolation['id'], '2026-03-05', '15000', '0', 'cash', null, null, null, $performedBy, 'Principal-only collection');
$profitIsolated = $finance->findByIdOrFail($docProfitIsolation['id']);
assertTrue($profitIsolated['principal_collected'] === '15000.00', 'Full principal collected');
assertTrue($profitIsolated['profit_collected'] === '0.00', 'Profit collected is exactly 0 - a principal-only collection never implicitly credits any profit');
assertTrue($profitIsolated['status'] === 'active', 'Principal fully settled but profit untouched (3000 still owed) - correctly still active, not closed');

// Over-collecting principal beyond what's outstanding is rejected even
// when profit has plenty of room left - the two are never pooled into
// one combined "amount available to collect".
try {
    $collections->record($docProfitIsolation['id'], '2026-03-10', '1', '0', 'cash', null, null, null, $performedBy, 'Should be rejected - no principal left');
    assertTrue(false, 'Collecting principal beyond its own outstanding is rejected even though profit still has room');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Collecting principal beyond its own outstanding is rejected even though profit still has room');
}
// But profit alone can still be collected against the same document.
$collections->record($docProfitIsolation['id'], '2026-03-10', '0', '3000', 'cash', null, null, null, $performedBy, 'Profit settled separately');
$fullyIsolated = $finance->findByIdOrFail($docProfitIsolation['id']);
assertTrue($fullyIsolated['status'] === 'closed', 'Profit collected separately afterward correctly closes the document once both are done');

// =====================================================================
// Reports/Ledger must show ACTUAL recorded profit, not a duplicated or
// estimated figure, across this whole sequence of collections.
// =====================================================================
$totalProfitCollectedAcrossAll = (int) $connection->pdo()->query('SELECT SUM(profit_collected) FROM collections')->fetchColumn();
// doc: 0, docBothRequired: 1000 + 3000 = 4000, docProfitIsolation: 0 + 3000 = 3000
assertTrue($totalProfitCollectedAcrossAll === 700000, 'Sum of all recorded profit collections across every document matches exactly (4000 + 3000 = 7000.00 in minor units) - no duplication, no estimation');

echo "\nAll Phase 19 business logic audit tests passed.\n";
