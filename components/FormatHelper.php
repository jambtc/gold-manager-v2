<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0209 #6: single source of truth for money formatting across the UI.
 * Canonical format (same as the sponsor page): "€1.234.567" — euro sign prefix,
 * no decimals, dot as thousands separator.
 */
final class FormatHelper
{
    public static function eur(int|float $amount): string
    {
        return '€' . number_format((float) $amount, 0, ',', '.');
    }
}
