<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchRevenueService;
use app\models\ClubInfrastructure;
use app\models\Competition;
use app\models\Fixture;
use app\models\Stadium;
use app\models\Team;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use Yii;

final class MatchRevenueServiceTest extends Unit
{
    private const PREFIX = 'UT MatchRevenue ';

    protected function _before(): void
    {
        $this->cleanup();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCreditsFinishedCompetitiveFixtureOnce(): void
    {
        [$competition, $home, $away, $fixture] = $this->createFixture('league', Fixture::STATUS_FINISHED);
        $this->createStadium((int) $home->id, 1000, 20);

        $credited = MatchRevenueService::creditFixture($fixture, 1_800_000_000, 0.50);

        $this->assertSame(10_000, $credited);
        $this->assertSame(10_000, (int) Team::findOne($home->id)->budget);
        $this->assertSame(0, (int) Team::findOne($away->id)->budget);
        $this->assertSame(10_000, (int) Stadium::findOne(['team_id' => $home->id])->season_revenue);
        $this->assertSame(1, (int) Fixture::findOne($fixture->id)->revenue_credited);

        $tx = TeamTransaction::findOne(['team_id' => $home->id, 'category' => TeamTransaction::CAT_MATCH_REVENUE]);
        $this->assertNotNull($tx);
        $this->assertSame(10_000, (int) $tx->amount);
        $this->assertSame(TeamTransaction::WALLET_BUDGET, (string) $tx->wallet);
        $this->assertStringContainsString((string) $away->name, (string) $tx->description);

        $this->assertSame(0, MatchRevenueService::creditFixture(Fixture::findOne($fixture->id), 1_800_000_001, 1.00));
        $this->assertSame(10_000, (int) Team::findOne($home->id)->budget);
        $this->assertSame(1, TeamTransaction::find()->where(['team_id' => $home->id, 'category' => TeamTransaction::CAT_MATCH_REVENUE])->count());

        unset($competition);
    }

    public function testFriendlyUsesTrackedSpectatorsAndFriendlyTicketPrice(): void
    {
        [, $home, , $fixture] = $this->createFixture('friendly', Fixture::STATUS_FINISHED);
        $this->createStadium((int) $home->id, 5000, 20, 7);
        $fixture->friendly_spectators = 321;
        $fixture->save(false);

        $credited = MatchRevenueService::creditFixture($fixture, 1_800_000_000);

        $this->assertSame(2247, $credited);
        $this->assertSame(2247, (int) Team::findOne($home->id)->budget);
        $this->assertSame(1, (int) Fixture::findOne($fixture->id)->revenue_credited);
    }

    public function testScheduledFixtureIsNotCredited(): void
    {
        [, $home, , $fixture] = $this->createFixture('league', Fixture::STATUS_SCHEDULED);
        $this->createStadium((int) $home->id, 1000, 20);

        $this->assertSame(0, MatchRevenueService::creditFixture($fixture, 1_800_000_000, 1.00));
        $this->assertSame(0, (int) Team::findOne($home->id)->budget);
        $this->assertSame(0, (int) Fixture::findOne($fixture->id)->revenue_credited);
    }

    public function testEstimateIsAvailableOnlyToHomeTeam(): void
    {
        [, $home, $away, $fixture] = $this->createFixture('league', Fixture::STATUS_SCHEDULED);
        $stadium = $this->createStadium((int) $home->id, 1000, 20);

        $this->assertSame(14_000, MatchRevenueService::estimateForTeam(
            $fixture,
            $stadium,
            (int) $home->id
        ));
        $this->assertSame(0, MatchRevenueService::estimateForTeam(
            $fixture,
            $stadium,
            (int) $away->id
        ));
        $this->assertSame(0, MatchRevenueService::estimateForTeam(null, $stadium, (int) $home->id));
    }

    public function testGatesRoofScreenAttendanceBonusIncreasesCreditedRevenueWithoutOverride(): void
    {
        // No $attendanceOverride here on purpose: this is the only path that exercises
        // the real competitiveAttendance() formula (every other test above passes an
        // explicit override, which bypasses it). SIP-0289 DEP-09 added the infra bonus
        // inside that formula. No Standing rows exist for either team in this fresh
        // competition, and it holds exactly this one finished fixture, so the position
        // terms are skipped and the "late round" term always applies: base = 0.60 + 0.18
        // = 0.78, then capped attendanceBonus 0.15 (3 types x level 10 x 0.005) = 0.93.
        [, $home, , $fixture] = $this->createFixture('league', Fixture::STATUS_FINISHED);
        $this->createStadium((int) $home->id, 1000, 20);
        foreach ([ClubInfrastructure::TYPE_GATES, ClubInfrastructure::TYPE_ROOF_UPGRADE, ClubInfrastructure::TYPE_SCREEN_UPGRADE] as $type) {
            $building = new ClubInfrastructure(['team_id' => (int) $home->id, 'type' => $type, 'level' => 10]);
            $this->assertTrue($building->save(false));
        }

        $credited = MatchRevenueService::creditFixture($fixture, 1_800_000_000);

        $this->assertSame((int) round(1000 * 0.93 * 20), $credited);
    }

    public function testAdminTestMarksCreditedWithoutRevenue(): void
    {
        [, $home, , $fixture] = $this->createFixture('admin_test', Fixture::STATUS_FINISHED);
        $this->createStadium((int) $home->id, 1000, 20);

        $this->assertSame(0, MatchRevenueService::creditFixture($fixture, 1_800_000_000, 1.00));
        $this->assertSame(0, (int) Team::findOne($home->id)->budget);
        $this->assertSame(1, (int) Fixture::findOne($fixture->id)->revenue_credited);
        $this->assertSame(0, TeamTransaction::find()->where(['team_id' => $home->id])->count());
    }

    /**
     * @return array{Competition,Team,Team,Fixture}
     */
    private function createFixture(string $competitionType, int $status): array
    {
        $suffix = uniqid('', true);

        $competition = new Competition();
        $competition->name = self::PREFIX . 'Competition ' . $suffix;
        $competition->type = $competitionType;
        $competition->season = 1;
        $competition->tier = 3;
        $competition->group_number = 1;
        $competition->country_code = 'IT';
        $competition->save(false);

        $home = $this->createTeam(self::PREFIX . 'Home ' . $suffix);
        $away = $this->createTeam(self::PREFIX . 'Away ' . $suffix);

        $fixture = new Fixture();
        $fixture->competition_id = (int) $competition->id;
        $fixture->home_team_id = (int) $home->id;
        $fixture->away_team_id = (int) $away->id;
        $fixture->match_date = 1_800_000_000;
        $fixture->home_score = $status === Fixture::STATUS_FINISHED ? 1 : null;
        $fixture->away_score = $status === Fixture::STATUS_FINISHED ? 0 : null;
        $fixture->status = $status;
        $fixture->language = 'en-US';
        $fixture->revenue_credited = 0;
        $fixture->save(false);

        return [$competition, $home, $away, $fixture];
    }

    private function createTeam(string $name): Team
    {
        $team = new Team();
        $team->name = $name;
        $team->is_cpu = 1;
        $team->budget = 0;
        $team->academy_budget = 0;
        $team->country_code = 'IT';
        $team->save(false);

        return $team;
    }

    private function createStadium(int $teamId, int $capacity, int $ticketPrice, int $friendlyTicketPrice = 10): Stadium
    {
        $stadium = new Stadium();
        $stadium->team_id = $teamId;
        $stadium->name = self::PREFIX . 'Stadium ' . $teamId;
        $stadium->capacity = $capacity;
        $stadium->level = 1;
        $stadium->upgrade_cost = 500_000;
        $stadium->ticket_price = $ticketPrice;
        $stadium->friendly_ticket_price = $friendlyTicketPrice;
        $stadium->season_revenue = 0;
        $stadium->condition = 100;
        $stadium->maintenance_unpaid_weeks = 0;
        $stadium->failure_active = 0;
        $stadium->save(false);

        return $stadium;
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $teamIds = (new \yii\db\Query())
            ->select('id')
            ->from('{{%team}}')
            ->where(['like', 'name', self::PREFIX . '%', false])
            ->column();
        $competitionIds = (new \yii\db\Query())
            ->select('id')
            ->from('{{%competition}}')
            ->where(['like', 'name', self::PREFIX . '%', false])
            ->column();

        if (!empty($competitionIds)) {
            $db->createCommand()->delete('{{%fixture}}', ['competition_id' => $competitionIds])->execute();
            $db->createCommand()->delete('{{%competition}}', ['id' => $competitionIds])->execute();
        }
        if (!empty($teamIds)) {
            $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => $teamIds])->execute();
            $db->createCommand()->delete('{{%stadium}}', ['team_id' => $teamIds])->execute();
            $db->createCommand()->delete('{{%club_infrastructure}}', ['team_id' => $teamIds])->execute();
            $db->createCommand()->delete('{{%team}}', ['id' => $teamIds])->execute();
        }
    }
}
