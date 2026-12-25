<?php

declare(strict_types=1);

namespace app\tests\Unit\Commands;

use app\commands\EconomyController;
use app\models\Contract;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\Player;
use Codeception\Test\Unit;
use Yii;

/**
 * SIP-0319 follow-up: a season-end contract expiry on a human team must clear
 * the player from that team's saved active formation, not just null team_id
 * (components/FormationAvailabilityService::removePlayerFromFormations).
 */
final class EconomyContractExpiryFormationCleanupTest extends Unit
{
    private const USER_ID = 99862;
    private const TEAM_ID = 99862;
    private const PLAYER_ID = 998621;
    private const FORMATION_ID = 99862;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_test_econ_expiry_',
            'password_hash' => 'x', 'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'is_cpu' => 0,
            'name' => '_test_econ_expiry_', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'is_youth' => 0,
            'name' => '_test_econ_expiry_player_', 'position' => 'MF', 'age' => 27,
            'general_skill' => 50, 'number' => null, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%contract}}', [
            'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'salary' => 10_000,
            'termination_fee' => 0, 'season_start' => 1, 'season_end' => 2,
            'status' => Contract::STATUS_ACTIVE, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%formation}}', [
            'id' => self::FORMATION_ID, 'team_id' => self::TEAM_ID,
            'name' => '_test_econ_expiry_formation_', 'is_active' => 1, 'is_youth' => 0, 'is_snapshot' => 0,
            'captain_player_id' => self::PLAYER_ID, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%formation_slot}}', [
            'formation_id' => self::FORMATION_ID, 'zone' => 1011, 'player_id' => self::PLAYER_ID,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%formation_slot}}', ['formation_id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%formation}}', ['id' => self::FORMATION_ID])->execute();
        $db->createCommand()->delete('{{%player_pool}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%contract}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }

    public function testExpiredContractReleaseClearsTheSavedFormation(): void
    {
        $ec = new EconomyController('economy', Yii::$app);
        $method = new \ReflectionMethod(EconomyController::class, 'expireContractsAndReleaseFreeAgents');
        $result = $method->invoke($ec, [self::TEAM_ID], 3);

        $this->assertSame(1, $result['expired']);
        $this->assertSame(1, $result['released']);
        $this->assertSame(
            Contract::STATUS_EXPIRED,
            Contract::findOne(['player_id' => self::PLAYER_ID])?->status
        );
        $this->assertNull(Player::findOne(self::PLAYER_ID)?->team_id);

        $this->assertNull(FormationSlot::findOne([
            'formation_id' => self::FORMATION_ID, 'player_id' => self::PLAYER_ID,
        ]));
        $this->assertNull(Formation::findOne(self::FORMATION_ID)?->captain_player_id);
    }
}
