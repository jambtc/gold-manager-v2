<?php

declare(strict_types=1);

use yii\db\Migration;

/** SIP-0248: team-level man/zone marking training. */
final class m260825_120000_add_marking_training_levels extends Migration
{
    private const COLUMNS = ['marcatura_uomo', 'marcatura_zona'];

    public function safeUp(): void
    {
        foreach (self::COLUMNS as $column) {
            $this->addColumn(
                '{{%training_tactic}}',
                $column,
                $this->smallInteger()->notNull()->defaultValue(100)->after('attacco_centrale')
            );
            $this->addColumn(
                '{{%training_tactic_plan}}',
                $column,
                $this->smallInteger()->notNull()->defaultValue(0)->after('attacco_centrale')
            );
            $this->addColumn(
                '{{%training_tactic_snapshot}}',
                $column,
                $this->smallInteger()->notNull()->defaultValue(100)
            );
        }
    }

    public function safeDown(): void
    {
        foreach (array_reverse(self::COLUMNS) as $column) {
            $this->dropColumn('{{%training_tactic_snapshot}}', $column);
            $this->dropColumn('{{%training_tactic_plan}}', $column);
            $this->dropColumn('{{%training_tactic}}', $column);
        }
    }
}
