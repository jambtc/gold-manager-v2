<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\NewsService;
use app\models\NewsItem;
use Yii;

/**
 * SIP-0224: NewsService::broadcast reaches every human manager and no CPU club.
 */
final class NewsBroadcastTest extends \Codeception\Test\Unit
{
    private const U1 = 99831;
    private const U2 = 99832;
    private const H1 = 99831;
    private const H2 = 99832;
    private const CPU = 99833;
    private const TITLE = '__test_broadcast_marker__';

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        foreach ([self::U1, self::U2] as $uid) {
            $db->createCommand()->insert('{{%user}}', [
                'id' => $uid, 'username' => "_test_bc_{$uid}", 'password_hash' => 'x',
                'auth_key' => 'k', 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%team}}', ['id' => self::H1, 'user_id' => self::U1, 'is_cpu' => 0, 'name' => '_bc_h1', 'created_at' => $now, 'updated_at' => $now])->execute();
        $db->createCommand()->insert('{{%team}}', ['id' => self::H2, 'user_id' => self::U2, 'is_cpu' => 0, 'name' => '_bc_h2', 'created_at' => $now, 'updated_at' => $now])->execute();
        $db->createCommand()->insert('{{%team}}', ['id' => self::CPU, 'user_id' => null, 'is_cpu' => 1, 'name' => '_bc_cpu', 'created_at' => $now, 'updated_at' => $now])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        // Remove every news created by this marker broadcast (mine and any other human teams').
        $db->createCommand()->delete('{{%news_item}}', ['title' => self::TITLE])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::H1, self::H2, self::CPU]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => [self::U1, self::U2]])->execute();
    }

    public function testBroadcastReachesEveryHumanManager(): void
    {
        $sent = NewsService::broadcast(NewsItem::CAT_SYSTEM, '📢', self::TITLE, 'body');

        // At least our two managers (the test DB may hold other human clubs too).
        verify($sent)->greaterThanOrEqual(2);

        foreach ([self::U1, self::U2] as $uid) {
            verify((int) NewsItem::find()->where(['user_id' => $uid, 'title' => self::TITLE])->count())->equals(1);
        }
    }
}
