<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\PlayerPositionFitHelper;
use app\components\PitchZoneHelper;
use app\models\Player;

/**
 * SIP-0144 — Formation position-fit bar normalisation.
 */
final class PlayerPositionFitHelperTest extends \Codeception\Test\Unit
{
    // ── helpers ───────────────────────────────────────────────────────────────

    /**
     * Build a mock Player whose getOverallForPosition() returns a
     * predictable value based on the engine zone passed in.
     *
     * Approach: set skill attributes so that getOverallForPosition()
     * gives GK_ZONE a high value for a GK and low for outfield.
     * For simplicity we inject values directly via setAttributes.
     */
    private function makeGk(int $skill = 70): Player
    {
        $p = new Player();
        $p->position   = 'GK';
        $p->skill_po   = $skill;
        $p->skill_df   = 10;
        $p->skill_cn   = 10;
        $p->skill_pa   = 10;
        $p->skill_rg   = 10;
        $p->skill_cr   = 10;
        $p->skill_tc   = 10;
        $p->skill_tr   = 10;
        $p->skill_cp   = 5;
        $p->experience = 10;
        $p->foot       = 'R';
        $p->general_skill = $skill;
        return $p;
    }

    private function makeFw(int $tr = 75, int $df = 15): Player
    {
        $p = new Player();
        $p->position   = 'FW';
        $p->skill_po   = 10;
        $p->skill_df   = $df;
        $p->skill_cn   = 20;
        $p->skill_pa   = 25;
        $p->skill_rg   = 20;
        $p->skill_cr   = 30;
        $p->skill_tc   = 60;
        $p->skill_tr   = $tr;
        $p->skill_cp   = 10;
        $p->experience = 15;
        $p->foot       = 'R';
        $p->general_skill = (int) round(($p->skill_po + $p->skill_df + $p->skill_cn + $p->skill_pa +
            $p->skill_rg + $p->skill_cr + $p->skill_tc + $p->skill_tr) / 8);
        return $p;
    }

    // ── fitData ───────────────────────────────────────────────────────────────

    public function testFitPercentIsClamped0To100(): void
    {
        $p   = $this->makeFw();
        $dz  = 4; // arbitrary outfield zone
        $fit = PlayerPositionFitHelper::fitData($p, $dz);
        $this->assertGreaterThanOrEqual(0, $fit['percent']);
        $this->assertLessThanOrEqual(100, $fit['percent']);
    }

    public function testMaxOverallZoneGives100Percent(): void
    {
        $p = $this->makeFw();

        // Find the display zone with the highest score for this player
        $best = null; $bestScore = PHP_INT_MIN;
        foreach (array_merge(range(1, 63), [PitchZoneHelper::DISPLAY_GK_ZONE]) as $dz) {
            $ez = PitchZoneHelper::normalizeDisplayZone($dz);
            $sc = $p->getOverallForPosition($ez);
            if ($sc > $bestScore) { $bestScore = $sc; $best = $dz; }
        }

        $fit = PlayerPositionFitHelper::fitData($p, $best);
        $this->assertSame(100, $fit['percent'], 'Best zone must give 100%');
    }

    public function testMinOverallZoneGives0Percent(): void
    {
        $p = $this->makeFw();

        // Find the display zone with the lowest score
        $worst = null; $worstScore = PHP_INT_MAX;
        foreach (array_merge(range(1, 63), [PitchZoneHelper::DISPLAY_GK_ZONE]) as $dz) {
            $ez = PitchZoneHelper::normalizeDisplayZone($dz);
            $sc = $p->getOverallForPosition($ez);
            if ($sc < $worstScore) { $worstScore = $sc; $worst = $dz; }
        }

        $fit = PlayerPositionFitHelper::fitData($p, $worst);
        $this->assertSame(0, $fit['percent'], 'Worst zone must give 0%');
    }

    public function testMaxEqualsMinReturns100(): void
    {
        // Craft a player where all skills are equal so all zone scores converge
        $p = new Player();
        $p->position   = 'MF';
        foreach (['skill_po','skill_df','skill_cn','skill_pa','skill_rg','skill_cr','skill_tc','skill_tr','skill_cp'] as $s) {
            $p->$s = 50;
        }
        $p->experience = 0;
        $p->foot       = 'LR';
        $p->general_skill = 50;

        $fit = PlayerPositionFitHelper::fitData($p, 32);
        $this->assertSame(100, $fit['percent'], 'Equal scores must return 100%');
    }

    public function testGkInGkZoneGetsHighFit(): void
    {
        $p   = $this->makeGk(80);
        $fit = PlayerPositionFitHelper::fitData($p, PitchZoneHelper::DISPLAY_GK_ZONE);
        $this->assertGreaterThanOrEqual(90, $fit['percent'], 'GK in GK zone should have high fit');
    }

    public function testFitDataKeysPresent(): void
    {
        $p   = $this->makeFw();
        $fit = PlayerPositionFitHelper::fitData($p, 4);
        $this->assertArrayHasKey('percent', $fit);
        $this->assertArrayHasKey('current', $fit);
        $this->assertArrayHasKey('min', $fit);
        $this->assertArrayHasKey('max', $fit);
        $this->assertArrayHasKey('best_zone', $fit);
    }

    public function testCurrentBetweenMinAndMax(): void
    {
        $p   = $this->makeFw();
        $fit = PlayerPositionFitHelper::fitData($p, 18);
        $this->assertGreaterThanOrEqual($fit['min'], $fit['current']);
        $this->assertLessThanOrEqual($fit['max'], $fit['current']);
    }
}
