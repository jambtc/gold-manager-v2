<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0100 hardening: remove legacy user+code unique key after adding user FK index.
 */
final class m260605_193000_drop_legacy_achievement_unique_index extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%manager_achievement}}', true) === null) {
            return;
        }

        $this->createIndexIfMissing('idx-manager_achievement-user_id', '{{%manager_achievement}}', 'user_id');
        $this->dropIndexIfExists('uq_manager_achievement', '{{%manager_achievement}}');
        $this->dropIndexIfExists('ux-manager_achievement-user-code', '{{%manager_achievement}}');
        $this->createIndexIfMissing(
            'ux-manager_achievement-user-code-season',
            '{{%manager_achievement}}',
            ['user_id', 'code', 'season'],
            true
        );
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%manager_achievement}}', true) === null) {
            return;
        }

        $this->dropIndexIfExists('ux-manager_achievement-user-code-season', '{{%manager_achievement}}');
        $this->createIndexIfMissing('uq_manager_achievement', '{{%manager_achievement}}', ['user_id', 'code'], true);
    }

    private function dropIndexIfExists(string $name, string $table): void
    {
        try {
            $this->dropIndex($name, $table);
        } catch (\Throwable) {
            // Index may not exist depending on historical migration path.
        }
    }

    private function createIndexIfMissing(string $name, string $table, string|array $columns, bool $unique = false): void
    {
        try {
            $this->createIndex($name, $table, $columns, $unique);
        } catch (\Throwable) {
            // Index already exists.
        }
    }
}
