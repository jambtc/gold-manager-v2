<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0165: Top Scorer / Top Assist season award — wage increase demands.
 */
class m260612_120000_create_wage_demand_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%wage_demand}}', [
            'id'              => $this->primaryKey(),
            'player_id'       => $this->integer()->notNull(),
            'team_id'         => $this->integer()->notNull(),
            'competition_id'  => $this->integer()->notNull(),
            'season'          => $this->integer()->notNull(),
            'award_type'      => $this->string(20)->notNull(),
            'demanded_salary' => $this->integer()->notNull(),
            'status'          => $this->string(20)->notNull()->defaultValue('pending'),
            'expires_at'      => $this->integer()->notNull(),
            'created_at'      => $this->integer()->notNull(),
            'updated_at'      => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-wd-status-expires_at', '{{%wage_demand}}', ['status', 'expires_at']);
        $this->createIndex('uidx-wd-player-competition-season-award', '{{%wage_demand}}', ['player_id', 'competition_id', 'season', 'award_type'], true);

        $this->addForeignKey('fk-wd-player_id', '{{%wage_demand}}', 'player_id', '{{%player}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-wd-team_id', '{{%wage_demand}}', 'team_id', '{{%team}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-wd-competition_id', '{{%wage_demand}}', 'competition_id', '{{%competition}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-wd-competition_id', '{{%wage_demand}}');
        $this->dropForeignKey('fk-wd-team_id', '{{%wage_demand}}');
        $this->dropForeignKey('fk-wd-player_id', '{{%wage_demand}}');
        $this->dropTable('{{%wage_demand}}');
    }
}
