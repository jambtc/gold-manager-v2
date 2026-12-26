<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Stadium;

final class StadiumTest extends \Codeception\Test\Unit
{
    protected function _after(): void
    {
        putenv('GM_STADIUM_RENAME_COST');
        putenv('GM_STADIUM_RENAME_COOLDOWN_DAYS');
        putenv('GM_STADIUM_MAINTENANCE_PER_SEAT');
        putenv('GM_INFRA_REPAIR_COST_RATE');
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY');
        putenv('GM_INFRA_CONDITION_RECOVERY_PAID');
        putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD');
    }

    public function testPaidMaintenanceRecoversConditionWithoutAFailure(): void
    {
        putenv('GM_INFRA_CONDITION_RECOVERY_PAID');
        putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD');

        $stadium = new Stadium();
        $stadium->failure_active = 0;
        $stadium->condition = 60;
        verify($stadium->conditionAfterPaidMaintenance())->equals(65);

        $stadium->condition = 98;
        verify($stadium->conditionAfterPaidMaintenance())->equals(100);
    }

    public function testActiveFailureStopsRecoveryAtTheFailureThreshold(): void
    {
        putenv('GM_INFRA_CONDITION_RECOVERY_PAID');
        putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD');

        $stadium = new Stadium();
        $stadium->failure_active = 1;
        $stadium->condition = 40;
        verify($stadium->conditionAfterPaidMaintenance())->equals(45);

        $stadium->condition = 48;
        verify($stadium->conditionAfterPaidMaintenance())->equals(50);

        // Left above the threshold by the old rule: brought back to it.
        $stadium->condition = 100;
        verify($stadium->conditionAfterPaidMaintenance())->equals(50);
    }

    public function testFailureThresholdRespectsEnvOverride(): void
    {
        putenv('GM_INFRA_CONDITION_RECOVERY_PAID');
        putenv('GM_INFRA_FAILURE_CONDITION_THRESHOLD=70');

        $stadium = new Stadium();
        $stadium->failure_active = 1;
        $stadium->condition = 69;

        verify(Stadium::failureConditionThreshold())->equals(70);
        verify($stadium->conditionAfterPaidMaintenance())->equals(70);
    }

    public function testRenameCostDefaultsTo50000(): void
    {
        putenv('GM_STADIUM_RENAME_COST');

        verify((new Stadium())->renameCost())->equals(50000);
    }

    public function testRenameCostRespectsEnvOverride(): void
    {
        putenv('GM_STADIUM_RENAME_COST=12345');

        verify((new Stadium())->renameCost())->equals(12345);
    }

    public function testRenameCooldownDaysDefaultsTo30(): void
    {
        putenv('GM_STADIUM_RENAME_COOLDOWN_DAYS');

        verify((new Stadium())->renameCooldownDays())->equals(30);
    }

    public function testRenameCooldownDaysRespectsEnvOverride(): void
    {
        putenv('GM_STADIUM_RENAME_COOLDOWN_DAYS=7');

        verify((new Stadium())->renameCooldownDays())->equals(7);
    }

    public function testMaintenanceCostDefaultsToCapacityTimesTwo(): void
    {
        putenv('GM_STADIUM_MAINTENANCE_PER_SEAT');

        $stadium = new Stadium();
        $stadium->capacity = 10000;

        verify($stadium->maintenanceCost())->equals(20000);
    }

    public function testMaintenanceCostRespectsEnvOverride(): void
    {
        putenv('GM_STADIUM_MAINTENANCE_PER_SEAT=3');

        $stadium = new Stadium();
        $stadium->capacity = 10000;

        verify($stadium->maintenanceCost())->equals(30000);
    }

    public function testRepairCostDefaultsToHalfMaintenanceCost(): void
    {
        putenv('GM_STADIUM_MAINTENANCE_PER_SEAT');
        putenv('GM_INFRA_REPAIR_COST_RATE');

        $stadium = new Stadium();
        $stadium->capacity = 10000;

        verify($stadium->repairCost())->equals(10000);
    }

    public function testRepairCostRespectsEnvOverride(): void
    {
        putenv('GM_STADIUM_MAINTENANCE_PER_SEAT');
        putenv('GM_INFRA_REPAIR_COST_RATE=0.25');

        $stadium = new Stadium();
        $stadium->capacity = 10000;

        verify($stadium->repairCost())->equals(5000);
    }

    // Issue #77: the ticket-price preview (stadium.js) must apply the same multiplier
    // as calculateMatchRevenue(), so both quote the same estimate.
    public function testRevenueMultiplierIsOneWithoutAnActiveFailure(): void
    {
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY');

        $stadium = new Stadium();
        $stadium->failure_active = 0;

        verify($stadium->revenueMultiplier())->equals(1.0);
    }

    public function testRevenueMultiplierAppliesTheDefaultPenaltyWhenFailureIsActive(): void
    {
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY');

        $stadium = new Stadium();
        $stadium->failure_active = 1;

        verify($stadium->revenueMultiplier())->equals(0.75);
    }

    public function testRevenueMultiplierRespectsEnvOverrideWhenFailureIsActive(): void
    {
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY=0.4');

        $stadium = new Stadium();
        $stadium->failure_active = 1;

        verify($stadium->revenueMultiplier())->equals(0.6);
    }

    public function testCalculateMatchRevenueUsesTheSameMultiplier(): void
    {
        putenv('GM_STADIUM_FAILURE_REVENUE_PENALTY=0.4');

        $stadium = new Stadium();
        $stadium->capacity = 10000;
        $stadium->ticket_price = 15;
        $stadium->failure_active = 1;

        verify($stadium->calculateMatchRevenue(0.7))->equals((int) round(10000 * 0.7 * 15 * 0.6));
    }
}
