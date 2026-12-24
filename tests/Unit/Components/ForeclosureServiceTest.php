<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\ForeclosureService;
use app\models\BankLoan;
use app\models\BankLoanCollateral;
use app\models\ClubInfrastructure;
use app\models\Stadium;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * SIP-0318: on default the pledged assets are foreclosed; a one-shot sale pays
 * the debt first and puts the rest in the budget.
 */
final class ForeclosureServiceTest extends Unit
{
    private ?Transaction $transaction = null;
    private int $teamId;
    private int $bankId;
    private int $stadiumId;

    protected function _before(): void
    {
        $this->transaction = Yii::$app->db->beginTransaction();
        $db = Yii::$app->db;
        $now = time();
        $tag = bin2hex(random_bytes(5));
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'Foreclose-' . $tag, 'budget' => 1000, 'user_id' => null,
            'is_cpu' => 0, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->teamId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%bank}}', [
            'name' => 'Bank-' . $tag, 'type' => 'retail', 'base_rate' => 5, 'max_ltv' => 0.6,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->bankId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%stadium}}', [
            'team_id' => $this->teamId, 'name' => 'Arena ' . $tag, 'capacity' => 20000, 'level' => 4,
            'upgrade_cost' => 2000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->stadiumId = (int) $db->getLastInsertID();
    }

    protected function _after(): void
    {
        $this->transaction?->rollBack();
        $this->transaction = null;
    }

    private function loan(int $remaining, string $status = BankLoan::STATUS_DEFAULTED): BankLoan
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%bank_loan}}', [
            'team_id' => $this->teamId, 'bank_id' => $this->bankId, 'principal' => $remaining,
            'remaining_principal' => $remaining, 'nominal_annual_rate' => 5, 'effective_annual_rate' => 5,
            'term_weeks' => 52, 'weekly_payment' => 1000, 'status' => $status,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $loan = BankLoan::findOne((int) Yii::$app->db->getLastInsertID());
        $this->assertNotNull($loan);

        return $loan;
    }

    private function pledge(BankLoan $loan, string $type, int $assetId, string $status = BankLoanCollateral::STATUS_ACTIVE): BankLoanCollateral
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%bank_loan_collateral}}', [
            'loan_id' => (int) $loan->id, 'team_id' => $this->teamId, 'asset_type' => $type, 'asset_id' => $assetId,
            'asset_label' => 'Asset ' . $assetId, 'asset_market_value' => 1, 'collateral_value' => 1, 'ltv' => 0.5,
            'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $collateral = BankLoanCollateral::findOne((int) Yii::$app->db->getLastInsertID());
        $this->assertNotNull($collateral);

        return $collateral;
    }

    private function building(string $type, int $level): ClubInfrastructure
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%club_infrastructure}}', [
            'team_id' => $this->teamId, 'type' => $type, 'level' => $level, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $building = ClubInfrastructure::findOne((int) Yii::$app->db->getLastInsertID());
        $this->assertNotNull($building);

        return $building;
    }

    private function budget(): int
    {
        return (int) Yii::$app->db->createCommand('SELECT budget FROM {{%team}} WHERE id = :id', [':id' => $this->teamId])->queryScalar();
    }

    public function testForecloseLoanMarksOnlyItsActivePledges(): void
    {
        $loan = $this->loan(500000);
        $stadiumPledge = $this->pledge($loan, BankLoanCollateral::ASSET_STADIUM, $this->stadiumId);
        $other = $this->loan(1000, BankLoan::STATUS_ACTIVE);
        $otherPledge = $this->pledge($other, BankLoanCollateral::ASSET_INFRA, 999999);

        $this->assertSame(1, ForeclosureService::forecloseLoan($loan));

        $stadiumPledge->refresh();
        $otherPledge->refresh();
        $this->assertSame(BankLoanCollateral::STATUS_FORECLOSED, $stadiumPledge->status);
        $this->assertSame(BankLoanCollateral::STATUS_ACTIVE, $otherPledge->status);
        $stadium = Stadium::findOne($this->stadiumId);
        $this->assertNotNull($stadium);
        $this->assertTrue($stadium->isForeclosed());
        // Still counted as mortgaged: it cannot back a new loan.
        $this->assertTrue(BankLoanCollateral::isAssetMortgaged($this->teamId, BankLoanCollateral::ASSET_STADIUM, $this->stadiumId));
    }

    public function testThirdMissedInstallmentForeclosesThePledge(): void
    {
        $loan = $this->loan(500000, BankLoan::STATUS_ACTIVE);
        Yii::$app->db->createCommand()->update('{{%bank_loan}}', ['missed_installments' => BankLoan::MAX_MISSED_BEFORE_DEFAULT - 1], ['id' => (int) $loan->id])->execute();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%bank_loan_installment}}', [
            'loan_id' => (int) $loan->id, 'installment_number' => 3, 'payment_amount' => 50000, 'principal_amount' => 40000,
            'interest_amount' => 10000, 'remaining_principal_after' => 460000, 'status' => 'scheduled',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $pledge = $this->pledge($loan, BankLoanCollateral::ASSET_STADIUM, $this->stadiumId);
        $loan->refresh();

        $stats = \app\components\LoanPaymentService::processLoan($loan);

        $this->assertSame(1, $stats['defaulted']);
        $pledge->refresh();
        $this->assertSame(BankLoanCollateral::STATUS_FORECLOSED, $pledge->status);
    }

    public function testForeclosedStadiumCannotBeUpgradedOrRepaired(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', ['budget' => 100000000], ['id' => $this->teamId])->execute();
        Yii::$app->db->createCommand()->update('{{%stadium}}', ['failure_active' => 1], ['id' => $this->stadiumId])->execute();
        $this->pledge($this->loan(500000), BankLoanCollateral::ASSET_STADIUM, $this->stadiumId, BankLoanCollateral::STATUS_FORECLOSED);
        $stadium = Stadium::findOne($this->stadiumId);
        $this->assertNotNull($stadium);
        $team = $stadium->team;
        $this->assertNotNull($team);

        $this->assertFalse($stadium->startConstruction());
        $this->assertFalse($stadium->repair($team));
        $this->assertSame(100000000, $this->budget());
    }

    public function testForeclosedBuildingCannotBeBuiltRepairedOrDemolished(): void
    {
        Yii::$app->db->createCommand()->update('{{%team}}', ['budget' => 100000000], ['id' => $this->teamId])->execute();
        $building = $this->building(ClubInfrastructure::ALL_TYPES[0], 2);
        Yii::$app->db->createCommand()->update('{{%club_infrastructure}}', ['failure_active' => 1], ['id' => (int) $building->id])->execute();
        $building->refresh();
        $this->pledge($this->loan(500000), BankLoanCollateral::ASSET_INFRA, (int) $building->id, BankLoanCollateral::STATUS_FORECLOSED);
        $team = $building->team;
        $this->assertNotNull($team);

        $this->assertTrue($building->isForeclosed());
        $this->assertFalse($building->startConstruction());
        $this->assertFalse($building->repair($team));
        $reason = null;
        $this->assertFalse($building->canDemolish($reason));
        $this->assertSame(100000000, $this->budget());
    }

    public function testSaleCoveringTheDebtClosesTheLoanAndCreditsTheRest(): void
    {
        $loan = $this->loan(1000000);
        $pledge = $this->pledge($loan, BankLoanCollateral::ASSET_STADIUM, $this->stadiumId, BankLoanCollateral::STATUS_FORECLOSED);
        $building = $this->building(ClubInfrastructure::ALL_TYPES[0], 1);
        $second = $this->pledge($loan, BankLoanCollateral::ASSET_INFRA, (int) $building->id, BankLoanCollateral::STATUS_FORECLOSED);
        // 20,000 seats level 4 minus the base (5,000 seats level 1): 15,000*800 + 3*150,000.
        $value = ForeclosureService::saleValue($pledge);
        $this->assertSame(12450000, $value);

        $result = ForeclosureService::sell($this->teamId, (int) $pledge->id);

        $this->assertTrue($result['ok']);
        $loan->refresh();
        $pledge->refresh();
        $second->refresh();
        $this->assertSame(BankLoan::STATUS_CLOSED, $loan->status);
        $this->assertSame(0, (int) $loan->remaining_principal);
        $this->assertSame(BankLoanCollateral::STATUS_RELEASED, $pledge->status);
        // Debt paid in full: the loan's other foreclosed asset is released, untouched.
        $this->assertSame(BankLoanCollateral::STATUS_RELEASED, $second->status);
        $building->refresh();
        $this->assertSame(1, (int) $building->level);
        $this->assertSame(1000 + $value - 1000000, $this->budget());
        $stadium = Stadium::findOne($this->stadiumId);
        $this->assertNotNull($stadium);
        $this->assertSame(1, (int) $stadium->level);
        $this->assertSame(5000, (int) $stadium->capacity);
        $this->assertFalse($stadium->isForeclosed());
        $sum = (int) TeamTransaction::find()->where(['team_id' => $this->teamId])->sum('amount');
        $this->assertSame($value - 1000000, $sum);
    }

    public function testSaleBelowTheDebtGoesAllToTheDebtAndReleasesTheAsset(): void
    {
        $building = $this->building(ClubInfrastructure::ALL_TYPES[0], 3);
        $loan = $this->loan(900000000);
        $pledge = $this->pledge($loan, BankLoanCollateral::ASSET_INFRA, (int) $building->id, BankLoanCollateral::STATUS_FORECLOSED);
        $value = ForeclosureService::saleValue($pledge);
        $this->assertGreaterThan(0, $value);

        $result = ForeclosureService::sell($this->teamId, (int) $pledge->id);

        $this->assertTrue($result['ok']);
        $loan->refresh();
        $pledge->refresh();
        $building->refresh();
        $this->assertSame(BankLoan::STATUS_DEFAULTED, $loan->status);
        $this->assertSame(900000000 - $value, (int) $loan->remaining_principal);
        $this->assertSame(BankLoanCollateral::STATUS_RELEASED, $pledge->status);
        $this->assertSame(0, (int) $building->level);
        $this->assertSame(1000, $this->budget());
    }

    public function testSaleIsOneShotAndOwnTeamOnly(): void
    {
        $pledge = $this->pledge($this->loan(1000), BankLoanCollateral::ASSET_STADIUM, $this->stadiumId, BankLoanCollateral::STATUS_FORECLOSED);

        $this->assertFalse(ForeclosureService::sell($this->teamId + 100000, (int) $pledge->id)['ok']);
        $this->assertTrue(ForeclosureService::sell($this->teamId, (int) $pledge->id)['ok']);
        $budgetAfter = $this->budget();
        $this->assertFalse(ForeclosureService::sell($this->teamId, (int) $pledge->id)['ok']);
        $this->assertSame($budgetAfter, $this->budget());
    }

    public function testActivePledgeCannotBeSold(): void
    {
        $pledge = $this->pledge($this->loan(1000, BankLoan::STATUS_ACTIVE), BankLoanCollateral::ASSET_STADIUM, $this->stadiumId);

        $this->assertFalse(ForeclosureService::sell($this->teamId, (int) $pledge->id)['ok']);
        $stadium = Stadium::findOne($this->stadiumId);
        $this->assertNotNull($stadium);
        $this->assertSame(4, (int) $stadium->level);
    }
}
