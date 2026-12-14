<?php

use yii\db\Migration;

/**
 * SIP-0210 #1: per-team season upgrade counter. Caps infrastructure + stadium
 * upgrades at 2 per season (combined). `season_upgrades_season` records which
 * season the counter refers to, so it resets automatically at season rollover.
 */
class m260714_090000_sip0210_season_upgrade_counter extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'season_upgrades', $this->integer()->notNull()->defaultValue(0)->after('budget'));
        $this->addColumn('{{%team}}', 'season_upgrades_season', $this->integer()->notNull()->defaultValue(0)->after('season_upgrades'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'season_upgrades_season');
        $this->dropColumn('{{%team}}', 'season_upgrades');
    }
}
