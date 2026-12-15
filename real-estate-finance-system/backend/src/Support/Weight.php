<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Gold loan weight, stored as integer 1/100-gram units - the same
 * fixed-point strategy as Money (minor units) and LandValue (cent
 * hundredths), so weight entry/display never touches a float.
 */
final class Weight
{
    public static function gramsToHundredths(string $grams): int
    {
        $normalized = trim($grams);
        if ($normalized === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            throw new \InvalidArgumentException("Invalid gram amount: \"{$normalized}\"");
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0', STR_PAD_RIGHT);

        return (int) $whole * 100 + (int) $fraction;
    }

    public static function hundredthsToGramsString(int $hundredths): string
    {
        $whole = intdiv($hundredths, 100);
        $fraction = $hundredths % 100;

        return sprintf('%d.%02d', $whole, $fraction);
    }
}
