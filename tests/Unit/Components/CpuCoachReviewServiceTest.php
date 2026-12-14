<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CpuCoachReviewService;
use app\models\Staff;
use Codeception\Test\Unit;

final class CpuCoachReviewServiceTest extends Unit
{
    public function testStaffTierBoundaries(): void
    {
        $this->assertSame(0, Staff::efficiencyTier(0));
        $this->assertSame(1, Staff::efficiencyTier(1));
        $this->assertSame(1, Staff::efficiencyTier(34));
        $this->assertSame(2, Staff::efficiencyTier(35));
        $this->assertSame(3, Staff::efficiencyTier(60));
        $this->assertSame(4, Staff::efficiencyTier(80));
    }

    public function testUnderperformingTeamIsEligible(): void
    {
        $decision = CpuCoachReviewService::performanceDecision(14, 16, 10, 3, 5, 7);

        $this->assertTrue($decision['eligible']);
        $this->assertSame('underperformance', $decision['reason']);
    }

    public function testReviewRequiresEnoughMatchesAndBadRecentForm(): void
    {
        $tooEarly = CpuCoachReviewService::performanceDecision(16, 16, 5, 0, 5, 5);
        $recovering = CpuCoachReviewService::performanceDecision(16, 16, 10, 5, 5, 5);

        $this->assertFalse($tooEarly['eligible']);
        $this->assertSame('not_enough_matches', $tooEarly['reason']);
        $this->assertFalse($recovering['eligible']);
        $this->assertSame('recent_form_acceptable', $recovering['reason']);
    }

    public function testWeakSquadIsNotPunishedForExpectedPosition(): void
    {
        $decision = CpuCoachReviewService::performanceDecision(16, 16, 10, 2, 5, 14);

        $this->assertFalse($decision['eligible']);
        $this->assertSame('performance_matches_squad', $decision['reason']);
    }

    public function testCandidateMustGainTierOrTenEfficiencyPoints(): void
    {
        $this->assertTrue(CpuCoachReviewService::candidateQualifies(34, 35));
        $this->assertTrue(CpuCoachReviewService::candidateQualifies(50, 60));
        $this->assertFalse(CpuCoachReviewService::candidateQualifies(50, 59));
        $this->assertSame(35, CpuCoachReviewService::requiredCandidateEfficiency(34));
        $this->assertSame(60, CpuCoachReviewService::requiredCandidateEfficiency(50));
    }

    public function testBudgetKeepsTerminationAndTwoWagePeriodsReserved(): void
    {
        $this->assertSame(300000, CpuCoachReviewService::maxAffordableAmount(
            1000000,
            100000,
            600000
        ));
        $this->assertSame(0, CpuCoachReviewService::maxAffordableAmount(
            150000,
            100000,
            600000
        ));
    }
}
