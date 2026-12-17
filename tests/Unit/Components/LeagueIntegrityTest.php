<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LeagueIntegrity;
use app\components\MatchdayRunner;
use app\components\MatchEngine;
use app\commands\EconomyController;
use app\components\PromotionRelegationService;
use app\components\YouthLeagueService;
use app\components\seeders\FixtureSeeder;
use app\models\Competition;
use app\models\Fixture;
use app\models\MatchState;
use app\models\Standing;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Query;

final class LeagueIntegrityTest extends Unit
{
    private function insert(string $table, array $row): void
    {
        Yii::$app->db->createCommand()->insert($table, $row + ['created_at' => time(), 'updated_at' => time()])->execute();
    }

    private function league(int $id, string $country, int $tier, string $type = 'league', int $season = 2): void
    {
        $this->insert('competition', [
            'id' => $id, 'name' => "test303_$id", 'type' => $type, 'tier' => $tier,
            'country_code' => $country, 'season' => $season, 'group_number' => 1,
        ]);
    }

    private function club(int $id, string $country = 'IT'): void
    {
        $this->insert('team', [
            'id' => $id, 'name' => $id === 18 ? 'Folgore Litorale' : "club303_$id",
            'country_code' => $country, 'is_active' => 1, 'is_cpu' => 1, 'budget' => 3000000,
        ]);
    }

    private function register(int $id, int $team): void
    {
        $this->insert('standing', [
            'competition_id' => $id, 'team_id' => $team, 'points' => 0, 'played' => 0, 'won' => 0,
            'drawn' => 0, 'lost' => 0, 'goals_for' => 0, 'goals_against' => 0,
        ]);
    }

    public function testYouthMismatchRosterAndExcess(): void
    {
        $this->league(993031, 'IT', 2);
        $this->league(993032, 'IT', 2, 'youth');
        $this->league(993033, 'IT', 2, 'youth', 1);
        foreach (range(993031, 993051) as $team) {
            $this->club($team);
            $this->register(993032, $team);
            if ($team <= 993045) {
                $this->register(993031, $team);
            }
        }
        $report = LeagueIntegrity::scan();
        self::assertArrayNotHasKey(993033, LeagueIntegrity::competitions());
        self::assertArrayHasKey('size', $report['issues'][993031]);
        self::assertArrayHasKey('size', $report['issues'][993032]);
        self::assertArrayHasKey('mirror', $report['issues'][993032]);
        self::assertArrayNotHasKey('duplicate:993031', $report['issues'][993032]);
        self::assertArrayHasKey(993051, $report['missing']);
        self::assertFalse(LeagueIntegrity::canRebuild($report['issues'][993032]));
        $alerts = array_column(LeagueIntegrity::rosterAlerts(), null, 'id');
        self::assertTrue($alerts[993031]['critical']);
        self::assertSame(0, (int) $alerts[993031]['keepers']);
    }

    public function testSeniorSquadThresholdAndNoUpperLimit(): void
    {
        $this->club(993031);
        Team::updateAll(['is_cpu' => 0], ['id' => 993031]);
        for ($n = 1; $n <= 50; $n++) {
            $this->insert('player', [
                'name' => "test player $n", 'number' => $n, 'team_id' => 993031,
                'position' => $n === 16 ? 'GK' : 'MF', 'is_youth' => 0,
            ]);
            if ($n === 12 || $n === 15) {
                $alerts = array_column(LeagueIntegrity::rosterAlerts(), null, 'id');
                self::assertTrue($alerts[993031]['critical']);
                self::assertSame($n, (int) $alerts[993031]['total']);
            }
        }
        self::assertArrayNotHasKey(993031, array_column(LeagueIntegrity::rosterAlerts(), null, 'id'));
        Yii::$app->db->createCommand()->update('player', ['injury_weeks' => 1], ['team_id' => 993031, 'position' => 'GK'])->execute();
        self::assertArrayHasKey(993031, array_column(LeagueIntegrity::rosterAlerts(), null, 'id'));
    }

    public function testForeignDuplicateDoesNotReceiveDomesticBudgetGrant(): void
    {
        $this->club(993031, 'GB');
        $this->club(993032, 'IT');
        $controller = new EconomyController('economy', Yii::$app);
        $method = new \ReflectionMethod($controller, 'applySeasonBudgetGrants');
        $method->invoke($controller, [993031, 993032], [993032]);
        self::assertSame(3000000, (int) Team::find()->select('budget')->where(['id' => 993031])->scalar());
        self::assertGreaterThan(3000000, (int) Team::find()->select('budget')->where(['id' => 993032])->scalar());
        self::assertSame(0, (int) (new Query())->from('team_transaction')->where(['team_id' => 993031, 'category' => 'season_grant'])->count());
        self::assertSame(1, (int) (new Query())->from('team_transaction')->where(['team_id' => 993032, 'category' => 'season_grant'])->count());
    }

