<?php

declare(strict_types=1);

use yii\db\Expression;
use yii\db\Migration;

/**
 * SIP-0220: normalized admin activity feed support.
 */
class m260731_120000_create_admin_activity_monitor extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_event}}', 'created_at', $this->integer()->null()->after('detail'));

        // Preserve a useful chronology for existing rows. New Go/PHP inserts receive
        // the database clock even when the writer does not explicitly send created_at.
        $this->execute(
            'UPDATE {{%match_event}} me
             INNER JOIN {{%fixture}} f ON f.id = me.fixture_id
             SET me.created_at = GREATEST(
                 COALESCE(f.match_date, UNIX_TIMESTAMP()),
                 COALESCE(f.match_date, UNIX_TIMESTAMP()) + (me.minute * 5)
             )
             WHERE me.created_at IS NULL'
        );
        $this->alterColumn(
            '{{%match_event}}',
            'created_at',
            $this->integer()->notNull()->defaultValue(new Expression('UNIX_TIMESTAMP()'))
        );
        $this->createIndex('idx-match_event-created_at-id', '{{%match_event}}', ['created_at', 'id']);

        $this->createTable('{{%admin_activity_log}}', [
            'id' => $this->bigPrimaryKey()->unsigned(),
            'category' => $this->string(32)->notNull(),
            'event_type' => $this->string(80)->notNull(),
            'severity' => $this->string(12)->notNull()->defaultValue('info'),
            'source' => $this->string(40)->notNull()->defaultValue('application'),
            'source_id' => $this->bigInteger()->null(),
            'actor_user_id' => $this->integer()->null(),
            'team_id' => $this->integer()->null(),
            'fixture_id' => $this->integer()->null(),
            'title' => $this->string(160)->notNull(),
            'details' => $this->text()->null(),
            'metadata_json' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('idx-admin_activity-created-id', '{{%admin_activity_log}}', ['created_at', 'id']);
        $this->createIndex('idx-admin_activity-category-created', '{{%admin_activity_log}}', ['category', 'created_at']);
        $this->createIndex('idx-admin_activity-team-created', '{{%admin_activity_log}}', ['team_id', 'created_at']);
        $this->createIndex('idx-admin_activity-fixture-created', '{{%admin_activity_log}}', ['fixture_id', 'created_at']);
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%admin_activity_log}}');
        $this->dropIndex('idx-match_event-created_at-id', '{{%match_event}}');
        $this->dropColumn('{{%match_event}}', 'created_at');
    }
}
