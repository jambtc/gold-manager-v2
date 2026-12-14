<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_170000_seed_bank_installments_schedule extends Migration
{
    public function safeUp(): void
    {
        $now = time();
        $this->insert('{{%orchestrator_schedule}}', [
            'job_name'         => 'bank.process_installments',
            'enabled'          => 1,
            'cron_expr'        => null,
            'interval_seconds' => 604800, // weekly, same cadence as pay-wages
            'timezone'         => 'Europe/Rome',
            'next_run_at'      => $now + 604800,
            'payload_json'     => null,
            'last_run_at'      => null,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => 'bank.process_installments']);
    }
}
