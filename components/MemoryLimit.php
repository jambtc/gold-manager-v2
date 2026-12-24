<?php

declare(strict_types=1);

namespace app\components;

/**
 * Raises memory_limit for heavy work, never lowers it. Setting a fixed value
 * would cut a higher limit already in place (unlimited, a 1024M test run).
 */
final class MemoryLimit
{
    public static function raiseTo(string $limit): void
    {
        $current = self::toBytes((string) ini_get('memory_limit'));
        if ($current < 0) {
            return; // unlimited
        }
        if (self::toBytes($limit) > $current) {
            @ini_set('memory_limit', $limit);
        }
    }

    /** Bytes for an ini size such as 512M; -1 means unlimited. */
    public static function toBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
