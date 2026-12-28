<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Staff;
use Codeception\Test\Unit;

/**
 * Issue #115 (Sergio): staff termination fee follows the player rule of #112, seasons
 * left counting the current one, never above 100%, the last season pays its share.
 */
final class StaffTerminationFeeTest extends Unit
{
    private function staff(int $start, int $end, int $fee): Staff
    {
        return new Staff(['contract_start' => $start, 'contract_ends' => $end, 'termination_fee' => $fee]);
    }

    public function testFeeIsProRataCountingTheCurrentSeasonAndCapped(): void
    {
        $staff = $this->staff(3, 4, 10_000);
        verify($staff->currentTerminationFee(2))->equals(10_000);
        verify($staff->currentTerminationFee(3))->equals(10_000);
        verify($staff->currentTerminationFee(4))->equals(5_000);
        verify($this->staff(3, 5, 9_000)->currentTerminationFee(4))->equals(6_000);
    }

    public function testLastSeasonPaysItsShareAndAnEndedContractIsFree(): void
    {
        verify($this->staff(3, 3, 4_000)->currentTerminationFee(3))->equals(4_000);
        verify($this->staff(3, 4, 10_000)->currentTerminationFee(5))->equals(0);
        verify($this->staff(3, 4, 0)->currentTerminationFee(3))->equals(0);
    }
}
