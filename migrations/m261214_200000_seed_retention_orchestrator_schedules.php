<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0299: account retention and access-log pruning run in the Go orchestrator.
 * Schedules are inserted DISABLED: enable them after a dry run on production.
 */
class m261214_200000_seed_retention_orchestrator_schedules extends Migration
{
    private const JOBS = [
        // job_name                    interval_seconds  description
        ['account.retention_scan',    86400, 'Inactive-account notices and scheduled deletions (daily)'],
        ['account.retention_delete',  86400, 'Delete accounts whose scheduled deletion is due (daily)'],
        ['account.prune_access_logs', 86400, 'Prune access logs older than the retention period (daily)'],
    ];

    public function safeUp(): void
    {
        $now = time();
        foreach (self::JOBS as [$jobName, $interval]) {
            $exists = (new \yii\db\Query())
                ->from('{{%orchestrator_schedule}}')
                ->where(['job_name' => $jobName])
                ->exists($this->db);
            if ($exists) {
                continue;
            }

            $this->insert('{{%orchestrator_schedule}}', [
                'job_name'         => $jobName,
                'enabled'          => 0,
                'cron_expr'        => null,
                'interval_seconds' => $interval,
                'timezone'         => 'Europe/Rome',
                'next_run_at'      => $now + 3600,
                'payload_json'     => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        }
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => array_column(self::JOBS, 0)]);
    }
}
