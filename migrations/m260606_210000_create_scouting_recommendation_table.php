<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_210000_create_scouting_recommendation_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%scouting_recommendation}}', [
            'id' => $this->primaryKey(),
            'team_id' => $this->integer()->notNull(),
            'player_id' => $this->integer()->notNull(),
            'source_type' => $this->string(20)->notNull(),
            'source_ref_id' => $this->integer()->null(),
            'score' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'confidence' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'reason_text' => $this->string(255)->notNull(),
            'reason_json' => $this->text()->null(),
            'asking_fee' => $this->integer()->null(),
            'salary_ask' => $this->integer()->null(),
            'expires_at' => $this->integer()->null(),
            'status' => $this->string(20)->notNull()->defaultValue('active'),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-scouting_recommendation-team-status-exp', '{{%scouting_recommendation}}', ['team_id', 'status', 'expires_at']);
        $this->createIndex('idx-scouting_recommendation-team-player', '{{%scouting_recommendation}}', ['team_id', 'player_id']);

        $this->addForeignKey(
            'fk-scouting_recommendation-team',
            '{{%scouting_recommendation}}',
            'team_id',
            '{{%team}}',
            'id',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk-scouting_recommendation-player',
            '{{%scouting_recommendation}}',
            'player_id',
            '{{%player}}',
            'id',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-scouting_recommendation-player', '{{%scouting_recommendation}}');
        $this->dropForeignKey('fk-scouting_recommendation-team', '{{%scouting_recommendation}}');
        $this->dropTable('{{%scouting_recommendation}}');
    }
}
