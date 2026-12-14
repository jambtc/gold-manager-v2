<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_260000_create_fixture_opponent_analysis_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%fixture_opponent_analysis}}', [
            'id' => $this->primaryKey(),
            'fixture_id' => $this->integer()->notNull(),
            'team_id' => $this->integer()->notNull(),
            'user_id' => $this->integer()->notNull(),
            'side' => $this->string(10)->notNull(),
            'ai_status' => $this->string(20)->notNull()->defaultValue('idle'),
            'ai_requested_at' => $this->integer()->null(),
            'ai_completed_at' => $this->integer()->null(),
            'ai_model' => $this->string(80)->null(),
            'ai_payload' => $this->text()->null(),
            'ai_error' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-fixture-op-analysis-fixture-team', '{{%fixture_opponent_analysis}}', ['fixture_id', 'team_id'], true);
        $this->createIndex('idx-fixture-op-analysis-user', '{{%fixture_opponent_analysis}}', 'user_id');
        $this->createIndex('idx-fixture-op-analysis-ai-status', '{{%fixture_opponent_analysis}}', ['ai_status', 'ai_requested_at']);

        $this->addForeignKey('fk-fixture-op-analysis-fixture', '{{%fixture_opponent_analysis}}', 'fixture_id', '{{%fixture}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-fixture-op-analysis-team', '{{%fixture_opponent_analysis}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-fixture-op-analysis-user', '{{%fixture_opponent_analysis}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-fixture-op-analysis-user', '{{%fixture_opponent_analysis}}');
        $this->dropForeignKey('fk-fixture-op-analysis-team', '{{%fixture_opponent_analysis}}');
        $this->dropForeignKey('fk-fixture-op-analysis-fixture', '{{%fixture_opponent_analysis}}');
        $this->dropTable('{{%fixture_opponent_analysis}}');
    }
}
