<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Support\EnvLoader;

EnvLoader::load(dirname(__DIR__) . '/.env');

$localAppData = getenv('LOCALAPPDATA') ?: (getenv('HOME') . '/.local/share');
$defaultSqlitePath = rtrim($localAppData, '/\\') . '/RealEstateFinance/data/business.sqlite';
$defaultBackupsPath = rtrim($localAppData, '/\\') . '/RealEstateFinance/backups';
$defaultAttachmentsPath = rtrim($localAppData, '/\\') . '/RealEstateFinance/data/attachments';

return [
    // 'offline' => local SQLite, 'online' => hosted MySQL
    'mode' => EnvLoader::get('APP_MODE', 'offline'),

    'sqlite' => [
        'path' => EnvLoader::get('SQLITE_PATH', $defaultSqlitePath),
        'busy_timeout_ms' => (int) EnvLoader::get('SQLITE_BUSY_TIMEOUT_MS', 5000),
    ],

    'mysql' => [
        'host' => EnvLoader::get('MYSQL_HOST', '127.0.0.1'),
        'port' => (int) EnvLoader::get('MYSQL_PORT', 3306),
        'database' => EnvLoader::get('MYSQL_DATABASE', 'realestate_finance'),
        'username' => EnvLoader::get('MYSQL_USERNAME', 'root'),
        'password' => EnvLoader::get('MYSQL_PASSWORD', ''),
        'charset' => EnvLoader::get('MYSQL_CHARSET', 'utf8mb4'),
    ],

    // Where this install's License Server lives. In production this is the
    // vendor's hosted control plane; for local dev it defaults to the
    // license-server backend started alongside this one.
    'license_server_url' => EnvLoader::get('LICENSE_SERVER_URL', 'http://127.0.0.1:8099/api'),

    // Must match the license_products.code this build's licenses are
    // issued against (seeded by the license-server's own migration 0007).
    'license_product_code' => EnvLoader::get('LICENSE_PRODUCT_CODE', 'realestate-finance'),

    'license_public_key' => require __DIR__ . '/license_public_key.php',

    // The offline file-import activation path's trust root - a separate,
    // independent signing authority from license_public_key above. See
    // LicenseFileImportService's class docblock.
    'qynova_public_key' => require __DIR__ . '/qynova_public_key.php',

    // Part 14: where Backup & Restore writes/reads its .zip files, and
    // where a future attachments feature (Part 11's Attachments table has
    // existed since Phase 3, but no upload UI has been built yet) would
    // store its physical files. Both live outside the repo by default,
    // matching the installer's documented backups/ + attachments/ layout.
    'backups_path' => EnvLoader::get('BACKUPS_PATH', $defaultBackupsPath),
    'attachments_path' => EnvLoader::get('ATTACHMENTS_PATH', $defaultAttachmentsPath),
];
