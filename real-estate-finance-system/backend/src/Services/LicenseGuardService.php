<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\LicenseStateRepository;
use App\Support\DeviceId;
use App\Support\LicenseSignature;
use App\Support\QynovaLicenseFile;

/**
 * The offline license policy decision (Part 9). Never makes a network
 * call - everything here is re-derived from the locally cached signed
 * token on every evaluation, not trusted once and remembered as "ok":
 *
 *  1. Verify the signature against the embedded public key (tamper check).
 *  2. Confirm the signed device_id matches this machine (copying the
 *     database file to another computer doesn't copy a valid license).
 *  3. Confirm the signed product_code matches this build.
 *  4. Detect a rolled-back system clock (a forward-only ratchet timestamp;
 *     if "now" is meaningfully earlier than the latest time this install
 *     has ever legitimately observed, the clock was wound back - possibly
 *     to dodge an expiry or revalidation deadline).
 *  5. Check expiry_date, if the license has one.
 *  6. For a "Periodic Online Revalidation" policy license
 *     (revalidation_grace_days is not null), check that an online
 *     check-in (a successful LicenseClientService::activate() call -
 *     reusing the same endpoint doubles as a revalidation ping, see
 *     Phase 8) happened within the grace window.
 *
 * What this deliberately does NOT do: block login, or gate first-time
 * setup. The license key and the application login are separate concerns
 * (Part 6) - this only answers "is the cached license currently valid",
 * for the frontend to act on (e.g. a warning banner, or refusing further
 * use once truly invalid). Remote revocation and device-count changes on
 * a permanently offline computer cannot be enforced any faster than this
 * install's next successful online check-in - that is an inherent limit
 * of offline licensing, not a bug.
 */
final class LicenseGuardService
{
    private const CLOCK_ROLLBACK_TOLERANCE_SECONDS = 3600;
    private const GRACE_PERIOD_WARNING_DAYS = 3;

    public function __construct(
        private readonly LicenseStateRepository $state,
        private readonly string $publicKeyHex,
        private readonly string $expectedProductCode,
        private readonly ?string $deviceIdPath = null,
        private readonly ?string $qynovaPublicKeyHex = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function evaluate(): array
    {
        $state = $this->state->get();

        if ($state === null || ($state['signed_license'] === null && ($state['raw_license_file'] ?? null) === null)) {
            return $this->result(false, 'not_activated', $state, null, null);
        }

        if (($state['raw_license_file'] ?? null) !== null) {
            return $this->evaluateOfflineFile($state);
        }

        $claims = LicenseSignature::verify($state['signed_license'], $this->publicKeyHex);
        if ($claims === null) {
            return $this->result(false, 'signature_invalid', $state, null, null);
        }

        if (($claims['device_id'] ?? null) !== DeviceId::get($this->deviceIdPath)) {
            return $this->result(false, 'device_mismatch', $state, $claims, null);
        }

        if (($claims['product_code'] ?? null) !== $this->expectedProductCode) {
            return $this->result(false, 'product_mismatch', $state, $claims, null);
        }

        $now = time();
        $ratchetAt = $state['clock_ratchet_at'] !== null ? strtotime($state['clock_ratchet_at']) : null;
        $clockRolledBack = $ratchetAt !== false && $ratchetAt !== null && $now < ($ratchetAt - self::CLOCK_ROLLBACK_TOLERANCE_SECONDS);

        $newRatchet = $ratchetAt !== false && $ratchetAt !== null ? max($ratchetAt, $now) : $now;
        $this->state->upsert(['clock_ratchet_at' => gmdate('Y-m-d\TH:i:s\Z', $newRatchet)]);

        if ($clockRolledBack) {
            return $this->result(false, 'clock_rollback_detected', $state, $claims, null);
        }

        if ($claims['expiry_date'] !== null && $claims['expiry_date'] < gmdate('Y-m-d', $now)) {
            return $this->result(false, 'expired', $state, $claims, null);
        }

        $graceDays = $claims['revalidation_grace_days'] ?? null;
        $daysUntilRevalidation = null;

        if ($graceDays !== null) {
            $lastOnlineCheck = $state['last_online_check_at'] ?? $state['last_activated_at'] ?? null;
            $lastOnlineCheckTs = $lastOnlineCheck !== null ? strtotime($lastOnlineCheck) : false;

            if ($lastOnlineCheckTs === false || $lastOnlineCheckTs === null) {
                return $this->result(false, 'revalidation_required', $state, $claims, null);
            }

            $deadline = $lastOnlineCheckTs + ($graceDays * 86400);
            $daysUntilRevalidation = (int) floor(($deadline - $now) / 86400);

            if ($now > $deadline) {
                return $this->result(false, 'revalidation_required', $state, $claims, null);
            }
        }

        return $this->result(true, null, $state, $claims, $daysUntilRevalidation);
    }

    /**
     * The offline-file counterpart to the checks above, for a
     * LicenseFileImportService::importLicenseFile() activation. Deliberately
     * simpler than the network-activated path: the Qynova file format has
     * no product_code (one signing authority, shared across apps - see
     * QynovaLicenseFile's docblock) and no periodic-revalidation policy
     * (every license it issues is either "lifetime" or has a fixed
     * expiry_date, nothing in between), so there is nothing to check there.
     * Device authorization and expiry ARE re-verified from scratch every
     * time, same "never trust a cached verdict" policy as the network path.
     *
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function evaluateOfflineFile(array $state): array
    {
        if ($this->qynovaPublicKeyHex === null) {
            return $this->result(false, 'signature_invalid', $state, null, null);
        }

        $payload = QynovaLicenseFile::verify($state['raw_license_file'], $this->qynovaPublicKeyHex);
        if ($payload === null) {
            return $this->result(false, 'signature_invalid', $state, null, null);
        }

        if (($payload['status'] ?? null) !== 'active') {
            return $this->result(false, 'revoked', $state, $payload, null);
        }

        $deviceId = DeviceId::get($this->deviceIdPath);
        $authorizedDevices = is_array($payload['authorized_devices'] ?? null) ? $payload['authorized_devices'] : [];
        $thisDeviceAuthorized = false;
        foreach ($authorizedDevices as $device) {
            if (($device['device_id'] ?? null) === $deviceId) {
                $thisDeviceAuthorized = true;
                break;
            }
        }
        if (!$thisDeviceAuthorized) {
            return $this->result(false, 'device_mismatch', $state, $payload, null);
        }

        if (($payload['expiry_date'] ?? null) !== null && $payload['expiry_date'] < gmdate('Y-m-d')) {
            return $this->result(false, 'expired', $state, $payload, null);
        }

        return $this->result(true, null, $state, ['expiry_date' => $payload['expiry_date'] ?? null], null);
    }

    /** @param array<string,mixed>|null $state @param array<string,mixed>|null $claims */
    private function result(bool $valid, ?string $reason, ?array $state, ?array $claims, ?int $daysUntilRevalidation): array
    {
        return [
            'valid' => $valid,
            'reason' => $reason,
            'status' => $state['status'] ?? 'not_activated',
            'policy' => ($claims['revalidation_grace_days'] ?? null) !== null ? 'periodic_revalidation' : 'perpetual_or_subscription',
            'expiry_date' => $claims['expiry_date'] ?? null,
            'days_until_revalidation' => $daysUntilRevalidation,
            'grace_period_ending_soon' => $daysUntilRevalidation !== null && $daysUntilRevalidation <= self::GRACE_PERIOD_WARNING_DAYS,
        ];
    }
}
