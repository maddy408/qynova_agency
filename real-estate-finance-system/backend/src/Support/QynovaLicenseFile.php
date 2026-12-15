<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Verifies a .qlf-style offline license file produced by the Qynova
 * license generator (qynova-license-generator/src/crypto.js signPayload()).
 * This is a DIFFERENT wire format from LicenseSignature (the License
 * Server's base64url JWT-like token): here the signed bytes are the exact
 * JSON payload carried verbatim as base64 in payload_b64, never
 * re-serialized, so differences in how PHP vs. Node format JSON can never
 * break verification - see the generator's own crypto.js docblock for why
 * that distinction matters.
 */
final class QynovaLicenseFile
{
    /** @return array<string,mixed>|null null if missing, malformed, or tampered */
    public static function verify(string $fileContents, string $publicKeyHex): ?array
    {
        $file = json_decode($fileContents, true);
        if (!is_array($file) || !isset($file['payload_b64'], $file['signature'])) {
            return null;
        }

        $publicKey = sodium_hex2bin($publicKeyHex);
        $payloadBytes = base64_decode($file['payload_b64'], true);
        $signature = base64_decode($file['signature'], true);

        if ($payloadBytes === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        if (!sodium_crypto_sign_verify_detached($signature, $payloadBytes, $publicKey)) {
            return null;
        }

        $payload = json_decode($payloadBytes, true);

        return is_array($payload) ? $payload : null;
    }
}
