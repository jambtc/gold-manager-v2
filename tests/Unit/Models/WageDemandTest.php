<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\WageDemand;

final class WageDemandTest extends \Codeception\Test\Unit
{
    public function testStatusConstants(): void
    {
        verify(WageDemand::STATUS_PENDING)->equals('pending');
        verify(WageDemand::STATUS_ACCEPTED)->equals('accepted');
        verify(WageDemand::STATUS_EXPIRED)->equals('expired');
    }

    public function testAwardTypeConstants(): void
    {
        verify(WageDemand::AWARD_TOP_SCORER)->equals('top_scorer');
        verify(WageDemand::AWARD_TOP_ASSIST)->equals('top_assist');
    }

    public function testTtlIsFourteenDays(): void
    {
        verify(WageDemand::TTL_SECONDS)->equals(14 * 24 * 3600);
    }

    public function testRulesRestrictAwardTypeAndStatusToKnownValues(): void
    {
        $rules = (new WageDemand())->rules();

        $awardTypeRule = null;
        $statusRule = null;
        foreach ($rules as $rule) {
            if (in_array('award_type', (array) $rule[0], true) && $rule[1] === 'in') {
                $awardTypeRule = $rule;
            }
            if (in_array('status', (array) $rule[0], true) && $rule[1] === 'in') {
                $statusRule = $rule;
            }
        }

        verify($awardTypeRule)->notNull();
        verify($awardTypeRule['range'])->equals([WageDemand::AWARD_TOP_SCORER, WageDemand::AWARD_TOP_ASSIST]);

        verify($statusRule)->notNull();
        verify($statusRule['range'])->equals([WageDemand::STATUS_PENDING, WageDemand::STATUS_ACCEPTED, WageDemand::STATUS_EXPIRED]);
    }
}
