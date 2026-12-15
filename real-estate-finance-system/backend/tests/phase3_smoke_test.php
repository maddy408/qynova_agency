#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';
require __DIR__ . '/support/schema_relationship_suite.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;

$dbPath = sys_get_temp_dir() . '/rfms_phase3_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
$pdo = $connection->pdo();

assertTrue($connection->driver() === 'sqlite', 'ConnectionFactory builds a SQLite connection for mode=offline');
$fkMode = $pdo->query('PRAGMA foreign_keys')->fetchColumn();
assertTrue((int) $fkMode === 1, 'PRAGMA foreign_keys is ON');

$runner = new MigrationRunner($connection, __DIR__ . '/../migrations');
$applied = $runner->run();
assertTrue(in_array('0001_create_system_settings_table', $applied, true), 'First run applies migration 0001');
assertTrue($runner->run() === [], 'Second run is idempotent (nothing re-applied)');

runSchemaRelationshipTests($pdo);

unset($pdo, $connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');

echo "\nAll Phase 3 (SQLite) smoke tests passed.\n";
