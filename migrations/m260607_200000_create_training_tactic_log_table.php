<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0111: persist raw tactical training progress so the 7-day delta can keep decimals.
 */
class m260607_200000_create_training_tactic_log_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%training_tactic_log}}', [
            'id'         => $this->primaryKey(),
            'team_id'    => $this->integer()->notNull(),
            'season'     => $this->integer()->notNull()->defaultValue(1),
            'stat'       => $this->string(30)->notNull(),
            'xp_gained'  => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'new_value'  => $this->tinyInteger()->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx_training_tactic_log_team_stat', '{{%training_tactic_log}}', ['team_id', 'season', 'stat', 'created_at']);
        $this->addForeignKey(
            'fk_training_tactic_log_team',
            '{{%training_tactic_log}}',
            'team_id',
            '{{%team}}',
            'id',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_training_tactic_log_team', '{{%training_tactic_log}}');
        $this->dropTable('{{%training_tactic_log}}');
    }
}
