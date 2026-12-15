<?php

declare(strict_types=1);

namespace LicenseServer\Support;

/** Same minimal signed-token mechanism as the customer app (see its Token.php) - no shared code, just the same small, dependency-free approach. */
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

    /** @return array<string,mixed>|null */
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
