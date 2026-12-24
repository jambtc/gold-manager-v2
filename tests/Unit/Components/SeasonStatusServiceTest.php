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
