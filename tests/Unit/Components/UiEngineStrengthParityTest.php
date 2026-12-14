<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationStrengthHelper;
use app\components\StrengthProfileV2;

/**
 * SIP-0215 phase 6: the strength the UI shows must BE the strength the engine scores.
 * These tests exist to stop a second, parallel formula from creeping back in.
 */
final class UiEngineStrengthParityTest extends \Codeception\Test\Unit
{
    /**
     * @return array<string,mixed>
     */
    private function slot(
        string $expected,
        string $role,
        string $lane = 'C',
        string $foot = 'R',
        float $skill = 60.0,
        float $experience = 0.0
    ): array {
        return [
            'expected_role' => $expected,
            'player_role' => $role,
            'lane' => $lane,
            'foot' => $foot,
            'skills' => [
                'po' => $skill, 'df' => $skill, 'cn' => $skill, 'pa' => $skill,
                'rg' => $skill, 'tc' => $skill, 'tr' => $skill, 'cr' => $skill,
            ],
            'form' => 80.0,
            'freshness' => 80.0,
            'condition' => 80.0,
            'quadrant_bonus' => $experience,
            'cell_bonus' => 0.0,
        ];
    }

    public function testSlotBreakdownScoreMatchesTheAggregatedProfile(): void
    {
        // One outfield slot: the department average is that slot's score TIMES the SIP-0269
        // numerical-depth factor for a single occupant — both numbers are public (the diagnostic
        // 'depth' breakdown), so a divergence here still means evaluate() and slotBreakdown()
        // drifted apart with no second, hidden formula.
        $slot = $this->slot('DF', 'DF', 'L', 'L');
        $profile = StrengthProfileV2::evaluate([$slot], true);
        $breakdown = StrengthProfileV2::slotBreakdown($slot, true);
        $depthFactor = $profile['depth']['def']['depth_factor'];

        $this->assertEqualsWithDelta($profile['def']['overall'], $breakdown['score'] * $depthFactor, 0.001);
        // Lane L has exactly 1 occupant, matching its own reference (r=1) — depth factor is 1.0
        // there, so the lane value stays exact parity with the raw slot score.
        $this->assertEqualsWithDelta($profile['def']['l'], $breakdown['score'], 0.001);
    }

    public function testBreakdownFactorsReproduceTheScore(): void
    {
        $slot = $this->slot('MF', 'FW', 'R', 'L', 62.0, 3.0);
        $b = StrengthProfileV2::slotBreakdown($slot, true);

        $expected = (($b['base'] * $b['role_fit'] * $b['lane_fit'] * $b['lane_role_fit']) + $b['experience'])
            * $b['staff_multiplier'] * $b['readiness'];

        $this->assertEqualsWithDelta($expected, $b['score'], 0.001, 'the shown factors must explain the shown score');
    }

    public function testLaneFitIsVisibleAndAffectsTheScore(): void
    {
        // A left-footed player on the left lane vs the same player on the right.
        $left = StrengthProfileV2::slotBreakdown($this->slot('MF', 'MF', 'L', 'L'), true);
        $right = StrengthProfileV2::slotBreakdown($this->slot('MF', 'MF', 'R', 'L'), true);

        $this->assertNotEqualsWithDelta(
            $left['lane_fit'],
            $right['lane_fit'],
            0.001,
            'foot/lane must be a real, visible factor — this is what phase 6 had to expose'
        );
        $this->assertNotSame($left['score'], $right['score']);
    }

    public function testLiveAndBaseModesDifferOnlyByReadiness(): void
    {
        $slot = $this->slot('FW', 'FW');
        $live = StrengthProfileV2::slotBreakdown($slot, true);
        $base = StrengthProfileV2::slotBreakdown($slot, false);

        $this->assertSame(1.0, $base['readiness'], 'base strength must ignore readiness');
        $this->assertLessThan(1.0, $live['readiness'], 'form/freshness/condition below 100 must cost something');
        $this->assertGreaterThan($live['score'], $base['score']);
    }

