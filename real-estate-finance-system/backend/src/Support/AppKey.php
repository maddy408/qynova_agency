<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A local secret used to sign session tokens (see Token). Generated once on
 * first use and persisted outside the SQLite database, under the same
 * RealEstateFinance app-data root as the database itself. Losing or
 * rotating this file invalidates every active session - acceptable for a
 * local desktop app, not something that should ever happen in normal use.
 */
final class AppKey
{
    public static function defaultPath(): string
    {
        $localAppData = getenv('LOCALAPPDATA') ?: (getenv('HOME') . '/.local/share');

        return rtrim($localAppData, '/\\') . '/RealEstateFinance/config/app.key';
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
