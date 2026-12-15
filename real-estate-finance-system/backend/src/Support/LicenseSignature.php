<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Verifies a license payload signed by the License Server's
 * LicenseSigning::sign() (Ed25519 / libsodium). This class only ever holds
 * the PUBLIC key - it has no way to produce a valid signature itself,
 * which is exactly what makes a locally-cached signed license trustworthy
 * even with zero internet access (Part 9).
 */
final class LicenseSignature
{
    /** @return array<string,mixed>|null null if missing, malformed, or tampered */
    public static function verify(string $token, string $publicKeyHex): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signatureEncoded] = $parts;
        $signature = self::base64UrlDecode($signatureEncoded);
        $publicKey = sodium_hex2bin($publicKeyHex);

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $encoded, $publicKey)) {
            return null;
        }

        $claims = json_decode(self::base64UrlDecode($encoded), true);

        return is_array($claims) ? $claims : null;
    }

    private static function base64UrlDecode(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
