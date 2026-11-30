<?php

namespace App\Domain\Payroll\Support;

/**
 * docs/CLAUDE.md §47 "Money and Financial Precision": "Do not use
 * floating-point arithmetic for monetary values... deterministic
 * calculation logic." All Payroll arithmetic goes through this class
 * (bcmath, string-based) rather than native float/int math, and every
 * result is rounded to a fixed scale before being persisted to a
 * `decimal` column — see docs/DECISIONS.md ADR-22.
 */
final class Money
{
    /** Internal working scale, wider than the 2-decimal storage scale to reduce compounding rounding error across a chain of operations. */
    private const WORKING_SCALE = 6;

    /** Storage/display scale, matching every decimal(14,2) column this class feeds. */
    public const STORAGE_SCALE = 2;

    public static function add(string|int|float $a, string|int|float $b): string
    {
        return bcadd(self::norm($a), self::norm($b), self::WORKING_SCALE);
    }

    public static function sub(string|int|float $a, string|int|float $b): string
    {
        return bcsub(self::norm($a), self::norm($b), self::WORKING_SCALE);
    }

    public static function mul(string|int|float $a, string|int|float $b): string
    {
        return bcmul(self::norm($a), self::norm($b), self::WORKING_SCALE);
    }

    public static function div(string|int|float $a, string|int|float $b): string
    {
        if ((float) $b === 0.0) {
            return '0';
        }

        return bcdiv(self::norm($a), self::norm($b), self::WORKING_SCALE);
    }

    /**
     * Rounds to STORAGE_SCALE (2 decimal places) using standard
     * round-half-up, for the final value written to a decimal(14,2)
     * column. bcmath has no native rounding, so this adds a
     * sign-aware half-increment then truncates — a well-known bcmath
     * idiom, never float rounding.
     */
    public static function round(string|int|float $value, int $scale = self::STORAGE_SCALE): string
    {
        $value = self::norm($value);
        $negative = str_starts_with($value, '-');
        $abs = ltrim($value, '-');

        $half = bcdiv('5', bcpow('10', (string) ($scale + 1)), $scale + 1);
        $rounded = bcadd($abs, $half, $scale);

        return $negative && bccomp($rounded, '0', $scale) !== 0 ? '-'.$rounded : $rounded;
    }

    public static function sum(iterable $values): string
    {
        $total = '0';
        foreach ($values as $value) {
            $total = self::add($total, $value);
        }

        return self::round($total);
    }

    public static function compare(string|int|float $a, string|int|float $b): int
    {
        return bccomp(self::norm($a), self::norm($b), self::WORKING_SCALE);
    }

    private static function norm(string|int|float $value): string
    {
        if (is_float($value)) {
            // Only ever reached for literal 0/defaults in this codebase;
            // no monetary value should originate as a PHP float.
            return number_format($value, self::WORKING_SCALE, '.', '');
        }

        $value = (string) $value;

        return $value === '' ? '0' : $value;
    }
}
