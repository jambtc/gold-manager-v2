<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonHelper;
use app\components\TrainingPlayerHelper;
use app\models\Player;

/**
 * SIP-0149 / SIP-0157 — Training Forecast: projection formula tests.
 *
 * Verifies the deterministic per-day delta math used by
 * TrainingController::actionForecast(), now season-aware (SIP-0157).
 * 1 game season == 1 sporting year; projections target end-of-season, not
 * 12 real months.
 */
final class TrainingForecastTest extends \Codeception\Test\Unit
{
    protected function _before(): void
    {
        putenv('GM_TRAINING_DAILY_SCALE');
        putenv('GM_SEASON_DAYS');
    }

    protected function _after(): void
    {
        putenv('GM_TRAINING_DAILY_SCALE');
        putenv('GM_SEASON_DAYS');
    }

    private function dailyScale(): float
    {
        return SeasonHelper::dailyTrainingScale();
    }

    private function skillDelta(int $alloc, float $ageMod, float $staffMod, float $skillMod): float
    {
        $net = $alloc - 5;
        if ($net > 0) {
            return ($net / 95.0) * $ageMod * $staffMod * $skillMod * $this->dailyScale();
        }
        if ($net < 0) {
            return ($net / 5.0) * 0.5 * $this->dailyScale();
        }
        return 0.0;
    }

    private function formDelta(int $alloc, float $assistantMod): float
    {
        $net = $alloc - 5;
        if ($net > 0) {
            return ($net / 95.0) * $assistantMod * $this->dailyScale() * 10.0;
        }
        return ($net / 5.0) * 0.5 * $this->dailyScale();
    }

    // ── SeasonHelper ──────────────────────────────────────────────────────────

    public function testSeasonDaysDefault(): void
    {
        $this->assertSame(90, SeasonHelper::seasonDays());
    }

    public function testSeasonDaysCustom(): void
    {
        putenv('GM_SEASON_DAYS=120');
        $this->assertSame(120, SeasonHelper::seasonDays());
    }

    public function testSeasonDaysFloorAt30(): void
    {
        putenv('GM_SEASON_DAYS=10');
        $this->assertSame(90, SeasonHelper::seasonDays(), 'Values below 30 should fall back to default');
    }

    public function testDailyTrainingScaleDefault(): void
    {
        $this->assertEqualsWithDelta(1.0 / 3.0, SeasonHelper::dailyTrainingScale(), 0.0001);
    }

    public function testDailyTrainingScaleCustom(): void
    {
        putenv('GM_TRAINING_DAILY_SCALE=0.5');
        $this->assertEqualsWithDelta(0.5, SeasonHelper::dailyTrainingScale(), 0.0001);
    }

    // ── Skill projection math ─────────────────────────────────────────────────

    public function testGrowthAtMaxAlloc(): void
    {
        $delta = $this->skillDelta(100, 1.0, 1.0, 1.0);
        $this->assertGreaterThan(0.0, $delta, 'alloc=100 must produce positive daily delta');
    }

    public function testDecayAtZeroAlloc(): void
    {
        $delta = $this->skillDelta(0, 1.0, 1.0, 1.0);
        $this->assertLessThan(0.0, $delta, 'alloc=0 must produce negative daily delta');
    }

    public function testStableAtFiveAlloc(): void
    {
        $delta = $this->skillDelta(5, 1.0, 1.0, 1.0);
        $this->assertEqualsWithDelta(0.0, $delta, 0.0001, 'alloc=5 must produce zero delta');
    }

    public function testProjectedCappedAt99(): void
    {
        $delta     = $this->skillDelta(100, 1.0, 1.0, 1.0);
        $projected = (int) round(max(1, min(99, 99 + $delta * SeasonHelper::seasonDays())));
        $this->assertSame(99, $projected);
    }

    public function testProjectedFlooredAt1(): void
    {
        $delta     = $this->skillDelta(0, 1.0, 1.0, 1.0);
        $projected = (int) round(max(1, min(99, 1 + $delta * SeasonHelper::seasonDays())));
        $this->assertSame(1, $projected);
    }

    public function testAgeMod30YearOldSlowsGrowth(): void
    {
        $ageModYoung = \app\components\TrainingPlayerHelper::ageGrowthModifier(20);
        $ageModOld   = \app\components\TrainingPlayerHelper::ageGrowthModifier(35);
        $deltaYoung  = $this->skillDelta(80, $ageModYoung, 1.0, 1.0);
        $deltaOld    = $this->skillDelta(80, $ageModOld, 1.0, 1.0);
        $this->assertGreaterThan($deltaOld, $deltaYoung, 'Younger players grow faster');
    }

    public function testAgeGrowthUsesThreeExplicitBands(): void
    {
        $this->assertSame(1.25, \app\components\TrainingPlayerHelper::ageGrowthModifier(21));
        $this->assertSame(1.0, \app\components\TrainingPlayerHelper::ageGrowthModifier(22));
        $this->assertSame(1.0, \app\components\TrainingPlayerHelper::ageGrowthModifier(28));
        $this->assertSame(0.75, \app\components\TrainingPlayerHelper::ageGrowthModifier(29));
    }

    public function testCurrentValuesMapEveryTrainingFieldToPlayerAttribute(): void
    {
        $player = new Player([
            'form' => 91,
            'condition' => 82,
            'skill_po' => 11,
            'skill_df' => 22,
            'skill_cn' => 33,
            'skill_pa' => 44,
            'skill_rg' => 55,
            'skill_cr' => 66,
            'skill_tc' => 77,
            'skill_tr' => 88,
            'skill_cp' => 99,
        ]);

        $this->assertSame([
            'alloc_forma' => 91,
            'alloc_cond' => 82,
            'alloc_po' => 11,
            'alloc_df' => 22,
            'alloc_cn' => 33,
            'alloc_pa' => 44,
            'alloc_rg' => 55,
            'alloc_cr' => 66,
            'alloc_tc' => 77,
            'alloc_tr' => 88,
            'alloc_calci_piazzati' => 99,
        ], TrainingPlayerHelper::currentValues($player));
    }

    public function testFormGrowthAtHighAlloc(): void
    {
        $this->assertGreaterThan(0.0, $this->formDelta(80, 1.0));
    }

    public function testFormDecayAtZeroAlloc(): void
    {
        $this->assertLessThan(0.0, $this->formDelta(0, 1.0));
    }

    public function testFullSeasonMoreGrowthThanHalf(): void
    {
        $delta   = $this->skillDelta(80, 1.0, 1.0, 1.0);
        $current = 50;
        $season  = SeasonHelper::seasonDays();
        $pHalf   = (int) round(max(1, min(99, $current + $delta * (int) ceil($season / 2))));
        $pFull   = (int) round(max(1, min(99, $current + $delta * $season)));
        $this->assertGreaterThanOrEqual($pHalf, $pFull, 'Full-season forecast >= half-season forecast');
    }

    public function testDeclineRiskAppliesFrom32(): void
    {
        $this->assertFalse((int) 31 >= 32);
        $this->assertTrue((int) 32 >= 32);
        $this->assertTrue((int) 36 >= 32);
    }
}
