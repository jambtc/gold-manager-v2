<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Contract;
use app\models\Player;
use Yii;

/**
 * The CPU AI strategy pass eager-loads Player::activeContract to read each player's contract
 * end season and salary. That relation did not exist, so cpu.ai_strategy 500'd on every run
 * ("Player has no relation named activeContract") and never once succeeded. This pins the
 * relation down: exactly the active contract, resolvable both lazily and via with().
 */
final class PlayerActiveContractTest extends \Codeception\Test\Unit
{
    private const TEAM_ID = 99861;
    private const PLAYER_ID = 998611;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_active_contract_', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'name' => 'Test Player',
            'number' => null, 'position' => 'MF', 'is_youth' => 0, 'general_skill' => 50,
            'skill_tr' => 50, 'skill_tc' => 50, 'skill_cr' => 50, 'skill_pa' => 50,
            'skill_rg' => 50, 'skill_cn' => 50, 'skill_df' => 50, 'skill_po' => 50,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // One active contract (the one the relation must return) and one stale expired one.
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID,
            'salary' => 1000, 'season_start' => 1, 'season_end' => 5,
            'status' => Contract::STATUS_ACTIVE, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID,
            'salary' => 999, 'season_start' => 0, 'season_end' => 2,
            'status' => Contract::STATUS_EXPIRED, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }

    public function testActiveContractRelationReturnsOnlyTheActiveOne(): void
    {
        $player = Player::findOne(self::PLAYER_ID);
        verify($player)->notNull();
        verify($player->activeContract)->notNull();
        verify((int) $player->activeContract->season_end)->equals(5);
        verify((int) $player->activeContract->salary)->equals(1000);
    }

    public function testEagerLoadMatchesTheCpuAiStrategyAccessPattern(): void
    {
        // The exact query shape that used to throw in the CPU AI strategy pass.
        $players = Player::find()
            ->with('activeContract')
            ->where(['team_id' => self::TEAM_ID])
            ->all();

        verify($players)->arrayCount(1);
        $p = $players[0];
        verify((int) ($p->activeContract?->season_end ?? 0))->equals(5);
        verify((int) ($p->activeContract?->salary ?? 0))->equals(1000);
    }
}
