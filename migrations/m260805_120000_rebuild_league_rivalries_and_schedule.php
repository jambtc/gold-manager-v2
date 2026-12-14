<?php

declare(strict_types=1);

use app\components\ReputationService;
use yii\db\Migration;

/**
 * Rebuild rivalry/reputation projections from senior league fixtures only and
 * register their daily orchestrator safety-net. Orchestrator is the sole scheduler.
 */
final class m260805_120000_rebuild_league_rivalries_and_schedule extends Migration
{
    private const JOB = 'engagement.rebuild_reputation';

    public function safeUp(): void
    {
        // Previous calculations mixed league, friendly and youth fixtures. These tables
        // are derived projections, so replacing their contents is safe and deterministic.
        $this->delete('{{%club_rivalry}}');
        $this->delete('{{%manager_rivalry}}');
        $this->delete('{{%manager_reputation}}');
        ReputationService::rebuildAll(false);

        $now = time();
        $values = [
            'enabled' => 1,
            'schedule_type' => 'daily_at',
            'cron_expr' => null,
            'interval_seconds' => 86400,
            'run_hour' => 18,
            'run_minute' => 0,
            'run_weekday' => null,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $this->nextDailyRun($now, 18, 0),
            'updated_at' => $now,
        ];

        $exists = (bool) (new \yii\db\Query())
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => self::JOB])
            ->exists($this->db);

        if ($exists) {
            $this->update('{{%orchestrator_schedule}}', $values, ['job_name' => self::JOB]);
            return;
        }

        $this->insert('{{%orchestrator_schedule}}', array_merge($values, [
            'job_name' => self::JOB,
            'payload_json' => null,
            'last_run_at' => null,
            'created_at' => $now,
        ]));
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        // Derived rows remain valid league-only data. Reintroducing contaminated legacy
        // calculations on rollback would be unsafe.
    }

    private function nextDailyRun(int $timestamp, int $hour, int $minute): int
    {
        $timezone = new DateTimeZone('Europe/Rome');
        $now = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
        $next = $now->setTime($hour, $minute, 0);
        if ($next <= $now) {
            $next = $next->modify('+1 day');
        }
        return $next->getTimestamp();
    }
}
