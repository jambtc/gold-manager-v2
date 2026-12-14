<?php

use yii\db\Migration;

/**
 * SIP-0207 Phase 1b: dedicated moderation queue.
 *
 * Phase 1 logged blocked attempts only to the AdminActivityLog feed (read-only). This table
 * is the actionable queue: it deduplicates repeated attempts (occurrences) and carries a
 * review state the admin resolves (confirm / dismiss / ban / force-rename).
 */
class m260812_120000_sip0207_moderation_event extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%moderation_event}}', [
            'id'              => $this->primaryKey(),
            'user_id'         => $this->integer()->null(),
            'team_id'         => $this->integer()->null(),
            'field'           => $this->string(20)->notNull(),
            'reason'          => $this->string(20)->notNull(),
            'category'        => $this->string(20)->notNull()->defaultValue(''),
            'matched_term'    => $this->string(64)->null(),
            'attempted_value' => $this->string(255)->notNull()->defaultValue(''),
            'dedup_key'       => $this->string(191)->notNull(),
            'occurrences'     => $this->integer()->notNull()->defaultValue(1),
            'status'          => $this->string(16)->notNull()->defaultValue('pending'),
            'resolved_by'     => $this->integer()->null(),
            'resolved_at'     => $this->integer()->null(),
            'created_at'      => $this->integer()->notNull(),
            'updated_at'      => $this->integer()->notNull(),
        ]);

        $this->createIndex('idx_moderation_status', '{{%moderation_event}}', 'status');
        $this->createIndex('idx_moderation_user', '{{%moderation_event}}', 'user_id');
        // Dedup lookup is always scoped to a status, so index the pair.
        $this->createIndex('idx_moderation_dedup', '{{%moderation_event}}', ['dedup_key', 'status']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%moderation_event}}');
    }
}
