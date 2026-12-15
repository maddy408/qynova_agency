#!/usr/bin/env php
<?php

declare(strict_types=1);

// Prints the host `php -S` should bind to: "0.0.0.0" when LAN access is
// enabled, "127.0.0.1" otherwise (the default). Run by start.bat BEFORE
// the server starts, so it must read the setting directly rather than
// over HTTP - there is no server yet to ask.

require __DIR__ . '/../vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Repositories\SystemSettingRepository;
use App\Services\NetworkSettingsService;

$config = require __DIR__ . '/../config/config.php';
$connection = ConnectionFactory::fromConfig($config);
$service = new NetworkSettingsService(new SystemSettingRepository($connection));

echo $service->isLanAccessEnabled() ? '0.0.0.0' : '127.0.0.1';
