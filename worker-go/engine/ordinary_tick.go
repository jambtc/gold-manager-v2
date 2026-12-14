package engine

import (
	"database/sql"
	"encoding/json"
	"errors"

	"gold-manager-worker/models"
)

// Persist the ordinary action before publishing score, event or notifications.
// Gameplay effects can carry a durable plan; other auxiliary effects remain separate.
func (e *MatchEngine) commitOrdinaryTick(state *models.MatchState, kind, side string, playerID *int, detail string, plans ...*tickEffectsPlan) (int64, error) {
	if state.PendingTickEffects != nil || len(plans) > 1 {
		return 0, errors.New("pending tick effects must be consumed before another action")
	}
	var encodedPlan *string
	if len(plans) == 1 && plans[0] != nil {
		if err := plans[0].validate(*state, state.TickSequence+1); err != nil {
			return 0, err
		}
		encoded, err := json.Marshal(plans[0])
		if err != nil {
			return 0, err
		}
		if len(encoded) > 65535 {
			return 0, errors.New("tick effects plan too large")
		}
		value := string(encoded)
		encodedPlan = &value
	}
	tx, err := e.DB.Begin()
	if err != nil {
		return 0, err
	}
	defer tx.Rollback()
	stateSQL := "UPDATE match_state SET current_minute = ?, home_score = ?, away_score = ?, home_possession_ticks = ?, away_possession_ticks = ?, home_freshness_spent = ?, away_freshness_spent = ?"
	args := []interface{}{state.CurrentMinute, state.HomeScore, state.AwayScore, state.HomePossessionTicks, state.AwayPossessionTicks, state.HomeFreshnessSpent, state.AwayFreshnessSpent}
	if state.ClockVersion > 0 {
		// The clock must persist even when this tick has no chronicle event.
		stateSQL += ", added_minute = ?, clock_period_end = ?"
		args = append(args, state.AddedMinute, state.ClockPeriodEnd)
	}
	where := " WHERE id = ? AND pending_tick_effects IS NULL"
	if encodedPlan != nil {
		stateSQL += ", pending_tick_effects = ?"
		args = append(args, *encodedPlan)
	}
	args = append(args, state.ID)
	changed, err := tx.Exec(stateSQL+where, args...)
	if err != nil {
		return 0, err
	}
	rows, err := changed.RowsAffected()
	if err != nil {
		return 0, err
	}
	if rows == 0 {
		if encodedPlan != nil {
			return 0, errMatchTickStale
		}
		// MariaDB reports changed rows, so a valid set-piece may be a no-op.
		var id int
		err := tx.QueryRow("SELECT id FROM match_state WHERE id = ? AND pending_tick_effects IS NULL FOR UPDATE", state.ID).Scan(&id)
		if errors.Is(err, sql.ErrNoRows) {
			return 0, errMatchTickStale
		}
		if err != nil {
			return 0, err
		}
	} else if rows != 1 {
		return 0, errMatchTickStale
	}
	var eventID int64
	if kind != "" {
		res, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, player_id, detail) VALUES (?, ?, ?, ?, ?, ?)",
			state.FixtureID, state.CurrentMinute, kind, side, playerID, detail)
		if err != nil {
			return 0, err
		}
		eventID, err = res.LastInsertId()
		if err != nil {
			return 0, err
		}
		if kind == "goal" && state.ClockVersion > 0 {
			if _, err := tx.Exec("UPDATE match_state SET restart_goal_id = ?, restart_side = ?, stoppage_seconds = stoppage_seconds + 60 WHERE fixture_id = ?", eventID, oppositeSide(side), state.FixtureID); err != nil {
				return 0, err
			}
		}
	}
	if _, err := tx.Exec("UPDATE fixture SET home_score = ?, away_score = ? WHERE id = ?", state.HomeScore, state.AwayScore, state.FixtureID); err != nil {
		return 0, err
	}
	if err := e.commitTimelineTick(tx, state); err != nil {
		return 0, err
	}
	state.PendingTickEffects = encodedPlan
	return eventID, nil
}
