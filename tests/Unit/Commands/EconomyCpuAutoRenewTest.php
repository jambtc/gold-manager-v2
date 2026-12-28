<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\Contract;
use Codeception\Test\Unit;
use ReflectionMethod;
use Yii;

/**
 * Issue #111: the silent CPU renewal after a season-end award lasts exactly 2 seasons
 * (next season and the one after), like a 2-season renewal from the contracts page (#108).
 */
final class EconomyCpuAutoRenewTest extends Unit
{
    private const TEAM_ID = 99863;
    private const PLAYER_ID = 998631;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_cpu_autorenew_', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'is_youth' => 0,
            'name' => '_test_cpu_autorenew_player_', 'position' => 'MF', 'age' => 27,
            'general_skill' => 50, 'number' => null, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'salary' => 10_000,
            'termination_fee' => 0, 'season_start' => 2, 'season_end' => 3,
            'status' => Contract::STATUS_ACTIVE, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCpuRenewalCoversExactlyTheNextTwoSeasons(): void
    {
        $old = Contract::findOne(['player_id' => self::PLAYER_ID, 'status' => Contract::STATUS_ACTIVE]);
        $this->assertNotNull($old);

        $renew = new ReflectionMethod(EconomyController::class, 'autoRenewCpuContract');
        $renew->invoke(new EconomyController('economy', Yii::$app), $old, 12_000, 3);

        $old->refresh();
        $this->assertSame(Contract::STATUS_EXPIRED, $old->status);
        $new = Contract::findOne(['player_id' => self::PLAYER_ID, 'status' => Contract::STATUS_ACTIVE]);
        $this->assertNotNull($new);
        $this->assertSame([4, 5], [(int) $new->season_start, (int) $new->season_end]);
        $this->assertSame(12_000, (int) $new->salary);
        $this->assertSame(Contract::calcTerminationFee(12_000, 2, 0.40), (int) $new->termination_fee);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }
}
