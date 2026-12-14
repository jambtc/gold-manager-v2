<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AchievementService;
use app\models\Team;
use app\models\TeamTransaction;
use Yii;

/**
 * SIP-0224: unlocking an achievement credits a symbolic money reward, exactly once.
 */
final class AchievementRewardTest extends \Codeception\Test\Unit
{
    private const UID = 99821;
    private const TEAM = 99821;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::UID, 'username' => '_test_ach_reward_', 'password_hash' => 'x',
            'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM, 'user_id' => self::UID, 'is_cpu' => 0, 'name' => '_ach_team',
            'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%team_transaction}}', ['team_id' => self::TEAM])->execute();
        $db->createCommand()->delete('{{%news_item}}', ['user_id' => self::UID])->execute();
        $db->createCommand()->delete('{{%manager_achievement}}', ['user_id' => self::UID])->execute();
        $db->createCommand()->delete('{{%manager_trophy}}', ['user_id' => self::UID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::UID])->execute();
    }

    public function testUnlockCreditsRewardExactlyOnce(): void
    {
        verify(AchievementService::unlock(self::UID, 'first_win'))->true();

        verify((int) Team::findOne(self::TEAM)->budget)->equals(25000);
        verify((int) TeamTransaction::find()
            ->where(['team_id' => self::TEAM, 'category' => TeamTransaction::CAT_ACHIEVEMENT_REWARD])
            ->count())->equals(1);

        // Re-unlock the same achievement: idempotent, no second credit.
        verify(AchievementService::unlock(self::UID, 'first_win'))->false();
        verify((int) Team::findOne(self::TEAM)->budget)->equals(25000);
        verify((int) TeamTransaction::find()
            ->where(['team_id' => self::TEAM, 'category' => TeamTransaction::CAT_ACHIEVEMENT_REWARD])
            ->count())->equals(1);
    }
}
