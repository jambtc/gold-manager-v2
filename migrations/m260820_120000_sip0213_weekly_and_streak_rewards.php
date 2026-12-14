<?php

use yii\db\Migration;

/**
 * SIP-0213 B-D: idempotent weekly mission and daily streak rewards.
 */
final class m260820_120000_sip0213_weekly_and_streak_rewards extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%weekly_mission_progress}}', 'rewarded', $this->text()->null()->after('missions'));
        $this->addColumn('{{%weekly_mission_progress}}', 'bonus_rewarded', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('rewarded'));
        $this->addColumn('{{%daily_objective_progress}}', 'streak_rewarded', $this->text()->null()->after('streak'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%daily_objective_progress}}', 'streak_rewarded');
        $this->dropColumn('{{%weekly_mission_progress}}', 'bonus_rewarded');
        $this->dropColumn('{{%weekly_mission_progress}}', 'rewarded');
    }
}
