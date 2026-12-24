<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Admin activity feed: indexes that let each source read only its newest rows
 * instead of sorting or grouping the whole table.
 */
class m261223_140000_add_admin_activity_feed_indexes extends Migration
{
    private const INDEXES = [
        ['idx-orchestrator_run-started_at-id', '{{%orchestrator_run}}', ['started_at', 'id']],
        ['idx-orchestrator_run-job_name-id', '{{%orchestrator_run}}', ['job_name', 'id']],
        ['idx-training_snapshot-created_at-id', '{{%training_snapshot}}', ['created_at', 'id']],
        ['idx-formation-updated_at-id', '{{%formation}}', ['updated_at', 'id']],
    ];

    public function safeUp(): void
    {
        foreach (self::INDEXES as [$name, $table, $columns]) {
            if (!$this->indexExists($name, $table)) {
                $this->createIndex($name, $table, $columns);
            }
        }
    }

    public function safeDown(): void
    {
        foreach (array_reverse(self::INDEXES) as [$name, $table]) {
            if ($this->indexExists($name, $table)) {
                $this->dropIndex($name, $table);
            }
        }
    }

    /**
     * Re-entrant guard: lets safeUp/safeDown run again after a run that
     * stopped partway through (e.g. two concurrent `migrate/up` racing on
     * the same DB before the migration lock existed).
     */
    private function indexExists(string $name, string $table): bool
    {
        $rows = $this->db->createCommand(
            'SHOW INDEX FROM ' . $table . ' WHERE Key_name = :name',
            [':name' => $name]
        )->queryAll();

        return !empty($rows);
    }
}
