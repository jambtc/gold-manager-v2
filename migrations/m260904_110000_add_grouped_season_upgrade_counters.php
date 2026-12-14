<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0254: contatori upgrade per stagione SEPARATI per gruppo (stadio / impianti tecnici /
 * area academy). Sostituiscono il singolo contatore globale `season_upgrades` (lasciato per
 * retro-compatibilità ma non più usato). `season_upgrades_season` resta il marcatore di stagione
 * condiviso: al suo cambio i tre contatori vengono azzerati.
 */
final class m260904_110000_add_grouped_season_upgrade_counters extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'stadium_upgrades', $this->integer()->notNull()->defaultValue(0)->after('season_upgrades'));
        $this->addColumn('{{%team}}', 'facility_upgrades', $this->integer()->notNull()->defaultValue(0)->after('stadium_upgrades'));
        $this->addColumn('{{%team}}', 'academy_upgrades', $this->integer()->notNull()->defaultValue(0)->after('facility_upgrades'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'academy_upgrades');
        $this->dropColumn('{{%team}}', 'facility_upgrades');
        $this->dropColumn('{{%team}}', 'stadium_upgrades');
    }
}
