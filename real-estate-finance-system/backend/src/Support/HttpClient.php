<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The one outbound network call this whole offline-first app makes:
 * talking to the License Server. Kept to a single small curl wrapper
 * rather than a Composer HTTP client, since this is the only place it's
 * needed.
 */
final class HttpClient
{
    /**
     * @param array<string,mixed> $payload
     * @return array{status: int, body: array<string,mixed>|null, error: string|null}
     */
    public static function postJson(string $url, array $payload, int $timeoutSeconds = 8): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
        ]);

        $responseBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return ['status' => 0, 'body' => null, 'error' => $error];
        }

        $decoded = json_decode((string) $responseBody, true);

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null, 'error' => null];
    }
}
