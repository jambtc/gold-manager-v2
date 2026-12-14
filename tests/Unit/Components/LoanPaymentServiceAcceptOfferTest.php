<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\LoanPaymentService;
use app\models\Bank;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\BankLoanOffer;
use app\models\Team;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * DEP-08: single-process regression coverage for the acceptOffer refactor
 * (team/offer re-fetched under FOR UPDATE). The real concurrency fix itself is
 * covered by the two-process race in tests/integration/bank-loan-race.php.
 */
final class LoanPaymentServiceAcceptOfferTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_teamId;
    private int $_bankId;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $now = time();
        $db  = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'LoanAcceptTest-' . bin2hex(random_bytes(6)), 'budget' => 1000000,
            'is_cpu' => 1, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->_teamId = (int) $db->getLastInsertID();

        $bank = new Bank(['name' => 'LoanAcceptTest-' . bin2hex(random_bytes(4)), 'type' => Bank::TYPE_LOCAL,
            'base_rate' => 0.08, 'max_ltv' => 0.8, 'max_term_weeks' => 104, 'max_loan_amount' => 5000000, 'is_active' => 1]);
        $this->assertTrue($bank->save(false));
        $this->_bankId = (int) $bank->id;
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function makeOffer(array $overrides = []): BankLoanOffer
    {
        $offer = new BankLoanOffer(array_merge([
            'team_id' => $this->_teamId, 'bank_id' => $this->_bankId, 'requested_amount' => 100000,
            'approved_amount' => 100000, 'nominal_annual_rate' => 0.09, 'effective_annual_rate' => 0.10,
            'origination_fee' => 1500, 'term_weeks' => 52, 'weekly_payment' => 2500,
            'collateral_asset_type' => 'stadium', 'collateral_asset_id' => 1, 'collateral_label' => 'Test asset',
            'collateral_value' => 200000, 'ltv' => 0.5, 'status' => BankLoanOffer::STATUS_OFFERED,
            'expires_at' => time() + 3600,
        ], $overrides));
        $this->assertTrue($offer->save(false));
        return $offer;
    }

    public function testValidOfferIsAcceptedAndCreditsTheTeamOnce(): void
    {
        $offer = $this->makeOffer();

        $result = LoanPaymentService::acceptOffer($this->_teamId, (int) $offer->id);

        $this->assertInstanceOf(BankLoan::class, $result);
        $this->assertSame(BankLoan::STATUS_ACTIVE, $result->status);

        $offer->refresh();
        $this->assertSame(BankLoanOffer::STATUS_ACCEPTED, $offer->status);

        $team = Team::findOne($this->_teamId);
        $this->assertSame(1000000 + 100000 - 1500, (int) $team->budget);

        $this->assertSame(1, (int) BankLoanCollateral::find()
            ->where(['team_id' => $this->_teamId, 'asset_type' => 'stadium', 'asset_id' => 1, 'status' => BankLoanCollateral::STATUS_ACTIVE])
            ->count());
    }

    public function testMissingTeamIsRejected(): void
    {
        $offer = $this->makeOffer();

        $result = LoanPaymentService::acceptOffer($this->_teamId + 999000, (int) $offer->id);

        $this->assertIsString($result);
        $offer->refresh();
        $this->assertSame(BankLoanOffer::STATUS_OFFERED, $offer->status);
    }

    public function testExpiredOfferIsRejected(): void
    {
        $offer = $this->makeOffer(['expires_at' => time() - 1]);

        $result = LoanPaymentService::acceptOffer($this->_teamId, (int) $offer->id);

        $this->assertIsString($result);
        $this->assertSame(0, (int) BankLoan::find()->where(['team_id' => $this->_teamId])->count());
    }

    public function testAlreadyAcceptedOfferIsRejected(): void
    {
        $offer = $this->makeOffer(['status' => BankLoanOffer::STATUS_ACCEPTED]);

        $result = LoanPaymentService::acceptOffer($this->_teamId, (int) $offer->id);

        $this->assertIsString($result);
        $this->assertSame(0, (int) BankLoan::find()->where(['team_id' => $this->_teamId])->count());
    }

    public function testActiveLoanCapIsEnforced(): void
    {
        $now = time();
        for ($i = 0; $i < BankLoan::MAX_ACTIVE_LOANS; $i++) {
            $loan = new BankLoan(['team_id' => $this->_teamId, 'bank_id' => $this->_bankId,
                'principal' => 50000, 'remaining_principal' => 50000, 'nominal_annual_rate' => 0.09,
                'effective_annual_rate' => 0.10, 'term_weeks' => 52, 'weekly_payment' => 1200,
                'status' => BankLoan::STATUS_ACTIVE, 'accepted_at' => $now]);
            $this->assertTrue($loan->save(false));
        }
        $offer = $this->makeOffer();

        $result = LoanPaymentService::acceptOffer($this->_teamId, (int) $offer->id);

        $this->assertIsString($result);
        $this->assertSame(
            BankLoan::MAX_ACTIVE_LOANS,
            (int) BankLoan::find()->where(['team_id' => $this->_teamId, 'status' => BankLoan::STATUS_ACTIVE])->count()
        );
    }

    public function testAlreadyMortgagedCollateralIsRejected(): void
    {
        $otherLoan = new BankLoan(['team_id' => $this->_teamId, 'bank_id' => $this->_bankId,
            'principal' => 50000, 'remaining_principal' => 50000, 'nominal_annual_rate' => 0.09,
            'effective_annual_rate' => 0.10, 'term_weeks' => 52, 'weekly_payment' => 1200,
            'status' => BankLoan::STATUS_ACTIVE, 'accepted_at' => time()]);
        $this->assertTrue($otherLoan->save(false));
        $collateral = new BankLoanCollateral(['loan_id' => (int) $otherLoan->id, 'team_id' => $this->_teamId,
            'asset_type' => 'stadium', 'asset_id' => 1, 'asset_label' => 'Already mortgaged',
            'asset_market_value' => 200000, 'collateral_value' => 100000, 'ltv' => 0.5,
            'status' => BankLoanCollateral::STATUS_ACTIVE]);
        $this->assertTrue($collateral->save(false));

        $offer = $this->makeOffer();

        $result = LoanPaymentService::acceptOffer($this->_teamId, (int) $offer->id);

        $this->assertIsString($result);
        $this->assertSame(1, (int) BankLoan::find()->where(['team_id' => $this->_teamId, 'status' => BankLoan::STATUS_ACTIVE])->count());
    }
}
