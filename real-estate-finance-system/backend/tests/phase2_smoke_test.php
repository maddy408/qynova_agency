#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Support\Money;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$dbPath = sys_get_temp_dir() . '/rfms_phase2_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);

assertTrue($connection->driver() === 'sqlite', 'ConnectionFactory builds a SQLite connection for mode=offline');

$pdo = $connection->pdo();
$fkMode = $pdo->query('PRAGMA foreign_keys')->fetchColumn();
assertTrue((int) $fkMode === 1, 'PRAGMA foreign_keys is ON');

$runner = new MigrationRunner($connection, __DIR__ . '/../migrations');
$applied = $runner->run();
assertTrue(in_array('0001_create_system_settings_table', $applied, true), 'First run applies migration 0001');

$appliedAgain = $runner->run();
assertTrue($appliedAgain === [], 'Second run is idempotent (nothing re-applied)');

$versions = $runner->appliedVersions();
assertTrue(in_array('0001_create_system_settings_table', $versions, true), 'schema_migrations records the applied version');

$pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, :t)')
    ->execute(['k' => 'app.schema_version', 'v' => '1', 't' => gmdate('Y-m-d H:i:s')]);

$value = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
$value->execute(['k' => 'app.schema_version']);
assertTrue($value->fetchColumn() === '1', 'Insert/read round-trip on system_settings works');

// --- Money (integer minor units) ---
assertTrue(Money::toMinorUnits('123.45') === 12345, 'Money::toMinorUnits parses a decimal string');
assertTrue(Money::toMinorUnits('100') === 10000, 'Money::toMinorUnits parses a whole-number string');
assertTrue(Money::toMinorUnits('-50.5') === -5050, 'Money::toMinorUnits handles negative amounts');
assertTrue(Money::toDecimalString(12345) === '123.45', 'Money::toDecimalString formats back to a decimal string');
assertTrue(Money::toDecimalString(-5050) === '-50.50', 'Money::toDecimalString handles negative amounts');
assertTrue(Money::add(10000, 2345) === 12345, 'Money::add sums minor units exactly (no float drift)');
assertTrue(Money::subtract(12345, 345) === 12000, 'Money::subtract works on minor units');

try {
    Money::toMinorUnits('12.345');
    assertTrue(false, 'Money::toMinorUnits rejects more than 2 decimal places');
} catch (InvalidArgumentException) {
    assertTrue(true, 'Money::toMinorUnits rejects more than 2 decimal places');
}

unset($value, $pdo, $connection);
gc_collect_cycles();

// Windows can briefly hold the file handle after the PDO object is freed
// (WAL checkpoint on close); this is test cleanup only, not a product
// concern, so failing to delete the temp file is not fatal.
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');

echo "\nAll Phase 2 smoke tests passed.\n";
