<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * SIP-0186: backfill standing stats (penalties, clean sheets, best home/away)
 * from existing fixture data. Safe to re-run.
 */
class m260626_100000_backfill_standing_stats extends Migration
{
    public function safeUp(): void
    {
        $standings = $this->db->createCommand('SELECT id, competition_id, team_id FROM {{%standing}}')->queryAll();
        $updated = 0;

        foreach ($standings as $row) {
            $compId = (int) $row['competition_id'];
            $teamId = (int) $row['team_id'];

            $homeFixtures = $this->db->createCommand(
                'SELECT home_score, away_score FROM {{%fixture}} WHERE competition_id=:c AND home_team_id=:t AND status=2',
                [':c' => $compId, ':t' => $teamId]
            )->queryAll();

            $awayFixtures = $this->db->createCommand(
                'SELECT home_score, away_score FROM {{%fixture}} WHERE competition_id=:c AND away_team_id=:t AND status=2',
                [':c' => $compId, ':t' => $teamId]
            )->queryAll();

            $cleanSheets = 0;
            $bestHome = 0;
            $bestAway = 0;

            foreach ($homeFixtures as $f) {
                if ((int) $f['away_score'] === 0) {
                    $cleanSheets++;
                }
                $margin = (int) $f['home_score'] - (int) $f['away_score'];
                if ($margin > 0) {
                    $bestHome = max($bestHome, $margin);
                }
            }

            foreach ($awayFixtures as $f) {
                if ((int) $f['home_score'] === 0) {
                    $cleanSheets++;
                }
                $margin = (int) $f['away_score'] - (int) $f['home_score'];
                if ($margin > 0) {
                    $bestAway = max($bestAway, $margin);
                }
            }

            $penFor = (int) $this->db->createCommand(
                "SELECT COUNT(*) FROM {{%match_event}} me
                 JOIN {{%fixture}} f ON f.id = me.fixture_id
                 WHERE f.competition_id=:c AND me.type='goal' AND me.detail LIKE '%\"is_penalty\":true%'
                 AND ((me.team_side='home' AND f.home_team_id=:t) OR (me.team_side='away' AND f.away_team_id=:t))",
                [':c' => $compId, ':t' => $teamId]
            )->queryScalar();

            $penAgainst = (int) $this->db->createCommand(
                "SELECT COUNT(*) FROM {{%match_event}} me
                 JOIN {{%fixture}} f ON f.id = me.fixture_id
                 WHERE f.competition_id=:c AND me.type='goal' AND me.detail LIKE '%\"is_penalty\":true%'
                 AND ((me.team_side='home' AND f.away_team_id=:t) OR (me.team_side='away' AND f.home_team_id=:t))",
                [':c' => $compId, ':t' => $teamId]
            )->queryScalar();

            $this->db->createCommand()->update('{{%standing}}', [
                'clean_sheets' => $cleanSheets,
                'biggest_win_home' => $bestHome,
                'biggest_win_away' => $bestAway,
                'penalties_for' => $penFor,
                'penalties_against' => $penAgainst,
            ], ['id' => (int) $row['id']])->execute();
            $updated++;
        }

        echo "    > Backfilled {$updated} standing records.\n";
    }

    public function safeDown(): bool
    {
        echo "    > Cannot undo backfill.\n";
        return false;
    }
}
