<?php

use yii\db\Migration;

/** No historical backfill: only future kickoffs freeze crest colors and resolver version. */
class m261008_120000_sip0280_kit_snapshot extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'kit_snapshot', $this->text()->null());
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%match_state}}', 'kit_snapshot');
    }
}
