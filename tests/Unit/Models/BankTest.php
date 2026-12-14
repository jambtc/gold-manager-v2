<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Bank;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * DEP-07: the loan preview's weeks/amount ceiling comes from these aggregates.
 */
final class BankTest extends Unit
{
    private ?Transaction $_transaction = null;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        // Isolate the aggregates from whatever banks are actually seeded.
        Yii::$app->db->createCommand()->update('{{%bank}}', ['is_active' => 0])->execute();
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
    }

    private function insertBank(string $name, int $maxTermWeeks, int $maxLoanAmount, bool $active): void
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%bank}}', [
            'name' => $name, 'type' => Bank::TYPE_LOCAL, 'base_rate' => 0.08, 'max_ltv' => 0.8,
            'max_term_weeks' => $maxTermWeeks, 'max_loan_amount' => $maxLoanAmount,
            'is_active' => $active ? 1 : 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    public function testMaxActiveTermWeeksIgnoresInactiveBanksAndReturnsTheLargest(): void
    {
        $this->insertBank('BankTest-A-' . bin2hex(random_bytes(4)), 80, 1000000, true);
        $this->insertBank('BankTest-B-' . bin2hex(random_bytes(4)), 150, 2000000, true);
        $this->insertBank('BankTest-C-inactive-' . bin2hex(random_bytes(4)), 999, 9000000, false);

        $this->assertSame(150, Bank::maxActiveTermWeeks());
        $this->assertSame(2000000, Bank::maxActiveLoanAmount());
    }

    public function testMaxActiveBoundsAreZeroWhenNoBankIsActive(): void
    {
        $this->insertBank('BankTest-D-inactive-' . bin2hex(random_bytes(4)), 300, 10000000, false);

        $this->assertSame(0, Bank::maxActiveTermWeeks());
        $this->assertSame(0, Bank::maxActiveLoanAmount());
    }
}
