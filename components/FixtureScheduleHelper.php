<?php

declare(strict_types=1);

namespace app\components;

final class FixtureScheduleHelper
{
    public const TIMEZONE = 'Europe/Rome';
    public const SENIOR_KICKOFF_HOUR = 15;
    public const YOUTH_KICKOFF_HOUR = 14;

    public static function atItalianHour(int $timestamp, int $hour): int
    {
        $hour = max(0, min(23, $hour));

        return self::inItaly($timestamp)
            ->setTime($hour, 0, 0)
            ->getTimestamp();
    }

    public static function normalizeKickoff(int $timestamp, bool $isYouth): int
    {
        return self::atItalianHour(
            $timestamp,
            $isYouth ? self::YOUTH_KICKOFF_HOUR : self::SENIOR_KICKOFF_HOUR
        );
    }

    public static function normalizeForCompetitionType(int $timestamp, string $competitionType): int
    {
        return self::normalizeKickoff($timestamp, $competitionType === 'youth');
    }

    public static function addItalianDaysAtHour(int $timestamp, int $days, int $hour): int
    {
        return self::inItaly($timestamp)
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')
            ->setTime(max(0, min(23, $hour)), 0, 0)
            ->getTimestamp();
    }

    public static function addItalianDays(int $timestamp, int $days): int
    {
        return self::inItaly($timestamp)
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')
            ->getTimestamp();
    }

    public static function nextItalianWeekdayAtHour(
        int $fromTimestamp,
        int $weekday,
        int $hour,
        int $minimumLeadSeconds = 0
    ): int {
        $weekday = max(1, min(7, $weekday));
        $local = self::inItaly($fromTimestamp);
        $days = ($weekday - (int) $local->format('N') + 7) % 7;
        $candidate = $local
            ->setTime(max(0, min(23, $hour)), 0, 0)
            ->modify('+' . $days . ' days');

        if ($candidate->getTimestamp() <= $fromTimestamp + max(0, $minimumLeadSeconds)) {
            $candidate = $candidate->modify('+7 days');
        }

        return $candidate->getTimestamp();
    }

    /** @return array{0:int,1:int} */
    public static function italianDayBounds(int $timestamp): array
    {
        $start = self::inItaly($timestamp)->setTime(0, 0, 0);
        $end = $start->modify('+1 day')->modify('-1 second');

        return [$start->getTimestamp(), $end->getTimestamp()];
    }

    /** @return array{0:int,1:int} */
    public static function italianWeekBounds(int $timestamp): array
    {
        $local = self::inItaly($timestamp)->setTime(0, 0, 0);
        $start = $local->modify('-' . ((int) $local->format('N') - 1) . ' days');
        $end = $start->modify('+7 days')->modify('-1 second');

        return [$start->getTimestamp(), $end->getTimestamp()];
    }

    public static function italianDayOfWeek(int $timestamp): int
    {
        return (int) self::inItaly($timestamp)->format('N');
    }

    private static function inItaly(int $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone(self::TIMEZONE));
    }
}
