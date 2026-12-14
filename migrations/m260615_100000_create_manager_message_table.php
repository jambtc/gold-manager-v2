<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0129: direct messages between managers + spam reports.
 */
final class m260615_100000_create_manager_message_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%manager_message}}', [
            'id' => $this->primaryKey(),
            'from_user_id' => $this->integer()->notNull(),
            'to_user_id' => $this->integer()->notNull(),
            'subject' => $this->string(120)->null(),
            'body' => $this->text()->notNull(),
            'is_read' => $this->boolean()->notNull()->defaultValue(false),
            'reply_to_id' => $this->integer()->null(),
            'report_count' => $this->integer()->notNull()->defaultValue(0),
            'is_flagged' => $this->boolean()->notNull()->defaultValue(false),
            'created_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-manager-message-to-read', '{{%manager_message}}', ['to_user_id', 'is_read']);
        $this->createIndex('idx-manager-message-from-created', '{{%manager_message}}', ['from_user_id', 'created_at']);
        $this->createIndex('idx-manager-message-flagged', '{{%manager_message}}', 'is_flagged');

        $this->addForeignKey('fk-manager-message-from', '{{%manager_message}}', 'from_user_id', '{{%user}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-manager-message-to', '{{%manager_message}}', 'to_user_id', '{{%user}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-manager-message-reply', '{{%manager_message}}', 'reply_to_id', '{{%manager_message}}', 'id', 'SET NULL');

        $this->createTable('{{%manager_message_report}}', [
            'id' => $this->primaryKey(),
            'message_id' => $this->integer()->notNull(),
            'reporter_user_id' => $this->integer()->notNull(),
            'created_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('uq-manager-message-report', '{{%manager_message_report}}', ['message_id', 'reporter_user_id'], true);

        $this->addForeignKey('fk-manager-message-report-message', '{{%manager_message_report}}', 'message_id', '{{%manager_message}}', 'id', 'CASCADE');
        $this->addForeignKey('fk-manager-message-report-user', '{{%manager_message_report}}', 'reporter_user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%manager_message_report}}');

        $this->dropForeignKey('fk-manager-message-reply', '{{%manager_message}}');
        $this->dropForeignKey('fk-manager-message-to', '{{%manager_message}}');
        $this->dropForeignKey('fk-manager-message-from', '{{%manager_message}}');
        $this->dropTable('{{%manager_message}}');
    }
}
