<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260606_271000_create_academy_scout_request_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%academy_scout_request}}', [
            'id' => $this->primaryKey(),
            'team_id' => $this->integer()->notNull(),
            'user_id' => $this->integer()->notNull(),
            'status' => $this->string(20)->notNull()->defaultValue('pending'),
            'budget_spent' => $this->integer()->notNull()->defaultValue(0),
            'ready_at' => $this->integer()->null(),
            'completed_at' => $this->integer()->null(),
            'candidates_json' => $this->text()->null(),
            'error' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_academy_scout_request_team_status', '{{%academy_scout_request}}', ['team_id', 'status']);
        $this->createIndex('idx_academy_scout_request_user', '{{%academy_scout_request}}', 'user_id');
        $this->addForeignKey('fk_academy_scout_request_team', '{{%academy_scout_request}}', 'team_id', '{{%team}}', 'id', 'CASCADE');
        $this->addForeignKey('fk_academy_scout_request_user', '{{%academy_scout_request}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_academy_scout_request_user', '{{%academy_scout_request}}');
        $this->dropForeignKey('fk_academy_scout_request_team', '{{%academy_scout_request}}');
        $this->dropTable('{{%academy_scout_request}}');
    }
}
