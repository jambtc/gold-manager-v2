<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0317: player wages of a managed team become a due the manager pays, with a
 * 48h window. One row per team and pay day (the unique key keeps a retried pay-wages
 * pass from opening it twice); the orchestrator job settles the overdue ones late.
 */
final class m261224_120000_create_team_wage_due extends Migration
{
    private const TABLE = '{{%team_wage_due}}';
    private const JOB = 'economy.settle_wages';

    public function safeUp(): void
    {
        $this->createTable(self::TABLE, [
            'id'           => $this->primaryKey(),
            'team_id'      => $this->integer()->notNull(),
            'period_date'  => $this->string(10)->notNull(),
            'amount'       => $this->integer()->notNull(),
            'status'       => $this->string(16)->notNull()->defaultValue('pending'),
            'due_at'       => $this->integer()->notNull(),
            'settled_at'   => $this->integer()->null(),
            'morale_delta' => $this->integer()->null(),
            'created_at'   => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq_wage_due_team_period', self::TABLE, ['team_id', 'period_date'], true);
        $this->createIndex('idx_wage_due_status_due', self::TABLE, ['status', 'due_at']);
        $this->addForeignKey('fk_wage_due_team', self::TABLE, 'team_id', '{{%team}}', 'id', 'CASCADE');

        $now = time();
        $this->upsert('{{%orchestrator_schedule}}', [
            'job_name' => self::JOB,
            'enabled' => 1,
            'schedule_type' => 'interval',
            'cron_expr' => null,
            'interval_seconds' => 300,
            'timezone' => 'Europe/Rome',
            'next_run_at' => $now + 60,
            'payload_json' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'enabled' => 1,
            'interval_seconds' => 300,
            'updated_at' => $now,
        ]);
    }

    public function safeDown(): void
    {
        $this->delete('{{%orchestrator_schedule}}', ['job_name' => self::JOB]);
        $this->dropForeignKey('fk_wage_due_team', self::TABLE);
        $this->dropTable(self::TABLE);
    }
}
