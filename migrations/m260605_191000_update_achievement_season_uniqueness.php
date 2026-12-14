<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0100 hardening: seasonal achievements are repeatable per season.
 *
 * Permanent achievements use season=0. Seasonal achievements use the season number.
 */
final class m260605_191000_update_achievement_season_uniqueness extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%manager_achievement}}', true) === null) {
            return;
        }

        $this->createIndexIfMissing('idx-manager_achievement-user_id', '{{%manager_achievement}}', 'user_id');
        $this->dropIndexIfExists('uq_manager_achievement', '{{%manager_achievement}}');
        $this->dropIndexIfExists('ux-manager_achievement-user-code', '{{%manager_achievement}}');
        $this->dropIndexIfExists('ux-manager_achievement-user-code-season', '{{%manager_achievement}}');

        $this->update('{{%manager_achievement}}', ['season' => 0], ['season' => null]);
        $this->alterColumn('{{%manager_achievement}}', 'season', $this->integer()->notNull()->defaultValue(0));
        $this->createIndex(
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
        $this->alterColumn('{{%manager_achievement}}', 'season', $this->integer()->null());
        $this->update('{{%manager_achievement}}', ['season' => null], ['season' => 0]);
        $this->createIndex('ux-manager_achievement-user-code', '{{%manager_achievement}}', ['user_id', 'code'], true);
    }

    private function dropIndexIfExists(string $name, string $table): void
    {
        try {
            $this->dropIndex($name, $table);
        } catch (\Throwable) {
            // Index name differs between historical migrations or is already absent.
        }
    }

    private function createIndexIfMissing(string $name, string $table, string|array $columns): void
    {
        try {
            $this->createIndex($name, $table, $columns);
        } catch (\Throwable) {
            // Index already exists or DB chose a compatible index.
        }
    }
}
