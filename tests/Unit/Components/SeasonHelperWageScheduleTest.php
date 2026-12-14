<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\SeasonHelper;

final class SeasonHelperWageScheduleTest extends \Codeception\Test\Unit
{
    protected function _before(): void
    {
        putenv('GM_SEASON_DAYS');
    }

    public function testIsWagePaymentDayReturnsTrueOnMonday(): void
    {
        $monday = strtotime('2026-06-15 10:00:00');
        $this->assertTrue(SeasonHelper::isWagePaymentDay($monday));
    }

    public function testIsWagePaymentDayReturnsFalseOnNonMonday(): void
    {
        $tuesday = strtotime('2026-06-16 10:00:00');
        $this->assertFalse(SeasonHelper::isWagePaymentDay($tuesday));
    }

    public function testPeriodicWageUsesWeeklyPaySlice(): void
    {
        $this->assertSame(100, SeasonHelper::periodicWage(1200));
        $this->assertSame(0, SeasonHelper::periodicWage(0));
    }
}
