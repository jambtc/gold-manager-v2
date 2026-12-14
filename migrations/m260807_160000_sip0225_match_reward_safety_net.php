<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0225 Phase 2: make post-match reward reconciliation a mandatory orchestrator job.
 */
final class m260807_160000_sip0225_match_reward_safety_net extends Migration
{
    private const JOB = 'game.apply_match_rewards';

    public function safeUp(): void
    {
        $now = time();
        $values = [
            'enabled' => 1,
            'schedule_type' => 'interval',
            'cron_expr' => null,
            'interval_seconds' => 300,
            'run_hour' => null,
            'run_minute' => null,
            'run_weekday' => null,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 60,
            'updated_at' => $now,
        ];

        $exists = (bool) (new yii\db\Query())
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
    }
}
