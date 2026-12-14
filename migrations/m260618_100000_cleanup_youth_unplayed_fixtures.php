<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Full youth league reset + orchestrator schedule for youth fixtures.
 * After running, visit /academy/matches to trigger YouthLeagueService::syncFixtures()
 * which recreates the calendar mirroring the senior schedule (1h before each match).
 * The orchestrator will auto-play them via game.run_youth_fixtures every 5 min.
 */
class m260618_100000_cleanup_youth_unplayed_fixtures extends Migration
{
    public function safeUp(): void
    {
        // ── 1) Reset youth data ──────────────────────────────────────────────
        $youthCompIds = $this->db->createCommand(
            'SELECT id FROM {{%competition}} WHERE type = :type',
            [':type' => 'youth']
        )->queryColumn();

        if (!empty($youthCompIds)) {
            $placeholders = implode(',', array_map('intval', $youthCompIds));

            $youthFixtureIds = $this->db->createCommand(
                "SELECT id FROM {{%fixture}} WHERE competition_id IN ({$placeholders})"
            )->queryColumn();

            if (!empty($youthFixtureIds)) {
                $fPlaceholders = implode(',', array_map('intval', $youthFixtureIds));

                $events = $this->db->createCommand(
                    "DELETE FROM {{%match_event}} WHERE fixture_id IN ({$fPlaceholders})"
                )->execute();
                echo "    > Deleted {$events} youth match event(s).\n";

                $stats = $this->db->createCommand(
                    "DELETE FROM {{%player_stat}} WHERE fixture_id IN ({$fPlaceholders})"
                )->execute();
                echo "    > Deleted {$stats} youth player stat(s).\n";

                try {
                    $ms = $this->db->createCommand(
                        "DELETE FROM {{%match_state}} WHERE fixture_id IN ({$fPlaceholders})"
                    )->execute();
                    echo "    > Deleted {$ms} youth match state(s).\n";
                } catch (\Throwable $e) {
                    echo "    > match_state cleanup skipped: {$e->getMessage()}\n";
                }
            }

            $fixtures = $this->db->createCommand(
                "DELETE FROM {{%fixture}} WHERE competition_id IN ({$placeholders})"
            )->execute();
            echo "    > Deleted {$fixtures} youth fixture(s).\n";

            $standings = $this->db->createCommand(
                "DELETE FROM {{%standing}} WHERE competition_id IN ({$placeholders})"
            )->execute();
            echo "    > Deleted {$standings} youth standing(s).\n";
        } else {
            echo "    > No youth competitions found.\n";
        }

        // ── 2) Register orchestrator schedule for youth fixtures ─────────────
        $exists = $this->db->createCommand(
            'SELECT COUNT(*) FROM {{%orchestrator_schedule}} WHERE job_name = :j',
            [':j' => 'game.run_youth_fixtures']
        )->queryScalar();

        if ((int) $exists === 0) {
            $now = time();
            $this->db->createCommand()->insert('{{%orchestrator_schedule}}', [
                'job_name' => 'game.run_youth_fixtures',
                'interval_seconds' => 300,
                'next_run_at' => $now,
                'last_run_at' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            echo "    > Registered orchestrator schedule: game.run_youth_fixtures (every 5 min).\n";
        } else {
            echo "    > Orchestrator schedule game.run_youth_fixtures already exists.\n";
        }

        echo "    > Done. Visit /academy/matches to regenerate calendar.\n";
    }

    public function safeDown(): bool
    {
        $this->db->createCommand()->delete('{{%orchestrator_schedule}}', [
            'job_name' => 'game.run_youth_fixtures',
        ])->execute();
        echo "    > Removed orchestrator schedule. Cannot restore deleted fixture data.\n";
        return false;
    }
}
