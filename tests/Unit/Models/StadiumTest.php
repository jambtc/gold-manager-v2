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
}
