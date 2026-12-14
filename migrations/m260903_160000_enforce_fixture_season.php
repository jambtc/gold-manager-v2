<?php

declare(strict_types=1);

use yii\db\Migration;

/** SIP-0250: every fixture must belong to an explicit competition season. */
final class m260903_160000_enforce_fixture_season extends Migration
{
    public function safeUp(): void
    {
        $this->execute(
            'UPDATE {{%fixture}} f
             INNER JOIN {{%competition}} c ON c.id = f.competition_id
             SET f.season = c.season
             WHERE f.season IS NULL'
        );
        $this->alterColumn('{{%fixture}}', 'season', $this->smallInteger()->notNull());
    }

    public function safeDown(): void
    {
        $this->alterColumn('{{%fixture}}', 'season', $this->smallInteger()->null());
    }
}
