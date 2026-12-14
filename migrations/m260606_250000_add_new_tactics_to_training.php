<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0134: add ampiezza_fasce, attacco_centrale
 * to training_tactic, training_tactic_plan and training_tactic_snapshot.
 */
class m260606_250000_add_new_tactics_to_training extends Migration
{
    private const NEW_COLS = ['ampiezza_fasce', 'attacco_centrale'];

    public function safeUp(): void
    {
        foreach (self::NEW_COLS as $col) {
            $this->addColumn('{{%training_tactic}}', $col,
                $this->smallInteger()->notNull()->defaultValue(0)->after('fuorigioco'));
            $this->addColumn('{{%training_tactic_plan}}', $col,
                $this->smallInteger()->notNull()->defaultValue(0)->after('fuorigioco'));
        }

        foreach (self::NEW_COLS as $col) {
            try {
                $this->addColumn('{{%training_tactic_snapshot}}', $col,
                    $this->smallInteger()->notNull()->defaultValue(0));
            } catch (\Throwable) {
                // snapshot table may not exist yet
            }
        }
    }

    public function safeDown(): void
    {
        foreach (self::NEW_COLS as $col) {
            foreach (['{{%training_tactic}}', '{{%training_tactic_plan}}', '{{%training_tactic_snapshot}}'] as $table) {
                try {
                    $this->dropColumn($table, $col);
                } catch (\Throwable) {
                    // column may not exist (partial apply or missing table)
                }
            }
        }
    }
}
