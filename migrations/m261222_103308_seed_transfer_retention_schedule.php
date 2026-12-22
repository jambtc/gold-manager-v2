<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0311: transfer-market retention runs in the Go orchestrator.
 * Schedule is inserted DISABLED: enable after a dry run on production.
 */
class m261222_103308_seed_transfer_retention_schedule extends Migration
{
    private const JOB_NAME = 'market.prune_expired_transfers';

    public function safeUp(): void
    {
        $exists = (new \yii\db\Query())
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => self::JOB_NAME])
            ->exists($this->db);
        if ($exists) {
            return;
        }

        $now = time();
        $this->insert('{{%orchestrator_schedule}}', [
            'job_name'         => self::JOB_NAME,
            'enabled'          => 0,
            'cron_expr'        => null,
            'interval_seconds' => 86400,
            'timezone'         => 'Europe/Rome',
            'next_run_at'      => $now + 3600,
            'payload_json'     => null,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB_NAME]);
    }
}
