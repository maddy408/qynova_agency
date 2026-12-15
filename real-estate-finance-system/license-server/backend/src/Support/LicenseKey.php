<?php

declare(strict_types=1);

namespace LicenseServer\Support;

/**
 * Generates license keys like "ABCD-1234-EFGH-5678" (Part 7's example
 * format) and hashes them for storage. The hash is a fast, DETERMINISTIC
 * digest (not bcrypt) - deliberately, because the server must be able to
 * look a license up by the key a customer's app submits during activation
 * (Phase 8). This is not a password: a license key has far more entropy
 * than is practical to brute-force, and the plaintext key is shown to the
 * provider admin exactly once (at generation time) and never persisted.
 */
final class LicenseKey
{
    // Excludes 0/O/1/I/L to avoid transcription mistakes when an admin
    // reads a key aloud or a customer retypes it.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const GROUPS = 4;
    private const GROUP_LENGTH = 4;

    public static function generate(): string
    {
        $groups = [];
        for ($g = 0; $g < self::GROUPS; $g++) {
            $group = '';
            for ($i = 0; $i < self::GROUP_LENGTH; $i++) {
                $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $group;
        }

        return implode('-', $groups);
    }

    public static function hash(string $plaintextKey): string
    {
        return hash('sha256', strtoupper(trim($plaintextKey)));
    }
}
