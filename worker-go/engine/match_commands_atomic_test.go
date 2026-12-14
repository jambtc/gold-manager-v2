package engine

import (
	"context"
	"database/sql"
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

func atomicCommandDB(t *testing.T) (*sqlx.DB, sqlmock.Sqlmock) {
	t.Helper()
	db, mock, err := sqlmock.New()
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Error(err)
		}
		db.Close()
	})
	return sqlx.NewDb(db, "mysql"), mock
}

func expectAtomicCommandLock(mock sqlmock.Sqlmock) {
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT fixture_id FROM match_state .* FOR UPDATE").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* FOR UPDATE").WithArgs(42, 8).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, 10, "effort_change", `{"effort_level":75}`))
}

func expectAtomicCommandMarker(mock sqlmock.Sqlmock) *sqlmock.ExpectedExec {
	return mock.ExpectExec("UPDATE match_command SET processed = 1, executed_at_minute = .* WHERE fixture_id = .* AND id = .* AND processed = 0").WithArgs(45, 42, 8)
}

func TestAtomicCommandCommitIncludesMutationEventAndMarker(t *testing.T) {
	for _, version := range []int{0, 1} {
		t.Run(string(rune('0'+version)), func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			e := &MatchEngine{DB: db}
			e.clocks.Store(42, matchClock{Version: version, Added: 2, End: 45})
			expectAtomicCommandLock(mock)
			mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
			mock.ExpectExec("UPDATE match_state SET home_effort_level").WithArgs(75, 42).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectExec("INSERT INTO match_event").WithArgs(42, 45, "home", "{}").WillReturnResult(sqlmock.NewResult(99, 1))
			if version > 0 {
				mock.ExpectExec("UPDATE match_state SET added_minute").WithArgs(2, 45, 42).WillReturnResult(sqlmock.NewResult(0, 1))
			}
			expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectCommit()
			outcome, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(tx *sqlx.Tx, command models.MatchCommand) (matchCommandOutcome, error) {
				if command.ID != 8 || command.FixtureID != 42 || command.TeamID != 10 || command.CommandType != "effort_change" || command.Payload != `{"effort_level":75}` {
					t.Fatalf("wrong locked command: %+v", command)
				}
				if _, err := tx.Exec("UPDATE match_state SET home_effort_level = ? WHERE fixture_id = ?", 75, 42); err != nil {
					return matchCommandPending, err
				}
				_, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'effort_change', ?, ?)", 42, 45, "home", "{}")
				return matchCommandApplied, err
			})
			if err != nil || outcome != matchCommandApplied {
				t.Fatalf("outcome=%v err=%v", outcome, err)
			}
		})
	}
}

func TestAtomicCommandExecutionFailuresNeverMarkProcessed(t *testing.T) {
	for _, stage := range []string{"mutation", "event", "clock", "marker", "rows_error", "rows_zero", "rows_many", "commit"} {
		t.Run(stage, func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			e := &MatchEngine{DB: db}
			e.clocks.Store(42, matchClock{Version: 1, End: 45})
			failure := errors.New("retryable database failure")
			expectAtomicCommandLock(mock)
			mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
			mutation := mock.ExpectExec("UPDATE match_state SET home_effort_level")
			if stage == "mutation" {
				mutation.WillReturnError(failure)
			} else {
				mutation.WillReturnResult(sqlmock.NewResult(0, 1))
				event := mock.ExpectExec("INSERT INTO match_event")
				if stage == "event" {
					event.WillReturnError(failure)
				} else {
					event.WillReturnResult(sqlmock.NewResult(99, 1))
					clock := mock.ExpectExec("UPDATE match_state SET added_minute")
					if stage == "clock" {
						clock.WillReturnError(failure)
					} else {
						clock.WillReturnResult(sqlmock.NewResult(0, 1))
						switch marker := expectAtomicCommandMarker(mock); stage {
						case "marker":
							marker.WillReturnError(failure)
						case "rows_error":
							marker.WillReturnResult(sqlmock.NewErrorResult(failure))
						case "rows_zero":
							marker.WillReturnResult(sqlmock.NewResult(0, 0))
						case "rows_many":
							marker.WillReturnResult(sqlmock.NewResult(0, 2))
						case "commit":
							marker.WillReturnResult(sqlmock.NewResult(0, 1))
							mock.ExpectCommit().WillReturnError(failure)
						}
					}
				}
			}
			if stage != "commit" {
				mock.ExpectRollback()
			}
			outcome, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(tx *sqlx.Tx, _ models.MatchCommand) (matchCommandOutcome, error) {
				if _, err := tx.Exec("UPDATE match_state SET home_effort_level = ? WHERE fixture_id = ?", 75, 42); err != nil {
					return matchCommandApplied, err
				}
				_, err := e.execMatchEvent(tx, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'effort_change', ?, ?)", 42, 45, "home", "{}")
				return matchCommandApplied, err
			})
			if outcome != matchCommandPending || err == nil {
				t.Fatalf("outcome=%v err=%v", outcome, err)
			}
		})
	}
}

