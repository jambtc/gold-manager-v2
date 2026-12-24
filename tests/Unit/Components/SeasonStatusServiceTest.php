<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonStatusService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * Issue #38: the season read model behind the welcome page and the dashboard.
 */
final class SeasonStatusServiceTest extends Unit
{
    private const COUNTRY = 'ZZ';
    private const SEASON = 9;

    private ?Transaction $transaction = null;
    private int $teamId;
    /** @var list<int> */
    private array $rivals = [];

    protected function _before(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $this->teamId = $this->insertTeam('Mine');
        $this->rivals = [];
        for ($i = 0; $i < 7; $i++) {
            $this->rivals[] = $this->insertTeam('Rival' . $i);
        }
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    public function testOutcomeFollowsThreeUpThreeDown(): void
    {
        $this->assertSame(SeasonStatusService::OUTCOME_PROMOTED, SeasonStatusService::outcome(Competition::TIER_C, 1, 20));
        $this->assertSame(SeasonStatusService::OUTCOME_PROMOTED, SeasonStatusService::outcome(Competition::TIER_B, 3, 20));
        $this->assertNull(SeasonStatusService::outcome(Competition::TIER_A, 1, 20), 'Serie A has nowhere to go up');
        $this->assertNull(SeasonStatusService::outcome(Competition::TIER_B, 10, 20));
        $this->assertSame(SeasonStatusService::OUTCOME_RELEGATED, SeasonStatusService::outcome(Competition::TIER_A, 18, 20));
        $this->assertSame(SeasonStatusService::OUTCOME_REPLACED, SeasonStatusService::outcome(Competition::TIER_C, 20, 20));
        $this->assertNull(SeasonStatusService::outcome(Competition::TIER_C, 1, 6), 'too few teams to move three each way');
    }

    public function testRunningSeasonShowsMatchdayAndNextMatch(): void
    {
        $now = time();
        $competitionId = $this->insertLeague(1);
        $this->insertFixture($competitionId, $this->rivals[0], Fixture::STATUS_FINISHED, $now - 86400);
        $this->insertFixture($competitionId, $this->rivals[1], Fixture::STATUS_SCHEDULED, $now + 86400);

        $status = SeasonStatusService::forTeam($this->team(), $now);

        $this->assertNotNull($status);
        $this->assertFalse($status['ended']);
        $this->assertSame(1, $status['played']);
        $this->assertSame(2, $status['matches']);
        $this->assertSame(1, $status['position']);
        $this->assertSame(8, $status['teams']);
        $this->assertNull($status['outcome']);
        $this->assertNull($status['restart_at']);
        $this->assertNotNull($status['next_fixture']);
    }

    public function testEndedSeasonGivesOutcomeRestartAndExpiringContracts(): void
    {
        $now = time();
        $competitionId = $this->insertLeague(1);
        $this->insertFixture($competitionId, $this->rivals[0], Fixture::STATUS_FINISHED, $now - 86400);
        $this->setRollover($now + 3600, true);
        $this->insertContract(self::SEASON);
        $this->insertContract(self::SEASON + 2);

        $status = SeasonStatusService::forTeam($this->team(), $now);

        $this->assertNotNull($status);
        $this->assertTrue($status['ended']);
        $this->assertTrue($status['moves']);
        $this->assertSame(SeasonStatusService::OUTCOME_PROMOTED, $status['outcome']);
        $this->assertSame($now + 3600, $status['restart_at']);
        $this->assertSame(1, $status['expiring_contracts'], 'only the contract ending this season');
    }

    public function testRestartWaitsForTheOtherLeaguesAndForAnEnabledJob(): void
    {
        $now = time();
        $competitionId = $this->insertLeague(1);
        $this->insertFixture($competitionId, $this->rivals[0], Fixture::STATUS_FINISHED, $now - 86400);
        $this->setRollover($now + 3600, false);
        $this->assertNull(SeasonStatusService::forTeam($this->team(), $now)['restart_at'] ?? null, 'disabled job: no time promised');

        $this->setRollover($now + 3600, true);
        $otherLeague = $this->insertCompetition(Competition::TIER_B, 1);
        $this->insertFixture($otherLeague, $this->rivals[2], Fixture::STATUS_SCHEDULED, $now + 7200, $this->rivals[3]);

        $status = SeasonStatusService::forTeam($this->team(), $now);
        $this->assertNotNull($status);
        $this->assertTrue($status['ended']);
        $this->assertNull($status['restart_at'], 'another league of the country is still playing');
    }

    public function testLowerGroupsDoNotMove(): void
    {
        $now = time();
        $competitionId = $this->insertLeague(2);
        $this->insertFixture($competitionId, $this->rivals[0], Fixture::STATUS_FINISHED, $now - 86400);

        $status = SeasonStatusService::forTeam($this->team(), $now);

        $this->assertNotNull($status);
        $this->assertTrue($status['ended']);
        $this->assertFalse($status['moves']);
        $this->assertNull($status['outcome']);
    }

    public function testTeamWithoutLeagueHasNoStatus(): void
    {
        $this->assertNull(SeasonStatusService::forTeam($this->team()));
        $this->assertNull(SeasonStatusService::reviewForTeam($this->team()));
    }

    public function testReviewAfterRolloverTellsOutcomeChampionsMovesAndFirstMatch(): void
    {
        $now = time();
        // New season (SEASON) in Serie B: our team was promoted from Serie C last season.
        $newLeague = $this->insertCompetition(Competition::TIER_B, 1);
        $oldLeague = $this->insertCompetition(Competition::TIER_C, 1);
        $this->insertStanding($newLeague, $this->teamId);
        $this->insertFixture($newLeague, $this->rivals[0], Fixture::STATUS_SCHEDULED, $now + 86400);
        $this->insertArchive($oldLeague, $this->teamId, 2, 61);
        $this->insertMovementRun([
            'promoted_b' => [$this->rivals[1]], 'relegated_a' => [$this->rivals[2]],
            'promoted_c' => [$this->rivals[3], $this->teamId], 'relegated_b' => [$this->rivals[4]],
            'retired_c' => [$this->rivals[5]], 'replacement_ids' => [], 'vacancies' => [],
        ]);
        $this->insertHonour(Competition::TIER_C, $oldLeague, $this->rivals[3], 'Issue38 C champion');
        $this->insertHonour(Competition::TIER_A, $oldLeague + 1000, $this->rivals[6], 'Issue38 A champion');

        $review = SeasonStatusService::reviewForTeam($this->team());

        $this->assertNotNull($review);
        $this->assertSame(self::SEASON - 1, $review['season']);
        $this->assertSame(SeasonStatusService::OUTCOME_PROMOTED, $review['outcome']);
        $this->assertSame(2, $review['position']);
        $this->assertSame(61, $review['points']);
        $this->assertSame($oldLeague, (int) $review['previous_competition']?->id);
        $this->assertSame($newLeague, (int) $review['new_competition']->id);
        $this->assertNotNull($review['first_match']);

        $tiers = array_column($review['tiers'], null, 'tier');
        $this->assertSame([Competition::TIER_A, Competition::TIER_B, Competition::TIER_C], array_keys($tiers));
        $this->assertSame('Issue38 A champion', $tiers[Competition::TIER_A]['champions'][0]['name']);
        $this->assertSame([], $tiers[Competition::TIER_B]['champions'], 'no honour stored for Serie B');
        $cMoves = array_column($tiers[Competition::TIER_C]['moves'], null, 'kind');
        $this->assertSame([true], array_values(array_filter(
            array_column($cMoves[SeasonStatusService::MOVE_UP]['teams'], 'is_you')
        )), 'our team is marked among the promoted');
        $this->assertCount(1, $cMoves[SeasonStatusService::MOVE_OUT]['teams']);
        $this->assertSame(Competition::TIER_A, $tiers[Competition::TIER_B]['moves'][0]['to_tier']);
    }

    public function testReviewStaysOutcomeAndDisappearsAfterFirstLeagueMatch(): void
    {
        $now = time();
        $league = $this->insertCompetition(Competition::TIER_B, 1);
        $this->insertStanding($league, $this->teamId);
        $this->insertArchive($league, $this->teamId, 9, 40);

        $review = SeasonStatusService::reviewForTeam($this->team());
        $this->assertNotNull($review, 'archive alone is enough');
        $this->assertSame(SeasonStatusService::OUTCOME_STAYED, $review['outcome']);
        $this->assertSame([], $review['tiers']);
        $this->assertNull($review['first_match']);

        $this->insertFixture($league, $this->rivals[0], Fixture::STATUS_FINISHED, $now - 3600);
        $this->assertNull(SeasonStatusService::reviewForTeam($this->team()), 'gone once the new season is under way');
    }

    public function testNoReviewWithoutSnapshotsOrInFirstSeason(): void
    {
        $league = $this->insertCompetition(Competition::TIER_B, 1);
        $this->insertStanding($league, $this->teamId);
        $this->assertNull(SeasonStatusService::reviewForTeam($this->team()), 'nothing archived for last season');

        Yii::$app->db->createCommand()->update('{{%competition}}', ['season' => 1], ['id' => $league])->execute();
        $this->insertArchive($league, $this->teamId, 1, 70);
        $this->assertNull(SeasonStatusService::reviewForTeam($this->team()), 'first season has no previous one');
    }

    private function insertStanding(int $competitionId, int $teamId): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%standing}}', [
            'competition_id' => $competitionId, 'team_id' => $teamId, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    private function insertArchive(int $competitionId, int $teamId, int $position, int $points): void
    {
        Yii::$app->db->createCommand()->insert('{{%standing_archive}}', [
            'standing_id' => 0, 'competition_id' => $competitionId, 'team_id' => $teamId, 'season' => self::SEASON - 1,
            'final_position' => $position, 'points' => $points, 'archived_at' => time(),
        ])->execute();
    }

    /** @param array<string, mixed> $plan */
    private function insertMovementRun(array $plan): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%division_movement_run}}', [
            'country_code' => self::COUNTRY, 'season' => self::SEASON - 1, 'status' => 'completed',
            'details_json' => json_encode($plan, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    private function insertHonour(int $tier, int $sourceId, int $winnerId, string $winnerName): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%competition_honour}}', [
            'source_kind' => 'league', 'source_id' => $sourceId, 'season' => self::SEASON - 1, 'series_key' => 'issue38-' . $tier,
            'country_code' => self::COUNTRY, 'tier' => $tier, 'group_number' => 1, 'competition_name' => 'Issue38',
            'winner_team_id' => $winnerId, 'winner_identity' => $winnerId, 'winner_name' => $winnerName,
            'color_left' => '#000000', 'color_right' => '#ffffff', 'completed_at' => $now, 'provenance' => 'test',
            'created_at' => $now,
        ])->execute();
    }

    private function team(): Team
    {
        $team = Team::findOne($this->teamId);
        $this->assertNotNull($team);

        return $team;
    }

    private function insertTeam(string $name): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'name' => 'Issue38 ' . $name . '-' . bin2hex(random_bytes(4)), 'budget' => 0, 'is_cpu' => 0, 'is_active' => 0,
            'country_code' => self::COUNTRY, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    private function insertCompetition(int $tier, int $group): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%competition}}', [
            'name' => 'Issue38 league ' . bin2hex(random_bytes(3)), 'type' => Competition::TYPE_LEAGUE, 'tier' => $tier,
            'group_number' => $group, 'season' => self::SEASON, 'country_code' => self::COUNTRY,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        return (int) Yii::$app->db->getLastInsertID();
    }

    /** Serie C league of eight teams; our team leads the table. */
    private function insertLeague(int $group): int
    {
        $competitionId = $this->insertCompetition(Competition::TIER_C, $group);
        $now = time();
        $points = 30;
        foreach (array_merge([$this->teamId], $this->rivals) as $teamId) {
            Yii::$app->db->createCommand()->insert('{{%standing}}', [
                'competition_id' => $competitionId, 'team_id' => $teamId, 'points' => $points,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
            $points -= 3;
        }

        return $competitionId;
    }

    private function insertFixture(int $competitionId, int $awayId, int $status, int $date, ?int $homeId = null): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => $competitionId, 'home_team_id' => $homeId ?? $this->teamId, 'away_team_id' => $awayId,
            'match_date' => $date, 'season' => self::SEASON, 'status' => $status,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    private function insertContract(int $seasonEnd): void
    {
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%player}}', [
            'name' => 'Issue38', 'position' => 'MF', 'team_id' => $this->teamId, 'number' => 80 + $seasonEnd,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => (int) $db->getLastInsertID(), 'team_id' => $this->teamId, 'salary' => 1000, 'status' => 'active',
            'season_end' => $seasonEnd, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    /** Rolled back with the test transaction. */
    private function setRollover(int $nextRunAt, bool $enabled): void
    {
        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->delete('{{%orchestrator_schedule}}', ['job_name' => 'economy.auto_rollover'])->execute();
        $db->createCommand()->insert('{{%orchestrator_schedule}}', [
            'job_name' => 'economy.auto_rollover', 'enabled' => $enabled ? 1 : 0, 'next_run_at' => $nextRunAt,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }
}
