<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\StrengthProfileV2;

/**
 * SIP-0215: the match style is a real lever again.
 *
 * It used to exist only in the UI formula deleted in phase 6, so the badge moved but the
 * match ignored it — an expectation the engine never honoured. No gate reads
 * `formation.tactic`, so the profile is the one place it can be applied without breaking
 * the "every modifier once" rule.
 */
final class StrengthStyleFitTest extends \Codeception\Test\Unit
{
    /**
     * @return array<int,array<string,mixed>>
     */
    private function eleven(): array
    {
        $slot = static fn(string $role, string $expected, string $lane): array => [
            'player_role' => $role,
            'expected_role' => $expected,
            'lane' => $lane,
            'foot' => 'R',
            'skills' => [
                'po' => 60, 'df' => 60, 'cn' => 60, 'pa' => 60,
                'rg' => 60, 'tc' => 60, 'tr' => 60, 'cr' => 60,
            ],
            'form' => 100, 'freshness' => 100, 'condition' => 100,
        ];

        $slots = [$slot('GK', 'GK', 'C')];
        foreach (['L', 'C', 'C', 'R'] as $lane) {
            $slots[] = $slot('DF', 'DF', $lane);
        }
        foreach (['L', 'C', 'C', 'R'] as $lane) {
            $slots[] = $slot('MF', 'MF', $lane);
        }
        $slots[] = $slot('FW', 'FW', 'C');
        $slots[] = $slot('FW', 'FW', 'C');

        return $slots;
    }

    public function testDefensiveStyleTradesAttackForDefence(): void
    {
        $balanced = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced');
        $ultraDef = StrengthProfileV2::evaluate($this->eleven(), false, null, 'ultra_defensive');

        // The whole point of the lever: weak defenders + strong attack can be rebalanced.
        $this->assertGreaterThan($balanced['def']['overall'], $ultraDef['def']['overall']);
        $this->assertLessThan($balanced['att']['overall'], $ultraDef['att']['overall']);
        $this->assertGreaterThan($balanced['gk'], $ultraDef['gk']);
    }

    public function testOffensiveStyleTradesDefenceForAttack(): void
    {
        $balanced = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced');
        $ultraOff = StrengthProfileV2::evaluate($this->eleven(), false, null, 'ultra_offensive');

        $this->assertGreaterThan($balanced['att']['overall'], $ultraOff['att']['overall']);
        $this->assertLessThan($balanced['def']['overall'], $ultraOff['def']['overall']);
    }

    public function testStyleIsATradeNotAFreeBoost(): void
    {
        // Overall must stay close: the style redistributes, it does not hand out strength.
        $balanced = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced')['overall'];
        foreach (['ultra_defensive', 'ultra_offensive', 'all_out_attack'] as $style) {
            $overall = StrengthProfileV2::evaluate($this->eleven(), false, null, $style)['overall'];
            $this->assertEqualsWithDelta(
                $balanced,
                $overall,
                $balanced * 0.05,
                "{$style} must not move the overall more than 5%"
            );
        }
    }

    public function testStyleScalesMonotonically(): void
    {
        $order = ['ultra_defensive', 'very_defensive', 'defensive', 'balanced', 'offensive', 'very_offensive', 'ultra_offensive'];
        $previousDef = null;
        $previousAtt = null;
        foreach ($order as $style) {
            $p = StrengthProfileV2::evaluate($this->eleven(), false, null, $style);
            if ($previousDef !== null) {
                $this->assertLessThan($previousDef, $p['def']['overall'], "{$style}: defence must keep falling");
                $this->assertGreaterThan($previousAtt, $p['att']['overall'], "{$style}: attack must keep rising");
            }
            $previousDef = $p['def']['overall'];
            $previousAtt = $p['att']['overall'];
        }
    }

    public function testBalancedIsNeutralAndIsTheDefault(): void
    {
        $explicit = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced');
        $default = StrengthProfileV2::evaluate($this->eleven(), false);

        $this->assertSame($explicit, $default, 'the default must be the neutral style');
        foreach (StrengthProfileV2::config()['style_fit']['balanced'] as $role => $value) {
            $this->assertSame(1.0, $value, "{$role} must be neutral when balanced");
        }
    }

    public function testUnknownStyleFallsBackToNeutral(): void
    {
        // A style the contract does not know must never silently skew a match.
        $balanced = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced');

        $this->assertSame($balanced, StrengthProfileV2::evaluate($this->eleven(), false, null, 'nonsense'));
        $this->assertSame($balanced, StrengthProfileV2::evaluate($this->eleven(), false, null, ''));
    }

    public function testStyleAlsoMovesShotAndCross(): void
    {
        // Parked in defence, the forwards' shooting must drop too: a style that spared the
        // shot would leave the lever half applied.
        $balanced = StrengthProfileV2::evaluate($this->eleven(), false, null, 'balanced');
        $ultraDef = StrengthProfileV2::evaluate($this->eleven(), false, null, 'ultra_defensive');

        $this->assertLessThan($balanced['shot'], $ultraDef['shot']);
        $this->assertLessThan($balanced['cross'], $ultraDef['cross']);
    }

    public function testEveryContractStyleCoversEveryDepartment(): void
    {
        foreach (StrengthProfileV2::config()['style_fit'] as $style => $roles) {
            foreach (['GK', 'DF', 'MF', 'FW'] as $role) {
                $this->assertArrayHasKey($role, $roles, "{$style} misses {$role}");
            }
        }
    }
}
