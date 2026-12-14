package engine

import (
	"database/sql"
	"errors"
	"github.com/DATA-DOG/go-sqlmock"
	"math/rand"
	"regexp"
	"testing"

	"gold-manager-worker/models"
)

func TestStoppageGoalRestartTickIsDedicated(t *testing.T) {
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	for _, side := range []string{"home", "away"} {
		t.Run(side, func(t *testing.T) {
			e, mock, closeDB := newMockEngine(t)
			defer closeDB()
			goal, restartSide := 91, oppositeSide(side)
			state := models.MatchState{FixtureID: 42, ClockVersion: 1, ClockPeriodEnd: 45, Phase: "FIRST_HALF", CurrentMinute: 45, HomeScore: 2, AwayScore: 1, RestartGoalID: &goal, RestartSide: &restartSide, StoppageSeconds: 60}
			mock.ExpectQuery("SELECT t.name FROM team t JOIN fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Conceding team"))
			mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture WHERE id=?")).WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
			mock.ExpectBegin()
			mock.ExpectExec("INSERT INTO match_event .*'goal_restart'").WithArgs(42, 45, 1, 45, restartSide, 91, sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(92, 1))
			mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(45, 1, 42).WillReturnResult(sqlmock.NewResult(0, 1))
			expectTimelineCheckpoint(mock, 42, 0)
			mock.ExpectCommit()
			mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}))
			if err := e.runGoalRestart(&state); err != nil {
				t.Fatal(err)
			}
			if state.CurrentMinute != 45 || state.AddedMinute != 1 || state.HomeScore != 2 || state.AwayScore != 1 || state.HomeFreshnessSpent != 0 || state.HomePossessionTicks != 0 {
				t.Fatalf("restart changed gameplay: %+v", state)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestGoalRestartStaleCheckpointPreservesPendingRestart(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	goal, side := 91, "away"
	state := models.MatchState{FixtureID: 42, TickSequence: 8, ClockVersion: 1, ClockPeriodEnd: 45, Phase: "FIRST_HALF", CurrentMinute: 45, RestartGoalID: &goal, RestartSide: &side}
	mock.ExpectQuery("SELECT t.name FROM team t JOIN fixture").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"name"}).AddRow("Conceding team"))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture WHERE id=?")).WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
	mock.ExpectBegin()
	mock.ExpectExec("INSERT INTO match_event .*'goal_restart'").WithArgs(42, 45, 1, 45, side, goal, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(92, 1))
	mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(45, 1, 42).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("UPDATE match_state SET tick_sequence = tick_sequence \\+ 1").WithArgs(42, int64(8)).
		WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectRollback()
	if err := e.runGoalRestart(&state); !errors.Is(err, errMatchTickStale) {
		t.Fatalf("expected stale restart checkpoint, got %v", err)
	}
	if state.RestartGoalID == nil || *state.RestartGoalID != goal || state.RestartSide == nil || *state.RestartSide != side {
		t.Fatal("failed restart cleared its pending source before commit")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

// Clock-only calibration: compensate every restart, without changing resolver RNG.
func TestStoppageClockBatch1000PreservesOpenPlayTickCount(t *testing.T) {
	rng := rand.New(rand.NewSource(274))
	goals, restarts, recovery, openPlay := 0, 0, 0, 0
	for match := 0; match < 1000; match++ {
		for _, period := range []struct {
			phase string
			start int
		}{{"FIRST_HALF", 0}, {"SECOND_HALF", 45}} {
			state := models.MatchState{ClockVersion: 1, Phase: period.phase, CurrentMinute: period.start}
			pending := false
			for tick := 0; !clockReady(state) || pending; tick++ {
				if tick > 1000 {
					t.Fatal("clock did not terminate")
				}
				advanceClock(&state)
				if state.AddedMinute > 0 {
					recovery++
				}
				if pending {
					pending = false
					restarts++
					continue
				}
				openPlay++
				if rng.Float64() < 0.035 {
					goals++
					pending = true
					state.StoppageSeconds += 60
				}
			}
		}
	}
	if goals != restarts || recovery != restarts || openPlay != 90000 {
		t.Fatalf("goals=%d restarts=%d recovery=%d open_play=%d", goals, restarts, recovery, openPlay)
	}
	t.Logf("1000 clock simulations: goals=%d restarts=%d added_ticks=%d open_play=%d", goals, restarts, recovery, openPlay)
}

func TestStoppageEventInsertCarriesClockAndRollsBack(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	e.cacheClock(models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 45, AddedMinute: 2})
	mock.ExpectBegin()
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO match_event (fixture_id, minute, added_minute, clock_period_end, type, team_side, detail) VALUES (?, ?,2,45, 'goal', ?, ?)")).
		WithArgs(42, 45, "home", "{}").WillReturnResult(sqlmock.NewResult(7, 1))
	mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(2, 45, 42).WillReturnError(errors.New("state unavailable"))
	mock.ExpectRollback()
	tx, err := e.DB.Begin()
	if err != nil {
		t.Fatal(err)
	}
	_, err = e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'goal', ?, ?)", 42, 45, "home", "{}")
	if err == nil {
		t.Fatal("state failure must propagate before commit")
	}
	tx.Rollback()
	if err = mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestStoppageLedgerRecoversUnconsumedGoalOnlyOnce(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	state := models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: "FIRST_HALF", ClockPeriodEnd: 45, CurrentMinute: 45}
	rows := sqlmock.NewRows([]string{"id", "minute", "added_minute", "type", "team_side", "player_id", "source_event_id"}).
		AddRow(1, 10, 0, "goal", "home", nil, nil).
		AddRow(2, 11, 0, "goal_restart", "away", nil, 1).
		AddRow(3, 45, 1, "goal", "away", nil, nil)
	mock.ExpectQuery("SELECT id, minute, added_minute").WithArgs(42, 45).WillReturnRows(rows)
	mock.ExpectExec("UPDATE match_state SET clock_period_end").WithArgs(45, 1, 120, 3, "home", 42).WillReturnResult(sqlmock.NewResult(0, 1))
	if err := e.syncClock(&state); err != nil {
		t.Fatal(err)
	}
	if state.RestartGoalID == nil || *state.RestartGoalID != 3 || state.AddedMinute != 1 || state.StoppageSeconds != 120 {
		t.Fatalf("incorrect recovery: %+v", state)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestStoppageSecondsDeduplicatesFoulAndCards(t *testing.T) {
	events := []clockEvent{
		{Minute: 20, Type: "freekick", Side: "home", Player: sql.NullInt64{Int64: 7, Valid: true}},
		{Minute: 20, Type: "yellow_card", Side: "home", Player: sql.NullInt64{Int64: 7, Valid: true}},
		{Minute: 20, Type: "red_card", Side: "home", Player: sql.NullInt64{Int64: 7, Valid: true}},
		{Minute: 20, Type: "yellow_card", Side: "home", Player: sql.NullInt64{Int64: 8, Valid: true}},
		{Minute: 42, Type: "goal"}, {Minute: 43, Type: "substitution"},
		{Minute: 45, Added: 1, Type: "foul"}, {Minute: 45, Added: 2, Type: "foul"},
		{Minute: 45, Added: 2, Type: "goal_restart"}, {Minute: 120, Type: "penalty_shootout_goal"},
	}
	if got := stoppageSeconds(events); got != 240 {
		t.Fatalf("seconds = %d, want 240", got)
	}
}

func TestStoppageClockBoundariesAndPendingGoal(t *testing.T) {
	for _, phase := range []string{"FIRST_HALF", "SECOND_HALF", "EXTRA_TIME", "EXTRA_TIME_SECOND"} {
		end := playingPeriodEnd(phase)
		state := models.MatchState{ClockVersion: 1, ClockPeriodEnd: end, Phase: phase, CurrentMinute: end - 1, StoppageSeconds: 60}
		advanceClock(&state)
		if state.CurrentMinute != end || state.AddedMinute != 0 || clockReady(state) {
			t.Fatalf("premature boundary: %+v", state)
		}
		advanceClock(&state)
		if state.CurrentMinute != end || state.AddedMinute != 1 || !clockReady(state) {
			t.Fatalf("recovery boundary: %+v", state)
		}
		goal := 99
		state.RestartGoalID = &goal
		if clockReady(state) {
			t.Fatal("pending goal restart must prevent whistle")
		}
		state.StoppageSeconds += 60
		advanceClock(&state)
		state.RestartGoalID = nil
		if state.AddedMinute != 2 || !clockReady(state) {
			t.Fatal("recovery goal must extend same period")
		}
	}
}

func TestStoppageClockRoundingAndLegacy(t *testing.T) {
	state := models.MatchState{ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 45, StoppageSeconds: 15}
	if clockReady(state) {
		t.Fatal("15 seconds must round to one recovery minute")
	}
	advanceClock(&state)
	if !clockReady(state) {
		t.Fatal("one added minute should consume 15 seconds")
	}
	state.ClockVersion = 0
	advanceClock(&state)
	if state.CurrentMinute != 46 {
		t.Fatal("legacy clock changed")
	}
	for _, phase := range []string{"HALF_TIME", "EXTRA_TIME_WAIT", "EXTRA_TIME_HALF_TIME", "SHOOTOUT_WAIT", "SHOOTOUT", "FINISHED"} {
		if playingPeriodEnd(phase) != 0 {
			t.Fatalf("pause %s must not collect stoppage", phase)
		}
	}
	if ballPositionForTick("home", "goal_restart") != 50 || ballPositionForTick("away", "goal_restart") != 50 {
		t.Fatal("restart ball must be at centre")
	}
}
