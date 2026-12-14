<?php

use yii\db\Migration;

/**
 * SIP-0215: freeze the exact StrengthProfile v2 used at kickoff.
 *
 * Formation snapshots preserve players and zones, but player readiness, skills,
 * experience and staff can change after the match. These JSON payloads keep the
 * historical strength badge equal to the profile the engine actually used.
 */
class m260729_120000_sip0215_kickoff_strength_profiles extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'home_strength_profile', $this->text()->null()->after('away_avg_freshness'));
        $this->addColumn('{{%match_state}}', 'away_strength_profile', $this->text()->null()->after('home_strength_profile'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%match_state}}', 'away_strength_profile');
        $this->dropColumn('{{%match_state}}', 'home_strength_profile');
    }
}
