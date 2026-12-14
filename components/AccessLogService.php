<?php

declare(strict_types=1);

namespace app\components;

use app\models\User;
use app\models\UserAccessLog;
use app\models\UserRetentionAudit;
use Yii;

/**
 * SIP-0159: login access log + IP retention/anonymization.
 * SIP-0161: login-based rescue of `scheduled_deletion_reason = inactivity`.
 */
class AccessLogService
{
    public static function accessLogMaxRetentionDays(): int
    {
        return max(1, (int) (getenv('GM_ACCOUNT_ACCESS_LOG_MAX_RETENTION_DAYS') ?: 180));
    }

    public static function pruneMode(): string
    {
        $mode = (string) (getenv('GM_ACCOUNT_ACCESS_LOG_PRUNE_MODE') ?: 'delete');
        return in_array($mode, ['delete', 'anonymize'], true) ? $mode : 'delete';
    }

    /**
     * Records a login attempt and, on success, updates `last_login_at`/`last_login_ip`
     * and (per SIP-0161) rescues an inactivity-based scheduled deletion.
     *
     * @return bool true if a pending "inactivity" deletion was just cancelled by this login.
     */
    public static function recordLogin(User $user, bool $success, string $ip, string $userAgent, ?string $failureReason = null): bool
    {
        $log = new UserAccessLog();
        $log->user_id = (int) $user->id;
        $log->logged_at = time();
        $log->ip_address = $ip !== '' ? $ip : null;
        $log->user_agent = $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null;
        $log->success = $success;
        $log->failure_reason = $failureReason;
        $log->created_at = time();
        $log->save(false);

        if (!$success) {
            return false;
        }

        $rescued = false;
        $attributes = ['last_login_at', 'last_login_ip'];
        $user->last_login_at = time();
        $user->last_login_ip = $ip !== '' ? $ip : null;

        if ((string) $user->scheduled_deletion_reason === User::DELETION_REASON_INACTIVITY) {
            $user->deletion_notice_sent_at = null;
            $user->scheduled_deletion_at = null;
            $user->scheduled_deletion_reason = null;
            $attributes = array_merge($attributes, ['deletion_notice_sent_at', 'scheduled_deletion_at', 'scheduled_deletion_reason']);
            $rescued = true;
        }

        $user->save(false, $attributes);

        if ($rescued) {
            UserRetentionAudit::log((int) $user->id, UserRetentionAudit::ACTION_LOGIN_RESCUED, User::DELETION_REASON_INACTIVITY);
        }

        return $rescued;
    }

    /**
     * SIP-0159 "Esempio anonimizzazione": zero the last IPv4 octet, or keep only
     * the first 3 IPv6 groups (48 bits).
     */
    public static function anonymizeIp(string $ip): string
    {
        if ($ip === '') {
            return $ip;
        }
        if (str_contains($ip, ':')) {
            $parts = explode(':', $ip);
            $parts = array_slice(array_filter($parts, fn($p) => $p !== ''), 0, 3);
            return implode(':', $parts) . '::';
        }
        $parts = explode('.', $ip);
        if (count($parts) === 4) {
            $parts[3] = '0';
            return implode('.', $parts);
        }
        return $ip;
    }

    /**
     * SIP-0159: delete or anonymize access logs older than the retention window.
     *
     * @return array{candidates:int, processed:int, mode:string}
     */
    public static function pruneAccessLogs(bool $dryRun = false): array
    {
        $threshold = time() - self::accessLogMaxRetentionDays() * 86400;
        $mode = self::pruneMode();

        $query = UserAccessLog::find()
            ->where(['<', 'logged_at', $threshold])
            ->andWhere(['deleted_at' => null]);

        if ($mode === 'anonymize') {
            $query->andWhere(['anonymized_at' => null]);
        }

        $candidates = (clone $query)->count();
        $processed = 0;

        if (!$dryRun) {
            foreach ($query->each() as $log) {
                /** @var UserAccessLog $log */
                if ($mode === 'delete') {
                    $userId = (int) $log->user_id;
                    $log->delete();
                    UserRetentionAudit::log($userId, UserRetentionAudit::ACTION_ACCESS_LOG_DELETED);
                } else {
                    $log->ip_address = $log->ip_address !== null ? self::anonymizeIp($log->ip_address) : null;
                    $log->user_agent = null;
                    $log->anonymized_at = time();
                    $log->save(false, ['ip_address', 'user_agent', 'anonymized_at']);
                    UserRetentionAudit::log((int) $log->user_id, UserRetentionAudit::ACTION_ACCESS_LOG_ANON);
                }
                $processed++;
            }
        }

        return ['candidates' => (int) $candidates, 'processed' => $processed, 'mode' => $mode];
    }
}
