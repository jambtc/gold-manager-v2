package engine

import (
	"fmt"

	"github.com/jmoiron/sqlx"
)

// Auxiliary events belong to an already-owned primary tick. Commit their event
// and cached clock together, without advancing tick_sequence or next_tick_at.
// Planning, randomness, cosmetic reads and publication stay in the caller.
func (e *MatchEngine) commitAuxiliaryEvent(query string, args ...interface{}) (int64, error) {
	return e.commitAuxiliaryEventWithMutation(nil, query, args...)
}

// mutate, when supplied, must use only tx and must not publish or modify caches
// or caller state. Its writes commit with the event; publishable IDs are returned
// only after commit. This does not make the surrounding primary tick atomic.
func (e *MatchEngine) commitAuxiliaryEventWithMutation(mutate func(*sqlx.Tx) error, query string, args ...interface{}) (int64, error) {
	if len(args) == 0 {
		return 0, fmt.Errorf("missing auxiliary event fixture")
	}
	fixtureID, ok := args[0].(int)
	if !ok || fixtureID <= 0 {
		return 0, fmt.Errorf("invalid auxiliary event fixture")
	}
	tx, err := e.DB.Beginx()
	if err != nil {
		return 0, err
	}
	defer tx.Rollback()
	var locked int
	if err = tx.Get(&locked, "SELECT fixture_id FROM match_state WHERE fixture_id = ? FOR UPDATE", fixtureID); err != nil {
		return 0, err
	}
	if mutate != nil {
		if err = mutate(tx); err != nil {
			return 0, err
		}
	}
	// Reuse secondary-event row checks: event insert requires one row, while
	// an unchanged clock is valid because the state row exists and is locked.
	result, err := e.execMatchEvent(secondaryEventExecutor{tx}, query, args...)
	if err != nil {
		return 0, err
	}
	id, err := result.LastInsertId()
	if err != nil {
		return 0, err
	}
	if id <= 0 {
		return 0, fmt.Errorf("invalid auxiliary event ID: %d", id)
	}
	if err = tx.Commit(); err != nil {
		return 0, err
	}
	return id, nil
}
