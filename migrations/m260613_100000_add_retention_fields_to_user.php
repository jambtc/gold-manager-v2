<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0159 / SIP-0161: retention, access tracking and voluntary deletion fields on `user`.
 */
final class m260613_100000_add_retention_fields_to_user extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%user}}', 'last_login_at', $this->integer()->null());
        $this->addColumn('{{%user}}', 'last_login_ip', $this->string(45)->null());
        $this->addColumn('{{%user}}', 'last_activity_at', $this->integer()->null());
        $this->addColumn('{{%user}}', 'last_activity_ip', $this->string(45)->null());
        $this->addColumn('{{%user}}', 'deletion_notice_sent_at', $this->integer()->null());
        $this->addColumn('{{%user}}', 'scheduled_deletion_at', $this->integer()->null());
        $this->addColumn('{{%user}}', 'scheduled_deletion_reason', $this->string(20)->null());
        $this->addColumn('{{%user}}', 'delete_requested_at', $this->integer()->null());
        $this->addColumn('{{%user}}', 'retention_exempt', $this->boolean()->notNull()->defaultValue(false));
        $this->addColumn('{{%user}}', 'is_system', $this->boolean()->notNull()->defaultValue(false));

        // Legacy backfill (SIP-0159 "Utenze gia esistenti"): seed last_login_at from
        // updated_at (or created_at) so existing accounts get an immediate retention
        // baseline instead of being flagged as inactive on the next scan.
        $this->execute(
            'UPDATE {{%user}} SET last_login_at = COALESCE(updated_at, created_at) WHERE last_login_at IS NULL'
        );

        // Admins are excluded from automated retention regardless of activity.
        $this->update('{{%user}}', ['retention_exempt' => 1], ['role' => 'admin']);

        $this->createIndex('idx-user-scheduled-deletion', '{{%user}}', 'scheduled_deletion_at');
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx-user-scheduled-deletion', '{{%user}}');
        $this->dropColumn('{{%user}}', 'is_system');
        $this->dropColumn('{{%user}}', 'retention_exempt');
        $this->dropColumn('{{%user}}', 'delete_requested_at');
        $this->dropColumn('{{%user}}', 'scheduled_deletion_reason');
        $this->dropColumn('{{%user}}', 'scheduled_deletion_at');
        $this->dropColumn('{{%user}}', 'deletion_notice_sent_at');
        $this->dropColumn('{{%user}}', 'last_activity_ip');
        $this->dropColumn('{{%user}}', 'last_activity_at');
        $this->dropColumn('{{%user}}', 'last_login_ip');
        $this->dropColumn('{{%user}}', 'last_login_at');
    }
}
