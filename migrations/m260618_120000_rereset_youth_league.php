<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Re-reset youth league after first batch played without updating standings.
 * Visit /academy/matches after running to regenerate calendar.
 */
class m260618_120000_rereset_youth_league extends Migration
{
    public function safeUp(): void
    {
        $youthCompIds = $this->db->createCommand(
            'SELECT id FROM {{%competition}} WHERE type = :type',
            [':type' => 'youth']
        )->queryColumn();

        if (empty($youthCompIds)) {
            echo "    > No youth competitions found.\n";
            return;
        }

        $placeholders = implode(',', array_map('intval', $youthCompIds));

        $youthFixtureIds = $this->db->createCommand(
            "SELECT id FROM {{%fixture}} WHERE competition_id IN ({$placeholders})"
        )->queryColumn();

        if (!empty($youthFixtureIds)) {
            $fPlaceholders = implode(',', array_map('intval', $youthFixtureIds));

            $this->db->createCommand("DELETE FROM {{%match_event}} WHERE fixture_id IN ({$fPlaceholders})")->execute();
            $this->db->createCommand("DELETE FROM {{%player_stat}} WHERE fixture_id IN ({$fPlaceholders})")->execute();
            try {
                $this->db->createCommand("DELETE FROM {{%match_state}} WHERE fixture_id IN ({$fPlaceholders})")->execute();
            } catch (\Throwable) {}
        }

        $this->db->createCommand("DELETE FROM {{%fixture}} WHERE competition_id IN ({$placeholders})")->execute();
        $this->db->createCommand("DELETE FROM {{%standing}} WHERE competition_id IN ({$placeholders})")->execute();

        echo "    > Youth league re-reset complete. Visit /academy/matches to regenerate.\n";
    }

    public function safeDown(): bool
    {
        echo "    > Cannot undo.\n";
        return false;
    }
}
