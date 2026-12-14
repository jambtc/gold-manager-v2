<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Add scouting.recommend to orchestrator_schedule.
 * Replaces the old cron CRON_SCOUTING_RECOMMENDATIONS_SCHEDULE (every 4h).
 * The cron container has been removed; all jobs now run via Go orchestrator.
 */
class m260606_210000_seed_scouting_recommend_schedule extends Migration
{
    public function safeUp(): void
    {
        $now = time();
        $exists = (bool) $this->db->createCommand(
            "SELECT COUNT(*) FROM {{%orchestrator_schedule}} WHERE job_name = 'scouting.recommend'"
        )->queryScalar();

        $data = [
            'job_name' => 'scouting.recommend',
            'enabled' => 1,
            'cron_expr' => null,
            'interval_seconds' => 14400,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 60,
            'payload_json' => null,
            'last_run_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($exists) {
            $this->db->createCommand()->update('{{%orchestrator_schedule}}', [
                'enabled' => 1,
                'cron_expr' => null,
                'interval_seconds' => 14400,
                'timezone' => 'Europe/Rome',
                'updated_at' => $now,
            ], ['job_name' => 'scouting.recommend'])->execute();
            return;
        }

        $this->db->createCommand()->insert('{{%orchestrator_schedule}}', $data)->execute();
    }

    public function safeDown(): void
    {
        $this->getDb()->createCommand()->delete('{{%orchestrator_schedule}}', ['job_name' => 'scouting.recommend'])->execute();
    }
}
