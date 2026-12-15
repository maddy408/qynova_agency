#!/usr/bin/env php
<?php

declare(strict_types=1);

$pdo = new PDO(
    'mysql:host=' . getenv('MYSQL_HOST') . ';port=' . getenv('MYSQL_PORT') . ';dbname=' . getenv('MYSQL_DATABASE'),
    getenv('MYSQL_USERNAME'),
    getenv('MYSQL_PASSWORD'),
);

fwrite(STDOUT, (string) $pdo->query("SELECT COUNT(*) FROM license_devices WHERE status = 'active'")->fetchColumn());
