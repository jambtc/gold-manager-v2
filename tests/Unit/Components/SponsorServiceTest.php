<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SponsorService;
use app\models\Sponsor;
use app\models\TeamSponsor;

/**
 * SIP-0174 #9 — sponsor weekly installment is a pure formula of
 * base_payment / WEEKS_PER_SEASON, with no RNG or hidden state.
 * Re-running the daily tick with the same contract must yield the
 * same installment amount every time.
 */
final class SponsorServiceTest extends \Codeception\Test\Unit
{
    private function contractWithBasePayment(int $basePayment): TeamSponsor
    {
        $sponsor = new Sponsor();
        $sponsor->base_payment = $basePayment;

        $contract = new TeamSponsor();
        $contract->populateRelation('sponsor', $sponsor);

        return $contract;
    }

    public function testReturnsZeroForNullContract(): void
    {
        $this->assertSame(0, SponsorService::weeklyInstallment(null));
    }

    public function testReturnsZeroIfSponsorRelationMissing(): void
    {
        $contract = new TeamSponsor();
        $contract->populateRelation('sponsor', null);

        $this->assertSame(0, SponsorService::weeklyInstallment($contract));
    }

    public function testDividesBasePaymentByWeeksPerSeason(): void
    {
        // 130000 / 26 = 5000 exactly
        $contract = $this->contractWithBasePayment(130000);

        $this->assertSame(5000, SponsorService::weeklyInstallment($contract));
    }

    public function testRoundsToNearestInteger(): void
    {
        // 100000 / 26 = 3846.1538... -> rounds to 3846
        $contract = $this->contractWithBasePayment(100000);

        $this->assertSame(3846, SponsorService::weeklyInstallment($contract));
    }

    public function testIsIdempotentForSameStartingState(): void
    {
        $contract = $this->contractWithBasePayment(130000);

        $first  = SponsorService::weeklyInstallment($contract);
        $second = SponsorService::weeklyInstallment($contract);

        $this->assertSame($first, $second);
    }
}
