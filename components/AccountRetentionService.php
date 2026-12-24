<?php

declare(strict_types=1);

namespace app\components;

use app\jobs\AccountRetentionMailJob;
use app\models\Team;
use app\models\User;
use app\models\UserRetentionAudit;
use Yii;

/**
 * SIP-0159 / SIP-0161: inactive-account retention scan and deletion.
 */
class AccountRetentionService
{
    public static function enabled(): bool
    {
        return (string) (getenv('GM_ACCOUNT_RETENTION_ENABLED') ?: '1') === '1';
    }

    public static function retentionDays(): int
    {
        return max(1, (int) (getenv('GM_ACCOUNT_RETENTION_DAYS') ?: 180));
    }

    public static function noticeDays(): int
    {
        return max(1, (int) (getenv('GM_ACCOUNT_DELETION_NOTICE_DAYS') ?: 15));
    }

    public static function noticeThresholdDays(): int
    {
        return max(1, self::retentionDays() - self::noticeDays());
    }

    /**
     * SIP-0161: effective_last_seen_at = max(last_login_at, last_activity_at),
     * falling back to created_at for legacy rows with neither.
     */
    public static function effectiveLastSeenAt(User $user): int
    {
        $seen = max((int) $user->last_login_at, (int) $user->last_activity_at);
        return $seen > 0 ? $seen : (int) $user->created_at;
    }

    public static function isExcluded(User $user): bool
    {
        return $user->isRetentionExempt() || $user->status === User::STATUS_DELETED;
    }

