<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Widen player.morale_low_weeks so long unhappy streaks do not overflow tinyint.
 */
class m260607_160000_alter_morale_low_weeks_to_integer extends Migration
{
    public function safeUp(): void
    {
        $this->alterColumn('{{%player}}', 'morale_low_weeks', $this->integer()->notNull()->defaultValue(0));
    }

    public function safeDown(): void
    {
        $this->alterColumn('{{%player}}', 'morale_low_weeks', $this->tinyInteger()->notNull()->defaultValue(0));
    }
}
