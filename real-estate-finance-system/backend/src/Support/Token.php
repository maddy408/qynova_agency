<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Minimal signed session token - a deliberately small stand-in for JWT so
 * this project doesn't need a Composer dependency (or network access to
 * fetch one) just to sign a handful of claims. Format:
 *
 *   base64url(json claims) . '.' . hmac_sha256(that, secret)
 *
 * This is the SAME mechanism for offline and online mode (Part 6 allows
 * either session or JWT-based auth; this satisfies both without branching
 * business logic on mode).
 */
final class Token
{
    public static function issue(array $claims, int $ttlSeconds, string $secret): string
    {
        $payload = $claims + [
            'iat' => time(),
            'exp' => time() + $ttlSeconds,
        ];

        $encoded = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $encoded, $secret);

        return $encoded . '.' . $signature;
    }

    /** @return array<string,mixed>|null null if missing, malformed, tampered, or expired */
    public static function verify(string $token, string $secret): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;
        $expected = hash_hmac('sha256', $encoded, $secret);

        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $json = self::base64UrlDecode($encoded);
        $claims = json_decode($json, true);

        if (!is_array($claims) || !isset($claims['exp']) || !is_int($claims['exp'])) {
            return null;
        }

        if ($claims['exp'] < time()) {
            return null;
        }

        return $claims;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
