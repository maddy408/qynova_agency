#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use LicenseServer\Database\MigrationRunner;
use LicenseServer\Database\MySQLConnection;

$config = require __DIR__ . '/../config/config.php';

$connection = new MySQLConnection(
    $config['mysql']['host'],
    $config['mysql']['port'],
    $config['mysql']['database'],
    $config['mysql']['username'],
    $config['mysql']['password'],
    $config['mysql']['charset'],
);

$runner = new MigrationRunner($connection, __DIR__ . '/../migrations');

echo "Database: {$config['mysql']['database']}\n";

$applied = $runner->run();

if ($applied === []) {
    echo "No pending migrations.\n";
    exit(0);
}

foreach ($applied as $version) {
    echo "Applied: {$version}\n";
}
