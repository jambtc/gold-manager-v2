<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0225 Phase 1: observable, retryable CPU AI decision application pipeline.
 */
final class m260807_140000_sip0225_cpu_ai_apply_pipeline extends Migration
{
    private const JOB = 'economy.apply_cpu_ai_decisions';

    public function safeUp(): void
    {
        $this->addColumn(
            '{{%cpu_ai_decision}}',
            'apply_status',
            $this->string(16)->notNull()->defaultValue('pending')->after('apply_error')
        );
        $this->addColumn(
            '{{%cpu_ai_decision}}',
            'next_apply_at',
            $this->integer()->null()->after('apply_status')
        );

        $this->db->createCommand("\n            UPDATE {{%cpu_ai_decision}}\n               SET apply_status = CASE\n                   WHEN executed_at IS NULL THEN 'pending'\n                   WHEN apply_error IS NULL THEN 'applied'\n                   ELSE 'failed'\n               END,\n                   next_apply_at = CASE WHEN executed_at IS NULL THEN created_at ELSE NULL END,\n                   executed_at = CASE WHEN apply_error IS NULL THEN executed_at ELSE NULL END\n        ")->execute();

        $this->createIndex(
            'idx_cpu_ai_decision_apply_queue',
            '{{%cpu_ai_decision}}',
            ['apply_status', 'next_apply_at', 'expires_at']
        );

        $now = time();
        $row = (new yii\db\Query())
            ->from('{{%orchestrator_schedule}}')
            ->where(['job_name' => self::JOB])
            ->one();
        $values = [
            'enabled' => 1,
            'schedule_type' => 'interval',
            'interval_seconds' => 300,
            'run_hour' => null,
            'run_minute' => null,
            'run_weekday' => null,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 60,
            'updated_at' => $now,
        ];
        if ($row) {
            $this->update('{{%orchestrator_schedule}}', $values, ['job_name' => self::JOB]);
        } else {
            $this->insert('{{%orchestrator_schedule}}', array_merge($values, [
                'job_name' => self::JOB,
                'cron_expr' => null,
                'payload_json' => null,
                'created_at' => $now,
            ]));
        }
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        $this->dropIndex('idx_cpu_ai_decision_apply_queue', '{{%cpu_ai_decision}}');
        $this->dropColumn('{{%cpu_ai_decision}}', 'next_apply_at');
        $this->dropColumn('{{%cpu_ai_decision}}', 'apply_status');
    }
}
