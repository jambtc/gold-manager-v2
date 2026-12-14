<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0122: Club Infrastructure Expansion System.
 * One row per (team_id, type). Level 0 = not yet built.
 */
class m260606_230000_create_club_infrastructure_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%club_infrastructure}}', [
            'id'                  => $this->primaryKey(),
            'team_id'             => $this->integer()->notNull(),
            'type'                => $this->string(40)->notNull(),
            'level'               => $this->tinyInteger()->notNull()->defaultValue(0),
            'build_started_at'    => $this->integer()->null(),
            'build_ends_at'       => $this->integer()->null(),
            'build_next_cost'     => $this->integer()->notNull()->defaultValue(0),
            'created_at'          => $this->integer()->notNull(),
            'updated_at'          => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_club_infra_team_type', '{{%club_infrastructure}}', ['team_id', 'type'], true);
        $this->addForeignKey('fk_club_infra_team', '{{%club_infrastructure}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_club_infra_team', '{{%club_infrastructure}}');
        $this->dropTable('{{%club_infrastructure}}');
    }
}
