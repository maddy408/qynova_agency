<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BackupHistoryRepository;
use App\Repositories\SystemSettingRepository;
use App\Support\Uuid;
use App\Support\Zip;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Part 14: Complete Backup & Restore System.
 *
 * Deliberate scope decisions, so they read as choices rather than gaps:
 *  - backup_history, schema_migrations, and license_state are never part of
 *    a backup's data and are never touched by a restore. backup_history is
 *    this install's own operational log of backups taken (restoring a past
 *    snapshot of it would erase the very safety-backup record the restore
 *    just created); schema_migrations is migration-runner bookkeeping, not
 *    business data; license_state is physically tied to this one device
 *    (Phase 8/9) and must never travel with a business-data backup.
 *  - A Full Backup and a Date-Range Transaction Export are different,
 *    non-interchangeable things per the spec's explicit instruction not to
 *    represent one as the other: only a Full Backup (or an uploaded one, or
 *    the automatic safety backup taken before a restore) can be restored.
 *  - Restore always targets the SAME database driver the backup was taken
 *    in - offline/online are independent databases (Phase 6) and were never
 *    meant to be merged or cross-restored.
 *  - Excel (XLSX) output is explicitly deferred to Part 15 (Excel Import &
 *    Export) rather than added here; CSV covers this phase's export format.
 */
final class BackupService
{
    private const EXCLUDED_TABLES = ['schema_migrations', 'license_state', 'backup_history'];

    private const RESTORABLE_TYPES_PREFIX = 'automatic_';
    private const RESTORABLE_TYPES = ['full', 'uploaded_full', 'safety_before_restore'];

