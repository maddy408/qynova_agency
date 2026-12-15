#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Executes, for real, the exact "System A -> export -> System B -> fresh
 * install -> import" scenario requested for Phase 2/3 of the
 * offline-license-and-backup audit, plus the invalid-backup and
 * device-limit test cases from the same request.
 *
 * HONESTY NOTE (read before trusting any PASS below): "System A" and
 * "System B" are SIMULATED as isolated state within this one PHP process -
 * each gets its own throwaway SQLite file, its own device_id file, and its
 * own backups/attachments directories, exactly the same simulation
 * technique this project's own phase8/phase9 license tests already use.
 * This is NOT a test across two literal separate Windows computers - that
 * would require real hardware this sandbox does not have. What IS real:
 * every activation call in this file is a genuine HTTP request to the
 * license-server running as an actual `php -S` process on port 8099
 * (backed by a real dedicated MariaDB instance on 3307, started via
 * backend/bin/dev_mysql_start.sh), and every backup/restore call goes
 * through the real BackupService writing real ZIP files to real throwaway
 * directories - nothing here is mocked.
 *
 * Requires the license-server already running at LICENSE_SERVER_URL
 * (default http://127.0.0.1:8099/api) against its own MySQL, and a
 * license seeded with max_devices=3 - see tests/phase9_integration.sh for
 * the exact seeding steps this script's bash wrapper performs.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BackupHistoryRepository;
use App\Repositories\BankAccountRepository;
use App\Repositories\CollectionRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\LicenseStateRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BackupService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\FinanceService;
use App\Services\LicenseClientException;
use App\Services\LicenseClientService;

$licenseServerUrl = getenv('LICENSE_SERVER_URL') ?: 'http://127.0.0.1:8099/api';
$validKey = getenv('TEST_LICENSE_KEY');
if (!$validKey) {
    fwrite(STDERR, "Set TEST_LICENSE_KEY (see tests/phase9_integration.sh for how to seed one with max_devices=3)\n");
    exit(1);
}

/** @return array{connection: \App\Database\DatabaseConnection, dir: string, deviceIdPath: string, backupsPath: string, attachmentsPath: string} */
function bootSystem(string $label): array
{
    $dir = sys_get_temp_dir() . '/rfms_phase16_' . $label . '_' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $dbPath = $dir . '/business.sqlite';
    $connection = ConnectionFactory::fromConfig([
        'mode' => 'offline',
        'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
        'mysql' => [],
    ]);
    (new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

    return [
        'connection' => $connection,
        'dir' => $dir,
        'deviceIdPath' => $dir . '/device_id',
        'backupsPath' => $dir . '/backups',
        'attachmentsPath' => $dir . '/attachments',
    ];
}

function cleanupSystem(array $system): void
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($system['dir'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($system['dir']);
}

$systems = [];
register_shutdown_function(function () use (&$systems) {
    foreach ($systems as $s) {
        cleanupSystem($s);
    }
});

// =====================================================================
// Test Case 6 (device limit) + Scenario: System A, B, C activate; a 4th
// device on the same 3-slot license is rejected.
// =====================================================================
$systems['A'] = bootSystem('A');
$systems['B'] = bootSystem('B');
$systems['C'] = bootSystem('C');
$systems['D'] = bootSystem('D');

foreach (['A', 'B', 'C'] as $label) {
    $client = new LicenseClientService(new LicenseStateRepository($systems[$label]['connection']), $licenseServerUrl, $systems[$label]['deviceIdPath']);
    $state = $client->activate($validKey, "Phase16 Simulated System {$label}");
    assertTrue($state['status'] === 'active', "System {$label} - device activation succeeds (slot " . ($state['active_device_count'] ?? '?') . "/{$state['max_devices']})");
}

$clientD = new LicenseClientService(new LicenseStateRepository($systems['D']['connection']), $licenseServerUrl, $systems['D']['deviceIdPath']);
try {
    $clientD->activate($validKey, 'Phase16 Simulated System D (should be rejected)');
    assertTrue(false, 'A 4th device on a 3-device license is rejected');
} catch (LicenseClientException $e) {
    assertTrue($e->getMessage() !== '' && str_contains(strtolower($e->getMessage()), 'device') || $e->statusCode === 409, 'A 4th device on a 3-device license is rejected');
}

// =====================================================================
// System A: create real company data (customer, finance/distribution,
// partial collections, bank), then export a Full Backup.
// =====================================================================
$a = $systems['A'];
$userRepoA = new UserRepository($a['connection']);
$authA = new AuthService($userRepoA, 'phase16-test-secret-a');
$adminA = $authA->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');

$customerRepoA = new CustomerRepository($a['connection']);
$customersA = new CustomerService($customerRepoA);
$customerA = $customersA->create('Murugan', '9000000001', null, 'Main Street', 'Madurai', null);

$bankRepoA = new BankAccountRepository($a['connection']);
$ledgerRepoA = new LedgerRepository($a['connection']);
$banksA = new BankAccountService($a['connection'], $bankRepoA, $ledgerRepoA);
$bankA = $banksA->create('Phase16 Test Bank', null, null, null, '100000');

$financeRepoA = new FinanceDocumentRepository($a['connection']);
$financeA = new FinanceService($a['connection'], $financeRepoA, $customerRepoA, $bankRepoA, $ledgerRepoA);
$financeDocA = $financeA->create(
    $customerA['id'], 'PATTA-P16', 'SURVEY-P16', '500000', '60000', 'manual',
    '2026-01-01', null, 'bank', $bankA['id'], null, null, 'Phase16 distribution', null,
);

$collectionRepoA = new CollectionRepository($a['connection']);
$cashRepoA = new \App\Repositories\CashTransactionRepository($a['connection']);
$collectionsA = new CollectionService($a['connection'], $collectionRepoA, $financeRepoA, $bankRepoA, $cashRepoA, $ledgerRepoA);
$collectionsA->record($financeDocA['id'], '2026-02-01', '200000', '20000', 'bank', $bankA['id'], null, null, $adminA['id'], 'First partial collection');
$collectionsA->record($financeDocA['id'], '2026-03-01', '100000', '10000', 'cash', null, null, null, $adminA['id'], 'Second partial collection');

$backupHistoryA = new BackupHistoryRepository($a['connection']);
$settingsA = new SystemSettingRepository($a['connection']);
$backupServiceA = new BackupService($a['connection'], $backupHistoryA, $settingsA, $a['backupsPath'], $a['attachmentsPath']);
$fullBackupA = $backupServiceA->createFullBackup($adminA['id']);
assertTrue(is_file($fullBackupA['file_path']), 'Test Case 1 - Full Backup ZIP file actually exists on disk');

// registerUploadedBackup() MOVES (rename()s) its source file on success -
// correct behavior for a real upload's tmp_name, which is why every
// "simulate another upload of the same backup" below materializes a
// FRESH temp file from these bytes rather than reusing
// $fullBackupA['file_path'] directly (which stops existing at that path
// after the first successful upload consumes it).
$referenceZipBytes = file_get_contents($fullBackupA['file_path']);
function materializeTempZip(string $bytes, string $suffix = '.zip'): string
{
    $path = sys_get_temp_dir() . '/rfms_phase16_upload_' . bin2hex(random_bytes(4)) . $suffix;
    file_put_contents($path, $bytes);

    return $path;
}

$zipCheck = new \App\Support\Zip();
assertTrue($zipCheck->openExisting($fullBackupA['file_path']), 'Test Case 1 - exported ZIP opens as a valid archive');
$metaJson = $zipCheck->readEntry('backup_metadata.json');
assertTrue($metaJson !== null, 'Test Case 1 - ZIP contains backup_metadata.json');
$dbEntryExists = $zipCheck->readEntry('database.sqlite') !== null;
$zipCheck->close();
assertTrue($dbEntryExists, 'Test Case 1 - ZIP contains database.sqlite');

// License-leak check: open the embedded snapshot directly and confirm
// license_state (this install's own signed token/device_id) was scrubbed
// before export, per the fix to BackupService::addSqliteSnapshot().
$tmpExtract = sys_get_temp_dir() . '/rfms_phase16_extract_' . bin2hex(random_bytes(4)) . '.sqlite';
$zipCheck2 = new \App\Support\Zip();
$zipCheck2->openExisting($fullBackupA['file_path']);
$zipCheck2->extractEntryTo('database.sqlite', $tmpExtract);
$zipCheck2->close();
$snapshotPdo = new PDO('sqlite:' . $tmpExtract);
$licenseRowsInSnapshot = (int) $snapshotPdo->query('SELECT COUNT(*) FROM license_state')->fetchColumn();
unset($snapshotPdo);
@unlink($tmpExtract);
assertTrue($licenseRowsInSnapshot === 0, 'Security: the exported backup ZIP does not carry this install\'s license_state (device_id/signed token)');

// =====================================================================
// System B: fresh install (own license activation already done above,
// own empty database), import System A's backup.
// =====================================================================
$b = $systems['B'];
$userRepoB = new UserRepository($b['connection']);
$countBefore = (int) $b['connection']->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($countBefore === 0, 'Test Case 2 - fresh System B has zero customers before import');

$licenseStateB = new LicenseStateRepository($b['connection']);
$licenseStateBeforeRestore = $licenseStateB->get();
assertTrue($licenseStateBeforeRestore !== null && $licenseStateBeforeRestore['status'] === 'active', 'Test Case 2 - System B\'s own license is active before import');
$deviceIdBeforeRestore = $licenseStateBeforeRestore['device_id'];
$signedLicenseBeforeRestore = $licenseStateBeforeRestore['signed_license'];

$backupHistoryB = new BackupHistoryRepository($b['connection']);
$settingsB = new SystemSettingRepository($b['connection']);
$backupServiceB = new BackupService($b['connection'], $backupHistoryB, $settingsB, $b['backupsPath'], $b['attachmentsPath']);

$uploaded = $backupServiceB->registerUploadedBackup(materializeTempZip($referenceZipBytes), 'FromSystemA.zip', null);
assertTrue($uploaded['already_imported'] === false, 'Test Case 3 - first upload of System A\'s backup is a fresh import, not a duplicate');

$validated = $backupServiceB->prepareRestore($uploaded['id']);
assertTrue($validated['metadata']['driver'] === 'sqlite', 'Test Case 3 - backup validates (correct driver) before restoring');

$restoreResult = $backupServiceB->executeRestore($uploaded['id'], 'RESTORE', null);
assertTrue(($restoreResult['restored_table_counts']['customers'] ?? 0) === 1, 'Test Case 3 - restore reports exactly 1 customer restored');
assertTrue(is_array($restoreResult['safety_backup']), 'Restore automatically took a safety backup of System B\'s (empty) pre-restore state');

$customersAfter = $b['connection']->pdo()->query('SELECT * FROM customers')->fetchAll();
assertTrue(count($customersAfter) === 1, 'Test Case 3 - exactly one customer exists after restore (no duplication)');
assertTrue($customersAfter[0]['id'] === $customerA['id'], 'Test Case 3 - the customer UUID from System A is preserved exactly, not regenerated');
assertTrue($customersAfter[0]['name'] === 'Murugan', 'Test Case 3 - customer name matches System A');

$financeAfter = $b['connection']->pdo()->query('SELECT * FROM finance_documents')->fetch();
assertTrue($financeAfter['id'] === $financeDocA['id'], 'Test Case 3 - finance/distribution document UUID preserved');
assertTrue((int) $financeAfter['principal_amount'] === 50000000, 'Test Case 3 - distributed principal amount matches System A exactly (500000.00 in minor units)');

$collectionsAfter = $b['connection']->pdo()->query('SELECT COUNT(*) FROM collections')->fetchColumn();
assertTrue((int) $collectionsAfter === 2, 'Test Case 3 - both partial collections restored');

$principalCollectedAfter = (int) $b['connection']->pdo()->query('SELECT SUM(principal_collected) FROM collections')->fetchColumn();
assertTrue($principalCollectedAfter === 30000000, 'Test Case 3 - total principal collected matches System A (200000.00 + 100000.00)');

$outstandingAfter = ((int) $financeAfter['principal_amount']) - $principalCollectedAfter;
assertTrue($outstandingAfter === 20000000, 'Test Case 3 - outstanding balance correctly computed from restored data (500000 - 300000 = 200000.00)');

$ledgerCountAfter = (int) $b['connection']->pdo()->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn();
assertTrue($ledgerCountAfter > 0, 'Test Case 3 - ledger entries were restored (report/ledger will show historical data)');

// --- the critical security property: System B's license identity must
// be completely untouched by the restore ---
$licenseStateAfterRestore = $licenseStateB->get();
assertTrue($licenseStateAfterRestore['device_id'] === $deviceIdBeforeRestore, 'Security: System B\'s device_id is unchanged after restoring System A\'s backup');
assertTrue($licenseStateAfterRestore['signed_license'] === $signedLicenseBeforeRestore, 'Security: System B\'s signed license token is unchanged after restoring System A\'s backup');
assertTrue($licenseStateAfterRestore['status'] === 'active', 'Security: System B is still activated/licensed after the restore (license and business-data restore are independent, as required)');

// Re-uploading the exact same file again must be recognized as a
// duplicate, not silently create a second copy/history row.
$countBeforeDup = count($backupHistoryB->listRecent());
$uploadedAgain = $backupServiceB->registerUploadedBackup(materializeTempZip($referenceZipBytes), 'FromSystemA.zip', null);
assertTrue($uploadedAgain['already_imported'] === true, 'Test Case 4 - uploading the identical backup a second time is detected as a duplicate');
assertTrue($uploadedAgain['id'] === $uploaded['id'], 'Test Case 4 - the duplicate upload reuses the existing backup record, not a new one');
$countAfterDup = count($backupHistoryB->listRecent());
assertTrue($countAfterDup === $countBeforeDup, 'Test Case 4 - no new history row was created for the duplicate upload');

// =====================================================================
// Test Case 4: invalid backups must be rejected cleanly, without
// crashing and without touching System B's already-restored data.
// =====================================================================
$preInvalidCustomerCount = (int) $b['connection']->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();

$emptyZipPath = sys_get_temp_dir() . '/rfms_phase16_empty_' . bin2hex(random_bytes(4)) . '.txt';
file_put_contents($emptyZipPath, '');
try {
    $backupServiceB->registerUploadedBackup($emptyZipPath, 'empty.zip', null);
    assertTrue(false, 'Test Case 4 - an empty file is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Test Case 4 - an empty file is rejected');
}
@unlink($emptyZipPath);

$garbageZipPath = sys_get_temp_dir() . '/rfms_phase16_garbage_' . bin2hex(random_bytes(4)) . '.zip';
file_put_contents($garbageZipPath, 'this is not a real zip file, just random text pretending to be one');
try {
    $backupServiceB->registerUploadedBackup($garbageZipPath, 'garbage.zip', null);
    assertTrue(false, 'Test Case 4 - a non-ZIP file is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Test Case 4 - a non-ZIP file is rejected');
}
@unlink($garbageZipPath);

// A real ZIP that just doesn't contain a backup_metadata.json (e.g. some
// unrelated ZIP someone picked by mistake).
$wrongZipPath = sys_get_temp_dir() . '/rfms_phase16_wrongzip_' . bin2hex(random_bytes(4)) . '.zip';
$wrongZip = new \App\Support\Zip();
$wrongZip->create($wrongZipPath);
$wrongZip->addString('hello', 'not_a_backup.txt');
$wrongZip->close();
try {
    $backupServiceB->registerUploadedBackup($wrongZipPath, 'wrong.zip', null);
    assertTrue(false, 'Test Case 4 - a ZIP missing backup_metadata.json is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Test Case 4 - a ZIP missing backup_metadata.json is rejected');
}
@unlink($wrongZipPath);

// A corrupted real backup - take a genuine one and truncate it.
$corruptZipPath = materializeTempZip(substr($referenceZipBytes, 0, (int) (strlen($referenceZipBytes) / 3)));
try {
    $backupServiceB->registerUploadedBackup($corruptZipPath, 'corrupt.zip', null);
    assertTrue(false, 'Test Case 4 - a truncated/corrupted ZIP is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Test Case 4 - a truncated/corrupted ZIP is rejected');
}
@unlink($corruptZipPath);

// A date-range export (not restorable) must be rejected at restore time,
// not accepted and then silently fail.
$dateRangeExport = $backupServiceB->createDateRangeExport('2026-01-01', '2026-12-31', ['customers'], null);
try {
    $backupServiceB->prepareRestore($dateRangeExport['id']);
    assertTrue(false, 'Test Case 4 - a date-range export cannot be restored');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Test Case 4 - a date-range export cannot be restored');
}

$postInvalidCustomerCount = (int) $b['connection']->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($postInvalidCustomerCount === $preInvalidCustomerCount, 'Test Case 4 - none of the invalid-backup attempts altered System B\'s existing (already-restored) data');

// =====================================================================
// Test Case 5 (offline restart): close and reopen System B's database
// connection and confirm all restored + newly-added data survives, then
// add a new collection and confirm dashboard-relevant totals update -
// the SQLite-file-persists-across-process-restarts property is already
// covered extensively by the installer's own tests; this re-confirms it
// specifically for data that arrived via restore, not just data created
// normally.
// =====================================================================
unset($b['connection']);
$reopened = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $systems['B']['dir'] . '/business.sqlite', 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
$reopenedCustomerCount = (int) $reopened->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($reopenedCustomerCount === 1, 'Test Case 5 - restored data survives closing and reopening the database connection');

$collectionRepoB2 = new CollectionRepository($reopened);
$financeRepoB2 = new FinanceDocumentRepository($reopened);
$bankRepoB2 = new BankAccountRepository($reopened);
$cashRepoB2 = new \App\Repositories\CashTransactionRepository($reopened);
$ledgerRepoB2 = new LedgerRepository($reopened);
$collectionsB2 = new CollectionService($reopened, $collectionRepoB2, $financeRepoB2, $bankRepoB2, $cashRepoB2, $ledgerRepoB2);
// $adminA['id'] - the restore brought System A's users table over too
// (not excluded), so this is literally the same staff login now usable
// on System B.
$collectionsB2->record($financeDocA['id'], '2026-04-01', '50000', '5000', 'cash', null, null, null, $adminA['id'], 'Post-restore, post-restart collection on System B');

$finalCollectedTotal = (int) $reopened->pdo()->query('SELECT SUM(principal_collected) FROM collections')->fetchColumn();
assertTrue($finalCollectedTotal === 35000000, 'Test Case 5 - a brand-new collection recorded after restart adds correctly on top of restored data (300000 + 50000 = 350000.00)');

echo "\nAll Phase 16 multi-system backup/license tests passed.\n";
echo "(System A/B/C/D are simulated isolated state in this one process - see the file header for exactly what was and wasn't a real separate machine.)\n";