    /**
     * Scans for accounts inactive beyond the notice threshold and schedules
     * an "inactivity" deletion + sends the notice email.
     *
     * @return array{scanned:int, notified:int, skipped:int}
     */
    public static function scanInactive(bool $dryRun = false): array
    {
        $scanned = 0;
        $notified = 0;
        $skipped = 0;

        if (!self::enabled()) {
            return ['scanned' => $scanned, 'notified' => $notified, 'skipped' => $skipped];
        }

        $noticeThreshold = time() - self::noticeThresholdDays() * 86400;

        $candidates = User::find()
            ->where(['<', 'last_login_at', $noticeThreshold])
            ->andWhere(['scheduled_deletion_at' => null])
            ->andWhere(['not', ['status' => User::STATUS_DELETED]])
            ->all();

        foreach ($candidates as $user) {
            /** @var User $user */
            $scanned++;

            if (self::isExcluded($user)) {
                $skipped++;
                if (!$dryRun) {
                    $action = $user->is_system
                        ? UserRetentionAudit::ACTION_SKIPPED_GENERATED
                        : UserRetentionAudit::ACTION_SKIPPED_EXEMPT;
                    UserRetentionAudit::log((int) $user->id, $action);
                }
                continue;
            }

            // SIP-0299 (option A): without an email the notice cannot be sent,
            // so no deletion is scheduled until the manager adds one.
            if (trim((string) $user->email) === '') {
                $skipped++;
                continue;
            }

            $effective = self::effectiveLastSeenAt($user);
            if ($effective >= $noticeThreshold) {
                // Recent activity (SIP-0161): not actually inactive.
                continue;
            }

            // SIP-0299: long-inactive accounts still get the full notice period.
            $deletionAt = max(
                $effective + self::retentionDays() * 86400,
                time() + self::noticeDays() * 86400
            );

            if (!$dryRun) {
                $user->deletion_notice_sent_at = time();
                $user->scheduled_deletion_at = $deletionAt;
                $user->scheduled_deletion_reason = User::DELETION_REASON_INACTIVITY;
                $user->save(false, ['deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);

                UserRetentionAudit::log(
                    (int) $user->id,
                    UserRetentionAudit::ACTION_NOTICE_SENT,
                    User::DELETION_REASON_INACTIVITY,
                    $deletionAt
                );

                self::queueNotice($user, $deletionAt);
            }

            $notified++;
        }

        return ['scanned' => $scanned, 'notified' => $notified, 'skipped' => $skipped];
    }

    /**
     * Deletes (soft-delete + anonymize) accounts whose scheduled deletion is due,
     * for both `inactivity` and `user_request` reasons. Rescues `inactivity`
     * deletions if the user has been active since the notice was sent.
     *
     * @return array{scanned:int, deleted:int, rescued:int, skipped:int}
     */
    public static function deleteExpired(bool $dryRun = false): array
    {
        $scanned = 0;
        $deleted = 0;
        $rescued = 0;
        $skipped = 0;

        $now = time();
        $candidates = User::find()
            ->where(['<=', 'scheduled_deletion_at', $now])
            ->andWhere(['not', ['scheduled_deletion_at' => null]])
            ->andWhere(['not', ['status' => User::STATUS_DELETED]])
            ->all();

        foreach ($candidates as $user) {
            /** @var User $user */
            $scanned++;

            if (self::isExcluded($user)) {
                $skipped++;
                if (!$dryRun) {
                    $action = $user->is_system
                        ? UserRetentionAudit::ACTION_SKIPPED_GENERATED
                        : UserRetentionAudit::ACTION_SKIPPED_EXEMPT;
                    UserRetentionAudit::log((int) $user->id, $action);
                }
                continue;
            }

            $reason = (string) ($user->scheduled_deletion_reason ?: User::DELETION_REASON_INACTIVITY);

            // SIP-0159/SIP-0161: never delete an account that has been used
            // (login or activity) after the notice was sent — inactivity only.
            if ($reason === User::DELETION_REASON_INACTIVITY) {
                $effective = self::effectiveLastSeenAt($user);
                if ($effective > (int) $user->deletion_notice_sent_at) {
                    $rescued++;
                    if (!$dryRun) {
                        $user->deletion_notice_sent_at = null;
                        $user->scheduled_deletion_at = null;
                        $user->scheduled_deletion_reason = null;
                        $user->save(false, ['deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);
                        UserRetentionAudit::log((int) $user->id, UserRetentionAudit::ACTION_ACTIVITY_RESCUED, User::DELETION_REASON_INACTIVITY);
                    }
                    continue;
                }
            }

            $deleted++;
            if (!$dryRun) {
                $scheduledAt = (int) $user->scheduled_deletion_at;
                self::softDeleteAndAnonymize($user);
                UserRetentionAudit::log((int) $user->id, UserRetentionAudit::ACTION_DELETED, $reason, $scheduledAt);
            }
        }

        return ['scanned' => $scanned, 'deleted' => $deleted, 'rescued' => $rescued, 'skipped' => $skipped];
    }

    /**
     * Soft-delete + anonymize (SIP-0159 "Anonimizzazione") and free the user's
     * club so it can be picked up by CPU management.
     */
    public static function softDeleteAndAnonymize(User $user): void
    {
        $id = (int) $user->id;

        $user->status = User::STATUS_DELETED;
        $user->email = "deleted_user_{$id}@deleted.local";
        $user->username = "Deleted User #{$id}";
        $user->password_hash = Yii::$app->security->generatePasswordHash(Yii::$app->security->generateRandomString());
        $user->auth_key = Yii::$app->security->generateRandomString();
        $user->access_token = null;
        $user->last_login_ip = null;
        $user->last_activity_ip = null;
        $user->telegram_bot_token = null;
        $user->telegram_chat_id = null;
        $user->updated_at = time();
        $user->save(false, [
            'status', 'email', 'username', 'password_hash', 'auth_key', 'access_token',
            'last_login_ip', 'last_activity_ip', 'telegram_bot_token', 'telegram_chat_id', 'updated_at',
        ]);

        $team = Team::findOne(['user_id' => $id]);
        if ($team) {
            $team->user_id = null;
            $team->is_cpu = 1;
            $team->save(false, ['user_id', 'is_cpu']);
        }
    }

    private static function queueNotice(User $user, int $deletionAt): void
    {
        $email = (string) ($user->email ?? '');
        if ($email === '') {
            return;
        }

        /** @var \yii\queue\Queue $queue */
        $queue = Yii::$app->get('queue');
        $queue->push(new AccountRetentionMailJob([
            'userId' => (int) $user->id,
            'email' => $email,
            'username' => (string) $user->username,
            'template' => AccountRetentionMailJob::INACTIVE_NOTICE_TEMPLATE,
            'subject' => UserLanguage::run($user, static fn (): string => Yii::t('app', 'Inactive account notice — Gold Manager')),
            'params' => [
                'deletionDate' => date('d/m/Y', $deletionAt),
                'loginUrl' => Yii::$app->urlManager->createAbsoluteUrl(['/site/login']),
                'privacyUrl' => Yii::$app->urlManager->createAbsoluteUrl(['/site/privacy']),
            ],
        ]));
    }
}
