<?php

use yii\db\Migration;

/**
 * SIP-0100: manager achievements and daily objectives.
 */
class m260605_100000_add_achievements extends Migration
{
    public function safeUp(): void
    {
        // Permanent + seasonal achievements
        $this->createTable('{{%manager_achievement}}', [
            'id'          => $this->primaryKey(),
            'user_id'     => $this->integer()->notNull(),
            'code'        => $this->string(60)->notNull(),
            'season'      => $this->integer()->null(),
            'unlocked_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq_manager_achievement', '{{%manager_achievement}}', ['user_id', 'code'], true);
        $this->addForeignKey('fk_achievement_user', '{{%manager_achievement}}', 'user_id', '{{%user}}', 'id', 'CASCADE');

        // Daily objective completion tracking
        $this->createTable('{{%daily_objective_progress}}', [
            'id'         => $this->primaryKey(),
            'user_id'    => $this->integer()->notNull(),
            'date'       => $this->date()->notNull(),
            'objectives' => $this->text()->notNull()->defaultValue('[]'),
        ]);
        $this->createIndex('uq_daily_objective', '{{%daily_objective_progress}}', ['user_id', 'date'], true);
        $this->addForeignKey('fk_daily_obj_user', '{{%daily_objective_progress}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%daily_objective_progress}}');
        $this->dropTable('{{%manager_achievement}}');
    }
}
