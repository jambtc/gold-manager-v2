<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261110_120000_add_match_tick_timeline extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'tick_sequence', (string) $this->bigInteger()->unsigned()->notNull()->defaultValue(0));
        $this->addColumn('{{%match_state}}', 'next_tick_at', (string) $this->bigInteger()->null());
        $this->createIndex('idx_match_state_next_tick', '{{%match_state}}', ['next_tick_at', 'fixture_id']);
    }

    public function safeDown(): void
    {
        $this->dropIndex('idx_match_state_next_tick', '{{%match_state}}');
        $this->dropColumn('{{%match_state}}', 'next_tick_at');
        $this->dropColumn('{{%match_state}}', 'tick_sequence');
    }
}
