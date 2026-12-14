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

    public function testClampDecayDoesNotRaiseBelowFloor(): void
    {
        // An already-below-floor value (e.g. injury reset) is not lifted to the floor.
        $this->assertSame(8, R::clampDecay(10, 8));
        $this->assertSame(0, R::clampDecay(2, -3));
    }
}
