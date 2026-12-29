<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0209 #6: single source of truth for money formatting across the UI.
 * Canonical format (same as the sponsor page): "€1.234.567" — euro sign prefix,
 * no decimals, dot as thousands separator.
 *
 * Issue #88: plain numbers follow the same Italian convention as the money
 * amounts: dot for thousands ("9.500"), comma for decimals ("57,5").
 */
final class FormatHelper
{
    public static function eur(int|float $amount): string
    {
        return '€' . number_format((float) $amount, 0, ',', '.');
    }

    /** Whole number with a dot as thousands separator: 10009 → "10.009". */
    public static function int(int|float $value): string
    {
        return number_format((float) $value, 0, ',', '.');
    }

    /** Number with a comma as decimal separator: 57.5 → "57,5". */
    public static function dec(int|float $value, int $decimals = 1): string
    {
        return number_format((float) $value, max(0, $decimals), ',', '.');
    }
}
