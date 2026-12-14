<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;

final class MatchEngineStaffParityTest extends \Codeception\Test\Unit
{
    public function testTechnicalProfileMapsToOneEngineDepartmentOnly(): void
    {
        $engine = $this->engine();
        $totals = [
            'po' => 100, 'df' => 100, 'cn' => 100, 'rg' => 100, 'pa' => 100,
            'cr' => 100, 'tc' => 100, 'tr' => 100,
            'at_L' => 100, 'at_C' => 100, 'at_R' => 100,
        ];
        $staff = ['technical_percent' => ['GK' => 2, 'DF' => 3, 'MF' => 4, 'FW' => 5]];

        $actual = $engine->applyProfile($totals, $staff);

        $this->assertSame(102, $actual['po']);
        $this->assertSame(103, $actual['df']);
        foreach (['cn', 'rg', 'pa'] as $key) {
            $this->assertSame(104, $actual[$key], $key);
        }
        foreach (['cr', 'tc', 'tr', 'at_L', 'at_C', 'at_R'] as $key) {
            $this->assertSame(105, $actual[$key], $key);
        }
    }

    public function testCoachStyleIsAppliedOnceAtItsPhaseGate(): void
    {
        $engine = $this->engine();
        $base = ['def_mult' => 1.2, 'mid_mult' => 1.1, 'attack_mult' => 0.9];
        $staff = ['gate' => ['GK' => 1, 'DF' => 1.05, 'MF' => 1, 'FW' => 0.97]];

        $actual = $engine->applyGate($base, $staff);

        $this->assertEqualsWithDelta(1.26, $actual['def_mult'], 0.000001);
        $this->assertEqualsWithDelta(1.1, $actual['mid_mult'], 0.000001);
        $this->assertEqualsWithDelta(0.873, $actual['attack_mult'], 0.000001);
    }

    private function engine(): object
    {
        return new class extends MatchEngine {
            public function applyProfile(array $totals, array $profile): array
            {
                return $this->applyStaffProfileToTotals($totals, $profile);
            }

            public function applyGate(array $profile, array $staff): array
            {
                return $this->applyStaffGateToTacticProfile($profile, $staff);
            }
        };
    }
}
