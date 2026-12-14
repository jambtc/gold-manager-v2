<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0101: manager reputation and club rivalry baseline tables.
 */
final class m260605_180000_create_reputation_and_rivalry_tables extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%manager_reputation}}', true) === null) {
            $this->createTable('{{%manager_reputation}}', [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'team_id' => $this->integer()->notNull(),
                'score' => $this->integer()->notNull()->defaultValue(0),
                'tier' => $this->string(30)->notNull()->defaultValue('unknown'),
                'wins' => $this->integer()->notNull()->defaultValue(0),
                'losses' => $this->integer()->notNull()->defaultValue(0),
                'draws' => $this->integer()->notNull()->defaultValue(0),
                'promotions' => $this->integer()->notNull()->defaultValue(0),
                'clean_sheets' => $this->integer()->notNull()->defaultValue(0),
                'updated_at' => $this->integer()->notNull(),
            ]);

            $this->createIndex('ux-manager_reputation-user', '{{%manager_reputation}}', 'user_id', true);
            $this->createIndex('idx-manager_reputation-team', '{{%manager_reputation}}', 'team_id');
            $this->createIndex('idx-manager_reputation-tier', '{{%manager_reputation}}', 'tier');
        }

        if ($this->db->getTableSchema('{{%club_rivalry}}', true) === null) {
            $this->createTable('{{%club_rivalry}}', [
                'id' => $this->primaryKey(),
                'team_a_id' => $this->integer()->notNull(),
                'team_b_id' => $this->integer()->notNull(),
                'score' => $this->integer()->notNull()->defaultValue(0),
                'matches_played' => $this->integer()->notNull()->defaultValue(0),
                'team_a_wins' => $this->integer()->notNull()->defaultValue(0),
                'team_b_wins' => $this->integer()->notNull()->defaultValue(0),
                'draws' => $this->integer()->notNull()->defaultValue(0),
                'goals_total' => $this->integer()->notNull()->defaultValue(0),
                'last_fixture_id' => $this->integer()->null(),
                'updated_at' => $this->integer()->notNull(),
            ]);

            $this->createIndex('ux-club_rivalry-pair', '{{%club_rivalry}}', ['team_a_id', 'team_b_id'], true);
            $this->createIndex('idx-club_rivalry-score', '{{%club_rivalry}}', 'score');
            $this->createIndex('idx-club_rivalry-last_fixture', '{{%club_rivalry}}', 'last_fixture_id');
        }
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%club_rivalry}}', true) !== null) {
            $this->dropTable('{{%club_rivalry}}');
        }

        if ($this->db->getTableSchema('{{%manager_reputation}}', true) !== null) {
            $this->dropTable('{{%manager_reputation}}');
        }
    }
}
