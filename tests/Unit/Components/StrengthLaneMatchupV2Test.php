<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\MatchEngine;
use app\components\StrengthLaneMatchupV2;
use app\components\StrengthProfileV2;

final class StrengthLaneMatchupV2Test extends \Codeception\Test\Unit
{
    public function testSharedGoldenCases(): void
    {
        $path = dirname(__DIR__, 3) . '/resources/strength/lane-matchup-v2-golden.json';
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach ($fixture['cases'] as $case) {
            $actual = StrengthLaneMatchupV2::evaluate(
                $case['attacker'],
                $case['defender'],
                (string) ($case['focus_tactic'] ?? ''),
                (float) ($case['focus_level'] ?? 0.0)
            );
            $this->assertValues(
                $case['expected'],
                $actual,
                (float) $fixture['tolerance'],
                (string) $case['name']
            );
        }
    }

    public function testSelectionProbabilitiesStayBoundedAndSumToOneHundred(): void
    {
        $matchup = StrengthLaneMatchupV2::evaluate(
            ['mid' => ['l' => 99, 'c' => 1, 'r' => 1], 'att' => []],
            ['mid' => ['l' => 99, 'c' => 1, 'r' => 1], 'def' => []]
        );

        $sum = 0.0;
        foreach ($matchup['mid'] as $lane) {
            $probability = (float) $lane['selection_probability'];
            $this->assertGreaterThanOrEqual(20.0, $probability);
            $this->assertLessThanOrEqual(60.0, $probability);
            $sum += $probability;
        }
        $this->assertEqualsWithDelta(100.0, $sum, 0.000001);
    }

    public function testSelectionContractCanPreserveExactTotal(): void
    {
        $config = StrengthProfileV2::config()['lane_matchup'];
        $floor = (float) $config['selection_floor_percent'];
        $cap = (float) $config['selection_cap_percent'];

        $this->assertGreaterThanOrEqual(0.0, $floor);
        $this->assertLessThanOrEqual(100.0 / 3.0, $floor);
        $this->assertGreaterThanOrEqual($floor, $cap);
        $this->assertGreaterThanOrEqual(100.0 - (2.0 * $floor), $cap);
        $this->assertLessThanOrEqual(100.0, $cap);
    }

    public function testPhpMatchEngineExposesDiagnosticLaneMatchup(): void
    {
        $actual = (new MatchEngine())->diagnosticStrengthLaneMatchupV2(
            ['mid' => ['l' => 60, 'c' => 30, 'r' => 10], 'att' => ['l' => 70, 'c' => 50, 'r' => 20]],
            ['mid' => ['l' => 20, 'c' => 30, 'r' => 40], 'def' => ['l' => 80, 'c' => 50, 'r' => 35]]
        );

        $this->assertSame('r', $actual['mid']['l']['defending_lane']);
        $this->assertSame(40.0, $actual['mid']['l']['selection_probability']);
        $this->assertSame(2.0, $actual['attack']['l']['ratio']);
    }

    private function assertValues(array $expected, array $actual, float $tolerance, string $path): void
    {
        foreach ($expected as $key => $expectedValue) {
            $currentPath = $path . '.' . $key;
            $this->assertArrayHasKey($key, $actual, $currentPath);
            if (is_array($expectedValue)) {
                $this->assertValues($expectedValue, $actual[$key], $tolerance, $currentPath);
            } elseif (is_int($expectedValue) || is_float($expectedValue)) {
                $this->assertEqualsWithDelta((float) $expectedValue, (float) $actual[$key], $tolerance, $currentPath);
            } else {
                $this->assertSame($expectedValue, $actual[$key], $currentPath);
            }
        }
    }
}
