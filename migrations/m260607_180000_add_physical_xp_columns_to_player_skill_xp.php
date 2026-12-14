<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0107: persistent accumulators for deterministic physical training.
 */
class m260607_180000_add_physical_xp_columns_to_player_skill_xp extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%player_skill_xp}}', 'xp_form', $this->decimal(7, 4)->notNull()->defaultValue(0)->after('xp_cp'));
        $this->addColumn('{{%player_skill_xp}}', 'xp_cond', $this->decimal(7, 4)->notNull()->defaultValue(0)->after('xp_form'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%player_skill_xp}}', 'xp_cond');
        $this->dropColumn('{{%player_skill_xp}}', 'xp_form');
    }
}
