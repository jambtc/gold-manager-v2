<?php

declare(strict_types=1);

namespace app\jobs;

use app\components\UserLanguage;
use app\models\User;
use Yii;
use yii\base\BaseObject;
use yii\queue\JobInterface;

/**
 * SIP-0159 / SIP-0161: sends a retention/deletion related email via the queue.
 *
 * `email` is a snapshot taken at enqueue time, so the message can still be
 * delivered even if the account is anonymized before the job runs.
 */
final class AccountRetentionMailJob extends BaseObject implements JobInterface
{
    public const INACTIVE_NOTICE_TEMPLATE = 'accountInactiveNotice';

    public int $userId = 0;
    public string $email = '';
    public string $username = '';
    public string $template = '';
    public string $subject = '';

    /** @var array<string,mixed> */
    public array $params = [];

    public function execute($queue): void
    {
        if ($this->email === '' || $this->template === '') {
            return;
        }

        try {
            Yii::$app->db->createCommand('SELECT 1')->execute();
        } catch (\Exception $e) {
            Yii::$app->db->close();
            Yii::$app->db->open();
        }

        $user = User::findOne($this->userId);

        $sent = false;
        try {
            // The body is rendered in the recipient's language; the subject was translated when queued.
            $sent = (bool) UserLanguage::run($user ?? $this->userId, fn (): bool => Yii::$app->mailer->compose($this->template, array_merge([
                'user' => $user,
                'username' => $this->username,
            ], $this->params))
                ->setFrom([Yii::$app->params['senderEmail'] => Yii::$app->params['senderName'] ?? 'Gold Manager'])
                ->setTo($this->email)
                ->setSubject($this->subject)
                ->send());
        } catch (\Throwable $e) {
            Yii::warning('AccountRetentionMailJob send failed: ' . $e->getMessage(), 'retention');
        }

        if (!$sent && $this->template === self::INACTIVE_NOTICE_TEMPLATE && $user !== null) {
            self::cancelUnnotifiedDeletion($user);
        }
    }

    /**
     * SIP-0298: an inactivity deletion must not stay scheduled without the notice.
     * Clearing the schedule lets the next scan send the notice again.
     */
    private static function cancelUnnotifiedDeletion(User $user): void
    {
        if ((string) $user->scheduled_deletion_reason !== User::DELETION_REASON_INACTIVITY) {
            return;
        }

        $user->deletion_notice_sent_at = null;
        $user->scheduled_deletion_at = null;
        $user->scheduled_deletion_reason = null;
        $user->save(false, ['deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);
        Yii::warning('Inactivity notice not sent to user #' . (int) $user->id . ': scheduled deletion cancelled.', 'retention');
    }
}
