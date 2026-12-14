<?php

use yii\db\Migration;

/**
 * SIP-0211 Part B: coach traits (one fixed trait per head coach).
 *  - staff.trait / staff_market.trait: the head-coach trait (visible in the market).
 *  - team.coach_rest_available: 1 when the "rest day" active trait can be spent
 *    (set after a win, cleared on use).
 *  - team.coach_motivator_cd: games left before "motivator" can be used again (0 = ready).
 */
class m260714_110000_sip0211_coach_traits extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%staff}}', 'trait', $this->string(24)->null()->after('playing_style'));
        $this->addColumn('{{%staff_market}}', 'trait', $this->string(24)->null()->after('playing_style'));
        $this->addColumn('{{%team}}', 'coach_rest_available', $this->tinyInteger()->notNull()->defaultValue(0)->after('season_upgrades_season'));
        $this->addColumn('{{%team}}', 'coach_motivator_cd', $this->tinyInteger()->notNull()->defaultValue(0)->after('coach_rest_available'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'coach_motivator_cd');
        $this->dropColumn('{{%team}}', 'coach_rest_available');
        $this->dropColumn('{{%staff_market}}', 'trait');
        $this->dropColumn('{{%staff}}', 'trait');
    }
}
