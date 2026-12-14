<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0289 DEP-10: random post-match stadium seat damage. One row per fixture that
 * actually rolled an incident (fixture_id is the idempotency key: the roll happens
 * once, inside MatchRewardService::applyForFixture's existing claim).
 */
final class m261130_112842_create_stadium_damage_incident_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%stadium_damage_incident}}', [
            'id'                 => $this->primaryKey(),
            'team_id'            => $this->integer()->notNull(),
            'fixture_id'         => $this->integer()->notNull(),
            'seats_damaged'      => $this->integer()->notNull(),
            'status'             => $this->string(20)->notNull()->defaultValue('active'),
            'repair_mode'        => $this->string(20)->null(),
            'repair_cost'        => $this->integer()->null(),
            'repair_started_at'  => $this->integer()->null(),
            'repair_ends_at'     => $this->integer()->null(),
            'created_at'         => $this->integer()->notNull(),
            'updated_at'         => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_stadium_damage_team', '{{%stadium_damage_incident}}', 'team_id');
        $this->createIndex('idx_stadium_damage_fixture', '{{%stadium_damage_incident}}', 'fixture_id', true);
        $this->addForeignKey('fk_stadium_damage_team', '{{%stadium_damage_incident}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_stadium_damage_team', '{{%stadium_damage_incident}}');
        $this->dropTable('{{%stadium_damage_incident}}');
    }
}
