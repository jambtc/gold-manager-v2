<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260820_150000_backfill_scouting_recommendation_expiry extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%scouting_recommendation}}', true) === null) {
            return;
        }

        $configured = getenv('GM_LISTING_DAYS');
        $days = min(3, max(1, (int) ($configured !== false && $configured !== '' ? $configured : 3)));
        $this->update(
            '{{%scouting_recommendation}}',
            ['expires_at' => time() + ($days * 86400)],
            ['and', ['status' => 'active'], ['expires_at' => null]]
        );
    }

    public function safeDown(): void
    {
        // Existing deadlines cannot be distinguished safely from backfilled ones.
    }
}
