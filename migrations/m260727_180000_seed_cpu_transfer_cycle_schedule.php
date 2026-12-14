<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Restores the hourly CPU transfer cycle.
 *
 * Orchestrator is the only scheduler. economy.market_refresh maintains the
 * free-agent/staff pools; it does not process listed-player offers.
 */
final class m260727_180000_seed_cpu_transfer_cycle_schedule extends Migration
{
    private const JOB = 'economy.expire_transfers';
    private const INTERVAL = 3600;

    public function safeUp(): void
    {
        $now = time();
        $cpuListingExpiry = $now + (3 * 86400);
        $this->execute(
            "UPDATE {{%transfer}} tr
             INNER JOIN {{%team}} seller ON seller.id = tr.from_team_id
             SET tr.expires_at = :expiry, tr.updated_at = :now
             WHERE seller.is_cpu = 1
               AND tr.status IN ('listed', 'bid_made')
               AND (tr.expires_at IS NULL OR tr.expires_at <= 0)",
            [':expiry' => $cpuListingExpiry, ':now' => $now]
        );

        $exists = (bool) (new \yii\db\Query())
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => self::JOB])
            ->exists($this->db);

        $values = [
            'enabled' => 1,
            'schedule_type' => 'interval',
            'cron_expr' => null,
            'interval_seconds' => self::INTERVAL,
            'run_hour' => null,
            'run_minute' => null,
            'run_weekday' => null,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 60,
            'updated_at' => $now,
        ];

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
    }
}
