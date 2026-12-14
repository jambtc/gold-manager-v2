<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\UserTimezoneService;

/**
 * SIP-0173 #4 — per-user timezone preference: list/validate/resolve.
 */
final class UserTimezoneServiceTest extends \Codeception\Test\Unit
{
    public function testDefaultTimezoneIsEuropeRome(): void
    {
        $this->assertSame('Europe/Rome', UserTimezoneService::DEFAULT_TIMEZONE);
    }

    public function testAvailableTimezonesIncludesCommonZones(): void
    {
        $zones = UserTimezoneService::availableTimezones();

        $this->assertContains('Europe/Rome', $zones);
        $this->assertContains('Europe/London', $zones);
        $this->assertContains('UTC', $zones);
    }

    public function testIsValidAcceptsKnownTimezone(): void
    {
        $this->assertTrue(UserTimezoneService::isValid('Europe/Rome'));
        $this->assertTrue(UserTimezoneService::isValid('UTC'));
    }

    public function testIsValidRejectsUnknownTimezone(): void
    {
        $this->assertFalse(UserTimezoneService::isValid('Not/AZone'));
        $this->assertFalse(UserTimezoneService::isValid(''));
    }

    public function testResolveReturnsValidTimezoneUnchanged(): void
    {
        $this->assertSame('Europe/London', UserTimezoneService::resolve('Europe/London'));
    }

    public function testResolveFallsBackToDefaultForInvalidOrNull(): void
    {
        $this->assertSame('Europe/Rome', UserTimezoneService::resolve(null));
        $this->assertSame('Europe/Rome', UserTimezoneService::resolve('Not/AZone'));
    }

    public function testGroupedTimezonesGroupsByRegionPrefix(): void
    {
        $groups = UserTimezoneService::groupedTimezones();

        $this->assertArrayHasKey('Europe', $groups);
        $this->assertContains('Europe/Rome', $groups['Europe']);

        $this->assertArrayHasKey('UTC', $groups);
        $this->assertContains('UTC', $groups['UTC']);
    }
}
