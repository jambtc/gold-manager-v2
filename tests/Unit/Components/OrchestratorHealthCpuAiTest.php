<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\OrchestratorHealthService;

/**
 * SIP-0300: the CPU AI outcome is judged over a 24-hour window of decisions, so one cycle
 * with nothing applicable no longer raises a critical alert.
 */
final class OrchestratorHealthCpuAiTest extends \Codeception\Test\Unit
{
    public function testNothingPersistedIsCritical(): void
    {
        $out = OrchestratorHealthService::cpuAiWindowOutcome(0, 0, 0);
        $this->assertSame('critical', $out['status']);
        $this->assertSame('no_decisions', $out['reason']);
    }

    public function testAnyAppliedIsOkEvenWithFailures(): void
    {
        $out = OrchestratorHealthService::cpuAiWindowOutcome(577, 242, 335);
        $this->assertSame('ok', $out['status']);
    }

    public function testRealFailuresWithNothingAppliedAreCritical(): void
    {
        $out = OrchestratorHealthService::cpuAiWindowOutcome(5, 0, 2);
        $this->assertSame('critical', $out['status']);
        $this->assertSame('no_applied_decisions', $out['reason']);
    }

    public function testOnlySkippedOrPendingIsWarning(): void
    {
        $out = OrchestratorHealthService::cpuAiWindowOutcome(4, 0, 0);
        $this->assertSame('warning', $out['status']);
        $this->assertSame('nothing_applied', $out['reason']);
    }
}
