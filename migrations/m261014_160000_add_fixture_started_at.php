<?php

declare(strict_types=1);

use yii\db\Migration;

final class m261014_160000_add_fixture_started_at extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('{{%fixture}}', 'started_at', $this->integer()->null());
        // Recover actual kickoff only; historical scheduled times cannot be inferred reliably.
        $this->execute("UPDATE {{%fixture}} f JOIN (
            SELECT fixture_id, MIN(created_at) AS started_at FROM {{%match_event}}
            WHERE type = 'kickoff' AND created_at > 0 GROUP BY fixture_id HAVING COUNT(*) = 1
        ) e ON e.fixture_id = f.id SET f.started_at = e.started_at WHERE f.status IN (1, 2)");
    }

    public function safeDown(): void
    {
        $this->dropColumn('{{%fixture}}', 'started_at');
    }
}
