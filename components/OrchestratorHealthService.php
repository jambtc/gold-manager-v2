<?php

declare(strict_types=1);

namespace app\components;

use app\models\Fixture;
use Yii;
use yii\db\Query;

/**
 * Read-only operational health for the Go orchestrator and its domain projections.
 */
final class OrchestratorHealthService
{
    private const FAILED_EVENT_LOOKBACK = 86400;
    private const PENDING_EVENT_GRACE = 300;

    /**
     * @param list<array<string,mixed>> $schedules
     * @param array<string,array<string,mixed>> $lastRunByJob
     * @return array{status:string,alerts:list<array<string,mixed>>,metrics:array<string,mixed>,schedule_health:array<string,array<string,mixed>>}
     */
    public static function snapshot(array $schedules, array $lastRunByJob, ?int $now = null): array
    {
        $now ??= time();
        $alerts = [];
        $status = 'ok';

        $lastSuccessByJob = (new Query())
            ->select(['job_name', 'last_success_at' => new \yii\db\Expression('MAX(finished_at)')])
            ->from('{{%orchestrator_run}}')
            ->where(['status' => 'ok'])
            ->groupBy('job_name')
            ->indexBy('job_name')
            ->all();

        $scheduleHealth = [];
        foreach ($schedules as $schedule) {
            $job = (string) $schedule['job_name'];
            $lastSuccessAt = isset($lastSuccessByJob[$job]['last_success_at'])
                ? (int) $lastSuccessByJob[$job]['last_success_at']
                : null;
            $health = self::evaluateSchedule(
                $schedule,
                $lastRunByJob[$job] ?? null,
                $lastSuccessAt,
                $now
            );
            $scheduleHealth[$job] = $health;
            if (in_array($health['status'], ['warning', 'critical'], true)) {
                self::addAlert($alerts, $status, [
                    'code' => 'schedule_' . $health['reason'],
                    'severity' => $health['status'],
                    'title' => $job,
                    'detail' => $health['detail'],
                    'count' => 1,
                ]);
            }
        }

        $failedThreshold = self::envInt('GM_ORCHESTRATOR_HEALTH_FAILED_THRESHOLD', 5, 1, 1000);
        $failedEvents = (int) (new Query())
            ->from('{{%orchestrator_event}}')
            ->where(['status' => 'failed'])
            ->andWhere(['>=', 'created_at', $now - self::FAILED_EVENT_LOOKBACK])
            ->count();
        $latestFailed = (new Query())
            ->from('{{%orchestrator_event}}')
            ->where(['status' => 'failed'])
            ->andWhere(['>=', 'created_at', $now - self::FAILED_EVENT_LOOKBACK])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        if ($failedEvents > $failedThreshold) {
            self::addAlert($alerts, $status, [
                'code' => 'failed_events',
                'severity' => 'critical',
                'title' => 'Failed orchestrator events',
                'detail' => (string) ($latestFailed['last_error'] ?? 'No error detail'),
                'count' => $failedEvents,
            ]);
        }

        $overduePending = (int) (new Query())
            ->from('{{%orchestrator_event}}')
            ->where(['status' => 'pending'])
            ->andWhere(['<', 'available_at', $now - self::PENDING_EVENT_GRACE])
            ->count();
        $oldestPendingAt = (new Query())
            ->from('{{%orchestrator_event}}')
            ->where(['status' => 'pending'])
            ->andWhere(['<', 'available_at', $now - self::PENDING_EVENT_GRACE])
            ->min('available_at');
        if ($overduePending > 0) {
            self::addAlert($alerts, $status, [
                'code' => 'overdue_events',
                'severity' => 'critical',
                'title' => 'Overdue orchestrator events',
                'detail' => 'Oldest due event has not been processed.',
                'count' => $overduePending,
                'oldest_at' => $oldestPendingAt === false ? null : (int) $oldestPendingAt,
            ]);
        }

        $rewardHealth = MatchRewardService::pendingOfficialHumanHealth();
        if ($rewardHealth['count'] > 0) {
            self::addAlert($alerts, $status, [
                'code' => 'pending_rewards',
                'severity' => 'critical',
                'title' => 'Unreconciled human match rewards',
                'detail' => 'Finished official fixtures still have rewards_applied=0.',
                'count' => $rewardHealth['count'],
                'fixture_ids' => $rewardHealth['fixture_ids'],
            ]);
        }

        $pendingRevenue = self::pendingHumanRevenueCount();
        if ($pendingRevenue > 0) {
            self::addAlert($alerts, $status, [
                'code' => 'pending_revenue',
                'severity' => 'critical',
                'title' => 'Unreconciled human match revenue',
                'detail' => 'Finished eligible fixtures still have revenue_credited=0.',
                'count' => $pendingRevenue,
            ]);
        }

        $projection = self::projectionHealth();
        if ($projection['manager_reputation'] < $projection['human_teams']) {
            self::addAlert($alerts, $status, [
                'code' => 'manager_reputation_missing',
                'severity' => 'critical',
                'title' => 'Manager reputation projection incomplete',
                'detail' => 'Expected one reputation row per human team.',
                'count' => $projection['human_teams'] - $projection['manager_reputation'],
            ]);
        }
        if ($projection['club_rivalries'] < $projection['expected_rivalries']) {
            self::addAlert($alerts, $status, [
                'code' => 'club_rivalry_missing',
                'severity' => 'critical',
                'title' => 'Club rivalry projection incomplete',
                'detail' => 'League pairs with two matches exceed persisted rivalry rows.',
                'count' => $projection['expected_rivalries'] - $projection['club_rivalries'],
            ]);
        }

        $cpuAi = self::cpuAiHealth($now);
        if (in_array($cpuAi['status'], ['warning', 'critical'], true)) {
            self::addAlert($alerts, $status, [
                'code' => 'cpu_ai_' . $cpuAi['reason'],
                'severity' => $cpuAi['status'],
                'title' => 'CPU AI application outcome',
                'detail' => $cpuAi['detail'],
                'count' => $cpuAi['generated'],
            ]);
        }

        return [
            'status' => $status,
            'alerts' => $alerts,
            'schedule_health' => $scheduleHealth,
            'metrics' => [
                'failed_events_24h' => $failedEvents,
                'failed_event_threshold' => $failedThreshold,
                'overdue_pending_events' => $overduePending,
                'pending_human_rewards' => $rewardHealth['count'],
                'pending_human_revenue' => $pendingRevenue,
                'projection' => $projection,
                'cpu_ai' => $cpuAi,
            ],
        ];
    }

