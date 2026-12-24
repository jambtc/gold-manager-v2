<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\FriendlyChallengeService;
use app\components\OrchestratorTaskBridge;
use Yii;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/**
 * SIP-0077: Internal HTTP endpoints called by the Go orchestrator.
 * All actions require X-Orchestrator-Token header.
 */
class OrchestratorController extends Controller
{
    public $enableCsrfValidation = false;

    /**
     * SIP-0209 #16: orchestrator jobs are internal, heavy, full-world passes.
     * They must NOT run under yii2-debug (its LogTarget accumulates every log
     * message in memory → 128MB OOM on the cpu-formations pass, silently leaving
     * CPU formations un-refreshed). Raise memory and detach debug for these calls.
     */
    public function beforeAction($action)
    {
        \app\components\MemoryLimit::raiseTo('512M');
        if (Yii::$app->hasModule('debug')) {
            $debug = Yii::$app->getModule('debug');
            if (isset($debug->logTarget)) {
                $debug->logTarget->enabled = false;
            }
        }
        return parent::beforeAction($action);
    }

    public function behaviors(): array
    {
        $actions = [
            'market-resolve', 'market-refresh', 'flash-refresh',
            'run-youth-fixtures', 'cup-progress', 'assign-weather', 'rebuild-reputation',
            'notification-dispatch', 'pre-match-notifications', 'daily-digest',
            'pay-wages', 'settle-wages', 'daily-training', 'weekly-recovery',
            'loan-returns', 'auto-rollover', 'expansion-pool',
            'cpu-formations', 'cpu-formation-refresh', 'scouting', 'scouting-recommend',
            'expire-friendlies',
            'expire-transfers',
            'friendly-start-now',
            'academy-develop',
            'bank-process-installments',
            'cpu-ai-strategy',
            'apply-cpu-ai-decisions',
            'cpu-economy-tick',
            'apply-match-rewards',
            'retention-scan',
            'retention-delete',
            'prune-access-logs',
            'prune-expired-transfers',
        ];

        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => array_fill_keys($actions, ['post']),
            ],
        ];
    }

    // ── Market ────────────────────────────────────────────────────────────────

    public function actionMarketResolve(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::resolveMarketAuctions());
    }

    public function actionMarketRefresh(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::marketRefresh());
    }

    public function actionFlashRefresh(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::flashRefresh());
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    public function actionRunYouthFixtures(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::runYouthFixtures());
    }

    public function actionCupProgress(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::cupProgress());
    }

    public function actionAssignWeather(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::assignWeather());
    }

    public function actionSettleWages(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::settleWages());
    }

    public function actionRebuildReputation(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::rebuildReputation());
    }

    // ── Notifications ─────────────────────────────────────────────────────────

    public function actionNotificationDispatch(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::notificationDispatch());
    }

    public function actionPreMatchNotifications(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::preMatchNotifications());
    }

    public function actionDailyDigest(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::dailyDigest());
    }

    // ── Economy ───────────────────────────────────────────────────────────────

    public function actionPayWages(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::payWages());
    }

    public function actionDailyTraining(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::dailyTraining());
    }

    public function actionWeeklyRecovery(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::weeklyRecovery());
    }

    public function actionLoanReturns(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::loanReturns());
    }

    public function actionAutoRollover(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::autoRollover());
    }

    public function actionExpansionPool(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::expansionPool());
    }

    // ── Game ──────────────────────────────────────────────────────────────────

    public function actionCpuFormations(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::cpuFormations());
    }

    /** SIP-0209 #16: per-team formation refresh (event cpu.formation_refresh). */
    public function actionCpuFormationRefresh(): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }
        $teamId = (int) Yii::$app->request->post('team_id', 0);
        if ($teamId <= 0) {
            return $this->asJson(['ok' => false, 'error' => 'Missing team_id'])->setStatusCode(400);
        }
        try {
            $result = OrchestratorTaskBridge::cpuFormationRefresh($teamId);
            return $this->asJson(['ok' => true, 'result' => $result]);
        } catch (\Throwable $e) {
            Yii::warning("orchestrator cpu-formation-refresh team {$teamId}: " . $e->getMessage(), 'orchestrator');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    public function actionScouting(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::scoutingProcess());
    }

    public function actionScoutingRecommend(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::scoutingRecommend());
    }

    public function actionExpireFriendlies(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::expireFriendlyChallenges());
    }

    public function actionExpireTransfers(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::expireTransfers());
    }

    // ── Academy ───────────────────────────────────────────────────────────────

    public function actionAcademyDevelop(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::academyDevelop());
    }

    // ── Bank ──────────────────────────────────────────────────────────────────

    public function actionBankProcessInstallments(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::processInstallments());
    }

    // ── Events ────────────────────────────────────────────────────────────────

    /** SIP-0176: called by orchestrator event cpu.ai_strategy */
    public function actionCpuAiStrategy(): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }

        $teamId = (int) Yii::$app->request->post('team_id', 0);
        if ($teamId <= 0) {
            return $this->asJson(['ok' => false, 'error' => 'Missing team_id'])->setStatusCode(400);
        }

        try {
            $economy = new \app\commands\EconomyController('economy', Yii::$app);
            $result  = $economy->actionCpuAiStrategy($teamId);
            $response = $this->asJson($result);
            if (($result['ok'] ?? false) !== true) {
                $response->setStatusCode(502);
            }
            return $response;
        } catch (\Throwable $e) {
            Yii::warning("orchestrator cpu-ai-strategy team {$teamId}: " . $e->getMessage(), 'cpu_ai');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    public function actionApplyCpuAiDecisions(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::applyCpuAiDecisions());
    }

    public function actionCpuEconomyTick(): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }

        $teamId = (int) Yii::$app->request->post('team_id', 0);
        if ($teamId <= 0) {
            return $this->asJson(['ok' => false, 'error' => 'Missing team_id'])->setStatusCode(400);
        }

        try {
            $economy = new \app\commands\EconomyController('economy', Yii::$app);
            $result  = $economy->actionCpuEconomyTick($teamId);
            return $this->asJson($result);
        } catch (\Throwable $e) {
            Yii::warning("orchestrator cpu-economy-tick team {$teamId}: " . $e->getMessage(), 'orchestrator');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    public function actionFriendlyStartNow(): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }

        $id = (int) Yii::$app->request->post('id', 0);
        if ($id <= 0) {
            return $this->asJson(['ok' => false, 'error' => 'Missing challenge id'])->setStatusCode(400);
        }

        try {
            $result = FriendlyChallengeService::forceStartNow($id);
            if (!$result['ok']) {
                return $this->asJson(['ok' => false, 'result' => $result])->setStatusCode(409);
            }
            return $this->asJson(['ok' => true, 'result' => $result]);
        } catch (\Throwable $e) {
            Yii::warning('orchestrator friendly-start-now failed: ' . $e->getMessage(), 'orchestrator');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    // ── Post-match rewards (SIP-0222) ─────────────────────────────────────────

    /**
     * Apply post-match weekly missions + achievements for official fixtures the Go worker
     * finished. With an `id` it credits that single fixture (the match.rewards event);
     * without one it reconciles every pending fixture (the periodic safety-net job).
     */
    public function actionApplyMatchRewards(): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }

        $id = (int) Yii::$app->request->post('id', 0);
        try {
            if ($id > 0) {
                $fixture = \app\models\Fixture::findOne($id);
                if ($fixture === null) {
                    return $this->asJson(['ok' => false, 'error' => 'Fixture not found'])->setStatusCode(404);
                }
                $applied = \app\components\MatchRewardService::applyForFixture($fixture);
                return $this->asJson(['ok' => true, 'result' => ['fixture_id' => $id, 'applied' => $applied]]);
            }
            $count = \app\components\MatchRewardService::applyPending();
            return $this->asJson(['ok' => true, 'result' => ['reconciled' => $count]]);
        } catch (\Throwable $e) {
            Yii::warning('orchestrator apply-match-rewards failed: ' . $e->getMessage(), 'orchestrator');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    // ── Account retention (SIP-0299) ──────────────────────────────────────────

    public function actionRetentionScan(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::retentionScan());
    }

    public function actionRetentionDelete(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::retentionDelete());
    }

    public function actionPruneAccessLogs(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::pruneAccessLogs());
    }

    // SIP-0311
    public function actionPruneExpiredTransfers(): Response
    {
        return $this->job(fn() => OrchestratorTaskBridge::pruneExpiredTransfers());
    }

    private function job(\Closure $fn): Response
    {
        if (!$this->isAuthorized()) {
            return $this->asJson(['ok' => false, 'error' => 'Unauthorized'])->setStatusCode(401);
        }
        try {
            $result = $fn();
            return $this->asJson(['ok' => true, 'result' => $result]);
        } catch (\Throwable $e) {
            $action = Yii::$app->requestedAction->id ?? 'unknown';
            Yii::warning("orchestrator {$action} failed: " . $e->getMessage(), 'orchestrator');
            return $this->asJson(['ok' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    private function isAuthorized(): bool
    {
        $expected = trim((string) getenv('GM_ORCHESTRATOR_TOKEN'));
        if ($expected === '') {
            return false;
        }
        $given = (string) Yii::$app->request->headers->get('X-Orchestrator-Token', '');
        return hash_equals($expected, $given);
    }
}
