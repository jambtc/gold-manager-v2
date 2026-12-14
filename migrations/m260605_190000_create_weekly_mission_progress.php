<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0100 Phase 2: weekly missions table.
 *
 * One row per (user, week_start). The `missions` JSON column stores:
 *   [{"code":"week_win_2","target":2,"current":1,"completed":false}, ...]
 */
class m260605_190000_create_weekly_mission_progress extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%weekly_mission_progress}}', true) !== null) {
            return;
        }

        $this->createTable('{{%weekly_mission_progress}}', [
            'id'         => $this->primaryKey()->unsigned(),
            'user_id'    => $this->integer()->notNull(),
            'week_start' => $this->date()->notNull()->comment('Monday YYYY-MM-DD'),
            'missions'   => $this->text()->notNull()->defaultValue('[]'),
            'created_at' => $this->integer()->unsigned()->notNull(),
            'updated_at' => $this->integer()->unsigned()->notNull(),
        ]);

        $this->createIndex('ux_wmp_user_week', '{{%weekly_mission_progress}}', ['user_id', 'week_start'], true);
        $this->addForeignKey('fk_wmp_user', '{{%weekly_mission_progress}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%weekly_mission_progress}}', true) === null) {
            return;
        }

        $this->dropForeignKey('fk_wmp_user', '{{%weekly_mission_progress}}');
        $this->dropTable('{{%weekly_mission_progress}}');
    }
}
