<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\TacticalTrainingHelper;

final class TacticalTrainingHelperTest extends \Codeception\Test\Unit
{
    /** @dataProvider markingProvider */
    public function testMarkingMultiplier(string $marking, string $lane, int $level, float $expected): void
    {
        $this->assertEqualsWithDelta(
            $expected,
            TacticalTrainingHelper::markingMultiplier($marking, $lane, $level),
            0.000001
        );
    }

    /** @return iterable<string,array{string,string,int,float}> */
    public static function markingProvider(): iterable
    {
        yield 'untrained man neutral' => ['man', 'C', 0, 1.0];
        yield 'trained man central' => ['man', 'C', 100, 1.10];
        yield 'trained man wide tradeoff' => ['man', 'L', 100, 0.96];
        yield 'trained zone central' => ['zone', 'C', 100, 1.02];
        yield 'trained zone wide' => ['zone', 'R', 100, 1.06];
        yield 'half-trained zone wide' => ['zone', 'R', 50, 1.03];
        yield 'level clamped' => ['man', 'C', 150, 1.10];
    }

    public function testDefaultPlanFillsBothIndependentPools(): void
    {
        $this->assertSame(TacticalTrainingHelper::FIELDS, array_keys(TacticalTrainingHelper::DEFAULT_PLAN));
        $this->assertSame([
            'focus' => 100,
            'organization' => 100,
        ], TacticalTrainingHelper::planTotals(TacticalTrainingHelper::DEFAULT_PLAN));
    }

    public function testPlanTotalsKeepFocusAndOrganizationIndependent(): void
    {
        $this->assertSame([
            'focus' => 80,
            'organization' => 75,
        ], TacticalTrainingHelper::planTotals([
            'pressing' => 40,
            'possesso' => 40,
            'marcatura_uomo' => 25,
            'marcatura_zona' => 25,
            'fuorigioco' => 25,
        ]));
    }

    /** @dataProvider organizationMaintenanceProvider */
    public function testOrganizationMaintenanceFollowsCurrentLevel(int $level, float $expected): void
    {
        $this->assertEqualsWithDelta(
            $expected,
            TacticalTrainingHelper::organizationMaintenance($level),
            0.000001
        );
    }

    /** @return iterable<string,array{int,float}> */
    public static function organizationMaintenanceProvider(): iterable
    {
        yield 'untrained' => [0, 15.0];
        yield 'developing' => [25, 20.0];
        yield 'established' => [50, 25.0];
        yield 'advanced' => [75, 30.0];
        yield 'mastery' => [100, 35.0];
    }

    public function testOrganizationAllocationAtMaintenanceIsStable(): void
    {
        $progress = TacticalTrainingHelper::organizationDailyProgress(75, 30, 90, 1.0);

        $this->assertSame('stable', $progress['phase']);
        $this->assertSame(0.0, $progress['delta']);
        $this->assertSame(75, $progress['limit']);
    }

    public function testOrganizationAllocationAboveMaintenanceGrows(): void
    {
        $progress = TacticalTrainingHelper::organizationDailyProgress(75, 40, 90, 1.0);

        $this->assertSame('consolidation', $progress['phase']);
        $this->assertGreaterThan(0.0, $progress['delta']);
        $this->assertSame(80, $progress['limit']);
    }

    public function testOrganizationAllocationBelowMaintenanceDecaysAtHighLevel(): void
    {
        $progress = TacticalTrainingHelper::organizationDailyProgress(100, 30, 90, 1.0);

        $this->assertSame('decay', $progress['phase']);
        $this->assertEqualsWithDelta(-0.079365, $progress['delta'], 0.000001);
        $this->assertSame(35.0, $progress['maintenance']);
    }

    public function testThirtyThirtyFortyCannotMaintainThreeMasteredSystems(): void
    {
        $deltas = array_map(
            static fn (int $allocation): float => TacticalTrainingHelper::organizationDailyProgress(
                100,
                $allocation,
                90,
                1.0
            )['delta'],
            [30, 30, 40]
        );

        $this->assertLessThan(0.0, $deltas[0]);
        $this->assertLessThan(0.0, $deltas[1]);
        $this->assertSame(0.0, $deltas[2]);
    }
}
