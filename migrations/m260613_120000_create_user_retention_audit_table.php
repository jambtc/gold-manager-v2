<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0159 / SIP-0161: audit trail for retention/deletion actions.
 */
final class m260613_120000_create_user_retention_audit_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%user_retention_audit}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'action' => $this->string(32)->notNull(),
            'reason' => $this->string(20)->null(),
            'scheduled_deletion_at' => $this->integer()->null(),
            'performed_at' => $this->integer()->notNull(),
            'metadata_json' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx-user-retention-audit-user', '{{%user_retention_audit}}', 'user_id');
        $this->createIndex('idx-user-retention-audit-action', '{{%user_retention_audit}}', 'action');

        $this->addForeignKey('fk-user-retention-audit-user', '{{%user_retention_audit}}', 'user_id', '{{%user}}', 'id', 'CASCADE');
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk-user-retention-audit-user', '{{%user_retention_audit}}');
        $this->dropTable('{{%user_retention_audit}}');
    }
}
