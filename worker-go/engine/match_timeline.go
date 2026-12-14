package engine

import (
	"database/sql"
	"errors"
	"fmt"

	"gold-manager-worker/models"
)

var errKickoffNotPending = errors.New("kickoff no longer pending")
var errMatchTickStale = errors.New("match tick checkpoint already advanced")

// Advance from the stored deadline, not from the duration of the completed tick.
// Call only for a transaction owning the complete phase/restart state change.
func (e *MatchEngine) commitTimelineTick(tx *sql.Tx, state *models.MatchState) error {
	defer tx.Rollback()
	result, err := tx.Exec("UPDATE match_state SET tick_sequence = tick_sequence + 1, next_tick_at = COALESCE(next_tick_at, UNIX_TIMESTAMP()) + 5 WHERE fixture_id = ? AND tick_sequence = ?", state.FixtureID, state.TickSequence)
	if err != nil {
		return err
	}
	changed, err := result.RowsAffected()
	if err != nil {
		return err
	}
	if changed != 1 {
		return fmt.Errorf("fixture %d: %w", state.FixtureID, errMatchTickStale)
	}
	return tx.Commit()
}

func (e *MatchEngine) persistPauseTick(state *models.MatchState) error {
	tx, err := e.DB.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()
	if _, err := tx.Exec("UPDATE match_state SET half_time_ticks = ? WHERE fixture_id = ?", state.HalfTimeTicks, state.FixtureID); err != nil {
		return err
	}
	return e.commitTimelineTick(tx, state)
}

// Publish kickoff only after phase, event and actual start time commit together.
func (e *MatchEngine) commitKickoff(fixtureID int, side, detail string) (int64, error) {
	tx, err := e.DB.Begin()
	if err != nil {
		return 0, err
	}
	defer tx.Rollback()
	result, err := tx.Exec("UPDATE match_state SET phase = 'FIRST_HALF', current_minute = 0, tick_sequence = tick_sequence + 1, next_tick_at = UNIX_TIMESTAMP() + 5 WHERE fixture_id = ? AND phase = 'NOT_STARTED'", fixtureID)
	if err != nil {
		return 0, err
	}
	changed, err := result.RowsAffected()
	if err != nil {
		return 0, err
	}
	if changed != 1 {
		return 0, errKickoffNotPending
	}
	res, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 0, 'kickoff', ?, ?)", fixtureID, side, detail)
	if err != nil {
		return 0, err
	}
	if _, err = tx.Exec("UPDATE fixture SET started_at = COALESCE(started_at, UNIX_TIMESTAMP()) WHERE id = ?", fixtureID); err != nil {
		return 0, err
	}
	if err = tx.Commit(); err != nil {
		return 0, err
	}
	return res.LastInsertId()
}
