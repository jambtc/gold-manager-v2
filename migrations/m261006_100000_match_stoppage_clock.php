<?php

use yii\db\Migration;

/** SIP-0274: existing matches retain the legacy clock; new matches use stoppage. */
class m261006_100000_match_stoppage_clock extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%match_state}}', 'clock_version', $this->integer()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_state}}', 'clock_period_end', $this->integer()->notNull()->defaultValue(45));
        $this->addColumn('{{%match_state}}', 'added_minute', $this->integer()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_state}}', 'stoppage_seconds', $this->integer()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_state}}', 'restart_goal_id', $this->integer()->null());
        $this->addColumn('{{%match_state}}', 'restart_side', $this->string(4)->null());
        $this->alterColumn('{{%match_state}}', 'clock_version', $this->integer()->notNull()->defaultValue(1));
        $this->update('{{%match_state}}', ['clock_version' => 1], ['phase' => ['not_started', 'NOT_STARTED']]);
        $this->addColumn('{{%match_event}}', 'added_minute', $this->integer()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_event}}', 'clock_period_end', $this->integer()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_event}}', 'source_event_id', $this->integer()->null());
        $this->createIndex('uq_match_goal_restart', '{{%match_event}}', ['fixture_id', 'type', 'source_event_id'], true);
    }

    public function safeDown()
    {
        $this->dropIndex('uq_match_goal_restart', '{{%match_event}}');
        foreach (['added_minute', 'clock_period_end', 'source_event_id'] as $column) {
            $this->dropColumn('{{%match_event}}', $column);
        }
        foreach (['clock_version', 'clock_period_end', 'added_minute', 'stoppage_seconds', 'restart_goal_id', 'restart_side'] as $column) {
            $this->dropColumn('{{%match_state}}', $column);
        }
    }
}
