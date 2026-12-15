#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use LicenseServer\Support\LicenseSigning;
use LicenseServer\Support\SigningKey;

$path = SigningKey::defaultPath();

if (is_file($path)) {
    fwrite(STDERR, "A signing key already exists at {$path}.\n");
    fwrite(STDERR, "Re-generating would invalidate every license signed with the old key - refusing.\n");
    fwrite(STDERR, "Delete that file yourself first if you are certain you want a new keypair.\n");
    exit(1);
}

$keypair = LicenseSigning::generateKeypair();

$directory = dirname($path);
if (!is_dir($directory)) {
    mkdir($directory, 0700, true);
}

file_put_contents($path, $keypair['secret']);
@chmod($path, 0600);

echo "Private signing key written to: {$path}\n";
echo "(This file must NEVER be committed, copied to a customer machine, or shared.)\n\n";
echo "Public verification key (embed this in the customer app's committed config):\n\n";
echo "  {$keypair['public']}\n\n";
echo "Copy that value into backend/config/license_public_key.php in the customer app repo.\n";
