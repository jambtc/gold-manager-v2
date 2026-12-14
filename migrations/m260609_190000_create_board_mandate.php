<?php

declare(strict_types=1);

use yii\db\Migration;

class m260609_190000_create_board_mandate extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%board_mandate}}', [
            'id'           => $this->primaryKey()->unsigned(),
            'team_id'      => $this->integer()->unsigned()->notNull(),
            'competition_id' => $this->integer()->unsigned()->notNull(),
            'season'       => $this->integer()->notNull(),
            'objective'    => $this->string(30)->notNull(),
            'budget_bonus' => $this->integer()->unsigned()->defaultValue(0),
            'penalty_pct'  => $this->tinyInteger()->defaultValue(10),
            'status'       => "ENUM('active','met','failed') DEFAULT 'active'",
            'created_at'   => $this->integer()->notNull(),
            'updated_at'   => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_board_mandate_team_season', '{{%board_mandate}}', ['team_id', 'season']);
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%board_mandate}}');
    }
}
