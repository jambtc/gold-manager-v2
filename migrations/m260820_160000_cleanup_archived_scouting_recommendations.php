<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260820_160000_cleanup_archived_scouting_recommendations extends Migration
{
    public function safeUp(): void
    {
        if ($this->db->getTableSchema('{{%scouting_recommendation}}', true) === null) {
            return;
        }

        $this->delete('{{%scouting_recommendation}}', [
            'status' => ['archived', 'dismissed', 'expired', 'scouted'],
        ]);
    }

    public function safeDown(): void
    {
        // Deleted recommendations are intentionally not recreated.
    }
}