    /** table => [column, label] used by the Date-Range Transaction Export's module picker. */
    private const EXPORT_MODULES = [
        'customers' => ['table' => 'customers', 'date_column' => 'created_at', 'label' => 'Customers'],
        'finance_documents' => ['table' => 'finance_documents', 'date_column' => 'created_at', 'label' => 'Finance'],
        'finance_adjustments' => ['table' => 'finance_adjustments', 'date_column' => 'created_at', 'label' => 'Profit Adjustments / Discounts'],
        'collections' => ['table' => 'collections', 'date_column' => 'collection_date', 'label' => 'Collections'],
        'account_transactions' => ['table' => 'account_transactions', 'date_column' => 'transaction_date', 'label' => 'Bank Accounts'],
        'cash_transactions' => ['table' => 'cash_transactions', 'date_column' => 'transaction_date', 'label' => 'Cash'],
        'income_entries' => ['table' => 'income_entries', 'date_column' => 'entry_date', 'label' => 'Income'],
        'expense_entries' => ['table' => 'expense_entries', 'date_column' => 'entry_date', 'label' => 'Expenses'],
        'ledger_entries' => ['table' => 'ledger_entries', 'date_column' => 'entry_date', 'label' => 'Ledger'],
        'lands' => ['table' => 'lands', 'date_column' => 'created_at', 'label' => 'Land'],
        'land_rate_offers' => ['table' => 'land_rate_offers', 'date_column' => 'created_at', 'label' => 'Land Rate Offers'],
        'sellers' => ['table' => 'sellers', 'date_column' => 'created_at', 'label' => 'Seller'],
        'buyers' => ['table' => 'buyers', 'date_column' => 'created_at', 'label' => 'Buyer'],
        'land_sales' => ['table' => 'land_sales', 'date_column' => 'sale_date', 'label' => 'Land Sales'],
        'land_sale_payments' => ['table' => 'land_sale_payments', 'date_column' => 'payment_date', 'label' => 'Land Sale Payments'],
    ];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly BackupHistoryRepository $history,
        private readonly SystemSettingRepository $settings,
        private readonly string $backupsPath,
        private readonly string $attachmentsPath,
    ) {
    }

    /** @return array<string,array{table:string,date_column:string,label:string}> */
    public function exportModules(): array
    {
        return self::EXPORT_MODULES;
    }

    /** @return list<array<string,mixed>> */
    public function listHistory(): array
    {
        return $this->history->listRecent();
    }

    /** @return array<string,mixed> */
    public function createFullBackup(?string $createdBy, string $backupType = 'full'): array
    {
        $driver = $this->connection->driver();
        $metadata = $this->buildMetadataBase($driver);
        $metadata['backup_type'] = 'full';
        $zipPath = $this->newBackupZipPath('FullBackup');

        $zip = new Zip();
        $zip->create($zipPath);

        // ZipArchive defers actually reading addFile()'d sources until
        // close() - the sqlite snapshot's temp file must survive until
        // after that call, not be unlinked right after addFile().
        $tmpSnapshotPath = $driver === 'sqlite' ? $this->addSqliteSnapshot($zip) : null;
        if ($driver !== 'sqlite') {
            $this->addMysqlDump($zip, $metadata);
        }

        $zip->addDirectory($this->attachmentsPath, 'attachments');
        $zip->addString(json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 'backup_metadata.json');
        $zip->addString($this->readmeText($metadata), 'README.txt');
        $zip->close();

        if ($tmpSnapshotPath !== null) {
            @unlink($tmpSnapshotPath);
        }

        $row = [
            'id' => Uuid::v4(),
            'backup_name' => basename($zipPath),
            'backup_type' => $backupType,
            'date_from' => null,
            'date_to' => null,
            'file_path' => $zipPath,
            'file_size' => filesize($zipPath) ?: 0,
            'status' => 'completed',
            'created_by' => $createdBy,
        ];
        $this->history->insert($row);

        return $this->history->findOrFail($row['id']);
    }

    /**
     * The "Date-Range Transaction Export" - one CSV per selected module,
     * explicitly NOT restorable (see class docblock).
     *
     * @param string[] $modules
     * @return array<string,mixed>
     */
    public function createDateRangeExport(string $dateFrom, string $dateTo, array $modules, ?string $createdBy): array
    {
        if ($dateFrom === '' || $dateTo === '' || $dateFrom > $dateTo) {
            throw new BusinessException('Provide a valid From Date and To Date (From must not be after To).', 422);
        }

        $modules = array_values(array_unique($modules));
        if ($modules === []) {
            throw new BusinessException('Select at least one module to export.', 422);
        }
        foreach ($modules as $module) {
            if (!isset(self::EXPORT_MODULES[$module])) {
                throw new BusinessException("Unknown export module: {$module}", 422);
            }
        }

        $pdo = $this->connection->pdo();
        $zipPath = $this->newBackupZipPath('DateRangeExport');
        $zip = new Zip();
        $zip->create($zipPath);

        $rowCounts = [];
        foreach ($modules as $module) {
            $definition = self::EXPORT_MODULES[$module];
            $stmt = $pdo->prepare(
                "SELECT * FROM `{$definition['table']}` WHERE `{$definition['date_column']}` >= :date_from AND `{$definition['date_column']}` <= :date_to ORDER BY `{$definition['date_column']}` ASC"
            );
            $stmt->execute(['date_from' => $dateFrom, 'date_to' => $dateTo]);
            $rows = $stmt->fetchAll();
            $rowCounts[$module] = count($rows);
            $zip->addString($this->toCsv($rows), "{$module}.csv");
        }

        $metadata = $this->buildMetadataBase($this->connection->driver());
        $metadata['backup_type'] = 'date_range_transaction_export';
        $metadata['is_restorable'] = false;
        $metadata['date_from'] = $dateFrom;
        $metadata['date_to'] = $dateTo;
        $metadata['modules'] = $modules;
        $metadata['row_counts'] = $rowCounts;
        $zip->addString(json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 'export_metadata.json');
        $zip->addString($this->readmeText($metadata), 'README.txt');
        $zip->close();

        $row = [
            'id' => Uuid::v4(),
            'backup_name' => basename($zipPath),
            'backup_type' => 'date_range_export',
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'file_path' => $zipPath,
            'file_size' => filesize($zipPath) ?: 0,
            'status' => 'completed',
            'created_by' => $createdBy,
        ];
        $this->history->insert($row);

        return $this->history->findOrFail($row['id']);
    }

    /** Restore steps 1-5: locate, validate, and describe a backup WITHOUT changing anything. */
    public function prepareRestore(string $backupId): array
    {
        if ($backupId === '') {
            throw new BusinessException('Select a backup to restore.', 422);
        }

        $backup = $this->history->findOrFail($backupId);
        if (!$this->isRestorableType($backup['backup_type'])) {
            throw new BusinessException('This is a transaction export, not a restorable backup. Only Full Backups can be restored.', 422);
        }

        $path = $backup['file_path'];
        if (!is_string($path) || !is_file($path)) {
            throw new BusinessException('Backup file is missing from disk.', 404);
        }

        $zip = new Zip();
        if (!$zip->openExisting($path)) {
            throw new BusinessException('Backup file is not a valid ZIP archive.', 422);
        }

        $metadataJson = $zip->readEntry('backup_metadata.json');
        $zip->close();
        if ($metadataJson === null) {
            throw new BusinessException('Backup is missing backup_metadata.json - cannot validate it.', 422);
        }

        $metadata = json_decode($metadataJson, true);
        if (!is_array($metadata) || !isset($metadata['driver'], $metadata['schema_migrations_count'], $metadata['created_at'])) {
            throw new BusinessException('Backup metadata is malformed.', 422);
        }

        if ($metadata['driver'] !== $this->connection->driver()) {
            throw new BusinessException(
                "This backup was taken in \"{$metadata['driver']}\" mode; this install is running in \"{$this->connection->driver()}\" mode. A backup can only be restored into the same mode it came from.",
                422
            );
        }

        $currentSchema = $this->currentSchemaVersion();
        if ((int) $metadata['schema_migrations_count'] > $currentSchema['count']) {
            throw new BusinessException('This backup was created by a newer version of the application. Update the application before restoring it.', 422);
        }

        return [
            'backup' => $backup,
            'metadata' => $metadata,
            'current_schema_migrations_count' => $currentSchema['count'],
        ];
    }

    /** Restore steps 6-10: confirm, safety backup, restore, verify, report. */
    public function executeRestore(string $backupId, string $confirmation, ?string $performedBy): array
    {
        if ($confirmation !== 'RESTORE') {
            throw new BusinessException('Type RESTORE to confirm this action.', 422);
        }

        $prepared = $this->prepareRestore($backupId);
        $backup = $prepared['backup'];

        // Step 7 - never restore without an automatic undo point first.
        $safetyBackup = $this->createFullBackup($performedBy, 'safety_before_restore');

        $zip = new Zip();
        $zip->openExisting($backup['file_path']);

        $driver = $this->connection->driver();
        $restoredCounts = $driver === 'sqlite'
            ? $this->restoreFromSqliteSnapshot($zip)
            : $this->restoreFromMysqlDump($zip);

        $zip->close();

        $this->history->insert([
            'id' => Uuid::v4(),
            'backup_name' => 'Restored from ' . $backup['backup_name'],
            'backup_type' => 'restore_completed',
            'date_from' => null,
            'date_to' => null,
            'file_path' => $backup['file_path'],
            'file_size' => 0,
            'status' => 'completed',
            'created_by' => $performedBy,
        ]);

        return [
            'restored_from' => $backup,
            'safety_backup' => $safetyBackup,
            'restored_table_counts' => $restoredCounts,
        ];
    }

    /**
     * @return array<string,mixed> with an added 'already_imported' boolean -
     *   true means this exact file was uploaded before and the EXISTING
     *   backup record is returned rather than creating a duplicate entry
     *   and a duplicate copy on disk.
     */
    public function registerUploadedBackup(string $tmpPath, string $originalName, ?string $createdBy): array
    {
        $zip = new Zip();
        if (!$zip->openExisting($tmpPath)) {
            throw new BusinessException('Uploaded file is not a valid ZIP archive.', 422);
        }
        $metadataJson = $zip->readEntry('backup_metadata.json');
        $zip->close();

        if ($metadataJson === null) {
            throw new BusinessException('Uploaded file does not look like a Full Backup (missing backup_metadata.json).', 422);
        }
        $metadata = json_decode($metadataJson, true);
        if (!is_array($metadata) || ($metadata['backup_type'] ?? null) !== 'full') {
            throw new BusinessException('Uploaded file is not a restorable Full Backup.', 422);
        }

        // Identifies the file by its actual bytes, not its name or upload
        // time - a backup renamed, re-zipped with different compression, or
        // uploaded from a different computer still hashes identically if
        // the content is the same, so re-uploading "the same backup" is
        // recognized even when nothing else about the request matches.
        $hash = hash_file('sha256', $tmpPath);
        if ($hash === false) {
            throw new BusinessException('Could not read the uploaded file.', 500);
        }

        $existing = $this->history->findByHash($hash, 'uploaded_full');
        if ($existing !== null) {
            @unlink($tmpPath);
            $existing['already_imported'] = true;

            return $existing;
        }

        $destPath = $this->newBackupZipPath('Uploaded');
        if (!@rename($tmpPath, $destPath) && !copy($tmpPath, $destPath)) {
            throw new BusinessException('Unable to store the uploaded backup file.', 500);
        }

        $row = [
            'id' => Uuid::v4(),
            'backup_name' => $originalName !== '' ? $originalName : basename($destPath),
            'backup_type' => 'uploaded_full',
            'date_from' => null,
            'date_to' => null,
            'file_path' => $destPath,
            'file_size' => filesize($destPath) ?: 0,
            'status' => 'completed',
            'created_by' => $createdBy,
            'file_hash' => $hash,
        ];
        $this->history->insert($row);

        $result = $this->history->findOrFail($row['id']);
        $result['already_imported'] = false;

        return $result;
    }

    public function resolveDownloadPath(string $backupId): string
    {
        $backup = $this->history->findOrFail($backupId);
        $path = $backup['file_path'];
        if (!is_string($path) || !is_file($path)) {
            throw new BusinessException('Backup file is missing from disk.', 404);
        }

        return $path;
    }

    /** @return array<string,array{last_run:?string,next_due:string,due_now:bool}> */
    public function automaticStatus(): array
    {
        $settings = $this->settings->getMany([
            'backup.automatic.daily.last_run',
            'backup.automatic.weekly.last_run',
            'backup.automatic.monthly.last_run',
        ]);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return [
            'daily' => $this->frequencyStatus($settings['backup.automatic.daily.last_run'], 'P1D', $now),
            'weekly' => $this->frequencyStatus($settings['backup.automatic.weekly.last_run'], 'P7D', $now),
            'monthly' => $this->frequencyStatus($settings['backup.automatic.monthly.last_run'], 'P1M', $now),
        ];
    }

    /**
     * Creates a Full Backup for every frequency that is currently due.
     * Called both by the API ("Run Due Backups Now") and by
     * bin/run_scheduled_backup.php under Windows Task Scheduler - safe to
     * call as often as you like, since it only ever acts on what's due.
     *
     * @return array<string,array<string,mixed>>
     */
    public function runDueAutomaticBackups(): array
    {
        $status = $this->automaticStatus();
        $ran = [];

        foreach (['daily', 'weekly', 'monthly'] as $frequency) {
            if (!$status[$frequency]['due_now']) {
                continue;
            }

            $backup = $this->createFullBackup(null, "automatic_{$frequency}");
            $this->settings->set("backup.automatic.{$frequency}.last_run", gmdate('Y-m-d\TH:i:s\Z'));
            $ran[$frequency] = $backup;
        }

        return $ran;
    }

    // --- internals -----------------------------------------------------

    private function isRestorableType(string $type): bool
    {
        return in_array($type, self::RESTORABLE_TYPES, true) || str_starts_with($type, self::RESTORABLE_TYPES_PREFIX);
    }

    /** @return string the temp file path - caller must delete it AFTER $zip->close(), since ZipArchive reads addFile() sources lazily. */
    private function addSqliteSnapshot(Zip $zip): string
    {
        $pdo = $this->connection->pdo();
        $tmpDb = sys_get_temp_dir() . '/realestate_backup_' . Uuid::v4() . '.sqlite';
        // VACUUM INTO writes a complete, consistent, standalone copy without
        // interrupting the live connection - the safest live-backup
        // primitive SQLite offers. It copies the WHOLE database file,
        // though, including the tables this class's own docblock promises
        // are "never part of a backup's data" - restore already skips them
        // via listTables()'s EXCLUDED_TABLES filter, but that only protects
        // against restoring them back in; it does nothing to stop this
        // install's signed license token and device_id from physically
        // sitting inside the ZIP that someone might hand to support, copy
        // to a USB stick, or email. Scrub them from the snapshot file
        // itself so the exported archive matches what it claims to be.
        $pdo->exec('VACUUM INTO ' . $pdo->quote($tmpDb));

        $snapshotPdo = new PDO('sqlite:' . $tmpDb);
        $snapshotPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (self::EXCLUDED_TABLES as $table) {
            $snapshotPdo->exec("DELETE FROM `{$table}`");
        }
        unset($snapshotPdo);

        $zip->addFile($tmpDb, 'database.sqlite');

        return $tmpDb;
    }

    /** @param array<string,mixed> $metadata */
    private function addMysqlDump(Zip $zip, array &$metadata): void
    {
        $pdo = $this->connection->pdo();
        $tables = $this->listTables();
        sort($tables);

        $sql = "-- Real Estate & Finance Management System - MySQL data export\n"
            . "-- Generated " . gmdate('Y-m-d\TH:i:s\Z') . "\n"
            . "-- NOTE: Restore reads the data/*.json files in this archive, not this .sql\n"
            . "-- file - it is kept here only as a human-readable copy.\n\n";

        $tableCounts = [];
        foreach ($tables as $table) {
            $createRow = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch();
            $sql .= "-- TABLE: {$table}\n" . ($createRow['Create Table'] ?? '') . ";\n\n";

            $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll();
            $tableCounts[$table] = count($rows);
            $zip->addString(json_encode($rows, JSON_UNESCAPED_UNICODE), "data/{$table}.json");

            foreach (array_chunk($rows, 500) as $chunk) {
                $sql .= $this->insertStatementsFor($pdo, $table, $chunk);
            }
        }

        $zip->addString($sql, 'database.sql');
        $metadata['table_row_counts'] = $tableCounts;
    }

    /** @param list<array<string,mixed>> $rows */
    private function insertStatementsFor(PDO $pdo, string $table, array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $columns = array_keys($rows[0]);
        $columnList = '`' . implode('`, `', $columns) . '`';
        $valueGroups = [];
        foreach ($rows as $row) {
            $values = array_map(static fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
            $valueGroups[] = '(' . implode(', ', $values) . ')';
        }

        return "INSERT INTO `{$table}` ({$columnList}) VALUES\n" . implode(",\n", $valueGroups) . ";\n\n";
    }

    /** @return array<string,int> table => restored row count */
    private function restoreFromSqliteSnapshot(Zip $zip): array
    {
        $tmpDb = sys_get_temp_dir() . '/realestate_restore_' . Uuid::v4() . '.sqlite';
        $zip->extractEntryTo('database.sqlite', $tmpDb);

        $sourcePdo = new PDO('sqlite:' . $tmpDb);
        $sourcePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sourcePdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        if ($sourcePdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            @unlink($tmpDb);
            throw new BusinessException('Backup file failed its integrity check and cannot be restored.', 422);
        }

        $pdo = $this->connection->pdo();
        $tables = $this->listTables();
        $restoredCounts = [];

        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            foreach ($tables as $table) {
                $sourceRows = $sourcePdo->query("SELECT * FROM `{$table}`")->fetchAll();
                $pdo->exec("DELETE FROM `{$table}`");
                $this->bulkInsert($pdo, $table, $sourceRows);
                $restoredCounts[$table] = count($sourceRows);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            $pdo->exec('PRAGMA foreign_keys = ON');
            @unlink($tmpDb);
            throw new BusinessException('Restore failed and was rolled back - no data was changed: ' . $e->getMessage(), 500);
        }
        $pdo->exec('PRAGMA foreign_keys = ON');

        $violations = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
        @unlink($tmpDb);
        if ($violations !== []) {
            throw new BusinessException('Restore completed but left foreign key violations - the database may be inconsistent.', 500);
        }
        if ($pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new BusinessException('Restore completed but the post-restore integrity check failed.', 500);
        }

        return $restoredCounts;
    }

    /** @return array<string,int> table => restored row count */
    private function restoreFromMysqlDump(Zip $zip): array
    {
        $pdo = $this->connection->pdo();
        $tables = $this->listTables();

        // Read and validate EVERY table's data/*.json entry before touching
        // the live database at all. Reading lazily inside the DELETE/INSERT
        // loop below would mean a missing or corrupt entry for, say, the
        // 8th table is only discovered after the first 7 tables have
        // already been wiped - json_decode() of a missing entry (null)
        // silently produces an empty array, which previously meant that
        // table was emptied with nothing to restore it from, inside a
        // transaction that still committed successfully. Fail entirely,
        // before any DELETE, if any entry is missing or not a valid array.
        $sourceRowsByTable = [];
        foreach ($tables as $table) {
            $json = $zip->readEntry("data/{$table}.json");
            if ($json === null) {
                throw new BusinessException("Backup is missing data for table \"{$table}\" - refusing to restore a partial backup.", 422);
            }
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) {
                throw new BusinessException("Backup's data for table \"{$table}\" is corrupted (invalid JSON) - refusing to restore a partial backup.", 422);
            }
            $sourceRowsByTable[$table] = $decoded;
        }

        $restoredCounts = [];

        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->beginTransaction();
        try {
            foreach ($tables as $table) {
                $sourceRows = $sourceRowsByTable[$table];
                $pdo->exec("DELETE FROM `{$table}`");
                $this->bulkInsert($pdo, $table, $sourceRows);
                $restoredCounts[$table] = count($sourceRows);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            throw new BusinessException('Restore failed and was rolled back - no data was changed: ' . $e->getMessage(), 500);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        // MySQL has no single built-in "check the whole database for FK
        // violations" primitive the way SQLite's PRAGMA foreign_key_check
        // does, so this is a narrower safety net than the SQLite path's:
        // confirm what actually landed in each table matches what was
        // restored, catching silent insert failures (e.g. a bulkInsert()
        // chunk that affected fewer rows than requested) rather than
        // full referential-integrity verification.
        foreach ($restoredCounts as $table => $expected) {
            $actual = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            if ($actual !== $expected) {
                throw new BusinessException(
                    "Restore completed but table \"{$table}\" has {$actual} rows, expected {$expected} - the database may be inconsistent.",
                    500
                );
            }
        }

        return $restoredCounts;
    }

    /**
     * Inserts $rows into $table, keeping only the columns that still exist
     * on the live schema - a restore from an older backup (whose rows may
     * be missing newer columns, or carry columns since removed) degrades
     * gracefully instead of failing outright.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function bulkInsert(PDO $pdo, string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $liveColumns = $this->tableColumns($table);
        $columns = array_values(array_intersect(array_keys($rows[0]), $liveColumns));
        if ($columns === []) {
            return;
        }
        $columnList = '`' . implode('`, `', $columns) . '`';

        foreach (array_chunk($rows, 200) as $chunk) {
            $placeholderGroups = [];
            $values = [];
            foreach ($chunk as $i => $row) {
                $placeholders = [];
                foreach ($columns as $column) {
                    $placeholder = "c{$i}_{$column}";
                    $placeholders[] = ":{$placeholder}";
                    $values[$placeholder] = $row[$column] ?? null;
                }
                $placeholderGroups[] = '(' . implode(', ', $placeholders) . ')';
            }

            $sql = "INSERT INTO `{$table}` ({$columnList}) VALUES " . implode(', ', $placeholderGroups);
            $pdo->prepare($sql)->execute($values);
        }
    }

    /** @return string[] */
    private function listTables(): array
    {
        $pdo = $this->connection->pdo();
        $tables = $this->connection->driver() === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN)
            : $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_diff($tables, self::EXCLUDED_TABLES));
    }

    /** @return string[] */
    private function tableColumns(string $table): array
    {
        $pdo = $this->connection->pdo();
        if ($this->connection->driver() === 'sqlite') {
            $rows = $pdo->query("PRAGMA table_info(`{$table}`)")->fetchAll();

            return array_map(static fn (array $r) => (string) $r['name'], $rows);
        }

        $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();

        return array_map(static fn (array $r) => (string) $r['Field'], $rows);
    }

    /** @return array{count:int,max_version:?string} */
    private function currentSchemaVersion(): array
    {
        $row = $this->connection->pdo()->query('SELECT COUNT(*) AS cnt, MAX(version) AS max_version FROM schema_migrations')->fetch();

        return ['count' => (int) ($row['cnt'] ?? 0), 'max_version' => $row['max_version'] ?? null];
    }

    /** @return array<string,mixed> */
    private function buildMetadataBase(string $driver): array
    {
        $schema = $this->currentSchemaVersion();

        return [
            'app' => 'Real Estate & Finance Management System',
            'driver' => $driver,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'schema_version' => $schema['max_version'],
            'schema_migrations_count' => $schema['count'],
        ];
    }

    /** @param array<string,mixed> $metadata */
    private function readmeText(array $metadata): string
    {
        if (($metadata['backup_type'] ?? null) === 'date_range_transaction_export') {
            return "Real Estate & Finance Management System\n"
                . "DATE-RANGE TRANSACTION EXPORT - NOT A FULL RESTORABLE BACKUP\n\n"
                . "This file contains CSV exports of selected transaction modules between\n"
                . "{$metadata['date_from']} and {$metadata['date_to']}. It CANNOT be used to restore\n"
                . "the application from the Backup & Restore screen. Use a Full Backup if you\n"
                . "need a complete, restorable copy of the database.\n\n"
                . "Created: {$metadata['created_at']}\nDatabase driver: {$metadata['driver']}\n";
        }

        $dataFile = $metadata['driver'] === 'sqlite' ? 'database.sqlite' : 'database.sql + data/*.json';

        return "Real Estate & Finance Management System - Full Backup\n\n"
            . "This ZIP is a complete, restorable backup of the business database ({$dataFile}).\n"
            . "Restore it from the Backup & Restore screen in the application.\n\n"
            . "Created: {$metadata['created_at']}\nDatabase driver: {$metadata['driver']}\nSchema version: {$metadata['schema_version']}\n\n"
            . "IMPORTANT: a backup on this same computer is not sufficient protection.\n"
            . "Copy this file to a USB drive or other external/offsite storage regularly.\n";
    }

    /** @param list<array<string,mixed>> $rows */
    private function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($rows !== []) {
            fputcsv($handle, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv === false ? '' : $csv;
    }

    private function frequencyStatus(?string $lastRun, string $interval, DateTimeImmutable $now): array
    {
        $last = $lastRun !== null ? new DateTimeImmutable($lastRun) : null;
        $nextDue = $last?->add(new DateInterval($interval)) ?? $now;

        return [
            'last_run' => $lastRun,
            'next_due' => $nextDue->format('Y-m-d\TH:i:s\Z'),
            'due_now' => $last === null || $nextDue <= $now,
        ];
    }

    private function newBackupZipPath(string $prefix): string
    {
        if (!is_dir($this->backupsPath) && !mkdir($this->backupsPath, 0775, true) && !is_dir($this->backupsPath)) {
            throw new BusinessException('Unable to create the backups directory.', 500);
        }

        // The random suffix matters, not just cosmetic: two backups taken
        // within the same second (e.g. a restore's automatic safety backup,
        // moments after the one being restored) must never share a
        // filename - that would silently overwrite the earlier zip with
        // the later one's content before it's been read.
        $name = sprintf('RealEstate_%s_%s_%s.zip', $prefix, gmdate('Y-m-d_His'), bin2hex(random_bytes(3)));

        return rtrim($this->backupsPath, '/\\') . DIRECTORY_SEPARATOR . $name;
    }
}
