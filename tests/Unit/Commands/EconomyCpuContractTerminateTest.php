<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\Contract;
use app\models\Player;
use app\models\Team;
use app\models\TeamTransaction;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

/**
 * Issue #115 (Sergio): a contract terminated by the CPU AI costs the same pro-rata fee
 * a human team pays, and without the budget for it the termination does not happen.
 */
final class EconomyCpuContractTerminateTest extends Unit
{
    private const TEAM_ID = 99864;
    private const PLAYER_ID = 998641;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_cpu_terminate_', 'budget' => 100_000, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'is_youth' => 0,
            'name' => '_test_cpu_terminate_player_', 'position' => 'MF', 'age' => 27,
            'general_skill' => 50, 'number' => 8, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'salary' => 10_000,
            'termination_fee' => 10_000, 'season_start' => 3, 'season_end' => 4,
            'status' => Contract::STATUS_ACTIVE, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCpuPaysTheProRataFeeAndReleasesThePlayer(): void
    {
        // Season 4 is the last of a 3–4 contract: half of the 10.000 fee.
        $this->terminate(4);

        $this->assertSame(95_000, (int) Team::findOne(self::TEAM_ID)?->budget);
        $this->assertSame(Contract::STATUS_TERMINATED, Contract::findOne(['player_id' => self::PLAYER_ID])?->status);
        $this->assertNull(Player::findOne(self::PLAYER_ID)?->team_id);
        $log = TeamTransaction::findOne(['team_id' => self::TEAM_ID, 'category' => TeamTransaction::CAT_CONTRACT_TERMINATION]);
        $this->assertNotNull($log);
        $this->assertSame(-5_000, (int) $log->amount);
    }

    public function testWithoutBudgetTheContractStays(): void
    {
        Team::updateAll(['budget' => 1_000], ['id' => self::TEAM_ID]);

        try {
            $this->terminate(3);
            $this->fail('a CPU team without budget for the fee must not terminate');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Insufficient budget', $e->getMessage());
        }

        $this->assertSame(1_000, (int) Team::findOne(self::TEAM_ID)?->budget);
        $this->assertSame(Contract::STATUS_ACTIVE, Contract::findOne(['player_id' => self::PLAYER_ID])?->status);
        $this->assertSame(self::TEAM_ID, (int) Player::findOne(self::PLAYER_ID)?->team_id);
    }

    private function terminate(int $season): void
    {
        (new ReflectionMethod(EconomyController::class, 'applyAiContractTerminate'))
            ->invoke(new EconomyController('economy', Yii::$app), self::TEAM_ID, ['player_id' => self::PLAYER_ID], $season, time());
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }
}
