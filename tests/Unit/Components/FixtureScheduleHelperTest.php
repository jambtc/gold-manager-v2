<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FixtureScheduleHelper;
use Codeception\Test\Unit;

final class FixtureScheduleHelperTest extends Unit
{
    public function testSeniorKickoffIsThreePmInItalyDuringSummer(): void
    {
        $source = strtotime('2026-07-15 15:00:00 UTC');
        $result = FixtureScheduleHelper::normalizeKickoff($source, false);

        $this->assertSame('2026-07-15 15:00:00 +02:00', $this->italianDate($result));
    }

    public function testSeniorKickoffIsThreePmInItalyDuringWinter(): void
    {
        $source = strtotime('2026-12-15 15:00:00 UTC');
        $result = FixtureScheduleHelper::normalizeKickoff($source, false);

        $this->assertSame('2026-12-15 15:00:00 +01:00', $this->italianDate($result));
    }

    public function testYouthKickoffIsOneHourEarlier(): void
    {
        $source = strtotime('2026-07-15 15:00:00 UTC');
        $result = FixtureScheduleHelper::normalizeKickoff($source, true);

        $this->assertSame('2026-07-15 14:00:00 +02:00', $this->italianDate($result));
    }

    public function testAddingItalianDaysPreservesHourAcrossDstChange(): void
    {
        $source = (new \DateTimeImmutable('2026-10-24 15:00:00', new \DateTimeZone('Europe/Rome')))
            ->getTimestamp();
        $result = FixtureScheduleHelper::addItalianDaysAtHour($source, 1, 15);

        $this->assertSame('2026-10-25 15:00:00 +01:00', $this->italianDate($result));
    }

    public function testItalianDayBoundsFollowDstDayLength(): void
    {
        $source = (new \DateTimeImmutable('2026-10-25 12:00:00', new \DateTimeZone('Europe/Rome')))
            ->getTimestamp();
        [$start, $end] = FixtureScheduleHelper::italianDayBounds($source);

        $this->assertSame(90000, $end - $start + 1);
    }

    public function testNextWeekdayUsesItalianCalendarAndKickoffHour(): void
    {
        $source = strtotime('2026-07-13 10:00:00 UTC'); // Monday, 12:00 in Rome
        $result = FixtureScheduleHelper::nextItalianWeekdayAtHour($source, 4, 15, 3600);

        $this->assertSame('2026-07-16 15:00:00 +02:00', $this->italianDate($result));
    }

    private function italianDate(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Europe/Rome'))
            ->format('Y-m-d H:i:s P');
    }
}
