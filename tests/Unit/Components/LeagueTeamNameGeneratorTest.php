<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CountryContext;
use app\components\LeagueTeamNameGenerator;
use app\components\WorldData;

/**
 * SIP-0173 #5 — generated leagues must use a team-name pool matching the
 * league's country, with a country-neutral (non-Italian) fallback.
 */
final class LeagueTeamNameGeneratorTest extends \Codeception\Test\Unit
{
    public function testEveryCountryHasAPoolOfAtLeastSixty(): void
    {
        foreach (array_keys(CountryContext::catalog()) as $country) {
            $pool = WorldData::TEAM_NAME_POOLS[$country] ?? null;
            self::assertIsArray($pool, "Missing TEAM_NAME_POOLS entry for $country");
            self::assertGreaterThanOrEqual(60, count($pool), "Pool for $country has fewer than 60 names");
        }
    }

    public function testGenerateReturnsRequestedCount(): void
    {
        foreach (array_keys(CountryContext::catalog()) as $country) {
            $names = LeagueTeamNameGenerator::generate($country, 16);
            self::assertCount(16, $names, "generate() for $country did not return 16 names");
        }
    }

    public function testGenerateReturnsUniqueNames(): void
    {
        $names = LeagueTeamNameGenerator::generate('GB', 16);
        self::assertCount(16, array_unique($names));
    }

    public function testGenerateExcludesAlreadyUsedNames(): void
    {
        $alreadyUsed = array_slice(WorldData::TEAM_NAMES_EN, 0, 55);

        $names = LeagueTeamNameGenerator::generate('GB', 5, $alreadyUsed);

        foreach ($names as $name) {
            self::assertNotContains($name, $alreadyUsed);
        }
    }

    public function testEnglishLeagueDoesNotGenerateItalianNames(): void
    {
        $names = LeagueTeamNameGenerator::generate('GB', 16);

        foreach ($names as $name) {
            self::assertNotContains($name, WorldData::TEAM_NAMES, "GB pool leaked Italian name '$name'");
        }
    }

    public function testFallbackWhenPoolExhaustedIsCountryNeutral(): void
    {
        // Exclude the entire GB pool so every name must come from the fallback.
        $names = LeagueTeamNameGenerator::generate('GB', 3, WorldData::TEAM_NAMES_EN);

        self::assertCount(3, $names);
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^FC .+ \d{3}$/', $name);
            self::assertNotContains($name, WorldData::TEAM_NAMES, "Fallback for GB produced an Italian name '$name'");
        }
    }

    public function testUnknownCountryFallsBackToDefaultPool(): void
    {
        $names = LeagueTeamNameGenerator::generate('XX', 5);

        foreach ($names as $name) {
            self::assertContains($name, WorldData::TEAM_NAME_POOLS[CountryContext::DEFAULT_COUNTRY]);
        }
    }
}
