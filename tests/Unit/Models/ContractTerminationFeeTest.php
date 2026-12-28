<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Contract;
use Codeception\Test\Unit;

/**
 * Issue #112 (Sergio, option 1): the termination fee is pro-rata over the seasons left,
 * the current one counted, never above 100%; the last season pays its share.
 */
final class ContractTerminationFeeTest extends Unit
{
    private function contract(int $start, int $end, int $fee): Contract
    {
        return new Contract(['season_start' => $start, 'season_end' => $end, 'termination_fee' => $fee]);
    }

    public function testRenewalSignedBeforeItStartsCostsTheFullFeeNotMore(): void
    {
        // A 2-season renewal signed in season 2 covers seasons 3 and 4.
        verify($this->contract(3, 4, 10_000)->currentTerminationFee(2))->equals(10_000);
    }

    public function testFeeIsProRataOverTheSeasonsLeftCountingTheCurrentOne(): void
    {
        $contract = $this->contract(3, 4, 10_000);
        verify($contract->currentTerminationFee(3))->equals(10_000);
        verify($contract->currentTerminationFee(4))->equals(5_000);

        verify($this->contract(3, 7, 10_000)->currentTerminationFee(5))->equals(6_000);
    }

    public function testLastSeasonPaysItsShareAndAnEndedContractIsFree(): void
    {
        // A 1-season offer starts and ends in the current season.
        verify($this->contract(3, 3, 5_000)->currentTerminationFee(3))->equals(5_000);
        verify($this->contract(3, 3, 5_000)->currentTerminationFee(4))->equals(0);
        verify($this->contract(3, 4, 10_000)->currentTerminationFee(5))->equals(0);
    }

    public function testNoFeeWithoutATerminationFee(): void
    {
        verify($this->contract(3, 4, 0)->currentTerminationFee(3))->equals(0);
    }
}
