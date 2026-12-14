<?php

declare(strict_types=1);

use yii\db\Migration;

class m260607_210000_add_freshness_spent_to_match_state extends Migration
{
    public function safeUp(): void
    {
        // Accumulated freshness cost in hundredths of a point (e.g. 2800 = 28.00 pts).
        // Updated per tick so the live bar reflects real-time drain.
        $this->addColumn('{{%match_state}}', 'home_freshness_spent', $this->integer()->notNull()->defaultValue(0)->after('away_possession_ticks'));
        $this->addColumn('{{%match_state}}', 'away_freshness_spent', $this->integer()->notNull()->defaultValue(0)->after('home_freshness_spent'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%match_state}}', 'home_freshness_spent');
        $this->dropColumn('{{%match_state}}', 'away_freshness_spent');
    }
}
