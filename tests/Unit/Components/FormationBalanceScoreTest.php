<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\FormationAutoHelper;

/**
 * SIP-0241 — the best-lineup score rewards balance: a strong-attack / weak-defence lineup no
 * longer outscores a balanced one of similar overall strength.
 */
final class FormationBalanceScoreTest extends \Codeception\Test\Unit
{
    private function strength(int $gk, int $df, int $mf, int $fw): array
    {
        return ['dept' => ['GK' => $gk, 'DF' => $df, 'MF' => $mf, 'FW' => $fw], 'starters' => 11];
    }

    public function testBalancedBeatsAttackHeavyLineup(): void
    {
        // User example: 4-5-1 (DF40/MF55/FW63) vs 4-3-3 (DF50/MF52/FW58).
        $attackHeavy = FormationAutoHelper::finalFormationScore($this->strength(60, 40, 55, 63));
        $balanced    = FormationAutoHelper::finalFormationScore($this->strength(60, 50, 52, 58));

        $this->assertGreaterThan($attackHeavy, $balanced, '4-3-3 balanced must beat 4-5-1 attack-heavy');
    }

    public function testBalancedBeatsUltraOffensiveOfHigherRawStrength(): void
    {
        // User example: ultra-offensive GK60/DF49/MF58/FW64 vs balanced GK67/DF55/MF55/FW57.
        $ultra    = FormationAutoHelper::finalFormationScore($this->strength(60, 49, 58, 64));
        $balanced = FormationAutoHelper::finalFormationScore($this->strength(67, 55, 55, 57));

        $this->assertGreaterThan($ultra, $balanced, 'a solid defence beats a bigger but leaky attack');
    }

    public function testDefensiveVulnerabilityPenaltyScalesWithGap(): void
    {
        // Defence lagging the offensive push is penalised; keeping up is not.
        $leaky = FormationAutoHelper::defensiveVulnerabilityPenalty($this->strength(60, 40, 60, 64));
        $solid = FormationAutoHelper::defensiveVulnerabilityPenalty($this->strength(60, 62, 60, 58));

        $this->assertGreaterThan(0.0, $leaky);
        $this->assertSame(0.0, $solid, 'no penalty when the defence keeps up with the attack');
    }

    public function testBalanceGapExcludesGoalkeeper(): void
    {
        // A high GK must not create a spurious gap when the outfield is even.
        $this->assertSame(0.0, FormationAutoHelper::balanceGap($this->strength(80, 55, 55, 55)));
    }
}
