<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StadiumDamageService;
use app\models\ClubRivalry;
use app\models\Competition;
use app\models\Fixture;
use app\models\Stadium;
use app\models\StadiumDamageIncident;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\Transaction;

/**
 * SIP-0289 DEP-10: post-match seat damage. rollForFixture() is probabilistic, so
 * only its deterministic gates (win/draw/excluded type/no stadium) are asserted
 * exactly; the probability curve itself is checked statistically over many trials,
 * the same convention already used for worker-go's goal-rate tests.
 */
final class StadiumDamageServiceTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_homeId;
    private int $_awayId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_homeId = $this->team('StadiumDamage-Home-' . bin2hex(random_bytes(4)));
        $this->_awayId = $this->team('StadiumDamage-Away-' . bin2hex(random_bytes(4)));
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function team(string $name): int
    {
        $team = new Team(['name' => $name, 'is_cpu' => 1, 'budget' => 1000000]);
        $this->assertTrue($team->save(false));
        return (int) $team->id;
    }

    private function stadium(int $teamId, int $capacity = 10000): Stadium
    {
        $stadium = new Stadium(['team_id' => $teamId, 'name' => 'Damage test stadium', 'capacity' => $capacity,
            'level' => 1, 'upgrade_cost' => 500000, 'ticket_price' => 20, 'friendly_ticket_price' => 10]);
        $this->assertTrue($stadium->save(false));
        return $stadium;
    }

    private function fixture(string $type, int $homeScore, int $awayScore): Fixture
    {
        $competition = new Competition(['name' => 'StadiumDamageTest-' . bin2hex(random_bytes(4)), 'type' => $type,
            'season' => 1, 'tier' => Competition::TIER_C, 'group_number' => 1, 'country_code' => 'IT']);
        $this->assertTrue($competition->save(false));
        $fixture = new Fixture(['competition_id' => (int) $competition->id, 'home_team_id' => $this->_homeId,
            'away_team_id' => $this->_awayId, 'home_score' => $homeScore, 'away_score' => $awayScore,
            'status' => Fixture::STATUS_FINISHED, 'language' => 'en-US', 'match_date' => 1_800_000_000]);
        $this->assertTrue($fixture->save(false));
        return $fixture;
    }

    public function testHomeWinNeverRolls(): void
    {
        $this->stadium($this->_homeId);
        $fixture = $this->fixture('league', 2, 0);

        for ($i = 0; $i < 50; $i++) {
            $this->assertNull(StadiumDamageService::rollForFixture($fixture));
        }
    }

    public function testDrawNeverRolls(): void
    {
        $this->stadium($this->_homeId);
        $fixture = $this->fixture('league', 1, 1);

        for ($i = 0; $i < 50; $i++) {
            $this->assertNull(StadiumDamageService::rollForFixture($fixture));
        }
    }

    public function testExcludedCompetitionTypesNeverRollEvenOnABigLoss(): void
    {
        $this->stadium($this->_homeId);
        foreach (['friendly', 'youth', 'admin_test'] as $type) {
            $fixture = $this->fixture($type, 0, 5);
            for ($i = 0; $i < 30; $i++) {
                $this->assertNull(StadiumDamageService::rollForFixture($fixture), "type={$type}");
            }
        }
    }

    public function testNoStadiumNeverCreatesAnIncident(): void
    {
        // No stadium() call for the home team: a big loss would otherwise maximize
        // the roll probability, so this proves the stadium-lookup gate, not luck.
        $fixture = $this->fixture('league', 0, 6);

        for ($i = 0; $i < 60; $i++) {
            $this->assertNull(StadiumDamageService::rollForFixture($fixture));
        }
        $this->assertSame(0, (int) StadiumDamageIncident::find()->where(['team_id' => $this->_homeId])->count());
    }

    public function testMaxSeverityLossTriggersWithinTheExpectedProbabilityBand(): void
    {
        $this->stadium($this->_homeId);
        // Margin and rivalry are both saturated here, so the probability sits at the
        // documented cap (0.15): base 0.04 + margin min(0.06, 10*0.015=0.15) + rivalry
        // min(0.05, 1.0*0.05) = 0.04 + 0.06 + 0.05 = 0.15.
        $rivalry = new ClubRivalry(['team_a_id' => min($this->_homeId, $this->_awayId),
            'team_b_id' => max($this->_homeId, $this->_awayId), 'score' => 100, 'matches_played' => 10,
            'team_a_wins' => 5, 'team_b_wins' => 5, 'draws' => 0, 'goals_total' => 20, 'last_fixture_id' => 1,
            'updated_at' => time()]);
        $this->assertTrue($rivalry->save(false));

        // One fixture reused for every trial: the fixture_id uniqueness that matters
        // in production is already covered by testStaleDoubleStartRepairCannotDoubleCharge-
        // style tests elsewhere; this loop only needs a fresh incident row each time.
        $fixture = $this->fixture('league', 0, 10);
        $triggered = 0;
        $trials = 4000;
        for ($i = 0; $i < $trials; $i++) {
            StadiumDamageIncident::deleteAll(['team_id' => $this->_homeId]);
            if (StadiumDamageService::rollForFixture($fixture) !== null) {
                $triggered++;
            }
        }

        $rate = $triggered / $trials;
        // Generous band around the 0.15 cap to avoid a flaky test on normal variance.
        $this->assertGreaterThan(0.10, $rate, "observed rate {$rate}");
        $this->assertLessThan(0.20, $rate, "observed rate {$rate}");
    }

    public function testTriggeredIncidentNeverExceedsOperativeCapacity(): void
    {
        $this->stadium($this->_homeId, 100); // small capacity to stress the bound
        $fixture = $this->fixture('league', 0, 8);
        for ($i = 0; $i < 300; $i++) {
            StadiumDamageIncident::deleteAll(['team_id' => $this->_homeId]);
            $incident = StadiumDamageService::rollForFixture($fixture);
            if ($incident === null) {
                continue;
            }
            $this->assertGreaterThanOrEqual(1, $incident->seats_damaged);
            $this->assertLessThanOrEqual(100, $incident->seats_damaged);
        }
    }

    public function testQuoteRepairAppliesModeMultipliersToTheSameBaseCost(): void
    {
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));

        // base = 1500 + 50*80 = 5500
        $economy = StadiumDamageService::quoteRepair($incident, StadiumDamageIncident::REPAIR_MODE_ECONOMY);
        $standard = StadiumDamageService::quoteRepair($incident, StadiumDamageIncident::REPAIR_MODE_STANDARD);
        $urgent = StadiumDamageService::quoteRepair($incident, StadiumDamageIncident::REPAIR_MODE_URGENT);

        $this->assertSame(5500, $economy['cost']);
        $this->assertSame((int) round(5500 * 1.3), $standard['cost']);
        $this->assertSame((int) round(5500 * 1.8), $urgent['cost']);
        $this->assertGreaterThan($economy['cost'], $standard['cost']);
        $this->assertGreaterThan($standard['cost'], $urgent['cost']);
        // Urgent must be faster, not just more expensive.
        $this->assertLessThan($economy['days'], $urgent['days']);
        $this->assertLessThanOrEqual($economy['days'], $standard['days']);
    }

    public function testOperativeCapacitySubtractsOnlyActiveOrRepairingSeats(): void
    {
        $stadium = $this->stadium($this->_homeId, 10000);
        $this->assertSame(10000, $stadium->operativeCapacity());

        $active = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 300,
            'status' => StadiumDamageIncident::STATUS_ACTIVE]);
        $this->assertTrue($active->save(false));
        $repairing = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 2, 'seats_damaged' => 200,
            'status' => StadiumDamageIncident::STATUS_REPAIRING]);
        $this->assertTrue($repairing->save(false));
        $repaired = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 3, 'seats_damaged' => 500,
            'status' => StadiumDamageIncident::STATUS_REPAIRED]);
        $this->assertTrue($repaired->save(false));

        $this->assertSame(10000 - 300 - 200, $stadium->operativeCapacity());
    }

    public function testStartRepairDebitsBudgetAndSchedulesCompletion(): void
    {
        $this->stadium($this->_homeId);
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));
        $quote = StadiumDamageService::quoteRepair($incident, StadiumDamageIncident::REPAIR_MODE_STANDARD);

        $this->assertTrue(StadiumDamageService::startRepair($incident, StadiumDamageIncident::REPAIR_MODE_STANDARD));

        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRING, $incident->status);
        $this->assertSame($quote['cost'], (int) $incident->repair_cost);
        $this->assertSame(1000000 - $quote['cost'], (int) Team::findOne($this->_homeId)->budget);
        $this->assertNotNull($incident->repair_ends_at);
    }

    public function testStaleDoubleStartRepairCannotDoubleCharge(): void
    {
        $this->stadium($this->_homeId);
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));
        $first = StadiumDamageIncident::findOne($incident->id);
        $second = StadiumDamageIncident::findOne($incident->id);

        $this->assertTrue(StadiumDamageService::startRepair($first, StadiumDamageIncident::REPAIR_MODE_ECONOMY));
        $this->assertFalse(StadiumDamageService::startRepair($second, StadiumDamageIncident::REPAIR_MODE_URGENT));

        $quote = StadiumDamageService::quoteRepair($incident, StadiumDamageIncident::REPAIR_MODE_ECONOMY);
        $this->assertSame(1000000 - $quote['cost'], (int) Team::findOne($this->_homeId)->budget);
    }

    public function testInsufficientBudgetRejectsRepairStart(): void
    {
        Team::updateAll(['budget' => 0], ['id' => $this->_homeId]);
        $this->stadium($this->_homeId);
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));

        $this->assertFalse(StadiumDamageService::startRepair($incident, StadiumDamageIncident::REPAIR_MODE_URGENT));
        $this->assertSame(StadiumDamageIncident::STATUS_ACTIVE, StadiumDamageIncident::findOne($incident->id)->status);
    }

    /** @dataProvider failureStageProvider */
    public function testRepairStartPersistenceFailureRollsBackDebit(string $stage): void
    {
        $this->stadium($this->_homeId);
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));

        $class = $stage === 'wallet' ? Team::class : StadiumDamageIncident::class;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $class::EVENT_BEFORE_UPDATE, $handler);
        try {
            try {
                $this->assertFalse(StadiumDamageService::startRepair($incident, StadiumDamageIncident::REPAIR_MODE_STANDARD));
            } catch (\RuntimeException) {
                // A failed write may surface as an exception, but cannot partially commit.
            }
        } finally {
            Event::off($class, $class::EVENT_BEFORE_UPDATE, $handler);
        }

        $this->assertSame(1000000, (int) Team::findOne($this->_homeId)->budget);
        $this->assertSame(StadiumDamageIncident::STATUS_ACTIVE, StadiumDamageIncident::findOne($incident->id)->status);
    }

    public static function failureStageProvider(): array
    {
        return [['wallet'], ['incident']];
    }

    public function testCheckAndCompleteRepairClearsTheIncidentOnlyOnce(): void
    {
        $this->stadium($this->_homeId);
        $incident = new StadiumDamageIncident(['team_id' => $this->_homeId, 'fixture_id' => 1, 'seats_damaged' => 50]);
        $this->assertTrue($incident->save(false));
        $this->assertTrue(StadiumDamageService::startRepair($incident, StadiumDamageIncident::REPAIR_MODE_URGENT));
        $this->assertFalse(StadiumDamageService::checkAndCompleteRepair($incident), 'timer not elapsed yet');

        StadiumDamageIncident::updateAll(['repair_ends_at' => time() - 1], ['id' => $incident->id]);
        $incident->refresh();

        $first = StadiumDamageIncident::findOne($incident->id);
        $second = StadiumDamageIncident::findOne($incident->id);
        $this->assertTrue(StadiumDamageService::checkAndCompleteRepair($first));
        $this->assertFalse(StadiumDamageService::checkAndCompleteRepair($second));
        $this->assertSame(StadiumDamageIncident::STATUS_REPAIRED, StadiumDamageIncident::findOne($incident->id)->status);
    }
}
