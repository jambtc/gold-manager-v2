<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_200000_create_manager_rivalry extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%manager_rivalry}}', true) !== null) {
            return;
        }

        $this->createTable('{{%manager_rivalry}}', [
            'id'             => $this->primaryKey()->unsigned(),
            'user_a_id'      => $this->integer()->unsigned()->notNull(),
            'user_b_id'      => $this->integer()->unsigned()->notNull(),
            'score'          => $this->integer()->notNull()->defaultValue(0),
            'matches_played' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'user_a_wins'    => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'user_b_wins'    => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'draws'          => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'goals_total'    => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'last_fixture_id' => $this->integer()->unsigned()->null(),
            'updated_at'     => $this->integer()->notNull(),
        ]);

        $this->createIndex('ux-manager_rivalry-pair', '{{%manager_rivalry}}', ['user_a_id', 'user_b_id'], true);
        $this->createIndex('idx-manager_rivalry-user-a', '{{%manager_rivalry}}', 'user_a_id');
        $this->createIndex('idx-manager_rivalry-user-b', '{{%manager_rivalry}}', 'user_b_id');
        $this->createIndex('idx-manager_rivalry-score', '{{%manager_rivalry}}', 'score');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%manager_rivalry}}');
    }
}
