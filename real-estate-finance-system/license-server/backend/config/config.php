<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use LicenseServer\Support\EnvLoader;

EnvLoader::load(dirname(__DIR__) . '/.env');

return [
    'mysql' => [
        'host' => EnvLoader::get('MYSQL_HOST', '127.0.0.1'),
        'port' => (int) EnvLoader::get('MYSQL_PORT', 3306),
        'database' => EnvLoader::get('MYSQL_DATABASE', 'realestate_license_server'),
        'username' => EnvLoader::get('MYSQL_USERNAME', 'root'),
        'password' => EnvLoader::get('MYSQL_PASSWORD', ''),
        'charset' => EnvLoader::get('MYSQL_CHARSET', 'utf8mb4'),
    ],
];
