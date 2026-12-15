#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BackupHistoryRepository;
use App\Repositories\BankAccountRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BackupService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CustomerService;
use App\Support\Uuid;
use App\Support\Zip;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead (same pattern as the other Phase 11/12
// suites), exercising BackupService's MySQL JSON-dump restore path.
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase12_backup_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase12_backup_smoke_' . bin2hex(random_bytes(4));
$mysqlAdminPdo = null;

if ($mysqlHost) {
    $mysqlPort = (int) (getenv('MYSQL_PORT') ?: 3306);
    $mysqlUser = getenv('MYSQL_USERNAME') ?: 'root';
    $mysqlPass = getenv('MYSQL_PASSWORD') ?: '';

    $mysqlAdminPdo = new PDO("mysql:host={$mysqlHost};port={$mysqlPort};charset=utf8mb4", $mysqlUser, $mysqlPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mysqlAdminPdo->exec("CREATE DATABASE `{$mysqlDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $connection = ConnectionFactory::fromConfig([
        'mode' => 'online',
        'sqlite' => [],
        'mysql' => ['host' => $mysqlHost, 'port' => $mysqlPort, 'database' => $mysqlDatabase, 'username' => $mysqlUser, 'password' => $mysqlPass, 'charset' => 'utf8mb4'],
    ]);
    echo "Running against MySQL ({$mysqlDatabase})\n";
} else {
    $connection = ConnectionFactory::fromConfig([
        'mode' => 'offline',
        'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
        'mysql' => [],
    ]);
    echo "Running against SQLite\n";
}

(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$users = new UserRepository($connection);
$auth = new AuthService($users, 'test-secret');
$admin = $auth->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');
$performedBy = $admin['id'];

$customerRepo = new CustomerRepository($connection);
$customers = new CustomerService($customerRepo);

$ledgerRepo = new LedgerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);

$backupsPath = sys_get_temp_dir() . '/rfms_phase12_backups_' . bin2hex(random_bytes(4));
$attachmentsPath = sys_get_temp_dir() . '/rfms_phase12_attachments_' . bin2hex(random_bytes(4));
mkdir($attachmentsPath, 0775, true);
file_put_contents($attachmentsPath . '/sample.txt', 'a real attachment file, not a mock');

$backupHistory = new BackupHistoryRepository($connection);
$settings = new SystemSettingRepository($connection);
$backup = new BackupService($connection, $backupHistory, $settings, $backupsPath, $attachmentsPath);

// --- seed some real data to back up ---
$customers->create('Ramasamy', '9000000001', null, 'Chennai', null, null);
$bank = $banks->create('Bank 1', 'Test Bank', null, null, '100000');

$customersBefore = (int) $connection->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($customersBefore === 1, 'One customer seeded before backup');

// --- full backup ---
$fullBackup = $backup->createFullBackup($performedBy);
assertTrue($fullBackup['backup_type'] === 'full', 'Full backup recorded with type "full"');
assertTrue(is_file($fullBackup['file_path']), 'Full backup zip file actually exists on disk');
assertTrue((int) $fullBackup['file_size'] > 0, 'Full backup has a non-zero file size');

$zipCheck = new Zip();
assertTrue($zipCheck->openExisting($fullBackup['file_path']), 'Full backup zip opens as a valid archive');
$metadataJson = $zipCheck->readEntry('backup_metadata.json');
assertTrue($metadataJson !== null, 'Full backup contains backup_metadata.json');
$metadata = json_decode($metadataJson, true);
assertTrue($metadata['backup_type'] === 'full', 'Metadata records backup_type=full');
assertTrue($metadata['driver'] === $connection->driver(), 'Metadata records the correct driver');
$attachmentEntry = $zipCheck->readEntry('attachments/sample.txt');
assertTrue($attachmentEntry === 'a real attachment file, not a mock', 'Full backup includes the real attachments directory contents');
$zipCheck->close();

// --- restore validation (happy path) ---
$prepared = $backup->prepareRestore($fullBackup['id']);
assertTrue($prepared['metadata']['backup_type'] === 'full', 'prepareRestore returns the backup metadata');

// --- mutate data after the backup was taken ---
$customers->create('Second Customer', '9000000002', null, 'Madurai', null, null);
$banks->deposit($bank['id'], '50000', 'Extra deposit after backup', $performedBy);

$customersAfterMutation = (int) $connection->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($customersAfterMutation === 2, 'Second customer exists after the backup (before restore)');
$bankAfterMutation = current(array_filter($banks->listAll(), fn ($b) => $b['id'] === $bank['id']));
assertTrue($bankAfterMutation['current_balance'] === '150000.00', 'Bank balance reflects the post-backup deposit (before restore)');

// --- restore rejects a missing confirmation phrase ---
try {
    $backup->executeRestore($fullBackup['id'], 'yes please', $performedBy);
    assertTrue(false, 'Restore without the exact RESTORE confirmation phrase is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Restore without the exact RESTORE confirmation phrase is rejected');
}

// --- restore ---
$historyCountBeforeRestore = count($backup->listHistory());
$result = $backup->executeRestore($fullBackup['id'], 'RESTORE', $performedBy);
assertTrue($result['safety_backup']['backup_type'] === 'safety_before_restore', 'A safety backup is created automatically before restoring');
assertTrue(is_file($result['safety_backup']['file_path']), 'The safety backup file actually exists on disk');
assertTrue(count($backup->listHistory()) === $historyCountBeforeRestore + 2, 'Restore adds exactly two history rows (safety backup + restore record)');

$customersAfterRestore = (int) $connection->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($customersAfterRestore === 1, 'Restore removes the customer created after the backup (back to 1)');
$bankAfterRestore = current(array_filter($banks->listAll(), fn ($b) => $b['id'] === $bank['id']));
assertTrue($bankAfterRestore['current_balance'] === '100000.00', 'Restore reverts the bank balance to the backed-up value (100000, not 150000)');
assertTrue($result['restored_table_counts']['customers'] === 1, 'Restore reports the correct restored row count for customers');

// --- backup_history itself is never wiped by a restore ---
$stillHasOriginalBackupRecord = $backupHistory->findOrFail($fullBackup['id']);
assertTrue($stillHasOriginalBackupRecord['id'] === $fullBackup['id'], 'backup_history survives a restore untouched (it is excluded from the restored data)');

// --- date-range transaction export is explicitly not restorable ---
$export = $backup->createDateRangeExport('2020-01-01', '2030-01-01', ['customers'], $performedBy);
assertTrue($export['backup_type'] === 'date_range_export', 'Date-range export recorded with its own distinct type');
$exportZip = new Zip();
$exportZip->openExisting($export['file_path']);
$exportMetadataJson = $exportZip->readEntry('export_metadata.json');
$exportMetadata = json_decode($exportMetadataJson, true);
assertTrue($exportMetadata['backup_type'] === 'date_range_transaction_export', 'Export metadata is clearly distinguished from a full backup');
assertTrue($exportMetadata['is_restorable'] === false, 'Export metadata explicitly marks itself as not restorable');
$customersCsv = $exportZip->readEntry('customers.csv');
assertTrue($customersCsv !== null && str_contains($customersCsv, 'Ramasamy'), 'Date-range export CSV contains the exported customer row');
$exportZip->close();

try {
    $backup->prepareRestore($export['id']);
    assertTrue(false, 'Attempting to restore a date-range export is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Attempting to restore a date-range export is rejected');
}

try {
    $backup->createDateRangeExport('2020-01-01', '2030-01-01', [], $performedBy);
    assertTrue(false, 'A date-range export with no modules selected is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A date-range export with no modules selected is rejected');
}

// --- uploaded backup registration (simulating a restore from a USB copy) ---
$uploadScratchPath = sys_get_temp_dir() . '/rfms_phase12_upload_scratch_' . bin2hex(random_bytes(4)) . '.zip';
copy($fullBackup['file_path'], $uploadScratchPath);
$uploaded = $backup->registerUploadedBackup($uploadScratchPath, 'MyUsbCopy.zip', $performedBy);
assertTrue($uploaded['backup_type'] === 'uploaded_full', 'An uploaded backup is registered with type uploaded_full');
assertTrue($uploaded['backup_name'] === 'MyUsbCopy.zip', 'The uploaded backup keeps its original filename for display');
$uploadedPrepared = $backup->prepareRestore($uploaded['id']);
assertTrue($uploadedPrepared['backup']['id'] === $uploaded['id'], 'An uploaded backup validates for restore just like a locally-created one');

try {
    $backup->registerUploadedBackup(__FILE__, 'not-a-zip.zip', $performedBy);
    assertTrue(false, 'Uploading a non-zip file is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Uploading a non-zip file is rejected');
}

// --- automatic backup scheduling ---
$statusBefore = $backup->automaticStatus();
assertTrue($statusBefore['daily']['due_now'] === true, 'Daily automatic backup is due when it has never run');
assertTrue($statusBefore['weekly']['due_now'] === true, 'Weekly automatic backup is due when it has never run');
assertTrue($statusBefore['monthly']['due_now'] === true, 'Monthly automatic backup is due when it has never run');

$ran = $backup->runDueAutomaticBackups();
assertTrue(count($ran) === 3, 'All three automatic backup frequencies run on first call');
assertTrue($ran['daily']['backup_type'] === 'automatic_daily', 'Daily automatic backup recorded with the correct type');
assertTrue($ran['weekly']['backup_type'] === 'automatic_weekly', 'Weekly automatic backup recorded with the correct type');
assertTrue($ran['monthly']['backup_type'] === 'automatic_monthly', 'Monthly automatic backup recorded with the correct type');

$statusAfter = $backup->automaticStatus();
assertTrue($statusAfter['daily']['due_now'] === false, 'Daily automatic backup is no longer due immediately after running');
assertTrue($statusAfter['weekly']['due_now'] === false, 'Weekly automatic backup is no longer due immediately after running');
assertTrue($statusAfter['monthly']['due_now'] === false, 'Monthly automatic backup is no longer due immediately after running');

$ranAgain = $backup->runDueAutomaticBackups();
assertTrue($ranAgain === [], 'Calling runDueAutomaticBackups again immediately creates nothing (idempotent)');

// --- download path resolution ---
$downloadPath = $backup->resolveDownloadPath($fullBackup['id']);
assertTrue($downloadPath === $fullBackup['file_path'], 'resolveDownloadPath returns the backup file path');

$missingId = Uuid::v4();
try {
    $backup->resolveDownloadPath($missingId);
    assertTrue(false, 'resolveDownloadPath rejects an unknown backup id');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 404, 'resolveDownloadPath rejects an unknown backup id');
}

// --- cleanup ---
unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

array_map('unlink', glob($backupsPath . '/*') ?: []);
@rmdir($backupsPath);
@unlink($attachmentsPath . '/sample.txt');
@rmdir($attachmentsPath);
@unlink($uploadScratchPath);

echo "\nAll Phase 12 backup & restore smoke tests passed.\n";
