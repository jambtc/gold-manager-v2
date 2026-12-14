<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0100: manager achievements and daily objective progress.
 */
final class m260605_170000_create_manager_achievement_and_daily_objective_progress extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%manager_achievement}}', true) === null) {
            $this->createTable('{{%manager_achievement}}', [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'code' => $this->string(60)->notNull(),
                'season' => $this->integer()->null(),
                'unlocked_at' => $this->integer()->notNull(),
            ]);

            $this->createIndex(
                'idx-manager_achievement-user_id',
                '{{%manager_achievement}}',
                'user_id'
            );

            $this->createIndex(
                'ux-manager_achievement-user-code',
                '{{%manager_achievement}}',
                ['user_id', 'code'],
                true
            );
        }

        if ($this->db->getTableSchema('{{%daily_objective_progress}}', true) === null) {
            $this->createTable('{{%daily_objective_progress}}', [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'date' => $this->date()->notNull(),
                'objectives' => $this->text()->notNull(),
            ]);

            $this->createIndex(
                'idx-daily_objective_progress-user_id',
                '{{%daily_objective_progress}}',
                'user_id'
            );

            $this->createIndex(
                'ux-daily_objective_progress-user-date',
                '{{%daily_objective_progress}}',
                ['user_id', 'date'],
                true
            );
        }
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%daily_objective_progress}}', true) !== null) {
            $this->dropTable('{{%daily_objective_progress}}');
        }

        if ($this->db->getTableSchema('{{%manager_achievement}}', true) !== null) {
            $this->dropTable('{{%manager_achievement}}');
        }
    }
}
