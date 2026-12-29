package engine

import (
	"database/sql"
	"encoding/json"
	"fmt"
	"strings"

	"gold-manager-worker/models"
)

type matchClock struct {
	Version, Minute, Added, End int
	Phase                       string
}

type clockEvent struct {
	ID     int           `db:"id"`
	Minute int           `db:"minute"`
	Added  int           `db:"added_minute"`
	Type   string        `db:"type"`
	Side   string        `db:"team_side"`
	Player sql.NullInt64 `db:"player_id"`
	Source sql.NullInt64 `db:"source_event_id"`
}

func playingPeriodEnd(phase string) int {
	switch strings.ToUpper(phase) {
	case "FIRST_HALF":
		return 45
	case "SECOND_HALF":
		return 90
	case "EXTRA_TIME", "EXTRA_TIME_FIRST":
		return 105
	case "EXTRA_TIME_SECOND":
		return 120
	}
	return 0
}

func stoppageWeight(kind string) int {
	switch kind {
	case "goal", "substitution":
		return 60
	case "foul", "freekick", "penalty_awarded":
		return 15
	case "yellow_card":
		return 30
	case "red_card":
		return 60
	}
	return 0
}

// A foul and its card describe one stop, not two independent delays.
func stoppageSeconds(events []clockEvent) int {
	seconds := 0
	stops := map[string]int{}
	for _, event := range events {
		weight := stoppageWeight(event.Type)
		if event.Type == "goal" || event.Type == "substitution" {
			seconds += weight
			continue
		}
		key := fmt.Sprintf("%d:%d:%s:%d", event.Minute, event.Added, event.Side, event.Player.Int64)
		if weight > stops[key] {
			stops[key] = weight
		}
	}
	for _, weight := range stops {
		seconds += weight
	}
	return seconds
}

func (e *MatchEngine) cacheClock(state models.MatchState) {
	e.clocks.Store(state.FixtureID, matchClock{state.ClockVersion, state.CurrentMinute, state.AddedMinute, playingPeriodEnd(state.Phase), state.Phase})
}

func (e *MatchEngine) syncClock(state *models.MatchState) error {
	end := playingPeriodEnd(state.Phase)
	if state.ClockVersion == 0 || end == 0 {
		return nil
	}
	if state.ClockPeriodEnd != end {
		state.ClockPeriodEnd, state.AddedMinute, state.StoppageSeconds = end, 0, 0
	}
	var events []clockEvent
	if err := e.DB.Select(&events, "SELECT id, minute, added_minute, type, COALESCE(team_side, '') AS team_side, player_id, source_event_id FROM match_event WHERE fixture_id = ? AND clock_period_end = ? ORDER BY id", state.FixtureID, end); err != nil {
		return err
	}
	state.StoppageSeconds = stoppageSeconds(events)
	// Recover pending restart from durable events even after a worker crash.
	restarted := map[int64]bool{}
	for _, event := range events {
		if event.Type == "goal_restart" && event.Source.Valid {
			restarted[event.Source.Int64] = true
		}
		if event.Minute == end && event.Added > state.AddedMinute {
			state.AddedMinute = event.Added
		}
	}
	state.RestartGoalID, state.RestartSide = nil, nil
	for _, event := range events {
		if event.Type == "goal" && !restarted[int64(event.ID)] {
			id, side := event.ID, oppositeSide(event.Side)
			state.RestartGoalID, state.RestartSide = &id, &side
			break
		}
	}
	_, err := e.DB.Exec("UPDATE match_state SET clock_period_end = ?, added_minute = ?, stoppage_seconds = ?, restart_goal_id = ?, restart_side = ? WHERE fixture_id = ?", end, state.AddedMinute, state.StoppageSeconds, state.RestartGoalID, state.RestartSide, state.FixtureID)
	e.cacheClock(*state)
	return err
}

func clockReady(state models.MatchState) bool {
	return state.ClockVersion == 0 || (state.CurrentMinute >= playingPeriodEnd(state.Phase) && state.AddedMinute >= (state.StoppageSeconds+59)/60 && state.RestartGoalID == nil)
}

func advanceClock(state *models.MatchState) {
	end := playingPeriodEnd(state.Phase)
	if state.ClockVersion > 0 && state.CurrentMinute >= end {
		state.CurrentMinute = end
		state.AddedMinute++
	} else {
		state.CurrentMinute++
	}
}

type eventExecutor interface {
	Exec(string, ...interface{}) (sql.Result, error)
}

