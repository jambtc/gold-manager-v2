<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0174 / wages split: align pay-wages schedule to weekly cadence.
 */
final class m260615_110000_update_pay_wages_schedule_to_weekly extends Migration
{
    public function safeUp(): void
    {
        $now = time();
        $nextMonday = strtotime('monday this week midnight', $now);
        if ($nextMonday === false || $nextMonday <= $now) {
            $nextMonday = strtotime('next monday midnight', $now);
        }
        if ($nextMonday === false) {
            $nextMonday = $now + 604800;
        }

        $this->update('{{%orchestrator_schedule}}', [
            'interval_seconds' => 604800,
            'next_run_at'      => $nextMonday,
            'updated_at'       => $now,
        ], ['job_name' => 'economy.pay_wages']);
    }

    public function safeDown(): void
    {
        $now = time();
        $this->update('{{%orchestrator_schedule}}', [
            'interval_seconds' => 86400,
            'next_run_at'      => $now + 86400,
            'updated_at'       => $now,
        ], ['job_name' => 'economy.pay_wages']);
    }
}
