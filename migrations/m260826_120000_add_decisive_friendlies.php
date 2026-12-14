<?php

declare(strict_types=1);

use yii\db\Migration;

/** Adds the optional extra-time and shootout mode to friendly challenges. */
final class m260826_120000_add_decisive_friendlies extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn(
            '{{%friendly_challenge}}',
            'play_to_penalties',
            $this->tinyInteger(1)->notNull()->defaultValue(0)->after('proposed_at')
        );
        $this->addColumn(
            '{{%fixture}}',
            'play_to_penalties',
            $this->tinyInteger(1)->notNull()->defaultValue(0)->after('away_penalties')
        );
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%fixture}}', 'play_to_penalties');
        $this->dropColumn('{{%friendly_challenge}}', 'play_to_penalties');
    }
}
