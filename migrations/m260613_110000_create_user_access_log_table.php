<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0159: access log table (login attempts), retained max 180 days.
 */
final class m260613_110000_create_user_access_log_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%user_access_log}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'logged_at' => $this->integer()->notNull(),
            'ip_address' => $this->string(45)->null(),
            'user_agent' => $this->string(255)->null(),
            'success' => $this->boolean()->notNull()->defaultValue(true),
            'failure_reason' => $this->string(255)->null(),
            'device_hash' => $this->string(64)->null(),
            'anonymized_at' => $this->integer()->null(),
            'deleted_at' => $this->integer()->null(),
            'created_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-user-access-log-user-logged', '{{%user_access_log}}', ['user_id', 'logged_at']);
        $this->createIndex('idx-user-access-log-logged-at', '{{%user_access_log}}', 'logged_at');

        $this->addForeignKey('fk-user-access-log-user', '{{%user_access_log}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-user-access-log-user', '{{%user_access_log}}');
        $this->dropTable('{{%user_access_log}}');
    }
}
