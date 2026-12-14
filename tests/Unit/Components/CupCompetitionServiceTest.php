<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CupCompetitionService;
use Codeception\Test\Unit;

final class CupCompetitionServiceTest extends Unit
{
    /** @dataProvider championsQuotaProvider */
    public function testChampionsQuota(int $leagueCount, int $expected): void
    {
        $this->assertSame($expected, CupCompetitionService::championsQuota($leagueCount));
    }

    public static function championsQuotaProvider(): array
    {
        return [[0, 0], [1, 0], [2, 1], [4, 1], [5, 1], [12, 1]];
    }

    /** @dataProvider championsRunnerUpSlotsProvider */
    public function testChampionsRunnerUpSlotsFillBracketWithoutByes(int $leagueCount, int $expected): void
    {
        $this->assertSame($expected, CupCompetitionService::championsRunnerUpSlots($leagueCount));
    }

    public static function championsRunnerUpSlotsProvider(): array
    {
        return [[0, 0], [1, 0], [2, 0], [3, 1], [4, 0], [5, 3], [6, 2], [7, 1], [8, 0], [12, 4]];
    }

    public function testBestRunnerUpsUsePointsGoalDifferenceGoalsAndStableId(): void
    {
        $row = static fn(int $id, int $points, int $gd, int $goals): array => [
            'team_id' => $id,
            'source_competition_id' => $id + 100,
            'qualification_rank' => 2,
            'tier' => 1,
            'points' => $points,
            'gd' => $gd,
            'goals_for' => $goals,
        ];
        $selected = CupCompetitionService::bestChampionsRunnerUps([
            $row(5, 60, 20, 40),
            $row(4, 61, 10, 30),
            $row(3, 60, 21, 35),
            $row(2, 60, 20, 41),
            $row(1, 60, 20, 41),
        ], 3);

        $this->assertSame([4, 3, 1], array_column($selected, 'team_id'));
    }

    public function testNationalOpeningPlanUsesLowerTiersAndHoldsSerieA(): void
    {
        $participants = [
            ['team_id' => 1, 'tier' => 1],
            ['team_id' => 2, 'tier' => 1],
            ['team_id' => 3, 'tier' => 2],
            ['team_id' => 4, 'tier' => 2],
            ['team_id' => 5, 'tier' => 3],
            ['team_id' => 6, 'tier' => 3],
        ];

        $this->assertSame([
            'preliminary' => [3, 4, 5, 6],
            'direct' => [1, 2],
        ], CupCompetitionService::nationalOpeningPlan($participants));
    }

    public function testNationalOpeningPlanFallsBackForMalformedPyramid(): void
    {
        $this->assertNull(CupCompetitionService::nationalOpeningPlan([
            ['team_id' => 1, 'tier' => 1],
            ['team_id' => 2, 'tier' => 2],
        ]));
    }

    /** @dataProvider bracketProvider */
    public function testBracketIsPaddedToNextPowerOfTwo(int $teams, int $size, int $rounds): void
    {
        $this->assertSame($size, CupCompetitionService::bracketSize($teams));
        $this->assertSame($rounds, CupCompetitionService::totalRounds($teams));
    }

    public static function bracketProvider(): array
    {
        return [[2, 2, 1], [3, 4, 2], [16, 16, 4], [48, 64, 6]];
    }
}
