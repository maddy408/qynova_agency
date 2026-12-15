<?php

declare(strict_types=1);

namespace App\Support;

/**
 * total_land_value = cent x rate_per_cent (Part 11.10/11.11). Cent area is
 * stored as integer 1/100-cent units (same fixed-point strategy as Money)
 * so this multiplication never touches a float; dividing by 100 at the end
 * undoes the area's own scaling, not the money's.
 */
final class LandValue
{
    public static function total(int $centHundredths, int $ratePerCentMinorUnits): int
    {
        return intdiv($centHundredths * $ratePerCentMinorUnits, 100);
    }

    public static function centToHundredths(string $cent): int
    {
        $normalized = trim($cent);
        if ($normalized === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            throw new \InvalidArgumentException("Invalid cent amount: \"{$normalized}\"");
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0', STR_PAD_RIGHT);

        return (int) $whole * 100 + (int) $fraction;
    }

    public static function hundredthsToCentString(int $centHundredths): string
    {
        $whole = intdiv($centHundredths, 100);
        $fraction = $centHundredths % 100;

        return sprintf('%d.%02d', $whole, $fraction);
    }
}