    public function testSimulationIncludesBreaksAndFailsExplicitlyIfStuck(): void
    {
        $this->club(993031);
        $this->club(993032);
        $this->league(993031, 'IT', 2);
        $this->game(993031, 993031, 993032, 1000);
        $fixture = Fixture::find()->where(['competition_id' => 993031])->one();
        self::assertNotNull($fixture);
        Yii::$app->db->createCommand()->insert('match_state', ['fixture_id' => $fixture->id, 'phase' => 'first_half'])->execute();
        $engine = new class extends MatchEngine {
            public int $ticks = 0;
            public int $target = 120;
            public function advanceTick(Fixture $fixture): array
            {
                if (++$this->ticks === $this->target) {
                    MatchState::updateAll(['phase' => 'finished'], ['fixture_id' => $fixture->id]);
                    Fixture::updateAll(['status' => 2], ['id' => $fixture->id]);
                }
                return [];
            }
        };
        $original = Yii::$app->has('matchEngine') ? Yii::$app->get('matchEngine') : null;
        Yii::$app->set('matchEngine', $engine);
        try {
            MatchdayRunner::simulate($fixture);
            self::assertSame(120, $engine->ticks);
            $engine->ticks = 0;
            $engine->target = 500;
            MatchState::updateAll(['phase' => 'first_half'], ['fixture_id' => $fixture->id]);
            $this->expectException(\RuntimeException::class);
            MatchdayRunner::simulate($fixture);
        } finally {
            Yii::$app->set('matchEngine', $original);
        }
    }

    public function testMovementPreservesArchiveAndReplacesOnlyForeignSlot(): void
    {
        if (Team::findOne(18) || Competition::find()->where(['id' => [1, 2, 3, 7]])->exists()) {
            self::markTestSkipped('Requires free historical fixture IDs on the isolated test schema.');
        }
        $this->club(18, 'GB');
        $this->league(7, 'GB', 1);
        $this->register(7, 18);
        $this->club(993099, 'GB');
        $this->register(7, 993099);
        $this->game(7, 18, 993099, 1000);
        foreach ([1, 2, 3] as $tier) {
            $this->league($tier, 'IT', $tier);
            $ids = [];
            for ($n = 0; $n < ($tier === 3 ? 15 : 16); $n++) {
                $team = $tier === 1 && !$n ? 18 : 993100 + 20 * $tier + $n;
                if ($team !== 18) {
                    $this->club($team);
                }
                $this->register($tier, $team);
                $ids[] = $team;
            }
            $date = 1000;
            foreach ($ids as $home) {
                foreach ($ids as $away) {
                    if ($home !== $away) {
                        $this->game($tier, $home, $away, $date++);
                    }
                }
            }
            $played = (count($ids) - 1) * 2;
            Standing::updateAll(['played' => $played, 'points' => $played, 'drawn' => $played], ['competition_id' => $tier]);
        }
        $issues = LeagueIntegrity::scan()['issues'];
        self::assertArrayHasKey('duplicate:18', $issues[1]);
        self::assertArrayHasKey('slot:18:league:1000', $issues[7]);
        self::assertArrayHasKey('preview', $issues[1]);
        self::assertArrayHasKey('size', $issues[3]);
        self::assertArrayHasKey('stats:18', $issues[7]);
        LeagueIntegrity::checkBeforeMovement(Competition::findOne(1));
        Team::updateAll(['name' => 'Coastal Rovers'], ['id' => 993099]);
        try {
            PromotionRelegationService::prepareCountry('IT', 2);
            self::fail('Name collision should have blocked the rollover.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('duplicate registration', $error->getMessage());
        }
        self::assertFalse((new Query())->from('standing_archive')->where(['competition_id' => 1, 'season' => 2])->exists());
        self::assertCount(2, Standing::findAll(['team_id' => 18]));
        Team::updateAll(['name' => 'club303_993099'], ['id' => 993099]);
        $result = PromotionRelegationService::prepareCountry('IT', 2);
        self::assertTrue($result['applied']);
        self::assertSame('Coastal Rovers', Team::find()->select('name')->where(['id' => 18])->scalar());
        self::assertSame([7], array_map('intval', Standing::find()->select('competition_id')->where(['team_id' => 18])->column()));
        self::assertTrue((new Query())->from('standing_archive')->where(['competition_id' => 1, 'team_id' => 18])->exists());
        foreach ([1, 2, 3] as $tier) {
            self::assertCount(16, Standing::findAll(['competition_id' => $tier]));
        }
        self::assertSame(210, (int) Fixture::find()->where(['competition_id' => 3])->count());
        self::assertFalse(PromotionRelegationService::prepareCountry('IT', 2)['applied']);
        $league = Competition::findOne(3);
        self::assertNotNull($league);
        $league->season = 3;
        $league->save(false);
        $ids = Standing::find()->select('team_id')->where(['competition_id' => 3])->column();
        Standing::updateAll(['played' => 0, 'points' => 0, 'drawn' => 0], ['competition_id' => 3]);
        (new FixtureSeeder())->seed(Team::findAll($ids), $league);
        $service = new YouthLeagueService();
        $youth = $service->ensureYouthCompetition($league);
        $service->ensureYouthCompetition($league);
        $report = LeagueIntegrity::scan();
        foreach ([$league->id, $youth->id] as $id) {
            self::assertSame(240, (int) Fixture::find()->where(['competition_id' => $id, 'season' => 3])->count());
            self::assertSame([], $report['issues'][$id] ?? []);
        }
    }

    private function game(int $id, int $home, int $away, int $date): void
    {
        $this->insert('fixture', [
            'competition_id' => $id, 'home_team_id' => $home, 'away_team_id' => $away,
            'match_date' => $date, 'home_score' => 0, 'away_score' => 0,
            'status' => Fixture::STATUS_FINISHED, 'season' => 2, 'language' => 'en-US',
        ]);
    }
}
