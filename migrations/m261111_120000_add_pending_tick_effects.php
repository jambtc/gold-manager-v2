<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261111_120000_add_pending_tick_effects extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%match_state}}', 'pending_tick_effects', (string) $this->text()->null());
    }

    public function safeDown(): bool
    {
        $pending = (int) $this->db->createCommand(
            'SELECT COUNT(*) FROM {{%match_state}} WHERE pending_tick_effects IS NOT NULL'
        )->queryScalar();
        if ($pending > 0) {
            throw new RuntimeException('Cannot remove pending tick effects before they are consumed');
        }
        $this->dropColumn('{{%match_state}}', 'pending_tick_effects');
        return true;
    }
}
