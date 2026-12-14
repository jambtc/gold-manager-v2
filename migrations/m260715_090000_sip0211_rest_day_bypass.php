<?php

use yii\db\Migration;

/**
 * SIP-0211 Part B (rest-day redesign): the "Rest Day" coach trait now works as a
 * GYM bypass. When granted, the players who played the last match get their gym
 * allocation treated as 0 for the next daily training cycle (freshness recovery),
 * WITHOUT changing their stored gym values.
 *
 *  - team.coach_rest_pending: 1 = rest granted, apply the bypass next daily cycle.
 *  - team.coach_rest_fixture_id: the fixture whose players rest (who actually played).
 */
class m260715_090000_sip0211_rest_day_bypass extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'coach_rest_pending', $this->tinyInteger()->notNull()->defaultValue(0)->after('coach_motivator_cd'));
        $this->addColumn('{{%team}}', 'coach_rest_fixture_id', $this->integer()->null()->after('coach_rest_pending'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'coach_rest_fixture_id');
        $this->dropColumn('{{%team}}', 'coach_rest_pending');
    }
}
