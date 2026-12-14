<?php

use yii\db\Migration;

/**
 * SIP-0213 Part A: daily objectives (SIP-0100) become rewarded missions.
 *
 *  - daily_objective_progress.rewarded: JSON array of codes already PAID today.
 *    Kept separate from `objectives` (completed) so that crediting stays idempotent
 *    even if the same code is marked twice, or if rewards are added to codes that
 *    were completed before this migration.
 *  - daily_objective_progress.streak: consecutive days with ALL objectives done, as
 *    of this date. SIP-0213 Part A only maintains the counter; the threshold prizes
 *    (3/7/14/30) belong to Part C, which can read this column without a new migration.
 */
class m260715_210000_sip0213_daily_mission_rewards extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%daily_objective_progress}}', 'rewarded', $this->text()->null()->after('objectives'));
        $this->addColumn('{{%daily_objective_progress}}', 'streak', $this->integer()->notNull()->defaultValue(0)->after('rewarded'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%daily_objective_progress}}', 'streak');
        $this->dropColumn('{{%daily_objective_progress}}', 'rewarded');
    }
}
