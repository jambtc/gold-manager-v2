<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260811_090000_add_player_talent_progress_xp extends Migration
{
    public function safeUp(): void
    {
        $schema = $this->db->schema->getTableSchema('{{%player_talent}}', true);
        if ($schema === null || isset($schema->columns['progress_xp'])) {
            return;
        }

        $this->addColumn(
            '{{%player_talent}}',
            'progress_xp',
            $this->decimal(8, 4)->notNull()->defaultValue(0)->after('progress_weeks')
        );
        $this->execute(
            'UPDATE {{%player_talent}} '
            . 'SET [[progress_xp]] = LEAST(GREATEST([[progress_weeks]] / 100.0, 0), 0.99)'
        );
    }

    public function safeDown(): void
    {
        $schema = $this->db->schema->getTableSchema('{{%player_talent}}', true);
        if ($schema === null || !isset($schema->columns['progress_xp'])) {
            return;
        }

        $this->dropColumn('{{%player_talent}}', 'progress_xp');
    }
}
