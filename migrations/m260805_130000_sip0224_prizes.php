<?php

use yii\db\Migration;

/**
 * SIP-0224 — Configurable league prizes + achievement rewards.
 *
 * - game_setting: generic admin-editable key/value store (first of its kind), seeded with
 *   the default prize amounts. Reused by future admin configs.
 * - league_prize_payout: idempotency ledger so a season rollover pays each team's position
 *   prize exactly once (unique on competition+season+team).
 */
class m260805_130000_sip0224_prizes extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%game_setting}}', [
            'setting_key' => $this->string(64)->notNull(),
            'int_value'   => $this->bigInteger()->notNull()->defaultValue(0),
            'updated_by'  => $this->integer()->null(),
            'updated_at'  => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->addPrimaryKey('pk_game_setting', '{{%game_setting}}', 'setting_key');

        $this->createTable('{{%league_prize_payout}}', [
            'id'             => $this->primaryKey(),
            'competition_id' => $this->integer()->notNull(),
            'season'         => $this->integer()->notNull(),
            'team_id'        => $this->integer()->notNull(),
            'position'       => $this->integer()->notNull(),
            'amount'         => $this->bigInteger()->notNull(),
            'paid_at'        => $this->integer()->notNull(),
        ]);
        $this->createIndex('uq_prize_payout', '{{%league_prize_payout}}', ['competition_id', 'season', 'team_id'], true);
        $this->createIndex('idx_prize_payout_team', '{{%league_prize_payout}}', 'team_id');

        // Default prize amounts (all admin-editable afterwards).
        $now = time();
        $defaults = [
            'prize.season.tier1.pos1' => 5000000,
            'prize.season.tier1.pos2' => 2000000,
            'prize.season.tier1.pos3' => 1000000,
            'prize.season.tier2.pos1' => 2000000,
            'prize.season.tier2.pos2' => 800000,
            'prize.season.tier2.pos3' => 400000,
            'prize.season.tier3.pos1' => 800000,
            'prize.season.tier3.pos2' => 300000,
            'prize.season.tier3.pos3' => 150000,
            'prize.achievement.reward' => 25000,
        ];
        $rows = [];
        foreach ($defaults as $k => $v) {
            $rows[] = [$k, $v, null, $now];
        }
        $this->batchInsert('{{%game_setting}}', ['setting_key', 'int_value', 'updated_by', 'updated_at'], $rows);
    }

    public function safeDown()
    {
        $this->dropTable('{{%league_prize_payout}}');
        $this->dropTable('{{%game_setting}}');
    }
}
