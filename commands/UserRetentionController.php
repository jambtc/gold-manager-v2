<?php

declare(strict_types=1);

namespace app\commands;

use app\components\AccessLogService;
use app\components\AccountRetentionService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * SIP-0159 / SIP-0161: inactive account retention, deletion and access log pruning.
 */
final class UserRetentionController extends Controller
{
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun']);
    }

    /**
     * Scans for accounts inactive beyond the notice threshold, schedules an
     * "inactivity" deletion and queues the notice email.
     *
     * Usage: ./yii user-retention/scan-inactive [--dryRun=1]
     */
    public function actionScanInactive(): int
    {
        $result = AccountRetentionService::scanInactive($this->dryRun);

        $this->stdout(sprintf(
            "%sscan-inactive: scanned=%d notified=%d skipped=%d\n",
            $this->dryRun ? '[dry-run] ' : '',
            $result['scanned'],
            $result['notified'],
            $result['skipped']
        ));

        return ExitCode::OK;
    }

    /**
     * Deletes (soft-delete + anonymize) accounts whose scheduled deletion is
     * due, for both `inactivity` and `user_request` reasons.
     *
     * Usage: ./yii user-retention/delete-expired [--dryRun=1]
     */
    public function actionDeleteExpired(): int
    {
        $result = AccountRetentionService::deleteExpired($this->dryRun);

        $this->stdout(sprintf(
            "%sdelete-expired: scanned=%d deleted=%d rescued=%d skipped=%d\n",
            $this->dryRun ? '[dry-run] ' : '',
            $result['scanned'],
            $result['deleted'],
            $result['rescued'],
            $result['skipped']
        ));

        return ExitCode::OK;
    }

    /**
     * Deletes or anonymizes access log entries older than the retention window.
     *
     * Usage: ./yii user-retention/prune-access-logs [--dryRun=1]
     */
    public function actionPruneAccessLogs(): int
    {
        $result = AccessLogService::pruneAccessLogs($this->dryRun);

        $this->stdout(sprintf(
            "%sprune-access-logs: mode=%s candidates=%d processed=%d\n",
            $this->dryRun ? '[dry-run] ' : '',
            $result['mode'],
            $result['candidates'],
            $result['processed']
        ));

        return ExitCode::OK;
    }
}
