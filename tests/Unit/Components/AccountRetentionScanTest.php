<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\AccountRetentionService;
use app\components\OrchestratorTaskBridge;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\queue\Queue;

/**
 * SIP-0299: retention scan run by the orchestrator.
 * - option A: accounts without an email are never scheduled for deletion;
 * - long-inactive accounts still get the full notice period before deletion.
 */
final class AccountRetentionScanTest extends Unit
{
    private ?Transaction $_transaction = null;
    private mixed $_queue = null;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_queue = Yii::$app->has('queue') ? Yii::$app->get('queue') : null;
        Yii::$app->set('queue', $this->createMock(Queue::class));
    }

    protected function _after(): void
    {
        $this->_transaction?->rollBack();
        Yii::$app->set('queue', $this->_queue);
    }

    private function user(string $email, int $lastSeen): User
    {
        $user = new User();
        $user->username = 'retention-' . bin2hex(random_bytes(5));
        $user->email = $email;
        $user->auth_key = Yii::$app->security->generateRandomString();
        $user->password_hash = Yii::$app->security->generatePasswordHash('secret-' . bin2hex(random_bytes(4)), 4);
        $user->status = User::STATUS_ACTIVE;
        $user->created_at = $lastSeen;
        $user->updated_at = $lastSeen;
        $user->last_login_at = $lastSeen;
        $this->assertTrue($user->save(false));

        return $user;
    }

    public function testUserWithoutEmailIsNotScheduled(): void
    {
        $user = $this->user('', time() - 400 * 86400);

        AccountRetentionService::scanInactive();

        $user->refresh();
        $this->assertNull($user->scheduled_deletion_at);
        $this->assertNull($user->deletion_notice_sent_at);
    }

    public function testLongInactiveUserGetsTheFullNoticePeriod(): void
    {
        $user = $this->user('retention-' . bin2hex(random_bytes(4)) . '@example.test', time() - 400 * 86400);
        $before = time();

        AccountRetentionService::scanInactive();

        $user->refresh();
        $this->assertNotNull($user->scheduled_deletion_at);
        $this->assertGreaterThanOrEqual(
            $before + AccountRetentionService::noticeDays() * 86400,
            (int) $user->scheduled_deletion_at
        );
    }

    public function testDeletionNeverPrecedesTheRetentionDeadline(): void
    {
        $lastSeen = time() - (AccountRetentionService::noticeThresholdDays() + 2) * 86400;
        $user = $this->user('retention-' . bin2hex(random_bytes(4)) . '@example.test', $lastSeen);

        AccountRetentionService::scanInactive();

        $user->refresh();
        $this->assertGreaterThanOrEqual(
            $lastSeen + AccountRetentionService::retentionDays() * 86400,
            (int) $user->scheduled_deletion_at
        );
    }

    public function testDryRunChangesNothing(): void
    {
        $user = $this->user('retention-' . bin2hex(random_bytes(4)) . '@example.test', time() - 400 * 86400);

        $result = AccountRetentionService::scanInactive(true);

        $user->refresh();
        $this->assertNull($user->scheduled_deletion_at);
        $this->assertGreaterThanOrEqual(1, $result['notified']);
    }

    public function testBridgeReturnsTheServiceCounters(): void
    {
        $this->assertSame(['scanned', 'notified', 'skipped'], array_keys(OrchestratorTaskBridge::retentionScan()));
        $this->assertArrayHasKey('deleted', OrchestratorTaskBridge::retentionDelete());
        $this->assertNotEmpty(OrchestratorTaskBridge::pruneAccessLogs());
    }
}
