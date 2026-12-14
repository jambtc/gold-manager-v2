<?php

use yii\db\Migration;

/**
 * SIP-0209 #15: freeze the per-side average freshness at full time so the match
 * report keeps the "as played" value instead of drifting with the post-match
 * daily freshness update. NULL while the match is live/scheduled.
 */
class m260713_120000_sip0209_freeze_match_freshness extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'home_avg_freshness', $this->integer()->null()->after('away_freshness_spent'));
        $this->addColumn('{{%match_state}}', 'away_avg_freshness', $this->integer()->null()->after('home_avg_freshness'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%match_state}}', 'away_avg_freshness');
        $this->dropColumn('{{%match_state}}', 'home_avg_freshness');
    }
}
