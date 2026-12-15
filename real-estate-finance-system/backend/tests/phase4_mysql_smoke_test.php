#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs the same relationship/constraint assertions as phase3_smoke_test.php
 * (SQLite) against a live MySQL/MariaDB server, proving the migrations and
 * business data behave identically on both drivers.
 *
 * Connection is read from env vars so this can point at any MySQL server:
 *   MYSQL_HOST, MYSQL_PORT, MYSQL_USERNAME, MYSQL_PASSWORD
 * A throwaway database is created, used, and dropped - nothing persists.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';
require __DIR__ . '/support/schema_relationship_suite.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('MYSQL_PORT') ?: 3306);
$username = getenv('MYSQL_USERNAME') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: '';
$database = 'rfms_phase4_smoke_' . bin2hex(random_bytes(4));

$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $username, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = ConnectionFactory::fromConfig([
        'mode' => 'online',
        'sqlite' => [],
        'mysql' => [
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
        ],
    ]);
    $pdo = $connection->pdo();

    assertTrue($connection->driver() === 'mysql', 'ConnectionFactory builds a MySQL connection for mode=online');

    $runner = new MigrationRunner($connection, __DIR__ . '/../migrations');
    $applied = $runner->run();
    assertTrue(in_array('0028_seed_default_roles_and_permissions', $applied, true), 'All 28 migrations apply cleanly on live MySQL/MariaDB');
    assertTrue($runner->run() === [], 'Second run against MySQL is idempotent (nothing re-applied)');

    runSchemaRelationshipTests($pdo);

    unset($pdo, $connection);

    echo "\nAll Phase 4 (MySQL/MariaDB) smoke tests passed.\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$database}`");
}
