<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0104: register flash opportunity refresh in orchestrator_schedule.
 */
class m260605_210000_seed_flash_opportunity_schedule extends Migration
{
    public function safeUp(): void
    {
        $exists = (bool) $this->db->createCommand(
            "SELECT COUNT(*) FROM {{%orchestrator_schedule}} WHERE job_name = 'economy.flash_refresh'"
        )->queryScalar();

        if (!$exists) {
            $now = time();
            $this->db->createCommand()->insert('{{%orchestrator_schedule}}', [
                'job_name'         => 'economy.flash_refresh',
                'enabled'          => 1,
                'cron_expr'        => null,
                'interval_seconds' => 4 * 3600, // every 4h
                'timezone'         => 'Europe/Rome',
                'next_run_at'      => $now + 3600,
                'payload_json'     => null,
                'created_at'       => $now,
                'updated_at'       => $now,
            ])->execute();
        }
    }

    public function safeDown(): void
    {
        $this->db->createCommand()->delete('{{%orchestrator_schedule}}', ['job_name' => 'economy.flash_refresh'])->execute();
    }
}
