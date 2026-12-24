<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0315 phase 1: the weather becomes stored match data.
 *
 * - fixture.weather: stable untranslated code (sunny|overcast|windy|rain|fog|cold),
 *   null until assigned. Old fixtures are not backfilled.
 * - status + match_date index for the periodic assignment pass (and the
 *   pre-match notification scan, which filters on the same columns).
 * - game.assign_weather: orchestrator job that assigns the code once a
 *   scheduled fixture enters the 24h window before kickoff.
 */
class m261224_100000_add_weather_to_fixture extends Migration
{
    private const JOB = 'game.assign_weather';
    private const INDEX = 'idx-fixture-status-match_date';

    public function safeUp(): void
    {
        $this->addColumn('{{%fixture}}', 'weather', (string) $this->string(16)->null()->after('language'));
        $this->createIndex(self::INDEX, '{{%fixture}}', ['status', 'match_date']);

        $now = time();
        $this->upsert('{{%orchestrator_schedule}}', [
            'job_name' => self::JOB,
            'enabled' => 1,
            'schedule_type' => 'interval',
            'cron_expr' => null,
            'interval_seconds' => 300,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 30,
            'payload_json' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'enabled' => 1,
            'interval_seconds' => 300,
            'next_run_at' => $now + 30,
            'updated_at' => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        $this->dropIndex(self::INDEX, '{{%fixture}}');
        $this->dropColumn('{{%fixture}}', 'weather');
    }
}
