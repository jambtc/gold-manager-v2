<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0107: XP accumulator for deterministic skill training.
 * One row per player; fractional progress persists between daily ticks.
 */
class m260606_200000_create_player_skill_xp_table extends Migration
{
    public function safeUp(): void
    {
        $this->createTable('{{%player_skill_xp}}', [
            'player_id' => $this->integer()->notNull(),
            'xp_po'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_df'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_cn'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_pa'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_rg'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_cr'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_tc'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_tr'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'xp_cp'     => $this->decimal(7, 4)->notNull()->defaultValue(0),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->addPrimaryKey('pk_player_skill_xp', '{{%player_skill_xp}}', 'player_id');
        $this->addForeignKey(
            'fk_player_skill_xp_player',
            '{{%player_skill_xp}}',
            'player_id',
            '{{%player}}',
            'id',
            'CASCADE'
        );
    }

    public function safeDown(): void
    {
        $this->dropForeignKey('fk_player_skill_xp_player', '{{%player_skill_xp}}');
        $this->dropTable('{{%player_skill_xp}}');
    }
}
