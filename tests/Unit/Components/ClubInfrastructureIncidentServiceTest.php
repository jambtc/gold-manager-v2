<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ClubInfrastructureIncidentService;
use app\models\ClubInfrastructure;
use app\models\ClubInfrastructureIncident;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\Transaction;

/**
 * SIP-0289 DEP-11.B: extraordinary-event catalog for the 12 non-stadium
 * ClubInfrastructure types (weather/equipment/water). The weekly roll
 * (ClubInfrastructure::maybeRollIncident(), called from applyWeeklyMaintenance())
 * is probabilistic, so only its deterministic gates are asserted exactly; the
 * probability itself is checked statistically over many trials — same convention
 * as StadiumDamageServiceTest (DEP-10).
 */
final class ClubInfrastructureIncidentServiceTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $team = new Team(['name' => 'InfraIncident-' . bin2hex(random_bytes(4)), 'is_cpu' => 1, 'budget' => 1000000]);
        $this->assertTrue($team->save(false));
        $this->_teamId = (int) $team->id;
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function building(string $type, int $level, int $condition = 100): ClubInfrastructure
    {
        $building = new ClubInfrastructure(['team_id' => $this->_teamId, 'type' => $type, 'level' => $level, 'condition' => $condition]);
        $this->assertTrue($building->save(false));
        return $building;
    }

    public function testCategoryAssignmentCoversAllThirteenTypesWithoutOverlap(): void
    {
        $byCategory = [ClubInfrastructureIncident::CATEGORY_WEATHER => 0, ClubInfrastructureIncident::CATEGORY_EQUIPMENT => 0, ClubInfrastructureIncident::CATEGORY_WATER => 0];
        foreach (ClubInfrastructure::ALL_TYPES as $type) {
            $category = ClubInfrastructureIncident::categoryForType($type);
            $this->assertNotNull($category, "type {$type} has no category");
            $this->assertContains($category, ClubInfrastructureIncident::CATEGORIES);
            $byCategory[$category]++;
        }
        $this->assertSame(13, array_sum($byCategory));
        $this->assertSame(2, $byCategory[ClubInfrastructureIncident::CATEGORY_WEATHER]);
        $this->assertSame(5, $byCategory[ClubInfrastructureIncident::CATEGORY_EQUIPMENT]);
        $this->assertSame(6, $byCategory[ClubInfrastructureIncident::CATEGORY_WATER]);
    }

    public function testNoIncidentIsRolledWhenFailureActiveAlreadyOwnsTheMutex(): void
    {
        $team = Team::findOne($this->_teamId);
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1, 0);
        $building->failure_active = 1;
        $building->save(false);

        for ($i = 0; $i < 50; $i++) {
            $building->refresh();
            $building->applyWeeklyMaintenance($team);
        }

        $this->assertSame(0, (int) ClubInfrastructureIncident::find()->where(['club_infrastructure_id' => $building->id])->count());
    }

    /**
     * applyWeeklyMaintenance() adjusts condition (+5 paid / -15 unpaid, clamped) BEFORE
     * rolling, and maybeRollFailure() (the old neglect-only mechanic) is NOT gated out
     * until condition reaches 50+ — so a naive loop that just repeats applyWeeklyMaintenance
     * drifts condition and lets the OLD mechanic contaminate what should be an isolated
     * measurement of the NEW independent roll. Each trial below explicitly re-pins both
     * condition and team budget first, so every call starts from the same known state and
     * exercises maybeRollIncident() at a fixed, intended condition.
     */
    public function testIndependentBaseRiskExistsEvenAtPerfectCondition(): void
    {
        $team = Team::findOne($this->_teamId);
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1, 95);

        $triggered = 0;
        $trials = 4000;
        for ($i = 0; $i < $trials; $i++) {
            ClubInfrastructureIncident::deleteAll(['club_infrastructure_id' => $building->id]);
            $building->failure_active = 0;
            $building->condition = 95; // +5 on payment => rolls at exactly 100.
            $building->save(false);
            Team::updateAll(['budget' => 1000000], ['id' => $this->_teamId]);
            $team->budget = 1000000;
            $building->applyWeeklyMaintenance($team);
            if ((int) $building->failure_active === 1) {
                $triggered++;
            }
        }

        $rate = $triggered / $trials;
        // Documented base rate at condition=100 is exactly 2%; generous band to avoid flakes.
        $this->assertGreaterThan(0.01, $rate, "observed rate {$rate}");
        $this->assertLessThan(0.04, $rate, "observed rate {$rate}");
    }

    public function testRiskIsHigherAtZeroConditionThanAtPerfectCondition(): void
    {
        // At condition=0 the OLD neglect-only maybeRollFailure() would itself fire with
        // ~100% chance (pointsBelow=50 * 0.02 = 1.0), which would swamp any attempt to
        // measure the NEW independent mechanic in isolation. Disabling the old mechanic's
        // threshold for the duration of this test isolates exactly what this test is meant
        // to check: the new mechanic's own condition-dependent curve, as documented in
        // SIP-0289 DEP-11.B. Uses -1, not 0: the model reads it as `getenv(...) ?: 50`, and
        // PHP's `?:` treats the string "0" as falsy, which would silently fall back to the
        // real default of 50 instead of disabling it.
        putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD=-1');
        try {
            $team = Team::findOne($this->_teamId);
            $good = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1, 95);
            $bad = $this->building(ClubInfrastructure::TYPE_PHYSIO_ROOM, 1, 15);

            $trials = 4000;
            $goodTriggered = 0;
            $badTriggered = 0;
            for ($i = 0; $i < $trials; $i++) {
                ClubInfrastructureIncident::deleteAll(['club_infrastructure_id' => [$good->id, $bad->id]]);
                $good->failure_active = 0; $good->condition = 95; $good->save(false); // +5 paid => rolls at 100.
                $bad->failure_active = 0; $bad->condition = 15; $bad->save(false); // -15 unpaid => rolls at 0.

                Team::updateAll(['budget' => 1000000], ['id' => $this->_teamId]);
                $team->budget = 1000000;
                $good->applyWeeklyMaintenance($team);

                Team::updateAll(['budget' => 0], ['id' => $this->_teamId]); // force the unpaid branch for $bad.
                $team->budget = 0;
                $bad->applyWeeklyMaintenance($team);

                if ((int) $good->failure_active === 1) { $goodTriggered++; }
                if ((int) $bad->failure_active === 1) { $badTriggered++; }
            }

            $goodRate = $goodTriggered / $trials;
            $badRate = $badTriggered / $trials;
            $this->assertGreaterThan($goodRate, $badRate, "good={$goodRate} bad={$badRate}");
            // Documented cap at condition=0 is 4.4%; generous band around it.
            $this->assertGreaterThan(0.03, $badRate, "observed rate {$badRate}");
            $this->assertLessThan(0.06, $badRate, "observed rate {$badRate}");
        } finally {
            putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD');
        }
    }

    public function testQuoteRepairAppliesModeMultipliersToTheSameBaseCost(): void
    {
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));

        $economy = ClubInfrastructureIncidentService::quoteRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_ECONOMY);
        $standard = ClubInfrastructureIncidentService::quoteRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_STANDARD);
        $urgent = ClubInfrastructureIncidentService::quoteRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_URGENT);

        $this->assertSame(2000, $economy['cost']);
        $this->assertSame((int) round(2000 * 1.3), $standard['cost']);
        $this->assertSame((int) round(2000 * 1.8), $urgent['cost']);
        $this->assertLessThan($economy['days'], $urgent['days']);
        $this->assertLessThanOrEqual($economy['days'], $standard['days']);
    }

    public function testStartRepairDebitsBudgetAndSchedulesCompletion(): void
    {
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));
        $quote = ClubInfrastructureIncidentService::quoteRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_STANDARD);

        $this->assertTrue(ClubInfrastructureIncidentService::startRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_STANDARD));

        $this->assertSame(ClubInfrastructureIncident::STATUS_REPAIRING, $incident->status);
        $this->assertSame($quote['cost'], (int) $incident->repair_cost);
        $this->assertSame(1000000 - $quote['cost'], (int) Team::findOne($this->_teamId)->budget);
        $this->assertNotNull($incident->repair_ends_at);
    }

    public function testStaleDoubleStartRepairCannotDoubleCharge(): void
    {
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));
        $first = ClubInfrastructureIncident::findOne($incident->id);
        $second = ClubInfrastructureIncident::findOne($incident->id);

        $this->assertTrue(ClubInfrastructureIncidentService::startRepair($first, ClubInfrastructureIncident::REPAIR_MODE_ECONOMY));
        $this->assertFalse(ClubInfrastructureIncidentService::startRepair($second, ClubInfrastructureIncident::REPAIR_MODE_URGENT));

        $quote = ClubInfrastructureIncidentService::quoteRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_ECONOMY);
        $this->assertSame(1000000 - $quote['cost'], (int) Team::findOne($this->_teamId)->budget);
    }

    public function testInsufficientBudgetRejectsRepairStart(): void
    {
        Team::updateAll(['budget' => 0], ['id' => $this->_teamId]);
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));

        $this->assertFalse(ClubInfrastructureIncidentService::startRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_URGENT));
        $this->assertSame(ClubInfrastructureIncident::STATUS_ACTIVE, ClubInfrastructureIncident::findOne($incident->id)->status);
    }

    /** @dataProvider failureStageProvider */
    public function testRepairStartPersistenceFailureRollsBackDebit(string $stage): void
    {
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));

        $class = $stage === 'wallet' ? Team::class : ClubInfrastructureIncident::class;
        $handler = static function (ModelEvent $event): void {
            $event->isValid = false;
        };
        Event::on($class, $class::EVENT_BEFORE_UPDATE, $handler);
        try {
            try {
                $this->assertFalse(ClubInfrastructureIncidentService::startRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_STANDARD));
            } catch (\RuntimeException) {
                // A failed write may surface as an exception, but cannot partially commit.
            }
        } finally {
            Event::off($class, $class::EVENT_BEFORE_UPDATE, $handler);
        }

        $this->assertSame(1000000, (int) Team::findOne($this->_teamId)->budget);
        $this->assertSame(ClubInfrastructureIncident::STATUS_ACTIVE, ClubInfrastructureIncident::findOne($incident->id)->status);
    }

    public static function failureStageProvider(): array
    {
        return [['wallet'], ['incident']];
    }

    public function testCheckAndCompleteRepairClearsTheIncidentAndTheBuildingsFailureFlag(): void
    {
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $building->failure_active = 1;
        $building->save(false);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));
        $this->assertTrue(ClubInfrastructureIncidentService::startRepair($incident, ClubInfrastructureIncident::REPAIR_MODE_URGENT));
        $this->assertFalse(ClubInfrastructureIncidentService::checkAndCompleteRepair($incident), 'timer not elapsed yet');

        ClubInfrastructureIncident::updateAll(['repair_ends_at' => time() - 1], ['id' => $incident->id]);
        $incident->refresh();

        $this->assertTrue(ClubInfrastructureIncidentService::checkAndCompleteRepair($incident));
        $this->assertSame(ClubInfrastructureIncident::STATUS_REPAIRED, $incident->status);
        $this->assertSame(0, (int) ClubInfrastructure::findOne($building->id)->failure_active);
        $this->assertFalse(ClubInfrastructureIncidentService::checkAndCompleteRepair($incident), 'already repaired, no second completion');
    }

    public function testLegacyNeglectRepairRefusesWhenAnIncidentOwnsTheFailureFlag(): void
    {
        $team = Team::findOne($this->_teamId);
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1);
        $building->failure_active = 1;
        $building->save(false);
        $incident = new ClubInfrastructureIncident(['club_infrastructure_id' => $building->id, 'team_id' => $this->_teamId,
            'category' => ClubInfrastructureIncident::CATEGORY_EQUIPMENT, 'base_cost' => 2000, 'base_days' => 5]);
        $this->assertTrue($incident->save(false));

        // Must NOT be payable through the old flat 50%-of-maintenance neglect repair —
        // that would be a much cheaper unintended bypass of the new repair-mode flow.
        $this->assertFalse($building->repair($team));
        $this->assertSame(1, (int) ClubInfrastructure::findOne($building->id)->failure_active);
        $this->assertSame(1000000, (int) Team::findOne($this->_teamId)->budget);
    }

    public function testLegacyNeglectRepairStillWorksWithoutAnIncident(): void
    {
        $team = Team::findOne($this->_teamId);
        $building = $this->building(ClubInfrastructure::TYPE_MEDICAL_CENTER, 1, 10);
        $building->failure_active = 1;
        $building->save(false);

        $this->assertTrue($building->repair($team));
        $this->assertSame(0, (int) ClubInfrastructure::findOne($building->id)->failure_active);
    }
}
