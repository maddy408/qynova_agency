<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A stable device identity (Part 8) - generated once and persisted in
 * protected local app data, NOT derived from a MAC address and NOT stored
 * in browser localStorage. Losing this file means the License Server will
 * treat the next activation attempt as a new device (consuming another
 * slot), which is the same real-world consequence as replacing a PC.
 */
final class DeviceId
{
    public static function defaultPath(): string
    {
        $localAppData = getenv('LOCALAPPDATA') ?: (getenv('HOME') . '/.local/share');

        return rtrim($localAppData, '/\\') . '/RealEstateFinance/config/device_id';
    }

    public static function get(?string $path = null): string
    {
        $path ??= self::defaultPath();

        if (is_file($path)) {
            $id = trim(file_get_contents($path));
            if ($id !== '') {
                return $id;
            }
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("Unable to create device id directory: {$directory}");
        }

        $id = Uuid::v4();
        file_put_contents($path, $id);

        return $id;
    }
}
