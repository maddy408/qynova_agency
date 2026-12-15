<?php

declare(strict_types=1);

namespace LicenseServer\Support;

/**
 * The private Ed25519 signing key never leaves this server (Part 9). It is
 * generated once via bin/generate_signing_keys.php and lives only in
 * data/signing_key.hex (gitignored) - re-running that script after
 * licenses have been issued would make every previously-issued signed
 * license fail verification, so it deliberately refuses to overwrite an
 * existing key.
 */
final class SigningKey
{
    public static function defaultPath(): string
    {
        return dirname(__DIR__, 2) . '/data/signing_key.hex';
    }

    public static function get(?string $path = null): string
    {
        $path ??= self::defaultPath();

        if (!is_file($path)) {
            throw new \RuntimeException(
                "No signing key found at {$path}. Run bin/generate_signing_keys.php once to create one."
            );
        }

        $key = trim(file_get_contents($path));
        if ($key === '') {
            throw new \RuntimeException("Signing key file at {$path} is empty.");
        }

        return $key;
    }
}
