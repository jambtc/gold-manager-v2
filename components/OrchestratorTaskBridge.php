<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/**
 * SIP-0077: Bridge between the Go orchestrator and PHP command logic.
 * Delegates to canonical command actions, avoiding duplicate business logic.
 * Console STDOUT/STDERR/STDIN are silenced in web context.
 */
final class OrchestratorTaskBridge
{
    // ── CLI constant setup ────────────────────────────────────────────────────

    private static function boot(): void
    {
        if (!defined('STDOUT')) {
            define('STDOUT', fopen('/dev/null', 'w'));
        }
        if (!defined('STDERR')) {
            define('STDERR', fopen('/dev/null', 'w'));
        }
        if (!defined('STDIN')) {
            define('STDIN', fopen('/dev/null', 'r'));
        }
    }

    private static function economy(): \app\commands\EconomyController
    {
        self::boot();
        return new \app\commands\EconomyController('economy', Yii::$app);
    }

    private static function game(): \app\commands\GameController
    {
        self::boot();
        return new \app\commands\GameController('game', Yii::$app);
    }

    private static function notification(): \app\commands\NotificationController
    {
        self::boot();
        return new \app\commands\NotificationController('notification', Yii::$app);
    }

    private static function scouting(): \app\commands\ScoutingController
    {
        self::boot();
        return new \app\commands\ScoutingController('scouting', Yii::$app);
    }

    // ── Market ────────────────────────────────────────────────────────────────

    public static function resolveMarketAuctions(): array
    {
        $code = self::economy()->actionResolveMarketAuctions();
        return ['exit_code' => $code];
    }

    public static function marketRefresh(): array
    {
        $code = self::economy()->actionGenerateYouth();
        return ['exit_code' => $code];
    }

    public static function flashRefresh(): array
    {
        $code = self::economy()->actionRefreshFlashOpportunities();
        return ['exit_code' => $code];
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    public static function runYouthFixtures(): array
    {
        /** @var \yii\queue\Queue $queue */
        $queue = Yii::$app->get('queue');
        $queue->push(new \app\jobs\RunYouthFixturesJob());
        return ['exit_code' => 0];
    }

    /** SIP-0315: weather code for scheduled fixtures entering the 24h window. */
    public static function assignWeather(): array
    {
        return ['exit_code' => 0, 'assigned' => MatchWeather::assignDue()];
    }

    /** SIP-0317: player wages left unpaid after the 48h window are charged late. */
    public static function settleWages(): array
    {
        return ['exit_code' => 0, 'settled' => WagePaymentService::settleOverdue()];
    }

    public static function cupProgress(): array
    {
        return CupCompetitionService::progressAll();
    }

    public static function rebuildReputation(): array
    {
        return ReputationService::rebuildAll();
    }

    // ── Notifications ─────────────────────────────────────────────────────────

    public static function notificationDispatch(): array
    {
        $code = self::notification()->actionDispatch();
        return ['exit_code' => $code];
    }

    public static function preMatchNotifications(): array
    {
        $code = self::economy()->actionSendPreMatchNotifications();
        return ['exit_code' => $code];
    }

    public static function dailyDigest(): array
    {
        try {
            LeagueIntegrity::notifyAdmins();
        } catch (\Throwable $e) {
            Yii::error('League integrity check failed: ' . get_class($e), __METHOD__);
        }
        $code = self::economy()->actionSendDailyDigest();
        return ['exit_code' => $code];
    }

    // ── Economy ───────────────────────────────────────────────────────────────

    public static function payWages(): array
    {
        $code = self::economy()->actionPayWages();
        return ['exit_code' => $code];
    }

    public static function dailyTraining(): array
    {
        $code = self::economy()->actionApplyDailyTraining();
        return ['exit_code' => $code];
    }

    public static function weeklyRecovery(): array
    {
        $code = self::economy()->actionApplyWeeklyRecovery();
        return ['exit_code' => $code];
    }

    public static function loanReturns(): array
    {
        $code = self::economy()->actionProcessLoanReturns();
        return ['exit_code' => $code];
    }

    public static function autoRollover(): array
    {
        $code = self::economy()->actionAutoRollover();
        return ['exit_code' => $code];
    }

    public static function expansionPool(): array
    {
        $code = self::economy()->actionEnsureExpansionPool();
        return ['exit_code' => $code];
    }

    public static function applyCpuAiDecisions(): array
    {
        $code = self::economy()->actionApplyCpuAiDecisions();
        return ['exit_code' => $code];
    }

    // ── Game ──────────────────────────────────────────────────────────────────

    public static function cpuFormations(): array
    {
        // SIP-0209 #16: schedule one per-team event instead of a single heavy pass.
        $code = self::game()->actionScheduleCpuFormations();
        return ['exit_code' => $code];
    }

    public static function cpuFormationRefresh(int $teamId): array
    {
        $code = self::game()->actionRefreshCpuFormation($teamId);
        return ['exit_code' => $code];
    }

    public static function scoutingProcess(): array
    {
        $code = self::scouting()->actionProcess();
        return ['exit_code' => $code];
    }

    public static function scoutingRecommend(): array
    {
        $code = self::scouting()->actionRecommend();
        return ['exit_code' => $code];
    }

    public static function expireFriendlyChallenges(): array
    {
        $code = self::economy()->actionExpireFriendlyChallenges();
        return ['exit_code' => $code];
    }

    public static function expireTransfers(): array
    {
        $code = self::economy()->actionExpireTransfers();
        return ['exit_code' => $code];
    }

    // ── Academy ───────────────────────────────────────────────────────────────

    public static function academyDevelop(): array
    {
        $code = self::economy()->actionWeeklyAcademy();
        return ['exit_code' => $code];
    }

    // ── Bank ──────────────────────────────────────────────────────────────────

    private static function bank(): \app\commands\BankController
    {
        self::boot();
        return new \app\commands\BankController('bank', Yii::$app);
    }

    public static function processInstallments(): array
    {
        $code = self::bank()->actionProcessInstallments();
        return ['exit_code' => $code];
    }

    // ── Account retention (SIP-0299) ─────────────────────────────────────────

    /** @return array{scanned:int, notified:int, skipped:int} */
    public static function retentionScan(): array
    {
        return \app\components\AccountRetentionService::scanInactive();
    }

    /** @return array<string,mixed> */
    public static function retentionDelete(): array
    {
        return \app\components\AccountRetentionService::deleteExpired();
    }

    /** @return array<string,mixed> */
    public static function pruneAccessLogs(): array
    {
        return \app\components\AccessLogService::pruneAccessLogs();
    }

    /** @return array<string,mixed> */
    public static function pruneExpiredTransfers(): array
    {
        return \app\components\TransferRetentionService::pruneExpired();
    }
}