func TestAtomicCommandRejectionDeferralAndBadOutcome(t *testing.T) {
	for _, disposition := range []matchCommandOutcome{matchCommandRejected, matchCommandPending, 255} {
		for _, failRejection := range []bool{false, true} {
			db, mock := atomicCommandDB(t)
			expectAtomicCommandLock(mock)
			mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
			// Even a handler that wrote before rejecting/deferring cannot leak gameplay.
			mock.ExpectExec("UPDATE formation_slot").WillReturnResult(sqlmock.NewResult(0, 1))
			if disposition == matchCommandRejected {
				reject := mock.ExpectExec("ROLLBACK TO SAVEPOINT match_command_gameplay")
				if failRejection {
					reject.WillReturnError(errors.New("rollback failed"))
					mock.ExpectRollback()
				} else {
					reject.WillReturnResult(sqlmock.NewResult(0, 0))
					expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
					mock.ExpectCommit()
				}
			} else {
				mock.ExpectRollback()
			}
			outcome, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(tx *sqlx.Tx, _ models.MatchCommand) (matchCommandOutcome, error) {
				_, err := tx.Exec("UPDATE formation_slot SET player_id = 9 WHERE formation_id = 5")
				return disposition, err
			})
			want := matchCommandPending
			wantError := disposition == 255 || (disposition == matchCommandRejected && failRejection)
			if disposition == matchCommandRejected && !failRejection {
				want = matchCommandRejected
			}
			if outcome != want || (err != nil) != wantError {
				t.Fatalf("disposition=%v outcome=%v err=%v", disposition, outcome, err)
			}
		}
	}
}

func TestAtomicCommandLockFailuresLeavePending(t *testing.T) {
	for _, stage := range []string{"begin", "state", "command", "missing", "savepoint"} {
		t.Run(stage, func(t *testing.T) {
			db, mock := atomicCommandDB(t)
			failure := errors.New("database unavailable")
			begin := mock.ExpectBegin()
			if stage == "begin" {
				begin.WillReturnError(failure)
			} else {
				state := mock.ExpectQuery("SELECT fixture_id FROM match_state .* FOR UPDATE").WithArgs(42)
				if stage == "state" {
					state.WillReturnError(failure)
				} else {
					state.WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
					command := mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE.* AS payload FROM match_command .* FOR UPDATE").WithArgs(42, 8)
					switch stage {
					case "missing": // Already consumed, deleted, or belongs to another fixture.
						command.WillReturnError(sql.ErrNoRows)
					case "command":
						command.WillReturnError(failure)
					case "savepoint":
						command.WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(8, 10, "tactic", "{}"))
						mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnError(failure)
					}
				}
				mock.ExpectRollback()
			}
			outcome, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(*sqlx.Tx, models.MatchCommand) (matchCommandOutcome, error) {
				t.Fatal("handler called without locked pending command")
				return matchCommandPending, nil
			})
			if outcome != matchCommandPending || (err == nil) != (stage == "missing") {
				t.Fatalf("outcome=%v err=%v", outcome, err)
			}
		})
	}
}

func TestAtomicCommandPanicRollsBack(t *testing.T) {
	db, mock := atomicCommandDB(t)
	expectAtomicCommandLock(mock)
	mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectRollback()
	defer func() {
		if recover() == nil {
			t.Error("handler panic was swallowed")
		}
	}()
	_, _ = consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(*sqlx.Tx, models.MatchCommand) (matchCommandOutcome, error) {
		panic("handler failed")
	})
}

func TestAtomicCommandFailedRejectionCanRetry(t *testing.T) {
	db, mock := atomicCommandDB(t)
	failure := errors.New("validation query failed")
	expectAtomicCommandLock(mock)
	mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectRollback()
	outcome, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(*sqlx.Tx, models.MatchCommand) (matchCommandOutcome, error) {
		// A DB failure overrides even an explicit rejection: leave pending.
		return matchCommandRejected, failure
	})
	if outcome != matchCommandPending || !errors.Is(err, failure) {
		t.Fatalf("outcome=%v err=%v", outcome, err)
	}
	expectAtomicCommandLock(mock)
	mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec("ROLLBACK TO SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	expectAtomicCommandMarker(mock).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	outcome, err = consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, func(*sqlx.Tx, models.MatchCommand) (matchCommandOutcome, error) {
		return matchCommandRejected, nil
	})
	if outcome != matchCommandRejected || err != nil {
		t.Fatalf("retry outcome=%v err=%v", outcome, err)
	}
}

func TestAtomicCommandRejectsInvalidArguments(t *testing.T) {
	db, _ := atomicCommandDB(t)
	handler := func(*sqlx.Tx, models.MatchCommand) (matchCommandOutcome, error) {
		t.Fatal("invalid arguments reached handler")
		return matchCommandPending, nil
	}
	for _, ids := range [][3]int{{0, 8, 45}, {42, 0, 45}, {42, 8, -1}} {
		if outcome, err := consumeMatchCommandAtomic(context.Background(), db, ids[0], ids[1], ids[2], handler); outcome != matchCommandPending || err == nil {
			t.Fatalf("ids=%v outcome=%v err=%v", ids, outcome, err)
		}
	}
	if _, err := consumeMatchCommandAtomic(context.Background(), nil, 42, 8, 45, handler); err == nil {
		t.Fatal("nil DB accepted")
	}
	if _, err := consumeMatchCommandAtomic(context.Background(), db, 42, 8, 45, nil); err == nil {
		t.Fatal("nil handler accepted")
	}
}
