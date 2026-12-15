<?php

declare(strict_types=1);

namespace App\Support;

/**
 * All money in this application is stored and calculated as integer minor
 * units (e.g. paise, 1/100 rupee) to avoid floating-point drift in principal,
 * profit, collections, discounts, and balances. Floats must never touch a
 * financial column — convert at the boundary (user input / display) only.
 */
final class Money
{
    private const MINOR_UNITS_PER_MAJOR = 100;

    public static function toMinorUnits(string|int|float $amount): int
    {
        if (is_int($amount)) {
            return $amount * self::MINOR_UNITS_PER_MAJOR;
        }

        $normalized = is_float($amount)
            ? number_format($amount, 2, '.', '')
            : trim($amount);

        if ($normalized === '' || !preg_match('/^-?\d+(\.\d{1,2})?$/', $normalized)) {
            throw new \InvalidArgumentException("Invalid money amount: \"{$normalized}\"");
        }

        $sign = str_starts_with($normalized, '-') ? -1 : 1;
        $normalized = ltrim($normalized, '-');

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '0');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0', STR_PAD_RIGHT);

        return $sign * ((int) $whole * self::MINOR_UNITS_PER_MAJOR + (int) $fraction);
    }

    public static function toDecimalString(int $minorUnits): string
    {
        $sign = $minorUnits < 0 ? '-' : '';
        $abs = abs($minorUnits);
        $whole = intdiv($abs, self::MINOR_UNITS_PER_MAJOR);
        $fraction = $abs % self::MINOR_UNITS_PER_MAJOR;

        return sprintf('%s%d.%02d', $sign, $whole, $fraction);
    }

    public static function add(int ...$amounts): int
    {
        return array_sum($amounts);
    }

    public static function subtract(int $minuend, int $subtrahend): int
    {
        return $minuend - $subtrahend;
    }

    /**
     * Converts the given keys of a DB row from integer minor units to
     * decimal strings, for the API boundary - repositories/services work
     * in minor units internally, but the frontend should never see or
     * parse raw integer minor units.
     *
     * @param array<string,mixed> $row
     * @param string[] $moneyKeys
     * @return array<string,mixed>
     */
    public static function formatRow(array $row, array $moneyKeys): array
    {
        foreach ($moneyKeys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = self::toDecimalString((int) $row[$key]);
            }
        }

        return $row;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param string[] $moneyKeys
     * @return list<array<string,mixed>>
     */
    public static function formatRows(array $rows, array $moneyKeys): array
    {
        return array_map(static fn (array $row): array => self::formatRow($row, $moneyKeys), $rows);
    }
}
