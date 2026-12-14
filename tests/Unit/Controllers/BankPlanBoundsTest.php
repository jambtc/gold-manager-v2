<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\BankController;
use app\models\Bank;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

/**
 * DEP-07: BankController::actionPlan previously built one amortization row per
 * requested week with no ceiling and no finiteness check on the rate. These
 * cover the bound derived from active banks (Bank::maxActive*) plus the
 * calculator's own rate range (views/bank/index.php, #calc-rate).
 */
final class BankPlanBoundsTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_identity;
    private mixed $_controller;
    private mixed $_method;
    private array $_query;
    private ?string $_path;
    private int $_maxWeeks;
    private int $_maxAmount;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_controller = Yii::$app->controller;
        $this->_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->_query = Yii::$app->request->queryParams;
        $this->_path = (new \ReflectionProperty(\yii\web\Request::class, '_pathInfo'))->getValue(Yii::$app->request);
        Yii::$app->request->setPathInfo('bank/plan');
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $db  = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', [
            'username' => 'bank-plan-' . bin2hex(random_bytes(6)), 'password_hash' => 'unused',
            'auth_key' => 'unused', 'role' => 'manager', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $db->createCommand()->insert('{{%team}}', [
            'name' => 'Bank plan test ' . bin2hex(random_bytes(6)), 'user_id' => $userId,
            'is_cpu' => 0, 'is_active' => 1, 'budget' => 1000000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Deterministic bounds, isolated from whatever banks are actually seeded.
        $db->createCommand()->update('{{%bank}}', ['is_active' => 0])->execute();
        $this->_maxWeeks  = 200;
        $this->_maxAmount = 3000000;
        $db->createCommand()->insert('{{%bank}}', [
            'name' => 'BankPlanTest-' . bin2hex(random_bytes(4)), 'type' => Bank::TYPE_LOCAL,
            'base_rate' => 0.08, 'max_ltv' => 0.8, 'max_term_weeks' => $this->_maxWeeks,
            'max_loan_amount' => $this->_maxAmount, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->controller = $this->_controller;
        Yii::$app->request->setQueryParams($this->_query);
        Yii::$app->request->setPathInfo($this->_path);
        if ($this->_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->_method;
        }
        Yii::$app->response->clear();
        $this->_transaction?->rollBack();
    }

    private function plan(array $query): array
    {
        Yii::$app->request->setQueryParams($query);
        Yii::$app->controller = new BankController('bank', Yii::$app);
        $response = Yii::$app->controller->runAction('plan');
        return $response->data;
    }

    public function testValidMidRangeInputIsAccepted(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '52']);
        $this->assertArrayNotHasKey('error', $data);
        $this->assertCount(52, $data['rows']);
        $this->assertGreaterThan(0, $data['weekly_payment']);
    }

    public function testBoundaryWeeksAtBankMaxIsAccepted(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => (string) $this->_maxWeeks]);
        $this->assertArrayNotHasKey('error', $data);
        $this->assertCount($this->_maxWeeks, $data['rows']);
    }

    public function testBoundaryWeeksAtFourIsAccepted(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '4']);
        $this->assertArrayNotHasKey('error', $data);
        $this->assertCount(4, $data['rows']);
    }

    public function testWeeksAboveBankMaxIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => (string) ($this->_maxWeeks + 1)]);
        $this->assertSame('invalid', $data['error']);
    }

    public function testHugeWeeksDoesNotBuildAHugeRowSet(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '2000000000']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testWeeksBelowFourIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '3']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testZeroWeeksIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '0']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testAmountAboveBankMaxIsRejected(): void
    {
        $data = $this->plan(['amount' => (string) ($this->_maxAmount + 1), 'rate' => '0.09', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testZeroAndNegativeAmountAreRejected(): void
    {
        foreach (['0', '-500000'] as $amount) {
            $data = $this->plan(['amount' => $amount, 'rate' => '0.09', 'weeks' => '52']);
            $this->assertSame('invalid', $data['error']);
        }
    }

    public function testNonFiniteRateOverflowIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '1e400', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testRateAboveFortyPercentIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.41', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testNegativeRateIsRejected(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '-0.01', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testArrayAmountIsRejectedBeforeCasting(): void
    {
        $data = $this->plan(['amount' => ['500000', '1'], 'rate' => '0.09', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testArrayRateIsRejectedBeforeCasting(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => ['0.09'], 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }

    public function testArrayWeeksIsRejectedBeforeCasting(): void
    {
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => ['52', '1']]);
        $this->assertSame('invalid', $data['error']);
    }

    public function testNoActiveBankFailsClosed(): void
    {
        Yii::$app->db->createCommand()->update('{{%bank}}', ['is_active' => 0])->execute();
        $data = $this->plan(['amount' => '500000', 'rate' => '0.09', 'weeks' => '52']);
        $this->assertSame('invalid', $data['error']);
    }
}
