package main

import (
	"fmt"
	"log"
	"strconv"
	"sync/atomic"
	"time"

	"gold-manager-worker/engine"
)

// SIP-0319: Primavera (youth) fixtures are played by the Go engine in instant mode.
// The orchestrator job game.run_youth_fixtures starts startYouthFixturesJob; the
// "youth-instant <fixture_id>" command plays a single fixture, for local checks.

const (
	// youthStuckAfterSeconds: an instant match takes seconds, so a youth fixture
	// still playing after this long was interrupted (worker restart, crash).
	youthStuckAfterSeconds = 600
	// youthFixturesPerRun caps one run; the rest is played by the next run.
	youthFixturesPerRun = 40
)

// youthJobRunning keeps a single youth run at a time inside the worker.
var youthJobRunning atomic.Bool

type youthRunResult struct {
	Reconciled int64
	Recovered  int64
	Played     int
	Skipped    int
	Failed     int
}

// startYouthFixturesJob runs the youth fixtures in the background, so the
// orchestrator loop (events, other schedules) is not held for the whole batch,
// as the PHP queue job did before.
func startYouthFixturesJob() (map[string]any, error) {
	if !youthJobRunning.CompareAndSwap(false, true) {
		return map[string]any{"skipped": "youth fixtures run already in progress"}, nil
	}
	go func() {
		defer youthJobRunning.Store(false)
		defer func() {
			if rec := recover(); rec != nil {
				log.Printf("[youth] run panic: %v", rec)
			}
		}()
		res := runYouthFixturesOnce(time.Now().Unix())
		log.Printf("[youth] run done reconciled=%d recovered=%d played=%d skipped=%d failed=%d",
			res.Reconciled, res.Recovered, res.Played, res.Skipped, res.Failed)
	}()
	return map[string]any{"started": true}, nil
}

// runYouthFixturesOnce mirrors the old PHP command game/run-youth-fixtures, except
// that an unfinished match is played again by Go instead of being forced to a result.
func runYouthFixturesOnce(now int64) youthRunResult {
	var res youthRunResult
	var err error
	if res.Reconciled, err = reconcileOldSeasonYouthFixtures(now); err != nil {
		log.Printf("[youth] old-season reconciliation error: %v", err)
	}
	if res.Recovered, err = recoverStuckYouthFixtures(now); err != nil {
		log.Printf("[youth] stuck recovery error: %v", err)
	}
	ids, err := pendingYouthFixtureIDs(now)
	if err != nil {
		log.Printf("[youth] pending select error: %v", err)
		return res
	}
	for _, id := range ids {
		played, playErr := runYouthFixtureInstant(id)
		switch {
		case playErr != nil:
			res.Failed++
			log.Printf("[youth] fixture %d failed, scheduled again: %v", id, playErr)
			if played {
				if resetErr := resetYouthFixture(id); resetErr != nil {
					log.Printf("[youth] fixture %d reset error: %v", id, resetErr)
				}
			}
		case played:
			res.Played++
		default:
			res.Skipped++
		}
	}
	return res
}

// reconcileOldSeasonYouthFixtures closes previous-season youth fixtures whose match
// state is terminal but which were left playing (season rollover). Metadata only:
// old-season results must not touch current standings (FixtureRecoveryService).
func reconcileOldSeasonYouthFixtures(now int64) (int64, error) {
	r, err := db.Exec(`
		UPDATE fixture f
		JOIN competition c ON c.id = f.competition_id
		JOIN match_state ms ON ms.fixture_id = f.id
		SET f.status = 2, f.home_score = ms.home_score, f.away_score = ms.away_score, f.updated_at = ?
		WHERE f.status = 1 AND c.type = 'youth' AND f.season < c.season AND ms.phase = 'finished'`, now)
	if err != nil {
		return 0, err
	}
	return r.RowsAffected()
}

// recoverStuckYouthFixtures schedules again the current-season youth fixtures left
// playing by an interrupted run; the claim wipes their partial state before replay.
func recoverStuckYouthFixtures(now int64) (int64, error) {
	r, err := db.Exec(`
		UPDATE fixture f
		JOIN competition c ON c.id = f.competition_id
		SET f.status = 0
		WHERE f.status = 1 AND c.type = 'youth' AND f.season = c.season
		AND COALESCE(f.started_at, f.match_date) <= ?`, now-youthStuckAfterSeconds)
	if err != nil {
		return 0, err
	}
	return r.RowsAffected()
}

// pendingYouthFixtureIDs lists the due current-season youth fixtures, oldest first.
func pendingYouthFixtureIDs(now int64) ([]int, error) {
	ids := []int{}
	err := db.Select(&ids, `
		SELECT f.id FROM fixture f
		JOIN competition c ON c.id = f.competition_id
		WHERE f.status = 0 AND f.match_date <= ? AND c.type = 'youth' AND f.season = c.season
		ORDER BY f.match_date, f.id
		LIMIT ?`, now, youthFixturesPerRun)
	return ids, err
}

