<?php

declare(strict_types=1);

namespace LicenseServer\Support;

/**
 * Signs license payloads with Ed25519 (libsodium). Format:
 *
 *   base64url(json claims) . '.' . base64url(signature)
 *
 * The customer app's App\Support\LicenseSignature verifies these with only
 * the PUBLIC half of the keypair - it has no way to produce a valid
 * signature itself, which is the entire point.
 */
final class LicenseSigning
{
    public static function sign(array $claims, string $secretKeyHex): string
    {
        $encoded = self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = sodium_crypto_sign_detached($encoded, sodium_hex2bin($secretKeyHex));

        return $encoded . '.' . self::base64UrlEncode($signature);
    }

    /** @return array{public: string, secret: string} hex-encoded keypair */
    public static function generateKeypair(): array
    {
        $keypair = sodium_crypto_sign_keypair();

        return [
            'public' => sodium_bin2hex(sodium_crypto_sign_publickey($keypair)),
            'secret' => sodium_bin2hex(sodium_crypto_sign_secretkey($keypair)),
        ];
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
