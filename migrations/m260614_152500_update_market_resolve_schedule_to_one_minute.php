<?php

declare(strict_types=1);

use yii\db\Migration;

class m260614_152500_update_market_resolve_schedule_to_one_minute extends Migration
{
    public function safeUp(): void
    {
        $now = time();

        $this->update('{{%orchestrator_schedule}}', [
            'cron_expr' => '* * * * *',
            'interval_seconds' => 60,
            'updated_at' => $now,
        ], [
            'job_name' => 'market.resolve_auctions',
        ]);
    }

    public function safeDown(): void
    {
        $now = time();

        $this->update('{{%orchestrator_schedule}}', [
            'cron_expr' => '*/5 * * * *',
            'interval_seconds' => 300,
            'updated_at' => $now,
        ], [
            'job_name' => 'market.resolve_auctions',
        ]);
    }
}