// resetYouthFixture puts a claimed fixture that did not finish back to scheduled, so
// the next run plays it again from the start. A finished fixture is never touched.
func resetYouthFixture(fixtureID int) error {
	_, err := db.Exec("UPDATE fixture SET status = 0 WHERE id = ? AND status = 1", fixtureID)
	return err
}

// claimYouthFixture moves a scheduled youth fixture to playing with a clean state,
// the same reset the live admission does for official fixtures.
func claimYouthFixture(fixtureID int) (bool, error) {
	tx, err := db.Beginx()
	if err != nil {
		return false, err
	}
	defer tx.Rollback()

	var status int
	var competitionType string
	if err := tx.QueryRow(`
		SELECT f.status, c.type FROM fixture f JOIN competition c ON c.id = f.competition_id
		WHERE f.id = ? FOR UPDATE`, fixtureID).Scan(&status, &competitionType); err != nil {
		return false, err
	}
	if competitionType != "youth" {
		return false, fmt.Errorf("fixture %d is %s, not youth", fixtureID, competitionType)
	}
	if status != 0 {
		return false, nil
	}
	if _, err := tx.Exec("DELETE FROM match_event WHERE fixture_id = ?", fixtureID); err != nil {
		return false, err
	}
	if _, err := tx.Exec("DELETE FROM match_state WHERE fixture_id = ?", fixtureID); err != nil {
		return false, err
	}
	// Player stats are written only in the full-time transaction; clearing them keeps
	// a replay safe even if an older run left rows behind.
	if _, err := tx.Exec("DELETE FROM player_stat WHERE fixture_id = ?", fixtureID); err != nil {
		return false, err
	}
	if _, err := tx.Exec("UPDATE fixture SET weather = ? WHERE id = ? AND weather IS NULL", engine.NeutralWeatherCode, fixtureID); err != nil {
		return false, err
	}
	// started_at marks the claim time: the stuck recovery measures from it.
	if _, err := tx.Exec("UPDATE fixture SET status = 1, home_score = 0, away_score = 0, started_at = UNIX_TIMESTAMP() WHERE id = ? AND status = 0", fixtureID); err != nil {
		return false, err
	}
	return true, tx.Commit()
}

// runYouthFixtureInstant claims a youth fixture, makes sure both youth line-ups can
// field eleven players and plays the match to full time. claimed is false when the
// fixture was no longer scheduled (nothing was played or changed).
func runYouthFixtureInstant(fixtureID int) (claimed bool, err error) {
	claimed, err = claimYouthFixture(fixtureID)
	if err != nil || !claimed {
		return false, err
	}
	var teams struct {
		Home int `db:"home_team_id"`
		Away int `db:"away_team_id"`
	}
	if err := db.Get(&teams, "SELECT home_team_id, away_team_id FROM fixture WHERE id = ?", fixtureID); err != nil {
		return true, err
	}
	// Youth line-ups are completed for human clubs too, as the PHP engine did
	// (YouthLeagueService::ensureForTeam); a valid eleven is left untouched.
	for _, teamID := range []int{teams.Home, teams.Away} {
		if err := ensureCPUActiveFormation(fixtureID, teamID); err != nil {
			return true, fmt.Errorf("youth formation for team %d: %w", teamID, err)
		}
	}
	return true, matchEngine.RunInstant(fixtureID)
}

// runYouthInstantCommand handles "youth-instant <fixture_id>".
func runYouthInstantCommand(args []string) int {
	if len(args) != 1 {
		log.Println("usage: youth-instant <fixture_id>")
		return 2
	}
	fixtureID, err := strconv.Atoi(args[0])
	if err != nil || fixtureID <= 0 {
		log.Println("youth-instant: fixture_id must be a positive integer")
		return 2
	}
	claimed, err := runYouthFixtureInstant(fixtureID)
	if err != nil {
		log.Printf("youth-instant: fixture %d failed: %v", fixtureID, err)
		if claimed {
			if resetErr := resetYouthFixture(fixtureID); resetErr != nil {
				log.Printf("youth-instant: fixture %d reset error: %v", fixtureID, resetErr)
			}
		}
		return 1
	}
	if !claimed {
		log.Printf("youth-instant: fixture %d is not scheduled", fixtureID)
		return 1
	}
	var result struct {
		Home int `db:"home_score"`
		Away int `db:"away_score"`
	}
	_ = db.Get(&result, "SELECT home_score, away_score FROM fixture WHERE id = ?", fixtureID)
	log.Printf("youth-instant: fixture %d finished %d-%d", fixtureID, result.Home, result.Away)
	return 0
}
