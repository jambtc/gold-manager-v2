package engine

import (
	"database/sql/driver"
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/models"
)

func TestOrdinaryTickCheckpointRollback(t *testing.T) {
	for _, failure := range []string{"", "state", "event", "event-id", "restart", "fixture", "checkpoint", "stale", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state := models.MatchState{ID: 7, FixtureID: 42, CurrentMinute: 32, ClockVersion: 1, TickSequence: 9, HomeScore: 1, HomePossessionTicks: 20, AwayPossessionTicks: 12, HomeFreshnessSpent: 200, AwayFreshnessSpent: 210}
			mock.ExpectBegin()
			steps := []struct {
				stage, query string
				args         []driver.Value
			}{
				{"state", "UPDATE match_state SET current_minute", []driver.Value{32, 1, 0, 20, 12, 200, 210, 0, 0, 7}},
				{"event", "INSERT INTO match_event", []driver.Value{42, 32, "goal", "home", nil, "{}"}},
				{"restart", "UPDATE match_state SET restart_goal_id", []driver.Value{int64(101), "away", 42}},
				{"fixture", "UPDATE fixture SET home_score", []driver.Value{1, 0, 42}},
				{"checkpoint", "UPDATE match_state SET tick_sequence", []driver.Value{42, int64(9)}},
			}
			for _, step := range steps {
				expectation := mock.ExpectExec(step.query).WithArgs(step.args...)
				if step.stage == failure {
					expectation.WillReturnError(errors.New("test " + failure))
					break
				}
				if step.stage == "event" && failure == "event-id" {
					expectation.WillReturnResult(sqlmock.NewErrorResult(errors.New("event ID unavailable")))
					break
				}
				if step.stage == "checkpoint" && failure == "stale" {
					expectation.WillReturnResult(sqlmock.NewResult(0, 0))
					break
				}
				expectation.WillReturnResult(sqlmock.NewResult(101, 1))
			}
			switch failure {
			case "":
				mock.ExpectCommit()
			case "commit":
				mock.ExpectCommit().WillReturnError(errors.New("commit failure"))
			default:
				mock.ExpectRollback()
			}
			id, err := e.commitOrdinaryTick(&state, "goal", "home", nil, "{}")
			if failure == "" {
				if err != nil || id != 101 {
					t.Fatalf("goal commit id=%d err=%v", id, err)
				}
			} else if err == nil || id != 0 {
				t.Fatalf("failed tick must not be publishable: id=%d err=%v", id, err)
			}
			if failure == "stale" && !errors.Is(err, errMatchTickStale) {
				t.Fatalf("lost stale checkpoint outcome: %v", err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestOrdinaryTickWithoutEventStillCheckpoints(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state := models.MatchState{ID: 7, FixtureID: 42, CurrentMinute: 90, TickSequence: 9, ClockVersion: 1, AddedMinute: 3, ClockPeriodEnd: 90}
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(90, 0, 0, 0, 0, 0, 0, 3, 90, 7).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("UPDATE fixture SET home_score").WithArgs(0, 0, 42).
		WillReturnResult(sqlmock.NewResult(0, 1))
	expectTimelineCheckpoint(mock, 42, 9)
	mock.ExpectCommit()
	if id, err := e.commitOrdinaryTick(&state, "", "", nil, ""); err != nil || id != 0 {
		t.Fatalf("quiet tick id=%d err=%v", id, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestLegacyOrdinaryGoalKeepsLegacyRestartBehavior(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	state := models.MatchState{ID: 7, FixtureID: 42, CurrentMinute: 32, TickSequence: 9, AwayScore: 1}
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(32, 0, 1, 0, 0, 0, 0, 7).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event").WithArgs(42, 32, "goal", "away", nil, "{}").
		WillReturnResult(sqlmock.NewResult(101, 1))
	mock.ExpectExec("UPDATE fixture SET home_score").WithArgs(0, 1, 42).
		WillReturnResult(sqlmock.NewResult(0, 1))
	expectTimelineCheckpoint(mock, 42, 9)
	mock.ExpectCommit()
	if id, err := e.commitOrdinaryTick(&state, "goal", "away", nil, "{}"); err != nil || id != 101 {
		t.Fatalf("legacy goal id=%d err=%v", id, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
