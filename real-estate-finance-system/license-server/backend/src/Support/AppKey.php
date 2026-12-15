<?php

declare(strict_types=1);

namespace LicenseServer\Support;

/**
 * Secret used to sign provider-admin session tokens. Unlike the customer
 * app's AppKey (which lives under the customer's %LOCALAPPDATA%), this
 * server runs on the vendor's own hosting - the key just lives in this
 * deployment's own data/ directory (gitignored).
 */
final class AppKey
{
    public static function defaultPath(): string
    {
        return dirname(__DIR__, 2) . '/data/app.key';
    }

    public static function get(?string $path = null): string
    {
        $path ??= self::defaultPath();

        if (is_file($path)) {
            $key = trim(file_get_contents($path));
            if ($key !== '') {
                return $key;
            }
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Unable to create app key directory: {$directory}");
        }

        $key = bin2hex(random_bytes(32));
        file_put_contents($path, $key);
        @chmod($path, 0600);

        return $key;
    }
}