    public function testInvalidLaneFallsBackToCentre(): void
    {
        $b = StrengthProfileV2::slotBreakdown($this->slot('DF', 'DF', 'X'), true);

        $this->assertSame('C', $b['lane']);
    }

    public function testStaffMultiplierIsAppliedOncePerDepartmentAndCapped(): void
    {
        $slot = $this->slot('DF', 'DF');
        $cap = (float) StrengthProfileV2::config()['staff']['technical_percent_cap'];
        // Deliberately over the cap: the shown multiplier must be the clamped one, or the
        // UI would promise a staff boost the engine never grants.
        $staff = ['technical_percent' => ['GK' => 0.0, 'DF' => $cap + 5.0, 'MF' => 0.0, 'FW' => 0.0]];

        $withStaff = StrengthProfileV2::slotBreakdown($slot, true, $staff);
        $without = StrengthProfileV2::slotBreakdown($slot, true, null);

        $this->assertEqualsWithDelta(1.0 + ($cap / 100.0), $withStaff['staff_multiplier'], 0.001);
        $this->assertEqualsWithDelta(1.00, $without['staff_multiplier'], 0.001);
        $this->assertGreaterThan($without['score'], $withStaff['score']);
    }

    public function testNormalizedStaffProfileIsAcceptedIdempotently(): void
    {
        // calculate() passes an already normalized profile down to slotBreakdown().
        $slot = $this->slot('MF', 'MF');
        $raw = ['technical_percent' => ['GK' => 0.0, 'DF' => 0.0, 'MF' => 8.0, 'FW' => 0.0]];

        $once = StrengthProfileV2::slotBreakdown($slot, true, $raw);
        $profile = StrengthProfileV2::evaluate([$slot], true, $raw);

        // SIP-0269: same single-occupant depth factor as the test above.
        $depthFactor = $profile['depth']['mid']['depth_factor'];
        $this->assertEqualsWithDelta($profile['mid']['overall'], $once['score'] * $depthFactor, 0.001);
    }

    public function testEmptyStrengthKeepsTheUiContract(): void
    {
        // Views read these keys unconditionally; a missing one is a fatal on an empty team.
        $ref = new \ReflectionMethod(FormationStrengthHelper::class, 'emptyStrength');
        $ref->setAccessible(true);
        $empty = $ref->invoke(null);

        foreach (['overall', 'dept', 'quadrant', 'starters', 'lane', 'shot', 'cross', 'mode', 'version', 'players'] as $key) {
            $this->assertArrayHasKey($key, $empty, $key);
        }
        foreach (['def', 'mid', 'att'] as $line) {
            foreach (['l', 'c', 'r', 'overall'] as $lane) {
                $this->assertArrayHasKey($lane, $empty['lane'][$line]);
            }
        }
        $this->assertSame(['GK', 'DF', 'MF', 'WG', 'FW'], array_keys($empty['dept']));
    }

    public function testFrozenEngineProfileKeepsExactKickoffValues(): void
    {
        $profile = [
            'version' => '2.2.0',
            'mode' => 'live',
            'starters' => 11,
            'gk' => 61.4,
            'def' => ['l' => 50.1, 'c' => 52.2, 'r' => 54.3, 'overall' => 52.2],
            'mid' => ['l' => 47.1, 'c' => 48.2, 'r' => 49.3, 'overall' => 48.2],
            'att' => ['l' => 55.1, 'c' => 57.2, 'r' => 59.3, 'overall' => 57.2],
            'shot' => 63.6,
            'cross' => 51.4,
            'overall' => 53.4,
        ];

        $ui = FormationStrengthHelper::fromEngineProfileV2($profile, 'kickoff');

        $this->assertSame(53, $ui['overall']);
        $this->assertSame(['GK' => 61, 'DF' => 52, 'MF' => 48, 'WG' => 0, 'FW' => 57], $ui['dept']);
        $this->assertSame(64, $ui['shot']);
        $this->assertSame(51, $ui['cross']);
        $this->assertSame('kickoff', $ui['mode']);
        $this->assertSame('2.2.0', $ui['version']);
    }
}
