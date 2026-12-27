<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Contract;
use app\models\Player;

/**
 * Issue #78 (Sergio, option 2): renewal minimum capped at previous salary x raise factor,
 * so a contract far below market reaches it over a few renewals instead of in one jump.
 */
final class ContractRenewalTermsTest extends \Codeception\Test\Unit
{
    protected function _after(): void
    {
        putenv('GM_RENEWAL_MAX_RAISE_FACTOR');
    }

    private function player(int $skill = 57, int $experience = 15, int $morale = 70): Player
    {
        $p = new Player();
        $p->general_skill = $skill;
        $p->experience = $experience;
        $p->morale = $morale;
        $p->morale_low_weeks = 0;

        return $p;
    }

    public function testEndSeasonCoversExactlyTheChosenSeasons(): void
    {
        // Issue #108: season_end is inclusive.
        verify(Contract::endSeasonFor(4, 1))->equals(4);
        verify(Contract::endSeasonFor(4, 2))->equals(5);
        verify(Contract::endSeasonFor(3, 5))->equals(7);
        verify(Contract::endSeasonFor(3, 0))->equals(3);
    }

    public function testMarketSalaryFormula(): void
    {
        verify(Contract::marketSalary($this->player(57, 15)))->equals(57 * 500 + 15 * 100);
    }

    public function testLowSalaryIsCappedAtDoubleThePreviousOne(): void
    {
        // market 30.000, base floor 24.000, previous salary 2.640 -> cap 5.280
        $terms = Contract::renewalTerms($this->player(), 2640, null);

        verify($terms['market'])->equals(30000);
        verify($terms['cap'])->equals(5280);
        verify($terms['min'])->equals(5280);
        verify($terms['reason'])->equals('raise_cap');
        verify($terms['suggested'])->equals(5280);
    }

    public function testSalaryNearMarketIsNotAffectedByTheCap(): void
    {
        $terms = Contract::renewalTerms($this->player(), 20000, null);

        verify($terms['min'])->equals(24000);
        verify($terms['reason'])->equals('base');
        verify($terms['suggested'])->equals(27600); // 30.000 x 0.92
    }

    public function testWageDemandIsCappedToo(): void
    {
        $terms = Contract::renewalTerms($this->player(), 10000, 35000);

        verify($terms['min'])->equals(20000);
        verify($terms['reason'])->equals('raise_cap');
    }

    public function testNoPreviousSalaryMeansNoCap(): void
    {
        $terms = Contract::renewalTerms($this->player(), null, null);

        verify($terms['cap'])->null();
        verify($terms['min'])->equals(24000);
        verify($terms['reason'])->equals('base');
    }

    public function testRaiseFactorRespectsEnvAndNeverGoesBelowOne(): void
    {
        putenv('GM_RENEWAL_MAX_RAISE_FACTOR=1.5');
        verify(Contract::renewalTerms($this->player(), 10000, null)['min'])->equals(15000);

        putenv('GM_RENEWAL_MAX_RAISE_FACTOR=0.5');
        verify(Contract::maxRaiseFactor())->equals(1.0);
    }

    public function testSalaryInputIsValidWhenThePageOpens(): void
    {
        // Issue #78: the browser flags a number field invalid unless (value - min) % step === 0.
        foreach ([[5280, 5300], [24000, 27600], [2641, 2600], [15001, 99999]] as [$min, $suggested]) {
            $input = Contract::salaryInput(['min' => $min, 'suggested' => $suggested]);

            verify($input['min'])->greaterThanOrEqual($min);
            verify($input['value'])->greaterThanOrEqual($input['min']);
            verify(($input['value'] - $input['min']) % $input['step'])->equals(0);
            verify($input['min'] % $input['step'])->equals(0);
        }
    }

    public function testSalaryInputNeverOffersLessThanTheRealMinimum(): void
    {
        // A suggested value below the minimum is lifted to the (rounded-up) minimum.
        $input = Contract::salaryInput(['min' => 5280, 'suggested' => 1000]);

        verify($input['min'])->equals(5300);
        verify($input['value'])->equals(5300);
    }

    public function testRaiseFactorLabel(): void
    {
        verify(Contract::maxRaiseFactorLabel())->equals('2');
        putenv('GM_RENEWAL_MAX_RAISE_FACTOR=1.5');
        verify(Contract::maxRaiseFactorLabel())->equals('1,5');
    }
}