// Retain legacy SQL unchanged for old fixtures; new events carry authoritative clock.
func (e *MatchEngine) execMatchEvent(executor eventExecutor, query string, args ...interface{}) (sql.Result, error) {
	fixtureID, ok := args[0].(int)
	if !ok {
		return executor.Exec(query, args...)
	}
	value, exists := e.clocks.Load(fixtureID)
	if !exists || value.(matchClock).Version == 0 {
		return executor.Exec(query, args...)
	}
	clock := value.(matchClock)
	parts := strings.SplitN(query, "VALUES (", 2)
	if len(parts) != 2 {
		return nil, fmt.Errorf("unsupported match event insert")
	}
	values := strings.SplitN(parts[1], ",", 3)
	if len(values) != 3 {
		return nil, fmt.Errorf("unsupported match event values")
	}
	query = strings.Replace(parts[0], "(fixture_id, minute,", "(fixture_id, minute, added_minute, clock_period_end,", 1) +
		fmt.Sprintf("VALUES (%s,%s,%d,%d,%s", values[0], values[1], clock.Added, clock.End, values[2])
	res, err := executor.Exec(query, args...)
	if err != nil {
		return res, err
	}
	// Clock is saved with the event transaction, including set-piece-only ticks.
	_, err = executor.Exec("UPDATE match_state SET added_minute = ?, clock_period_end = ? WHERE fixture_id = ?", clock.Added, periodStateEnd(clock), fixtureID)
	return res, err
}

func periodStateEnd(clock matchClock) int {
	if clock.End != 0 {
		return clock.End
	}
	switch strings.ToUpper(clock.Phase) {
	case "NOT_STARTED":
		return 45
	case "HALF_TIME":
		return 45
	case "EXTRA_TIME_WAIT":
		return 90
	case "EXTRA_TIME_HALF_TIME", "EXTRA_TIME_BREAK":
		return 105
	default:
		return 120
	}
}

func (e *MatchEngine) runGoalRestart(state *models.MatchState) error {
	if state.RestartGoalID == nil || state.RestartSide == nil {
		return nil
	}
	advanceClock(state)
	e.cacheClock(*state)
	side := *state.RestartSide
	description := fmt.Sprintf("%s restart from the centre after conceding.", e.teamName(state.FixtureID, side))
	if e.fixtureLang(state.FixtureID) != "en-US" {
		description = fmt.Sprintf("%s riparte dal centro dopo il gol subito.", e.teamName(state.FixtureID, side))
	}
	detail, _ := json.Marshal(map[string]interface{}{"description": description, "source_event_id": *state.RestartGoalID, "attack_side": side, "attack_lane": "c", "attack_lane_source": "restart", "ball_position": 50})
	tx, err := e.DB.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback()
	res, err := tx.Exec("INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, source_event_id, detail) VALUES (?, ?, ?, ?, 'goal_restart', ?, ?, ?)", state.FixtureID, state.CurrentMinute, state.AddedMinute, state.ClockPeriodEnd, side, *state.RestartGoalID, string(detail))
	if err != nil {
		return err
	}
	if _, err = tx.Exec("UPDATE match_state SET current_minute = ?, added_minute = ?, restart_goal_id = NULL, restart_side = NULL WHERE fixture_id = ?", state.CurrentMinute, state.AddedMinute, state.FixtureID); err != nil {
		return err
	}
	if err = e.commitTimelineTick(tx, state); err != nil {
		return err
	}
	state.RestartGoalID, state.RestartSide = nil, nil
	id, _ := res.LastInsertId()
	e.broadcastEvent(state.FixtureID, id, state.CurrentMinute, "goal_restart", side, description, state.HomeScore, state.AwayScore, "")
	// SIP-0306 Phase 4 part 3: no man-marking override during a kickoff reset -- everyone is
	// returning to their own half, there is nothing to visibly track yet.
	frame := e.positionFrame(state.FixtureID, state.CurrentMinute, side, "goal_restart", "c", state.HomeFormationID, state.AwayFormationID, "", false, false)
	frame.BallX, frame.BallY = 0.5, 0.5
	frame.CentreRestart = true
	e.resetSpatial(state.FixtureID, frame)
	e.broadcast(state.FixtureID, streamPayload{"type": "state", "minute": state.CurrentMinute, "added_minute": state.AddedMinute, "phase": state.Phase, "home_score": state.HomeScore, "away_score": state.AwayScore, "attack_side": side, "attack_lane": "c", "ball_position": 50, "positions": frame})
	e.processMatchCommands(state.FixtureID, state.CurrentMinute)
	return nil
}
