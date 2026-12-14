<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Removes duplicate youth fixtures created by a syncFixtures bug:
 * senior match_date with non-zero seconds caused the day-level dedup to miss
 * the existing youth fixture (created with a rounded timestamp), generating
 * a second one that was then played a second time.
 *
 * Steps:
 *  1. Find all duplicate pairs (same youth competition + same teams + same calendar day).
 *  2. For each pair pick the fixture to DELETE:
 *     - if one has 0-0 score and the other has non-zero → delete the 0-0 one (stuck-recovery artefact)
 *     - otherwise delete the newer one (higher id)
 *  3. Delete match_event, match_state, player_stat rows for the deleted fixture.
 *  4. Delete the fixture row itself.
 *  5. Fully recalculate youth standings from the surviving finished fixtures.
 */
class m260701_200000_fix_youth_duplicate_fixtures extends Migration
{
    public function safeUp(): void
    {
        $db = $this->db;

        // ── 1. Collect youth competition IDs ─────────────────────────────────
        $youthCompIds = $db->createCommand(
            "SELECT id FROM {{%competition}} WHERE type = 'youth'"
        )->queryColumn();

        if (empty($youthCompIds)) {
            echo "    > No youth competitions found. Nothing to do.\n";
            return;
        }

        $inList = implode(',', array_map('intval', $youthCompIds));

        // ── 2. Find duplicate pairs (same comp + teams + calendar day) ────────
        // Self-join: f1 is the OLDER fixture (lower id), f2 is the NEWER one.
        $duplicates = $db->createCommand("
            SELECT f1.id        AS id_old,
                   f2.id        AS id_new,
                   f1.home_score AS hs_old, f1.away_score AS as_old,
                   f2.home_score AS hs_new, f2.away_score AS as_new
            FROM {{%fixture}} f1
            JOIN {{%fixture}} f2
                ON  f2.competition_id = f1.competition_id
                AND f2.home_team_id   = f1.home_team_id
                AND f2.away_team_id   = f1.away_team_id
                AND f2.id > f1.id
                AND DATE(FROM_UNIXTIME(f2.match_date)) = DATE(FROM_UNIXTIME(f1.match_date))
            WHERE f1.competition_id IN ({$inList})
        ")->queryAll();

        if (empty($duplicates)) {
            echo "    > No duplicate youth fixtures found.\n";
        } else {
            echo "    > Found " . count($duplicates) . " duplicate pair(s).\n";
        }

        $deletedFixtures = 0;
        $deletedEvents   = 0;
        $deletedStates   = 0;
        $deletedStats    = 0;

        foreach ($duplicates as $pair) {
            $idOld = (int) $pair['id_old'];
            $idNew = (int) $pair['id_new'];
            $hsOld = (int) $pair['hs_old'];
            $asOld = (int) $pair['as_old'];
            $hsNew = (int) $pair['hs_new'];
            $asNew = (int) $pair['as_new'];

            $oldIsZero = ($hsOld === 0 && $asOld === 0);
            $newIsZero = ($hsNew === 0 && $asNew === 0);

            // Choose which id to delete.
            // Prefer to keep the one with a non-zero score (real game).
            // If both zero or both non-zero → delete the newer one.
            if ($oldIsZero && !$newIsZero) {
                $toDelete = $idOld;
            } else {
                $toDelete = $idNew;
            }

            // Delete child records first.
            $deletedEvents += (int) $db->createCommand(
                'DELETE FROM {{%match_event}} WHERE fixture_id = :id', [':id' => $toDelete]
            )->execute();

            $deletedStates += (int) $db->createCommand(
                'DELETE FROM {{%match_state}} WHERE fixture_id = :id', [':id' => $toDelete]
            )->execute();

            $deletedStats += (int) $db->createCommand(
                'DELETE FROM {{%player_stat}} WHERE fixture_id = :id', [':id' => $toDelete]
            )->execute();

            // Delete the fixture itself.
            $db->createCommand(
                'DELETE FROM {{%fixture}} WHERE id = :id', [':id' => $toDelete]
            )->execute();

            $deletedFixtures++;
            echo "    > Deleted fixture #{$toDelete} (kept " . ($toDelete === $idOld ? $idNew : $idOld) . ").\n";
        }

        echo "    > Deleted: {$deletedFixtures} fixtures, {$deletedEvents} events, "
           . "{$deletedStates} states, {$deletedStats} player_stats.\n";

        // ── 3. Recalculate youth standings from scratch ───────────────────────
        echo "    > Recalculating youth standings...\n";

        // Reset all youth standing rows to zero.
        $db->createCommand("
            UPDATE {{%standing}} s
            JOIN {{%competition}} c ON c.id = s.competition_id
            SET s.played = 0, s.won = 0, s.drawn = 0, s.lost = 0,
                s.goals_for = 0, s.goals_against = 0, s.points = 0,
                s.clean_sheets = 0, s.penalties_for = 0, s.penalties_against = 0,
                s.biggest_win_home = 0, s.biggest_win_away = 0,
                s.updated_at = UNIX_TIMESTAMP()
            WHERE c.type = 'youth'
        ")->execute();

        // Reload finished fixtures for all youth competitions.
        $finished = $db->createCommand("
            SELECT f.id, f.competition_id, f.home_team_id, f.away_team_id,
                   f.home_score, f.away_score
            FROM {{%fixture}} f
            WHERE f.competition_id IN ({$inList})
              AND f.status = 2
        ")->queryAll();

        $standingCache = []; // [compId][teamId] => standing row id
        $updatedStandings = 0;

        foreach ($finished as $f) {
            $compId = (int) $f['competition_id'];
            $homeId = (int) $f['home_team_id'];
            $awayId = (int) $f['away_team_id'];
            $hs     = (int) $f['home_score'];
            $as     = (int) $f['away_score'];

            foreach ([
                ['team' => $homeId, 'gf' => $hs, 'ga' => $as, 'side' => 'home'],
                ['team' => $awayId, 'gf' => $as, 'ga' => $hs, 'side' => 'away'],
            ] as $side) {
                $teamId = $side['team'];
                $gf     = $side['gf'];
                $ga     = $side['ga'];
                $isHome = $side['side'] === 'home';

                // Find standing row.
                if (!isset($standingCache[$compId][$teamId])) {
                    $row = $db->createCommand(
                        'SELECT id FROM {{%standing}} WHERE competition_id=:c AND team_id=:t',
                        [':c' => $compId, ':t' => $teamId]
                    )->queryOne();
                    $standingCache[$compId][$teamId] = $row ? (int) $row['id'] : null;
                }
                $standingId = $standingCache[$compId][$teamId];
                if (!$standingId) {
                    continue;
                }

                if ($gf > $ga) {
                    $won = 1; $drawn = 0; $lost = 0; $pts = 3;
                } elseif ($gf === $ga) {
                    $won = 0; $drawn = 1; $lost = 0; $pts = 1;
                } else {
                    $won = 0; $drawn = 0; $lost = 1; $pts = 0;
                }

                $cleanSheet = ($ga === 0) ? 1 : 0;
                $margin = $gf - $ga;

                // Biggest win col depends on side.
                if ($isHome && $margin > 0) {
                    $db->createCommand("
                        UPDATE {{%standing}}
                        SET played      = played + 1,
                            won         = won + :won,
                            drawn       = drawn + :drawn,
                            lost        = lost + :lost,
                            goals_for   = goals_for + :gf,
                            goals_against = goals_against + :ga,
                            points      = points + :pts,
                            clean_sheets = clean_sheets + :cs,
                            biggest_win_home = GREATEST(biggest_win_home, :margin),
                            updated_at  = UNIX_TIMESTAMP()
                        WHERE id = :sid
                    ", [':won'=>$won,':drawn'=>$drawn,':lost'=>$lost,
                        ':gf'=>$gf,':ga'=>$ga,':pts'=>$pts,
                        ':cs'=>$cleanSheet,':margin'=>$margin,':sid'=>$standingId]
                    )->execute();
                } elseif (!$isHome && $margin > 0) {
                    $db->createCommand("
                        UPDATE {{%standing}}
                        SET played      = played + 1,
                            won         = won + :won,
                            drawn       = drawn + :drawn,
                            lost        = lost + :lost,
                            goals_for   = goals_for + :gf,
                            goals_against = goals_against + :ga,
                            points      = points + :pts,
                            clean_sheets = clean_sheets + :cs,
                            biggest_win_away = GREATEST(biggest_win_away, :margin),
                            updated_at  = UNIX_TIMESTAMP()
                        WHERE id = :sid
                    ", [':won'=>$won,':drawn'=>$drawn,':lost'=>$lost,
                        ':gf'=>$gf,':ga'=>$ga,':pts'=>$pts,
                        ':cs'=>$cleanSheet,':margin'=>$margin,':sid'=>$standingId]
                    )->execute();
                } else {
                    $db->createCommand("
                        UPDATE {{%standing}}
                        SET played      = played + 1,
                            won         = won + :won,
                            drawn       = drawn + :drawn,
                            lost        = lost + :lost,
                            goals_for   = goals_for + :gf,
                            goals_against = goals_against + :ga,
                            points      = points + :pts,
                            clean_sheets = clean_sheets + :cs,
                            updated_at  = UNIX_TIMESTAMP()
                        WHERE id = :sid
                    ", [':won'=>$won,':drawn'=>$drawn,':lost'=>$lost,
                        ':gf'=>$gf,':ga'=>$ga,':pts'=>$pts,
                        ':cs'=>$cleanSheet,':sid'=>$standingId]
                    )->execute();
                }
                $updatedStandings++;
            }
        }

        // Recalculate penalties_for / penalties_against from match_event detail.
        $penRows = $db->createCommand("
            SELECT f.competition_id, f.home_team_id, f.away_team_id, me.team_side
            FROM {{%match_event}} me
            JOIN {{%fixture}} f ON f.id = me.fixture_id
            WHERE f.competition_id IN ({$inList})
              AND f.status = 2
              AND me.type = 'goal'
              AND me.detail LIKE '%\"is_penalty\":true%'
        ")->queryAll();

        foreach ($penRows as $pen) {
            $compId  = (int) $pen['competition_id'];
            $side    = (string) $pen['team_side'];
            $scorerId = $side === 'home' ? (int) $pen['home_team_id'] : (int) $pen['away_team_id'];
            $concederId = $side === 'home' ? (int) $pen['away_team_id'] : (int) $pen['home_team_id'];

            foreach ([[$scorerId, 'penalties_for'], [$concederId, 'penalties_against']] as [$tid, $col]) {
                if (!isset($standingCache[$compId][$tid])) {
                    $row = $db->createCommand(
                        'SELECT id FROM {{%standing}} WHERE competition_id=:c AND team_id=:t',
                        [':c' => $compId, ':t' => $tid]
                    )->queryOne();
                    $standingCache[$compId][$tid] = $row ? (int) $row['id'] : null;
                }
                $sid = $standingCache[$compId][$tid];
                if ($sid) {
                    $db->createCommand(
                        "UPDATE {{%standing}} SET {$col} = {$col} + 1 WHERE id = :sid",
                        [':sid' => $sid]
                    )->execute();
                }
            }
        }

        echo "    > Updated {$updatedStandings} standing team-fixture entries.\n";
        echo "    > Done.\n";
    }

    public function safeDown(): bool
    {
        echo "    > Cannot undo: deleted fixtures and score data are not reversible.\n";
        return false;
    }
}
