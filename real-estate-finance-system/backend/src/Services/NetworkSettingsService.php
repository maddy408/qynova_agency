<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\SystemSettingRepository;

/**
 * Part 10 follow-up: "Online Mode" never meant a separate hosted-MySQL
 * deployment (see FinanceService/PHASE1_AUDIT's loan-type round for that
 * architecture decision) - it means reaching this SAME computer's
 * offline SQLite data from another device on the network. `php -S`
 * binds to 127.0.0.1 only by default; this one setting is the opt-in
 * that tells the installer's start.bat to bind 0.0.0.0 instead, so other
 * devices on the LAN can reach it. Defaults to disabled - a fresh
 * install never exposes itself to the network without an explicit,
 * deliberate choice.
 */
final class NetworkSettingsService
{
    private const SETTING_KEY = 'network.lan_access_enabled';

    public function __construct(private readonly SystemSettingRepository $settings)
    {
    }

    public function isLanAccessEnabled(): bool
    {
        return $this->settings->get(self::SETTING_KEY) === 'true';
    }

    public function setLanAccessEnabled(bool $enabled): bool
    {
        $this->settings->set(self::SETTING_KEY, $enabled ? 'true' : 'false');

        return $enabled;
    }
}
