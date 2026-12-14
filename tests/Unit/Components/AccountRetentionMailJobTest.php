<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\jobs\AccountRetentionMailJob;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\db\Transaction;
use yii\mail\MailerInterface;
use yii\queue\Queue;

/**
 * SIP-0298: an inactivity deletion does not stay scheduled when the notice is not sent.
 */
final class AccountRetentionMailJobTest extends Unit
{
    private ?Transaction $_transaction = null;
    private ?MailerInterface $_mailer = null;
    private int $_userId = 0;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_mailer = Yii::$app->mailer;
        Yii::$app->db->createCommand()->insert('{{%user}}', [
            'username' => 'retention-mail-' . bin2hex(random_bytes(6)),
            'email' => 'retention-' . bin2hex(random_bytes(6)) . '@example.test',
            'password_hash' => 'test-only', 'auth_key' => 'test-only',
            'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE,
            'created_at' => time(), 'updated_at' => time(),
            'deletion_notice_sent_at' => time(),
            'scheduled_deletion_at' => time() + 15 * 86400,
            'scheduled_deletion_reason' => User::DELETION_REASON_INACTIVITY,
        ])->execute();
        $this->_userId = (int) Yii::$app->db->getLastInsertID();
    }

    protected function _after(): void
    {
        Yii::$app->set('mailer', $this->_mailer);
        $this->_transaction?->rollBack();
    }

    public function testFailedNoticeCancelsTheScheduledDeletion(): void
    {
        Yii::$app->set('mailer', $this->mailerThatFails());

        $this->job(AccountRetentionMailJob::INACTIVE_NOTICE_TEMPLATE)->execute($this->createMock(Queue::class));

        $user = User::findOne($this->_userId);
        $this->assertNull($user->scheduled_deletion_at);
        $this->assertNull($user->deletion_notice_sent_at);
        $this->assertNull($user->scheduled_deletion_reason);
    }

    public function testSentNoticeKeepsTheScheduledDeletion(): void
    {
        $this->job(AccountRetentionMailJob::INACTIVE_NOTICE_TEMPLATE)->execute($this->createMock(Queue::class));

        $this->assertNotNull(User::findOne($this->_userId)->scheduled_deletion_at);
    }

    public function testOtherFailedEmailsDoNotTouchTheSchedule(): void
    {
        Yii::$app->set('mailer', $this->mailerThatFails());

        $this->job('accountDeletionCancelled')->execute($this->createMock(Queue::class));

        $this->assertNotNull(User::findOne($this->_userId)->scheduled_deletion_at);
    }

    private function job(string $template): AccountRetentionMailJob
    {
        $user = User::findOne($this->_userId);

        return new AccountRetentionMailJob([
            'userId' => $this->_userId,
            'email' => (string) $user->email,
            'username' => (string) $user->username,
            'template' => $template,
            'subject' => 'Test',
            'params' => [
                'deletionDate' => date('d/m/Y', time() + 15 * 86400),
                'loginUrl' => 'https://example.test/site/login',
                'privacyUrl' => 'https://example.test/site/privacy',
            ],
        ]);
    }

    private function mailerThatFails(): MailerInterface
    {
        return new class (['viewPath' => '@app/mail', 'useFileTransport' => false]) extends \yii\symfonymailer\Mailer {
            protected function sendMessage($message): bool
            {
                return false;
            }
        };
    }
}
