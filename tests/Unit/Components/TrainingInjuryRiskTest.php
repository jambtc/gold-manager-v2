<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PhysicalHelper;

/**
 * SIP-0209 #4: training injury risk scales with GYM load and is mitigated by
 * the physio room. Pure function — no DB.
 */
final class TrainingInjuryRiskTest extends \Codeception\Test\Unit
{
    public function testNoRiskAtOrBelowHalfLoad(): void
    {
        $this->assertSame(0.0, PhysicalHelper::trainingInjuryRisk(0));
        $this->assertSame(0.0, PhysicalHelper::trainingInjuryRisk(50));
    }

    public function testRiskRampsAboveHalfLoad(): void
    {
        // load 75 → over 25 → (25/50)*0.03 = 0.015
        $this->assertEqualsWithDelta(0.015, PhysicalHelper::trainingInjuryRisk(75), 0.0001);
    }

    public function testMaxRiskAtFullLoad(): void
    {
        // load 100 → over 50 → 0.03/day
        $this->assertEqualsWithDelta(0.03, PhysicalHelper::trainingInjuryRisk(100), 0.0001);
    }

    public function testRiskIsMonotonic(): void
    {
        $this->assertGreaterThan(
            PhysicalHelper::trainingInjuryRisk(60),
            PhysicalHelper::trainingInjuryRisk(90)
        );
    }

    public function testPhysioMitigationReducesRisk(): void
    {
        $base = PhysicalHelper::trainingInjuryRisk(100, 0.0);
        $mitig = PhysicalHelper::trainingInjuryRisk(100, 0.5);
        $this->assertEqualsWithDelta($base * 0.5, $mitig, 0.0001);
    }

    public function testFullMitigationZeroesRisk(): void
    {
        $this->assertSame(0.0, PhysicalHelper::trainingInjuryRisk(100, 1.0));
    }

    public function testMitigationClampedToOne(): void
    {
        // over-provisioned prevention must not flip the sign of the risk.
        $this->assertSame(0.0, PhysicalHelper::trainingInjuryRisk(100, 5.0));
    }

    public function testLoadClampedAtHundred(): void
    {
        $this->assertEqualsWithDelta(0.03, PhysicalHelper::trainingInjuryRisk(200), 0.0001);
    }
}
