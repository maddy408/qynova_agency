#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Part 14's "Automatic Backup" (Daily/Weekly/Monthly), run unattended via
 * Windows Task Scheduler rather than depending on a browser being open.
 * Idempotent and safe to run as often as you like - it only ever creates a
 * backup for whichever frequency is actually due (tracked in
 * system_settings, see SystemSettingRepository/BackupService).
 *
 * Register it once per installation, e.g. a daily trigger is enough since
 * this script itself decides whether weekly/monthly are also due that day:
 *
 *   schtasks /Create /SC DAILY /ST 02:00 /TN "RealEstateFinance Backup" /TR ^
 *     "\"C:\Path\To\php.exe\" \"C:\Path\To\backend\bin\run_scheduled_backup.php\""
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Database\ConnectionFactory;
use App\Repositories\BackupHistoryRepository;
use App\Repositories\SystemSettingRepository;
use App\Services\BackupService;

$config = require __DIR__ . '/../config/config.php';
$connection = ConnectionFactory::fromConfig($config);

$backupService = new BackupService(
    $connection,
    new BackupHistoryRepository($connection),
    new SystemSettingRepository($connection),
    $config['backups_path'],
    $config['attachments_path'],
);

$ran = $backupService->runDueAutomaticBackups();

if ($ran === []) {
    echo "No automatic backup due right now.\n";
    exit(0);
}

foreach ($ran as $frequency => $backup) {
    echo "Created {$frequency} automatic backup: {$backup['backup_name']} ({$backup['file_size']} bytes)\n";
}

exit(0);