    /**
     * @param array<string,mixed> $schedule
     * @param array<string,mixed>|null $latestRun
     * @return array{status:string,reason:string,detail:string,last_success_at:int|null}
     */
    public static function evaluateSchedule(array $schedule, ?array $latestRun, ?int $lastSuccessAt, int $now): array
    {
        if (!(bool) ($schedule['enabled'] ?? false)) {
            return self::scheduleResult('disabled', 'disabled', 'Schedule disabled.', $lastSuccessAt);
        }

        $window = self::scheduleWindowSeconds($schedule);
        $twoWindows = $window * 2;
        $createdAt = (int) ($schedule['created_at'] ?? $now);

        if ($latestRun !== null) {
            $runStatus = (string) ($latestRun['status'] ?? 'unknown');
            if ($runStatus === 'failed') {
                return self::scheduleResult(
                    'critical',
                    'last_run_failed',
                    (string) ($latestRun['error_text'] ?? 'Last run failed.'),
                    $lastSuccessAt
                );
            }
            if ($runStatus === 'running' && (int) ($latestRun['started_at'] ?? $now) < $now - $twoWindows) {
                return self::scheduleResult('critical', 'run_stuck', 'Latest run exceeded two expected windows.', $lastSuccessAt);
            }
            if ($runStatus === 'ok') {
                $outcome = self::applicationOutcome((string) ($latestRun['metrics_json'] ?? ''));
                if ($outcome === 'failed') {
                    return self::scheduleResult('critical', 'application_failed', 'Endpoint returned an application failure.', $lastSuccessAt);
                }
                if ($outcome === 'skipped') {
                    return self::scheduleResult('warning', 'application_skipped', 'Endpoint completed without applying domain work.', $lastSuccessAt);
                }
                if ($outcome === 'unknown') {
                    return self::scheduleResult('warning', 'application_unknown', 'Application outcome is missing or unreadable.', $lastSuccessAt);
                }
            }
        }

        if ($lastSuccessAt === null) {
            $status = $createdAt < $now - $twoWindows ? 'critical' : 'warning';
            return self::scheduleResult($status, 'no_success', 'No successful run recorded yet.', null);
        }
        if ($lastSuccessAt < $now - $twoWindows) {
            return self::scheduleResult('critical', 'success_stale', 'No successful run within two expected windows.', $lastSuccessAt);
        }
        if ((int) ($schedule['next_run_at'] ?? $now) < $now - 60) {
            return self::scheduleResult('warning', 'overdue', 'Next run time is overdue.', $lastSuccessAt);
        }

        return self::scheduleResult('ok', 'healthy', 'Recent application-level success.', $lastSuccessAt);
    }

