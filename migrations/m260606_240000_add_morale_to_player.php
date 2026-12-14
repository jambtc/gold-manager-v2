<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0131: Player Morale & Happiness.
 * Adds morale (0-100, default 70) and morale_low_weeks to player table.
 */
class m260606_240000_add_morale_to_player extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%player}}', 'morale',           $this->tinyInteger()->notNull()->defaultValue(70)->after('condition'));
        $this->addColumn('{{%player}}', 'morale_low_weeks', $this->tinyInteger()->notNull()->defaultValue(0)->after('morale'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%player}}', 'morale_low_weeks');
        $this->dropColumn('{{%player}}', 'morale');
    }
}
