<?php

use yii\db\Migration;

/**
 * SIP-0222 — Post-match reward reconciliation.
 *
 * Result-based weekly missions (win/noloss/clean/goals) and per-match achievement
 * checks live in MatchEngine::finalizeMatch, which only the PHP tick runs. Official
 * fixtures are settled by the Go worker, which never called that code, so those
 * rewards never fired (all such weekly missions sat permanently at 0/target).
 *
 * This flag mirrors the existing `revenue_credited` idempotency marker: MatchRewardService
 * claims a fixture by flipping it 0 -> 1, so a reward is applied exactly once whether it
 * comes from the Go event, the console command, or the finalize path.
 *
 * Baseline: everything already finished BEFORE the current mission week is marked applied,
 * so the reconciler never retroactively credits the current week with ancient results.
 * Finished fixtures inside the current week stay at 0 so the first reconcile run recovers
 * the rewards a manager legitimately earned this week.
 */
class m260804_120000_add_fixture_rewards_applied extends Migration
{
    public function safeUp()
    {
        $this->addColumn('{{%fixture}}', 'rewards_applied', $this->tinyInteger(1)->notNull()->defaultValue(0)->after('revenue_credited'));
        $this->createIndex('idx_fixture_rewards_applied', '{{%fixture}}', ['status', 'rewards_applied']);

        // Monday 00:00 of the current week, local time.
        $weekStart = strtotime('monday this week 00:00:00');

        $this->update(
            '{{%fixture}}',
            ['rewards_applied' => 1],
            ['and', ['status' => 2], ['<', 'match_date', $weekStart]]
        );
    }

    public function safeDown()
    {
        $this->dropIndex('idx_fixture_rewards_applied', '{{%fixture}}');
        $this->dropColumn('{{%fixture}}', 'rewards_applied');
    }
}
