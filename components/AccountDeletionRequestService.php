<?php

declare(strict_types=1);

namespace app\components;

use app\jobs\AccountRetentionMailJob;
use app\models\User;
use app\models\UserRetentionAudit;
use Yii;

/**
 * SIP-0161: user-initiated account deletion request with a grace period
 * during which the request can be cancelled.
 */
class AccountDeletionRequestService
{
    public static function graceDays(): int
    {
        return max(1, (int) (getenv('GM_USER_REQUESTED_DELETION_GRACE_DAYS') ?: 15));
    }

    /**
     * Validates and records a voluntary deletion request.
     *
     * @return array{ok:bool, error?:string}
     */
    public static function requestDeletion(User $user, string $password, bool $confirmed): array
    {
        if (!$confirmed) {
            return ['ok' => false, 'error' => Yii::t('app', 'Please confirm the account deletion checkbox.')];
        }

        if ($password === '' || !$user->validatePassword($password)) {
            return ['ok' => false, 'error' => Yii::t('app', 'Current password is incorrect.')];
        }

        if ((string) $user->scheduled_deletion_reason === User::DELETION_REASON_USER_REQUEST) {
            return ['ok' => false, 'error' => Yii::t('app', 'Account deletion has already been requested.')];
        }

        $now = time();
        $deletionAt = $now + self::graceDays() * 86400;

        $user->delete_requested_at = $now;
        $user->scheduled_deletion_at = $deletionAt;
        $user->scheduled_deletion_reason = User::DELETION_REASON_USER_REQUEST;
        $user->save(false, ['delete_requested_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);

        UserRetentionAudit::log(
            (int) $user->id,
            UserRetentionAudit::ACTION_DELETION_REQUESTED,
            User::DELETION_REASON_USER_REQUEST,
            $deletionAt
        );

        self::queueMail($user, 'accountDeletionRequested', UserLanguage::run($user, static fn (): string => Yii::t('app', 'Account deletion requested — Gold Manager')), [
            'deletionDate' => date('d/m/Y', $deletionAt),
            'cancelUrl' => Yii::$app->urlManager->createAbsoluteUrl(['/user/profile']),
            'privacyUrl' => Yii::$app->urlManager->createAbsoluteUrl(['/site/privacy']),
        ]);

        return ['ok' => true];
    }

    /**
     * Cancels a pending deletion request (any reason — voluntary or inactivity).
     *
     * @return array{ok:bool, error?:string}
     */
    public static function cancelDeletion(User $user): array
    {
        if ($user->scheduled_deletion_at === null && $user->scheduled_deletion_reason === null) {
            return ['ok' => false, 'error' => Yii::t('app', 'No deletion request to cancel.')];
        }

        $reason = (string) $user->scheduled_deletion_reason;

        $user->delete_requested_at = null;
        $user->deletion_notice_sent_at = null;
        $user->scheduled_deletion_at = null;
        $user->scheduled_deletion_reason = null;
        $user->save(false, ['delete_requested_at', 'deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);

        UserRetentionAudit::log((int) $user->id, UserRetentionAudit::ACTION_DELETION_CANCELLED, $reason ?: null);

        if ($reason === User::DELETION_REASON_USER_REQUEST) {
            self::queueMail($user, 'accountDeletionCancelled', UserLanguage::run($user, static fn (): string => Yii::t('app', 'Account deletion cancelled — Gold Manager')), []);
        }

        return ['ok' => true];
    }

    /**
     * @param array<string,mixed> $params
     */
    private static function queueMail(User $user, string $template, string $subject, array $params): void
    {
        $email = (string) ($user->email ?? '');
        if ($email === '') {
            return;
        }

        Yii::$app->queue->push(new AccountRetentionMailJob([
            'userId' => (int) $user->id,
            'email' => $email,
            'username' => (string) $user->username,
            'template' => $template,
            'subject' => $subject,
            'params' => $params,
        ]));
    }
}
