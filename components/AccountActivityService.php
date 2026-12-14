<?php

declare(strict_types=1);

namespace app\components;

use app\models\User;
use app\models\UserRetentionAudit;

/**
 * SIP-0161: throttled `last_activity_at`/`last_activity_ip` updates for
 * authenticated requests, with rescue of inactivity-based deletion notices.
 */
class AccountActivityService
{
    public static function touchIntervalMinutes(): int
    {
        return max(1, (int) (getenv('GM_ACCOUNT_ACTIVITY_TOUCH_INTERVAL_MINUTES') ?: 30));
    }

    /**
     * Updates `last_activity_at`/`last_activity_ip` if the throttle interval has
     * elapsed. If the account was scheduled for deletion due to inactivity, the
     * schedule is cancelled (the user is clearly still active).
     *
     * @return bool true if the row was updated.
     */
    public static function touch(User $user, string $ip): bool
    {
        $now = time();
        $interval = self::touchIntervalMinutes() * 60;
        $last = (int) $user->last_activity_at;

        if ($last > 0 && ($now - $last) < $interval) {
            return false;
        }

        $attributes = ['last_activity_at', 'last_activity_ip'];
        $user->last_activity_at = $now;
        $user->last_activity_ip = $ip !== '' ? $ip : null;

        $rescued = false;
        if ((string) $user->scheduled_deletion_reason === User::DELETION_REASON_INACTIVITY) {
            $user->deletion_notice_sent_at = null;
            $user->scheduled_deletion_at = null;
            $user->scheduled_deletion_reason = null;
            $attributes = array_merge($attributes, ['deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);
            $rescued = true;
        }

        $user->save(false, $attributes);

        if ($rescued) {
            UserRetentionAudit::log((int) $user->id, UserRetentionAudit::ACTION_ACTIVITY_RESCUED, User::DELETION_REASON_INACTIVITY);
        }

        return true;
    }
}
