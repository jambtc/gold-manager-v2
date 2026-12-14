<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Seed orchestrator schedule for youth fixtures.
 */
final class m260618_110000_seed_youth_fixtures_schedule extends Migration
{
    public function safeUp(): void
    {
        $exists = (new \yii\db\Query())
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => 'game.run_youth_fixtures'])
            ->exists($this->db);

        if ($exists) {
            return;
        }

        $now = time();
        $this->insert('{{%orchestrator_schedule}}', [
            'job_name' => 'game.run_youth_fixtures',
            'enabled' => 1,
            'cron_expr' => null,
            'interval_seconds' => 300,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 30,
            'payload_json' => null,
            'last_run_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', [
            'job_name' => 'game.run_youth_fixtures',
        ]);
    }
}
