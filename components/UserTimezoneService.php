<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0173 #4 — list/validate IANA timezones for the user profile setting
 * and resolve the effective timezone for a given preference.
 */
class UserTimezoneService
{
    public const DEFAULT_TIMEZONE = 'Europe/Rome';

    /** @return string[] all valid IANA timezone identifiers, including 'UTC'. */
    public static function availableTimezones(): array
    {
        return \DateTimeZone::listIdentifiers(\DateTimeZone::ALL);
    }

    /** @return array<string, string[]> timezone identifiers grouped by continent/region for the profile <select>. */
    public static function groupedTimezones(): array
    {
        $groups = [];
        foreach (self::availableTimezones() as $tz) {
            $region = strpos($tz, '/') !== false ? substr($tz, 0, strpos($tz, '/')) : $tz;
            $groups[$region][] = $tz;
        }

        return $groups;
    }

    public static function isValid(string $tz): bool
    {
        return in_array($tz, self::availableTimezones(), true);
    }

    /** Returns $tz if it's a valid IANA identifier, otherwise DEFAULT_TIMEZONE. */
    public static function resolve(?string $tz): string
    {
        return $tz !== null && self::isValid($tz) ? $tz : self::DEFAULT_TIMEZONE;
    }
}
