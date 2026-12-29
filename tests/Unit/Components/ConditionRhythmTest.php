<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ConditionRhythmHelper as R;

/**
 * SIP-0232 — condition as match rhythm: gain scales with minutes (starter > sub), bench decay
 * is slower than the gain (asymmetry), and decay respects the floor.
 */
final class ConditionRhythmTest extends \Codeception\Test\Unit
{
    public function testBenchDecaysNegative(): void
    {
        $this->assertSame(-R::benchDecayPerDay(), R::rhythmDelta(0));
        $this->assertSame(-R::benchDecayPerDay(), R::rhythmDelta(R::MIN_MINUTES - 1));
    }

    public function testStarterGetsFullGainSubGetsLess(): void
    {
        $starter = R::rhythmDelta(90);
        $sub     = R::rhythmDelta(45);

        $this->assertSame(R::matchGainPerDay(), $starter);
        $this->assertGreaterThan(0.0, $sub);
        $this->assertLessThan($starter, $sub, 'a substitute gains less than a starter');
    }

    public function testGainCappedAtFullMatch(): void
    {
        // More than 90 minutes in the window does not exceed the full-match gain.
        $this->assertSame(R::matchGainPerDay(), R::rhythmDelta(180));
    }

    public function testAsymmetryGainBeatsDecay(): void
    {
        $this->assertGreaterThan(R::benchDecayPerDay(), R::matchGainPerDay());
    }

    public function testClampDecayRespectsFloorFromAbove(): void
    {
        // Decaying from above the floor stops at the floor.
        $this->assertSame(R::FLOOR, R::clampDecay(R::FLOOR + 3, R::FLOOR - 5));
        // A normal decay above the floor passes through.
        $this->assertSame(70, R::clampDecay(72, 70));
    }

    public function testClampDecayNeverGoesUnderTheFloorAndNeverRaises(): void
    {
        // Issue #123: exactly at the floor it stays there (it used to drop to 39).
        $this->assertSame(R::FLOOR, R::clampDecay(R::FLOOR, R::FLOOR - 1));
        // Below the floor there is no further decay, and the clamp does not lift the value.
        $this->assertSame(10, R::clampDecay(10, 8));
        $this->assertSame(2, R::clampDecay(2, -3));
    }

    public function testBenchedPlayerUnderTheFloorClimbsBackSlowly(): void
    {
        // Issue #123: the floor holds for everyone, the bench climb runs at the bench rate.
        $this->assertSame(R::benchDecayPerDay(), R::dailyDelta(0, 0, 0.0));
        $this->assertSame(R::benchDecayPerDay(), R::dailyDelta(R::FLOOR - 1, 0, -2.0), 'a negative training residual does not stop the climb');
        // At or above the floor the bench still decays, toward the floor.
        $this->assertSame(-R::benchDecayPerDay(), R::dailyDelta(R::FLOOR, 0, 0.0));
        // Playing is unchanged.
        $this->assertSame(R::matchGainPerDay(), R::dailyDelta(0, 90, 0.0));
    }

    public function testGainCapsAtTheFloorForTheBenchAndAtTheCeilingWhenPlaying(): void
    {
        $this->assertSame(R::FLOOR, R::applyGain(R::FLOOR - 1, 3, 0));
        $this->assertSame(11, R::applyGain(10, 1, 0));
        $this->assertSame(R::FLOOR + 2, R::applyGain(R::FLOOR - 1, 3, 90));
        $this->assertSame(R::CEILING, R::applyGain(R::CEILING - 1, 5, 90));
    }

    public function testFromZeroTheBenchReachesTheFloorInAboutAMonth(): void
    {
        $condition = 0;
        $acc = 0.0;
        $days = 0;
        while ($condition < R::FLOOR && $days < 100) {
            $acc += R::dailyDelta($condition, 0, 0.0);
            if ($acc >= 1.0) {
                $step = (int) floor($acc);
                $condition = R::applyGain($condition, $step, 0);
                $acc -= $step;
            }
            $days++;
        }
        $this->assertSame(R::FLOOR, $condition);
        $this->assertGreaterThanOrEqual(30, $days);
        $this->assertLessThanOrEqual(35, $days);
    }
}
