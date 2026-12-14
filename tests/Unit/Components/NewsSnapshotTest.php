<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\NewsService;
use app\controllers\NotificationController;
use app\models\NewsItem;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;

final class NewsSnapshotTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_ownerId;
    private int $_otherId;
    private mixed $_identity;
    private string $_responseFormat;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_responseFormat = Yii::$app->response->format;
        $ids = [];
        foreach (range(1, 2) as $index) {
            Yii::$app->db->createCommand()->insert('{{%user}}', [
                'username' => 'news-snapshot-' . $index . '-' . bin2hex(random_bytes(6)),
                'password_hash' => 'unused',
                'auth_key' => 'unused',
                'role' => User::ROLE_MANAGER,
                'status' => User::STATUS_ACTIVE,
                'created_at' => time(),
                'updated_at' => time(),
            ])->execute();
            $ids[] = (int) Yii::$app->db->getLastInsertID();
        }
        [$this->_ownerId, $this->_otherId] = $ids;
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->response->format = $this->_responseFormat;
        $this->_transaction?->rollBack();
    }

    private function insert(int $userId, bool $read = false): int
    {
        $id = NewsService::create($userId, NewsItem::CAT_SYSTEM, 'i', 'Snapshot test');
        if ($read) {
            NewsItem::updateAll(['is_read' => 1], ['id' => $id]);
        }
        return $id;
    }

    public function testEmptyAndOtherUserNews(): void
    {
        $empty = ['unread_count' => 0, 'latest_id' => 0];
        $this->assertSame($empty, NewsService::snapshot($this->_ownerId));
        $otherNews = $this->insert($this->_otherId);
        $this->assertSame($empty, NewsService::snapshot($this->_ownerId));
        $this->assertSame(['unread_count' => 1, 'latest_id' => $otherNews], NewsService::snapshot($this->_otherId));
    }

    public function testReadUnreadCreationAndDeletion(): void
    {
        $first = $this->insert($this->_ownerId);
        $read = $this->insert($this->_ownerId, true);
        $this->insert($this->_otherId);
        $this->assertSame(['unread_count' => 1, 'latest_id' => $read], NewsService::snapshot($this->_ownerId));
        $last = $this->insert($this->_ownerId);
        $this->assertSame(['unread_count' => 2, 'latest_id' => $last], NewsService::snapshot($this->_ownerId));
        NewsItem::deleteAll(['id' => $last]);
        $this->assertSame(['unread_count' => 1, 'latest_id' => $read], NewsService::snapshot($this->_ownerId));
        NewsItem::deleteAll(['id' => [$first, $read]]);
        $this->assertSame(['unread_count' => 0, 'latest_id' => 0], NewsService::snapshot($this->_ownerId));
    }

    public function testMarkReadIsIsolatedAndDoesNotHideLatestId(): void
    {
        $last = $this->insert($this->_ownerId);
        $other = $this->insert($this->_otherId);
        NewsService::markAllRead($this->_ownerId);
        $this->assertSame(['unread_count' => 0, 'latest_id' => $last], NewsService::snapshot($this->_ownerId));
        $this->assertSame(['unread_count' => 1, 'latest_id' => $other], NewsService::snapshot($this->_otherId));
    }

    public function testSnapshotUsesOneQuery(): void
    {
        $this->insert($this->_ownerId);
        $db = Yii::$app->db;
        $profiling = $db->enableProfiling;
        $logger = Yii::getLogger();
        Yii::setLogger(new \yii\log\Logger(['flushInterval' => 0]));
        $db->enableProfiling = true;
        try {
            [$before] = Yii::getLogger()->getDbProfiling();
            $snapshot = NewsService::snapshot($this->_ownerId);
            [$after] = Yii::getLogger()->getDbProfiling();
            $this->assertSame(1, $after - $before);
            $this->assertSame(1, $snapshot['unread_count']);
        } finally {
            $db->enableProfiling = $profiling;
            Yii::setLogger($logger);
        }
    }

    public function testPollUsesAuthenticatedUserSnapshot(): void
    {
        $last = $this->insert($this->_ownerId, true);
        $this->insert($this->_otherId);
        Yii::$app->user->setIdentity(User::findOne($this->_ownerId));
        $controller = new NotificationController('notification', Yii::$app);
        $this->assertSame(['ok' => true, 'unread_count' => 0, 'latest_id' => $last], $controller->actionPoll());
        $this->assertSame(\yii\web\Response::FORMAT_JSON, Yii::$app->response->format);
    }
}
