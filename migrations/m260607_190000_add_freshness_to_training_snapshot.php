<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0108: persist freshness in training snapshots so the 14-day trend can include it.
 */
class m260607_190000_add_freshness_to_training_snapshot extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%training_snapshot}}', 'freshness', $this->tinyInteger()->notNull()->defaultValue(0)->after('condition_val'));

        // Backfill with current player freshness so the chart does not start flat at zero.
        $this->execute(
            'UPDATE {{%training_snapshot}} s
             JOIN {{%player}} p ON p.id = s.player_id
             SET s.freshness = p.freshness'
        );
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%training_snapshot}}', 'freshness');
    }
}
