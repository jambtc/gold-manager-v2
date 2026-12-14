<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0100 hardening: align weekly mission user_id with user.id and add FK.
 */
final class m260605_192000_add_weekly_mission_user_fk extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%weekly_mission_progress}}', true) === null) {
            return;
        }

        $this->dropForeignKeyIfExists('fk_wmp_user', '{{%weekly_mission_progress}}');
        $this->alterColumn('{{%weekly_mission_progress}}', 'user_id', $this->integer()->notNull());
        $this->addForeignKey('fk_wmp_user', '{{%weekly_mission_progress}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        if ($this->db->getTableSchema('{{%weekly_mission_progress}}', true) === null) {
            return;
        }

        $this->dropForeignKeyIfExists('fk_wmp_user', '{{%weekly_mission_progress}}');
        $this->alterColumn('{{%weekly_mission_progress}}', 'user_id', $this->integer()->unsigned()->notNull());
    }

    private function dropForeignKeyIfExists(string $name, string $table): void
    {
        try {
            $this->dropForeignKey($name, $table);
        } catch (\Throwable) {
            // FK may not exist on databases migrated before this hardening step.
        }
    }
}
