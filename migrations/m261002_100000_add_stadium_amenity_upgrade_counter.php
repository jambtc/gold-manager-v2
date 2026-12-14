<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0279: quarto contatore upgrade per stagione, separato da stadio/impianti tecnici/academy
 * (`migrations/m260904_110000_add_grouped_season_upgrade_counters.php`) — gli ampliamenti stadio
 * acquistabili (parcheggio, museo, centro commerciale, ingressi, copertura, campo riscaldato,
 * monitor) hanno un proprio tetto stagionale, non condiviso con "Impianti tecnici".
 */
final class m261002_100000_add_stadium_amenity_upgrade_counter extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%team}}', 'stadium_amenity_upgrades', $this->integer()->notNull()->defaultValue(0)->after('academy_upgrades'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%team}}', 'stadium_amenity_upgrades');
    }
}
