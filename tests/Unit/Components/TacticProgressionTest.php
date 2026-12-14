<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

/**
 * SIP-0196: Verifies the 3-phase tactic training progression curve.
 *
 * Calibration (commit 86f9e6b) raised the per-phase daily caps to 120/75/35
 * (base/consolidation/mastery) for faster tactic growth; expectations below track
 * that. Simulation bounds are empirical (min/max over 400 runs + margin).
 */
final class TacticProgressionTest extends \Codeception\Test\Unit
{
    private \app\commands\EconomyController $ec;
    private \ReflectionMethod $gainMethod;
    private \ReflectionMethod $rollMethod;

    protected function _before(): void
    {
        $this->ec = new \app\commands\EconomyController('economy', \Yii::$app);
        $this->gainMethod = new \ReflectionMethod($this->ec, 'tacticExpectedDailyGain');
        $this->gainMethod->setAccessible(true);
        $this->rollMethod = new \ReflectionMethod($this->ec, 'rollScaledPositive');
        $this->rollMethod->setAccessible(true);
    }

    private function gain(int $value, int $alloc, int $days = 90, float $staff = 1.0): array
    {
        return $this->gainMethod->invoke($this->ec, $value, $alloc, $days, $staff);
    }

    private function simulate(int $startValue, int $alloc, int $days, float $staff = 1.0): int
    {
        $value = $startValue;
        for ($d = 0; $d < $days; $d++) {
            $r = $this->gain($value, $alloc, 90, $staff);
            if ($r['gain'] <= 0) break;
            $delta = $this->rollMethod->invoke($this->ec, $r['gain'], 1.0);
            if ($delta > 0) {
                $value = min($r['limit'], $value + $delta);
            }
        }
        return $value;
    }

    public function testBasePhaseAt0(): void
    {
        $r = $this->gain(0, 100);
        $this->assertSame('base', $r['phase']);
        $this->assertSame(30, $r['limit']);
        $this->assertEqualsWithDelta(1.333, $r['gain'], 0.01); // 120/90
    }

    public function testConsolidationPhaseAt30(): void
    {
        $r = $this->gain(30, 100);
        $this->assertSame('consolidation', $r['phase']);
        $this->assertSame(80, $r['limit']);
        $this->assertEqualsWithDelta(0.833, $r['gain'], 0.01); // 75/90
    }

    public function testMasteryPhaseAt80(): void
    {
        $r = $this->gain(80, 100);
        $this->assertSame('mastery', $r['phase']);
        $this->assertSame(100, $r['limit']);
        $this->assertEqualsWithDelta(0.389, $r['gain'], 0.01); // 35/90
    }

    public function testAllocBelow5ReturnsZero(): void
    {
        $r = $this->gain(50, 5);
        $this->assertSame(0.0, $r['gain']);
        $this->assertSame('none', $r['phase']);
    }

    public function testAlloc50HalvesGain(): void
    {
        $r100 = $this->gain(0, 100);
        $r50 = $this->gain(0, 50);
        $this->assertEqualsWithDelta($r100['gain'] * 0.4737, $r50['gain'], 0.02);
    }

    public function testStaffAccelerates(): void
    {
        $normal = $this->gain(0, 100, 90, 1.0);
        $boosted = $this->gain(0, 100, 90, 1.15);
        $this->assertGreaterThan($normal['gain'], $boosted['gain']);
    }

    public function testStaffCappedAt115(): void
    {
        $r = $this->gain(0, 100, 90, 2.0);
        $capped = $this->gain(0, 100, 90, 1.15);
        $this->assertEqualsWithDelta($capped['gain'], $r['gain'], 0.001);
    }

    public function testSimulation0to30Alloc100In30Days(): void
    {
        // Faster calibration clears the base cap (30) well within 30 days and
        // continues into consolidation. Empirical range ~32–41.
        $value = $this->simulate(0, 100, 30);
        $this->assertGreaterThanOrEqual(29, $value);
        $this->assertLessThanOrEqual(45, $value);
    }

    public function testSimulation30to80Alloc100In90Days(): void
    {
        // Empirical range ~83–100 (reaches the consolidation cap 80 and enters
        // mastery within the 90-day window).
        $value = $this->simulate(30, 100, 90);
        $this->assertGreaterThanOrEqual(78, $value);
        $this->assertLessThanOrEqual(100, $value);
    }

    public function testSimulation80to100Alloc100In90Days(): void
    {
        $value = $this->simulate(80, 100, 90);
        $this->assertGreaterThanOrEqual(94, $value);
        $this->assertLessThanOrEqual(100, $value);
    }

    public function testBasePhaseCapsAt30ThenTransitions(): void
    {
        // Base phase (cap 30) is cleared quickly under the current calibration, so
        // by 30 days the value has already entered consolidation (~32–41), and a
        // longer run (35 days, ~34–45) has progressed further on average.
        $at30 = $this->simulate(0, 100, 30);
        $this->assertGreaterThanOrEqual(30, $at30);
        $this->assertLessThanOrEqual(45, $at30);

        $at35 = $this->simulate(0, 100, 35);
        $this->assertGreaterThan(30, $at35);
        $this->assertLessThanOrEqual(48, $at35);
    }

    public function testAlloc50After30Days(): void
    {
        // Empirical range ~14–29 (half allocation → ~0.47× the daily gain).
        $value = $this->simulate(0, 50, 30);
        $this->assertGreaterThanOrEqual(9, $value);
        $this->assertLessThanOrEqual(33, $value);
    }

    public function testAlloc50After90Days(): void
    {
        // Empirical range ~37–63 (half allocation over a full season).
        $value = $this->simulate(0, 50, 90);
        $this->assertGreaterThanOrEqual(32, $value);
        $this->assertLessThanOrEqual(68, $value);
    }

    public function testValueAt100ReturnsNone(): void
    {
        $r = $this->gain(100, 100);
        $this->assertSame('none', $r['phase']);
        $this->assertSame(0.0, $r['gain']);
    }
}
