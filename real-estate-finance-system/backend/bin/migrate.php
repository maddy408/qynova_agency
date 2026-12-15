#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;

$config = require __DIR__ . '/../config/config.php';
$connection = ConnectionFactory::fromConfig($config);
$runner = new MigrationRunner($connection, __DIR__ . '/../migrations');

echo "Mode: {$config['mode']}\n";
echo "Driver: {$connection->driver()}\n";

$applied = $runner->run();

if ($applied === []) {
    echo "No pending migrations.\n";
    exit(0);
}

foreach ($applied as $version) {
    echo "Applied: {$version}\n";
}
