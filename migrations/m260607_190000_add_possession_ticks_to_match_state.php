<?php

declare(strict_types=1);

use yii\db\Migration;

class m260607_190000_add_possession_ticks_to_match_state extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'home_possession_ticks', $this->integer()->notNull()->defaultValue(0)->after('away_ejected'));
        $this->addColumn('{{%match_state}}', 'away_possession_ticks', $this->integer()->notNull()->defaultValue(0)->after('home_possession_ticks'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%match_state}}', 'home_possession_ticks');
        $this->dropColumn('{{%match_state}}', 'away_possession_ticks');
    }
}
