<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AchievementService;
use app\components\DailyMissionRewardService;
use app\models\DailyObjectiveProgress;

/**
 * SIP-0213 Part A: rewarded daily missions on top of the SIP-0100 objectives.
 */
final class DailyMissionTest extends \Codeception\Test\Unit
{
    private function row(array $rewarded): DailyObjectiveProgress
    {
        $row = new DailyObjectiveProgress();
        $row->user_id = 1;
        $row->date = '2026-07-15';
        $row->objectives = '[]';
        $row->rewarded = json_encode($rewarded);

        return $row;
    }

    // ── Rotation ──────────────────────────────────────────────────────────────

    public function testRotatingCodeIsStableForTheSameUserAndDay(): void
    {
        $a = AchievementService::rotatingCodeFor(7, '2026-07-15');
        $b = AchievementService::rotatingCodeFor(7, '2026-07-15');

        $this->assertSame($a, $b, 'the mission must not change while the day is running');
    }

    public function testRotatingCodeIsAlwaysFromThePool(): void
    {
        $pool = array_keys(AchievementService::rotatingDailyObjectives());
        for ($day = 1; $day <= 31; $day++) {
            $code = AchievementService::rotatingCodeFor(42, sprintf('2026-07-%02d', $day));
            $this->assertContains($code, $pool);
        }
    }

    public function testRotationActuallyRotatesOverTime(): void
    {
        $seen = [];
        for ($day = 1; $day <= 31; $day++) {
            $seen[] = AchievementService::rotatingCodeFor(42, sprintf('2026-07-%02d', $day));
        }

        $this->assertGreaterThan(1, count(array_unique($seen)), 'a fixed mission every day is not a rotation');
    }

    public function testDailyObjectivesAddTheRotatingOneForAUser(): void
    {
        $fixed = AchievementService::fixedDailyObjectives();
        $forUser = AchievementService::dailyObjectives(7, '2026-07-15');

        $this->assertCount(count($fixed) + 1, $forUser);
        $this->assertArrayHasKey(AchievementService::rotatingCodeFor(7, '2026-07-15'), $forUser);
    }

    public function testDailyObjectivesWithoutUserAreTheFixedOnesOnly(): void
    {
        $this->assertSame(
            AchievementService::fixedDailyObjectives(),
            AchievementService::dailyObjectives()
        );
    }

    public function testEveryObjectiveHasALabel(): void
    {
        foreach (AchievementService::dailyObjectiveLabels() as $code => $label) {
            $this->assertNotSame('', trim($label), "missing label for {$code}");
        }
    }

    // ── Rewards ───────────────────────────────────────────────────────────────

    public function testFirstMissionOfTheDayPaysFull(): void
    {
        $this->assertSame(
            DailyMissionRewardService::REWARD_PER_MISSION,
            DailyMissionRewardService::payableAmount($this->row([]))
        );
    }

    public function testDailyCapStopsPayingBeyondFiveMissions(): void
    {
        $five = ['formation_check', 'market_check', 'scout_check', 'tactic_set', 'login_check'];
        $row = $this->row($five);

        $this->assertSame(DailyMissionRewardService::DAILY_CAP, DailyMissionRewardService::paidToday($row));
        $this->assertSame(0, DailyMissionRewardService::payableAmount($row), 'the cap must stop further payouts');
    }

    public function testPaidTodayNeverExceedsTheCap(): void
    {
        // Defensive: even if more codes were somehow recorded, the cap holds.
        $row = $this->row(['a', 'b', 'c', 'd', 'e', 'f', 'g']);

        $this->assertSame(DailyMissionRewardService::DAILY_CAP, DailyMissionRewardService::paidToday($row));
        $this->assertSame(0, DailyMissionRewardService::payableAmount($row));
    }

    public function testPaidTodayGrowsWithEachMission(): void
    {
        $this->assertSame(0, DailyMissionRewardService::paidToday($this->row([])));
        $this->assertSame(
            2 * DailyMissionRewardService::REWARD_PER_MISSION,
            DailyMissionRewardService::paidToday($this->row(['formation_check', 'market_check']))
        );
    }

    public function testAlreadyRewardedCodeIsNotPaidTwice(): void
    {
        $row = $this->row(['formation_check']);

        $this->assertTrue($row->isRewarded('formation_check'));
        $this->assertFalse($row->isRewarded('market_check'));
        // credit() short-circuits on isRewarded before touching any wallet.
        $this->assertSame(0, DailyMissionRewardService::credit($row, 'formation_check'));
    }

    public function testCapIsConsistentWithThePoolSize(): void
    {
        // 4 fixed + 1 rotating = 5 payable missions a day.
        $missionsPerDay = count(AchievementService::fixedDailyObjectives()) + 1;

        $this->assertSame(
            $missionsPerDay * DailyMissionRewardService::REWARD_PER_MISSION,
            DailyMissionRewardService::DAILY_CAP,
            'the cap must match what a perfect day can actually pay'
        );
    }
}
