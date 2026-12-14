package engine

import (
	"errors"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/models"
)

func expectTimelineCheckpoint(mock sqlmock.Sqlmock, fixtureID int, sequence int64) {
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_state SET tick_sequence = tick_sequence + 1, next_tick_at = COALESCE(next_tick_at, UNIX_TIMESTAMP()) + 5 WHERE fixture_id = ? AND tick_sequence = ?")).
		WithArgs(fixtureID, sequence).WillReturnResult(sqlmock.NewResult(0, 1))
}

func TestPauseTickRollsBackCounterAndCheckpointTogether(t *testing.T) {
	for _, failure := range []string{"", "counter", "checkpoint", "stale", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			state := models.MatchState{FixtureID: 42, TickSequence: 8, HalfTimeTicks: 3}
			mock.ExpectBegin()
			counter := mock.ExpectExec(regexp.QuoteMeta("UPDATE match_state SET half_time_ticks = ? WHERE fixture_id = ?")).WithArgs(3, 42)
			if failure == "counter" {
				counter.WillReturnError(errors.New("counter failure"))
			} else {
				counter.WillReturnResult(sqlmock.NewResult(0, 1))
				checkpoint := mock.ExpectExec("UPDATE match_state SET tick_sequence = tick_sequence \\+ 1").WithArgs(42, int64(8))
				switch failure {
				case "checkpoint":
					checkpoint.WillReturnError(errors.New("checkpoint failure"))
				case "stale":
					checkpoint.WillReturnResult(sqlmock.NewResult(0, 0))
				default:
					checkpoint.WillReturnResult(sqlmock.NewResult(0, 1))
				}
			}
			switch failure {
			case "":
				mock.ExpectCommit()
			case "commit":
				mock.ExpectCommit().WillReturnError(errors.New("commit failure"))
			default:
				mock.ExpectRollback()
			}
			err := e.persistPauseTick(&state)
			if (failure == "") != (err == nil) {
				t.Fatalf("unexpected pause result: %v", err)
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

func TestKickoffCommitsActualTimeWithoutRescheduling(t *testing.T) {
	for _, failure := range []string{"", "phase", "event", "timestamp", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, closeDB := newMockEngine(t)
			defer closeDB()
			mock.ExpectBegin()
			queries := []struct {
				stage, query string
			}{
				{"phase", "UPDATE match_state SET phase = 'FIRST_HALF', current_minute = 0, tick_sequence = tick_sequence + 1, next_tick_at = UNIX_TIMESTAMP() + 5 WHERE fixture_id = ? AND phase = 'NOT_STARTED'"},
				{"event", "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, 0, 'kickoff', ?, ?)"},
				{"timestamp", "UPDATE fixture SET started_at = COALESCE(started_at, UNIX_TIMESTAMP()) WHERE id = ?"},
			}
			for _, query := range queries {
				expectation := mock.ExpectExec(regexp.QuoteMeta(query.query))
				if query.stage == "event" {
					expectation.WithArgs(42, "home", "{}")
				} else {
					expectation.WithArgs(42)
				}
				if query.stage == failure {
					expectation.WillReturnError(errors.New("test failure"))
					break
				}
				expectation.WillReturnResult(sqlmock.NewResult(7, 1))
			}
			if failure == "" {
				mock.ExpectCommit()
			} else if failure == "commit" {
				mock.ExpectCommit().WillReturnError(errors.New("commit failure"))
			} else {
				mock.ExpectRollback()
			}
			id, err := e.commitKickoff(42, "home", "{}")
			if failure == "" && (err != nil || id != 7) {
				t.Fatalf("kickoff id=%d err=%v", id, err)
			}
			if failure != "" && err == nil {
				t.Fatal("failure must prevent publication")
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestKickoffRetryDoesNotAppendEventOrAdvanceTimelineAgain(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE match_state SET phase = 'FIRST_HALF'.*AND phase = 'NOT_STARTED'").
		WithArgs(42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectRollback()
	if _, err := e.commitKickoff(42, "home", "{}"); !errors.Is(err, errKickoffNotPending) {
		t.Fatalf("expected rejected kickoff retry, got %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
