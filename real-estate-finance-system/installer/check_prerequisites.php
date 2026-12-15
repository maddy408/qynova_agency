<?php

declare(strict_types=1);

/**
 * Part 10 step 5: "Check installation prerequisites." Run by install.bat
 * with whichever php.exe it found (bundled or system) before copying any
 * files, so a missing extension fails fast with a clear message instead
 * of surfacing later as a confusing runtime error deep in the app.
 */
$requiredExtensions = ['pdo', 'pdo_sqlite', 'pdo_mysql', 'zip', 'mbstring', 'sodium', 'json', 'openssl'];
$missing = array_values(array_filter($requiredExtensions, static fn (string $ext): bool => !extension_loaded($ext)));

$ok = true;

if (PHP_VERSION_ID < 80200) {
    echo 'ERROR: PHP 8.2 or newer is required (found ' . PHP_VERSION . ").\n";
    $ok = false;
}

if ($missing !== []) {
    echo 'ERROR: Missing required PHP extensions: ' . implode(', ', $missing) . ".\n";
    $ok = false;
}

if (!$ok) {
    echo "\nInstall/enable the above, or use a PHP build that already has them, then re-run install.bat.\n";
    echo "See README.txt for how to point this installer at a portable PHP runtime.\n";
    exit(1);
}

echo 'PHP ' . PHP_VERSION . " - all required extensions present.\n";
exit(0);