    public static function applicationOutcome(string $metricsJson): string
    {
        if ($metricsJson === '') {
            return 'unknown';
        }
        $metrics = json_decode($metricsJson, true);
        if (!is_array($metrics)) {
            return 'unknown';
        }
        $response = $metrics['response'] ?? $metrics;
        if (is_string($response)) {
            $decoded = json_decode($response, true);
            if (is_array($decoded)) {
                $response = $decoded;
            } else {
                return 'unknown';
            }
        }
        if (!is_array($response)) {
            return 'unknown';
        }
        if (!array_key_exists('ok', $response)) {
            return 'unknown';
        }
        if (($response['ok'] ?? true) === false) {
            return 'failed';
        }
        if (($response['skipped'] ?? false) === true || (($response['result']['skipped'] ?? false) === true)) {
            return 'skipped';
        }
        return 'success';
    }

    /** @param array<string,mixed> $schedule */
    private static function scheduleWindowSeconds(array $schedule): int
    {
        return match ((string) ($schedule['schedule_type'] ?? 'interval')) {
            'daily_at' => 86400,
            'weekly_at' => 604800,
            default => max(30, (int) ($schedule['interval_seconds'] ?? 300)),
        };
    }

    /** @return array{status:string,reason:string,detail:string,last_success_at:int|null} */
    private static function scheduleResult(string $status, string $reason, string $detail, ?int $lastSuccessAt): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'detail' => $detail,
            'last_success_at' => $lastSuccessAt,
        ];
    }

    private static function pendingHumanRevenueCount(): int
    {
        return (int) (new Query())
            ->from('{{%fixture}} f')
            ->innerJoin('{{%competition}} c', 'c.id = f.competition_id')
            ->innerJoin('{{%team}} home_team', 'home_team.id = f.home_team_id')
            ->innerJoin('{{%team}} away_team', 'away_team.id = f.away_team_id')
            ->where(['f.status' => Fixture::STATUS_FINISHED, 'f.revenue_credited' => 0])
            ->andWhere(['not in', 'c.type', ['admin_test', 'youth']])
            ->andWhere(['or', ['home_team.is_cpu' => 0], ['away_team.is_cpu' => 0]])
            ->count();
    }

    /** @return array{human_teams:int,manager_reputation:int,expected_rivalries:int,club_rivalries:int} */
    private static function projectionHealth(): array
    {
        $db = Yii::$app->db;
        $rivalryCounts = $db->createCommand(
            "SELECT COUNT(*) AS expected_count,
                    SUM(CASE WHEN cr.id IS NOT NULL THEN 1 ELSE 0 END) AS persisted_count
             FROM (
                SELECT LEAST(f.home_team_id, f.away_team_id) AS team_a_id,
                       GREATEST(f.home_team_id, f.away_team_id) AS team_b_id
                FROM {{%fixture}} f
                JOIN {{%competition}} c ON c.id = f.competition_id
                WHERE f.status = :finished AND c.type = 'league'
                  AND f.home_score IS NOT NULL AND f.away_score IS NOT NULL
                GROUP BY LEAST(f.home_team_id, f.away_team_id), GREATEST(f.home_team_id, f.away_team_id)
                HAVING COUNT(*) >= 2
             ) expected_pairs
             LEFT JOIN {{%club_rivalry}} cr
               ON cr.team_a_id = expected_pairs.team_a_id
              AND cr.team_b_id = expected_pairs.team_b_id",
            [':finished' => Fixture::STATUS_FINISHED]
        )->queryOne();

        $humanTeams = (int) (new Query())
            ->from('{{%team}}')
            ->where(['is_cpu' => 0])
            ->andWhere(['not', ['user_id' => null]])
            ->count();
        $reputationRows = (int) (new Query())
            ->from('{{%team}} t')
            ->innerJoin('{{%manager_reputation}} mr', 'mr.team_id = t.id AND mr.user_id = t.user_id')
            ->where(['t.is_cpu' => 0])
            ->andWhere(['not', ['t.user_id' => null]])
            ->count('DISTINCT t.id');

        return [
            'human_teams' => $humanTeams,
            'manager_reputation' => $reputationRows,
            'expected_rivalries' => (int) ($rivalryCounts['expected_count'] ?? 0),
            'club_rivalries' => (int) ($rivalryCounts['persisted_count'] ?? 0),
        ];
    }

    /** SIP-0300: the CPU AI outcome is judged over all decisions of this window, not one cycle. */
    private const CPU_AI_WINDOW_SECONDS = 86400;

    /** @return array{status:string,reason:string,detail:string,generated:int,applied:int,skipped:int,failed:int,event_id:int|null} */
    private static function cpuAiHealth(int $now): array
    {
        $empty = ['generated' => 0, 'applied' => 0, 'skipped' => 0, 'failed' => 0, 'event_id' => null];
        if (!self::envBool('GM_AI_MANAGER_ENABLED')) {
            return ['status' => 'disabled', 'reason' => 'disabled', 'detail' => 'CPU AI manager disabled by environment.'] + $empty;
        }

        // Cycles still queued or running are not a failure: judge the latest finished one.
        $event = (new Query())
            ->from('{{%orchestrator_event}}')
            ->where(['event_type' => 'cpu.ai_strategy', 'status' => ['done', 'failed']])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        if (!$event) {
            return ['status' => 'warning', 'reason' => 'no_cycle', 'detail' => 'No CPU AI strategy cycle recorded.'] + $empty;
        }
        $empty['event_id'] = (int) $event['id'];
        if ((string) $event['status'] !== 'done') {
            return ['status' => 'critical', 'reason' => 'cycle_failed', 'detail' => (string) ($event['last_error'] ?? 'Latest CPU AI cycle did not finish.')] + $empty;
        }

        $counts = (new Query())
            ->select(['n' => 'COUNT(*)', 'apply_status'])
            ->from('{{%cpu_ai_decision}}')
            ->where(['>=', 'created_at', $now - self::CPU_AI_WINDOW_SECONDS])
            ->groupBy('apply_status')
            ->indexBy('apply_status')
            ->column();
        $generated = (int) array_sum($counts);
        $applied = (int) ($counts['applied'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);

        return self::cpuAiWindowOutcome($generated, $applied, $failed) + [
            'generated' => $generated,
            'applied' => $applied,
            'skipped' => (int) ($counts['skipped'] ?? 0),
            'failed' => $failed,
            'event_id' => (int) $event['id'],
        ];
    }

    /**
     * SIP-0300: ok when anything was applied in the window; critical only for real failures
     * with nothing applied, or when nothing was persisted at all; otherwise a warning (only
     * skipped, pending or expired decisions).
     *
     * @return array{status:string,reason:string,detail:string}
     */
    public static function cpuAiWindowOutcome(int $generated, int $applied, int $failed): array
    {
        if ($generated === 0) {
            return ['status' => 'critical', 'reason' => 'no_decisions', 'detail' => 'No CPU AI decision persisted in the last 24 hours.'];
        }
        if ($applied > 0) {
            return ['status' => 'ok', 'reason' => 'healthy', 'detail' => 'CPU AI decisions applied in the last 24 hours.'];
        }
        if ($failed > 0) {
            return ['status' => 'critical', 'reason' => 'no_applied_decisions', 'detail' => 'CPU AI decisions failed in the last 24 hours and none was applied.'];
        }

        return ['status' => 'warning', 'reason' => 'nothing_applied', 'detail' => 'No CPU AI decision applied in the last 24 hours: only skipped or pending ones.'];
    }

    /**
     * @param list<array<string,mixed>> $alerts
     * @param-out non-empty-list<array<string,mixed>> $alerts
     * @param array<string,mixed> $alert
     */
    private static function addAlert(array &$alerts, string &$status, array $alert): void
    {
        $alerts[] = $alert;
        if ($alert['severity'] === 'critical') {
            $status = 'critical';
        } elseif ($status === 'ok') {
            $status = 'warning';
        }
    }

    private static function envBool(string $name): bool
    {
        return in_array(strtolower((string) getenv($name)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function envInt(string $name, int $default, int $min, int $max): int
    {
        $value = filter_var(getenv($name), FILTER_VALIDATE_INT);
        return max($min, min($max, $value === false ? $default : (int) $value));
    }
}
