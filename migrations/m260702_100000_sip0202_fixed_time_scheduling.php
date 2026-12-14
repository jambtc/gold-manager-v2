<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0202: Add schedule_type / run_hour / run_minute / run_weekday to orchestrator_schedule.
 * Migrates daily/weekly jobs from interval-based to fixed-time scheduling.
 */
class m260702_100000_sip0202_fixed_time_scheduling extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%orchestrator_schedule}}', 'schedule_type', $this->string(32)->notNull()->defaultValue('interval')->after('enabled'));
        $this->addColumn('{{%orchestrator_schedule}}', 'run_hour',    $this->tinyInteger()->unsigned()->null()->after('interval_seconds'));
        $this->addColumn('{{%orchestrator_schedule}}', 'run_minute',  $this->tinyInteger()->unsigned()->null()->after('run_hour'));
        $this->addColumn('{{%orchestrator_schedule}}', 'run_weekday', $this->tinyInteger()->unsigned()->null()->after('run_minute'));

        $tz = new DateTimeZone('Europe/Rome');
        $now = new DateTimeImmutable('now', $tz);

        // ── Daily fixed-time jobs ─────────────────────────────────────────────
        $dailyJobs = [
            'economy.daily_digest'   => [9,  30],
            'economy.daily_training' => [4,  30],
            'economy.auto_rollover'  => [5,   0],
            'economy.expansion_pool' => [5,  15],
            'game.cpu_formations'    => [6,   0],
        ];

        foreach ($dailyJobs as $jobName => [$hour, $minute]) {
            $nextRun = $this->nextDailyAt($now, $hour, $minute, $tz);
            $this->db->createCommand("
                UPDATE {{%orchestrator_schedule}}
                SET schedule_type = 'daily_at',
                    run_hour      = :h,
                    run_minute    = :m,
                    next_run_at   = :nr,
                    updated_at    = UNIX_TIMESTAMP()
                WHERE job_name = :jn
            ", [':h' => $hour, ':m' => $minute, ':nr' => $nextRun, ':jn' => $jobName])->execute();
        }

        // ── Weekly fixed-time jobs (ISO weekday: 1=Mon) ───────────────────────
        $weeklyJobs = [
            'economy.pay_wages'       => [1, 4,  0],
            'economy.weekly_recovery' => [1, 4, 10],
            'economy.academy_develop' => [1, 4, 20],
        ];

        foreach ($weeklyJobs as $jobName => [$weekday, $hour, $minute]) {
            $nextRun = $this->nextWeeklyAt($now, $weekday, $hour, $minute, $tz);
            $this->db->createCommand("
                UPDATE {{%orchestrator_schedule}}
                SET schedule_type = 'weekly_at',
                    run_weekday   = :wd,
                    run_hour      = :h,
                    run_minute    = :m,
                    next_run_at   = :nr,
                    updated_at    = UNIX_TIMESTAMP()
                WHERE job_name = :jn
            ", [':wd' => $weekday, ':h' => $hour, ':m' => $minute, ':nr' => $nextRun, ':jn' => $jobName])->execute();
        }
    }

    public function safeDown(): void
    {
        // Reset migrated jobs back to interval-based.
        $this->db->createCommand("
            UPDATE {{%orchestrator_schedule}}
            SET schedule_type = 'interval', run_hour = NULL, run_minute = NULL, run_weekday = NULL
            WHERE schedule_type IN ('daily_at', 'weekly_at')
        ")->execute();

        $this->dropColumn('{{%orchestrator_schedule}}', 'run_weekday');
        $this->dropColumn('{{%orchestrator_schedule}}', 'run_minute');
        $this->dropColumn('{{%orchestrator_schedule}}', 'run_hour');
        $this->dropColumn('{{%orchestrator_schedule}}', 'schedule_type');
    }

    private function nextDailyAt(DateTimeImmutable $now, int $hour, int $minute, DateTimeZone $tz): int
    {
        $target = $now->setTime($hour, $minute, 0);
        if ($target <= $now) {
            $target = $target->modify('+1 day');
        }
        return $target->getTimestamp();
    }

    private function nextWeeklyAt(DateTimeImmutable $now, int $isoWeekday, int $hour, int $minute, DateTimeZone $tz): int
    {
        // PHP N = 1(Mon)..7(Sun), same as our ISO convention.
        $target = $now->setTime($hour, $minute, 0);
        $currentDay = (int) $now->format('N');
        $diff = ($isoWeekday - $currentDay + 7) % 7;
        if ($diff === 0 && $target <= $now) {
            $diff = 7;
        }
        if ($diff > 0) {
            $target = $target->modify("+{$diff} days");
        }
        return $target->getTimestamp();
    }
}
