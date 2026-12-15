<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchRewardService;
use app\components\WeeklyMissionService;
use app\models\ClubRivalry;
use app\models\Fixture;
use app\models\MatchEvent;
use app\models\WeeklyMissionProgress;
use Yii;

/**
 * SIP-0222/SIP-0213: official fixtures credit result missions; friendlies credit only
 * participation and young-player missions. Each fixture is claimed exactly once through
 * fixture.rewards_applied.
 */
final class MatchRewardServiceTest extends \Codeception\Test\Unit
{
    private const USER_ID = 99871;
    private const HUMAN_TEAM_ID = 99871;
    private const CPU_TEAM_ID = 99872;
    private const CPU_TEAM_2_ID = 99873;
    private const LEAGUE_COMP_ID = 99871;
    private const FRIENDLY_COMP_ID = 99873;
    private const FIXTURE_ID = 99871;
    private const FRIENDLY_FIXTURE_ID = 99872;
    private const SECOND_FIXTURE_ID = 99874;
    private const CPU_ONLY_FIXTURE_ID = 99875;
    private const YOUNG_PLAYER_ID = 99871;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_test_match_reward_',
            'password_hash' => 'x', 'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::HUMAN_TEAM_ID, 'user_id' => self::USER_ID, 'is_cpu' => 0,
            'name' => '_test_human_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::CPU_TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_cpu_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::CPU_TEAM_2_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_cpu_2_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::LEAGUE_COMP_ID, 'name' => '_test_league_', 'season' => 1,
            'type' => 'league', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::FRIENDLY_COMP_ID, 'name' => '_test_friendly_', 'season' => 1,
            'type' => 'friendly', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Human wins 2-0 at home: win + noloss + clean sheet + 2 goals.
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FIXTURE_ID, 'competition_id' => self::LEAGUE_COMP_ID,
            'home_team_id' => self::HUMAN_TEAM_ID, 'away_team_id' => self::CPU_TEAM_ID,
            'season' => 1, 'match_date' => $now, 'status' => Fixture::STATUS_FINISHED,
            'home_score' => 2, 'away_score' => 0, 'rewards_applied' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%player}}', [
            'id' => self::YOUNG_PLAYER_ID,
            'team_id' => self::HUMAN_TEAM_ID,
            'name' => '_test_young_player_',
            'number' => null,
            'position' => 'MF',
            'is_youth' => 0,
            'age' => 20,
            'general_skill' => 50,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FRIENDLY_FIXTURE_ID, 'competition_id' => self::FRIENDLY_COMP_ID,
            'home_team_id' => self::HUMAN_TEAM_ID, 'away_team_id' => self::CPU_TEAM_ID,
            'season' => 1, 'match_date' => $now, 'status' => Fixture::STATUS_FINISHED,
            'home_score' => 3, 'away_score' => 0, 'rewards_applied' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%match_event}}', [
            'fixture_id' => self::FRIENDLY_FIXTURE_ID,
            'minute' => 60,
            'type' => MatchEvent::TYPE_SUBSTITUTION,
            'team_side' => 'home',
            'player_id' => self::YOUNG_PLAYER_ID,
        ])->execute();
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::CPU_ONLY_FIXTURE_ID, 'competition_id' => self::LEAGUE_COMP_ID,
            'home_team_id' => self::CPU_TEAM_ID, 'away_team_id' => self::CPU_TEAM_2_ID,
            'season' => 1, 'match_date' => $now, 'status' => Fixture::STATUS_FINISHED,
            'home_score' => 1, 'away_score' => 0, 'rewards_applied' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Deterministic weekly missions for this week: one win, one clean, one goals(5).
        $db->createCommand()->insert('{{%weekly_mission_progress}}', [
            'user_id' => self::USER_ID,
            'week_start' => WeeklyMissionService::currentWeekStart(),
            'missions' => json_encode([
                ['code' => 'week_win_1', 'target' => 1, 'current' => 0, 'completed' => false],
                ['code' => 'week_clean_1', 'target' => 1, 'current' => 0, 'completed' => false],
                ['code' => 'week_score_5', 'target' => 5, 'current' => 0, 'completed' => false],
                ['code' => 'week_play_1', 'target' => 1, 'current' => 0, 'completed' => false],
                ['code' => 'week_young_1', 'target' => 1, 'current' => 0, 'completed' => false],
            ]),
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%manager_reputation}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%club_rivalry}}', [
            'team_a_id' => min(self::HUMAN_TEAM_ID, self::CPU_TEAM_ID),
            'team_b_id' => max(self::HUMAN_TEAM_ID, self::CPU_TEAM_ID),
        ])->execute();
        $db->createCommand()->delete('{{%weekly_mission_progress}}', ['user_id' => self::USER_ID])->execute();
        $db->createCommand()->delete('{{%match_event}}', ['fixture_id' => [self::FIXTURE_ID, self::FRIENDLY_FIXTURE_ID, self::SECOND_FIXTURE_ID, self::CPU_ONLY_FIXTURE_ID]])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['id' => [self::FIXTURE_ID, self::FRIENDLY_FIXTURE_ID, self::SECOND_FIXTURE_ID, self::CPU_ONLY_FIXTURE_ID]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => [self::LEAGUE_COMP_ID, self::FRIENDLY_COMP_ID]])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::YOUNG_PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HUMAN_TEAM_ID, self::CPU_TEAM_ID, self::CPU_TEAM_2_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }

    /** @return array<string,array<string,mixed>> code => mission row */
    private function missionsByCode(): array
    {
        $row = WeeklyMissionProgress::findOne([
            'user_id' => self::USER_ID,
            'week_start' => WeeklyMissionService::currentWeekStart(),
        ]);
        $out = [];
        foreach ($row->getMissions() as $m) {
            $out[$m['code']] = $m;
        }
        return $out;
    }

    public function testOfficialWinCreditsWeeklyMissionsAndFlagsFixture(): void
    {
        $fixture = Fixture::findOne(self::FIXTURE_ID);
        verify(MatchRewardService::applyForFixture($fixture))->true();

        $fixture->refresh();
        verify((int) $fixture->rewards_applied)->equals(1);

        $m = $this->missionsByCode();
        verify($m['week_play_1']['completed'])->true();   // senior match activity
        verify($m['week_win_1']['completed'])->true();     // win
        verify($m['week_clean_1']['completed'])->true();   // clean sheet (conceded 0)
        verify((int) $m['week_score_5']['current'])->equals(2); // scored 2 of 5
    }

    public function testSecondCallIsIdempotentAndDoesNotDoubleCredit(): void
    {
        verify(MatchRewardService::applyForFixture(Fixture::findOne(self::FIXTURE_ID)))->true();
        // Fresh reload: the DB flag is now 1, so the conditional claim credits nothing.
        verify(MatchRewardService::applyForFixture(Fixture::findOne(self::FIXTURE_ID)))->false();

        $m = $this->missionsByCode();
        verify((int) $m['week_win_1']['current'])->equals(1); // still 1, not doubled
        verify((int) $m['week_score_5']['current'])->equals(2);
    }

    public function testFriendlyGrantsActivityOnlyAndNoResultMission(): void
    {
        verify(MatchRewardService::applyForFixture(Fixture::findOne(self::FRIENDLY_FIXTURE_ID)))->true();

        $friendly = Fixture::findOne(self::FRIENDLY_FIXTURE_ID);
        verify((int) $friendly->rewards_applied)->equals(1);

        $m = $this->missionsByCode();
        verify($m['week_play_1']['completed'])->true();
        verify($m['week_young_1']['completed'])->true();
        verify((int) $m['week_win_1']['current'])->equals(0);
        verify((int) $m['week_clean_1']['current'])->equals(0);
    }

    public function testApplyPendingReconcilesTheOfficialFixtureOnly(): void
    {
        $count = MatchRewardService::applyPending();
        verify($count)->greaterThanOrEqual(1);

        verify((int) Fixture::findOne(self::FIXTURE_ID)->rewards_applied)->equals(1);
        // Friendly stays untouched by the reconcile.
        verify((int) Fixture::findOne(self::FRIENDLY_FIXTURE_ID)->rewards_applied)->equals(0);
    }

    public function testHumanHealthExcludesFriendlyAndCpuOnlyFixtures(): void
    {
        $health = MatchRewardService::pendingOfficialHumanHealth();

        verify(in_array(self::FIXTURE_ID, $health['fixture_ids'], true))->true();
        verify(in_array(self::FRIENDLY_FIXTURE_ID, $health['fixture_ids'], true))->false();
        verify(in_array(self::CPU_ONLY_FIXTURE_ID, $health['fixture_ids'], true))->false();
        verify($health['oldest_match_at'])->notNull();
    }

    public function testSecondLeagueMeetingRefreshesRivalryThroughPostMatchPipeline(): void
    {
        verify(MatchRewardService::applyForFixture(Fixture::findOne(self::FIXTURE_ID)))->true();

        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'id' => self::SECOND_FIXTURE_ID,
            'competition_id' => self::LEAGUE_COMP_ID,
            'home_team_id' => self::CPU_TEAM_ID,
            'away_team_id' => self::HUMAN_TEAM_ID,
            'season' => 1,
            'match_date' => $now,
            'status' => Fixture::STATUS_FINISHED,
            'home_score' => 1,
            'away_score' => 1,
            'rewards_applied' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        verify(MatchRewardService::applyForFixture(Fixture::findOne(self::SECOND_FIXTURE_ID)))->true();
        $rivalry = ClubRivalry::findBetween(self::HUMAN_TEAM_ID, self::CPU_TEAM_ID);
        verify($rivalry)->notNull();
        verify((int) $rivalry->matches_played)->equals(2);
    }
}
