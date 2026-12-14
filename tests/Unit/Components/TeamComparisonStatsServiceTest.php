<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TeamComparisonStatsService;
use app\models\Fixture;
use app\models\MatchEvent;
use Yii;

/**
 * SIP-0287 slice 1 — reliability rules for the team comparison aggregates:
 * below 3 fixtures no rate is published, a zero denominator is "not
 * available" rather than 0%, and partial match_event coverage is reported
 * distinctly from a genuine zero.
 */
final class TeamComparisonStatsServiceTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995310;
    private const CUP_COMP_ID = 995311;
    private const TEAM_ID = 995312;
    private const OPP_ID = 995313;
    private const SEASON = 7;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        foreach ([[self::TEAM_ID, '_cmp_team_'], [self::OPP_ID, '_cmp_opp_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_cmp_league_', 'type' => 'league',
            'season' => self::SEASON, 'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::CUP_COMP_ID, 'name' => '_cmp_cup_', 'type' => 'cup',
            'season' => self::SEASON, 'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testBelowThreeFixturesPublishesNoAggregateButKeepsRawFixtures(): void
    {
        $this->insertFixture(true, 2, 0, 100);
        $this->insertFixture(false, 1, 1, 200);

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertFalse($result['sample']['reliable']);
        $this->assertNull($result['sample']['label']);
        $this->assertNull($result['results']);
        $this->assertNull($result['shots']);
        $this->assertCount(2, $result['fixtures']);
    }

    public function testThreeFixturesPublishesCorrectAggregateResults(): void
    {
        // Two home wins (2-0, 3-1) and one home draw (1-1): 7 points / 3 games.
        $this->insertFixture(true, 2, 0, 100);
        $this->insertFixture(true, 3, 1, 200);
        $this->insertFixture(true, 1, 1, 300);

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertTrue($result['sample']['reliable']);
        $this->assertSame('limited', $result['sample']['label']);
        $this->assertSame(3, $result['results']['played']);
        $this->assertEqualsWithDelta(round(7 / 3, 2), $result['results']['points_per_game'], 0.001);
        $this->assertSame(6, $result['results']['goals_for']);
        $this->assertSame(2, $result['results']['goals_against']);
        $this->assertSame(1, $result['results']['clean_sheets']);
        $this->assertSame(0, $result['results']['scoreless_games']);
    }

    public function testExtendedSampleLabelFromTenFixturesUp(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->insertFixture(true, 1, 0, 100 + $i);
        }

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertSame('extended', $result['sample']['label']);
    }

    public function testWindowLast5UsesOnlyMostRecentFiveOfSix(): void
    {
        for ($i = 0; $i < 6; $i++) {
            // Older fixtures lose (would drag points/game down if wrongly included).
            $this->insertFixture(true, 0, 1, 100 + $i);
        }
        // Most recent fixture (highest match_date offset) is a win.
        $this->insertFixture(true, 5, 0, 1000);

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_LAST_5, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertSame(5, $result['sample']['requested']);
        $this->assertSame(5, $result['sample']['used']);
        // 5 most recent = the win (offset 1000) + the 4 most recent losses (offsets 102-105);
        // the oldest loss (offset 100) must be excluded by the window.
        $this->assertSame(5, $result['results']['goals_for']);
        $this->assertSame(4, $result['results']['goals_against']);
        $this->assertEqualsWithDelta(0.6, $result['results']['points_per_game'], 0.001);
    }

    public function testVenueHomeOnlyExcludesAwayFixtures(): void
    {
        $this->insertFixture(true, 2, 0, 100);
        $this->insertFixture(true, 1, 0, 200);
        $this->insertFixture(true, 1, 0, 400);
        $this->insertFixture(false, 0, 5, 300); // away fixture, would tank the average if wrongly included

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_HOME);

        $this->assertSame(3, $result['sample']['used']);
        $this->assertSame(0, $result['results']['goals_against']);
    }

    public function testCupCompetitionFixturesAreExcludedFromLeagueComparison(): void
    {
        $this->insertFixture(true, 2, 0, 100);
        $this->insertFixture(true, 1, 0, 200);
        $this->insertFixture(true, 1, 0, 300);
        $this->insertFixture(true, 9, 9, 400, self::CUP_COMP_ID); // cup blowout, must not count

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertSame(3, $result['sample']['used']);
        $this->assertSame(4, $result['results']['goals_for']);
    }

    public function testZeroAttemptsYieldsNullPrecisionNotZeroPercent(): void
    {
        $id1 = $this->insertFixture(true, 0, 0, 100);
        $id2 = $this->insertFixture(true, 0, 0, 200);
        $id3 = $this->insertFixture(true, 0, 0, 300);
        // Each fixture logs ONE unrelated event (so it counts as "covered")
        // but zero shot-type events at all → attempts must be 0, not missing.
        foreach ([$id1, $id2, $id3] as $fid) {
            $this->insertEvent($fid, 'corner', 'home');
        }

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertSame(3, $result['shots']['coverage']['covered']);
        $this->assertSame(0, $result['shots']['attempts']);
        $this->assertNull($result['shots']['precision']);
        $this->assertNull($result['shots']['conversion']);
    }

    public function testPartialEventCoverageReportedSeparatelyFromZero(): void
    {
        $id1 = $this->insertFixture(true, 1, 0, 100);
        $this->insertFixture(true, 0, 0, 200); // gets NO match_event rows at all: "not covered", not "zero shots".
        $this->insertEvent($id1, MatchEvent::TYPE_GOAL, 'home');
        $this->insertEvent($id1, MatchEvent::TYPE_NEAR_MISS, 'home');
        $this->insertFixture(true, 2, 0, 300); // third fixture to clear the reliability floor, also uncovered

        $result = TeamComparisonStatsService::build(self::TEAM_ID, self::SEASON, TeamComparisonStatsService::WINDOW_SEASON, TeamComparisonStatsService::VENUE_BOTH);

        $this->assertSame(3, $result['shots']['coverage']['total']);
        $this->assertSame(1, $result['shots']['coverage']['covered']);
        $this->assertSame(2, $result['shots']['attempts']); // 1 goal + 1 near miss from the one covered fixture
        $this->assertSame(1, $result['shots']['on_target']);
        $this->assertEqualsWithDelta(0.5, $result['shots']['precision'], 0.001);
        $this->assertEqualsWithDelta(0.5, $result['shots']['conversion'], 0.001);
    }

    private function insertFixture(bool $home, int $forScore, int $againstScore, int $dateOffset, ?int $competitionId = null): int
    {
        $now = time();
        $homeScore = $home ? $forScore : $againstScore;
        $awayScore = $home ? $againstScore : $forScore;
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => $competitionId ?? self::COMP_ID,
            'home_team_id' => $home ? self::TEAM_ID : self::OPP_ID,
            'away_team_id' => $home ? self::OPP_ID : self::TEAM_ID,
            'match_date' => $now + $dateOffset,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'status' => Fixture::STATUS_FINISHED,
            'season' => self::SEASON,
            'language' => 'it-IT',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        return (int) Yii::$app->db->getLastInsertID();
    }

    private function insertEvent(int $fixtureId, string $type, string $side): void
    {
        $event = new MatchEvent(['fixture_id' => $fixtureId, 'minute' => 10, 'type' => $type, 'team_side' => $side, 'detail' => '{}']);
        self::assertTrue($event->save(false));
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $fixtureIds = (new \yii\db\Query())->select('id')->from('{{%fixture}}')->where(['competition_id' => [self::COMP_ID, self::CUP_COMP_ID]]);
        $db->createCommand()->delete('{{%match_event}}', ['fixture_id' => $fixtureIds])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => [self::COMP_ID, self::CUP_COMP_ID]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::COMP_ID, self::CUP_COMP_ID]])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::TEAM_ID, self::OPP_ID]])->execute();
    }
}
