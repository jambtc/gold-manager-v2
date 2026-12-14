<?php

declare(strict_types=1);

namespace app\components;

/**
 * SIP-0173 #5: picks team names matching a league's country/locale.
 */
final class LeagueTeamNameGenerator
{
    /**
     * Returns up to $count unique names for $countryCode, excluding $exclude
     * (e.g. names already used by other teams in the database).
     *
     * If the country's pool can't cover $count, the remainder is filled with
     * country-neutral "FC {Lastname} {n}" names built from that country's
     * fallback nationality (never hardcoded to Italian).
     *
     * @param string[] $exclude
     * @return string[]
     */
    public static function generate(string $countryCode, int $count, array $exclude = []): array
    {
        $countryCode = CountryContext::normalize($countryCode);
        $pool = WorldData::TEAM_NAME_POOLS[$countryCode] ?? WorldData::TEAM_NAMES;

        $available = array_values(array_diff($pool, $exclude));
        shuffle($available);

        $names = array_slice($available, 0, $count);

        $remaining = $count - count($names);
        for ($i = 0; $i < $remaining; $i++) {
            $names[] = self::fallbackName($countryCode, array_merge($exclude, $names));
        }

        return $names;
    }

    /**
     * @param string[] $taken
     */
    private static function fallbackName(string $countryCode, array $taken): string
    {
        $nationality = WorldData::TEAM_NAME_FALLBACK_NATIONALITY[$countryCode] ?? 'ITA';

        $attempts = 0;
        do {
            $name = 'FC ' . WorldData::randomLastName($nationality) . ' ' . random_int(100, 999);
            $attempts++;
        } while (in_array($name, $taken, true) && $attempts < 50);

        return $name;
    }
}
