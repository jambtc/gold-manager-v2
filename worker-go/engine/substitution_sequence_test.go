package engine

import (
	"encoding/json"
	"errors"
	"fmt"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/models"
)

func expectSubQueue(mock sqlmock.Sqlmock, payload string) {
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT fixture_id FROM match_state").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
	rows := sqlmock.NewRows([]string{"id", "team_id", "payload"})
	if payload != "" {
		rows.AddRow(8, 10, payload)
	}
	mock.ExpectQuery("SELECT id, team_id, payload FROM match_command").WithArgs(42).WillReturnRows(rows)
	if payload != "" {
		mock.ExpectQuery("SELECT home_team_id, away_team_id FROM fixture").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id"}).AddRow(10, 20))
	}
}

func expectSubPair(mock sqlmock.Sqlmock, missing bool) {
	rows := sqlmock.NewRows([]string{"zone", "out_name", "out_number", "in_name", "in_number", "position"})
	if !missing {
		rows.AddRow(1038, "Outgoing", 4, "Incoming", 9, "MF")
	}
	mock.ExpectQuery("SELECT fs.zone, po.name").WithArgs(3, 5, 2, 10, 10, 42).WillReturnRows(rows)
}

func TestSubstitutionTickClockAndPauseParity(t *testing.T) {
	for _, phase := range []string{"FIRST_HALF", "SECOND_HALF", "EXTRA_TIME", "EXTRA_TIME_SECOND", "HALF_TIME", "EXTRA_TIME_WAIT", "EXTRA_TIME_HALF_TIME"} {
		t.Run(phase, func(t *testing.T) {
			t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
			e, mock, closeDB := newMockEngine(t)
			defer closeDB()
			form := 5
			end := playingPeriodEnd(phase)
			state := models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: phase, HomeFormationID: &form,
				CurrentMinute: 45, AddedMinute: 2, HalfTimeTicks: 14}
			if end != 0 {
				state.CurrentMinute, state.ClockPeriodEnd = end, end
			}
			payload, _ := json.Marshal(substitutionOrder{Out: 2, In: 3, Batch: 8, Started: true})
			expectSubQueue(mock, string(payload))
			expectSubPair(mock, false)
			mock.ExpectExec("UPDATE formation_slot").WithArgs(3, 5, 2).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectQuery("SELECT COALESCE").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
			added, seconds, pause := 2, 0, 15
			if end != 0 {
				added, seconds, pause = 2, 60, 14
			}
			mock.ExpectExec("INSERT INTO match_event .*'substitution'").WithArgs(42, state.CurrentMinute, added, end, "home", 3, sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(9, 1))
			mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(state.CurrentMinute, added, seconds, pause, 1, 42).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectExec("UPDATE match_command SET processed").WithArgs(state.CurrentMinute, 8).WillReturnResult(sqlmock.NewResult(0, 1))
			expectTimelineCheckpoint(mock, 42, 0)
			mock.ExpectCommit()
			handled, err := e.runSubstitutionTick(&state)
			if err != nil || !handled {
				t.Fatalf("handled=%v err=%v", handled, err)
			}
			if state.AddedMinute != added || state.StoppageSeconds != seconds || state.HalfTimeTicks != pause || state.TickSequence != 1 {
				t.Fatalf("wrong clock %+v", state)
			}
			if err = mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestSubstitutionBatchStartAndPairCommitTogether(t *testing.T) {
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	form := 5
	state := models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 44, HomeFormationID: &form}
	expectSubQueue(mock, `{"out":2,"in":3}`)
	mock.ExpectExec("UPDATE match_command SET payload").WithArgs(sqlmock.AnyArg(), 8).WillReturnResult(sqlmock.NewResult(0, 1))
	expectSubPair(mock, false)
	expectSubPair(mock, false)
	mock.ExpectExec("UPDATE match_command SET payload").WithArgs(sqlmock.AnyArg(), 8).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event .*'substitution_batch_start'").WithArgs(42, 45, 0, 45, "home", sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(7, 1))
	mock.ExpectExec("UPDATE formation_slot").WithArgs(3, 5, 2).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectQuery("SELECT COALESCE").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
	mock.ExpectExec("INSERT INTO match_event .*'substitution'").WithArgs(42, 45, 0, 45, "home", 3, sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(9, 1))
	mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(45, 0, 60, 0, 1, 42).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("UPDATE match_command SET processed").WithArgs(45, 8).WillReturnResult(sqlmock.NewResult(0, 1))
	expectTimelineCheckpoint(mock, 42, 0)
	mock.ExpectCommit()
	if ok, err := e.runSubstitutionTick(&state); !ok || err != nil {
		t.Fatalf("%v %v", ok, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestSubstitutionFailureDoesNotConsumeClockOrOrder(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	form := 5
	state := models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 44, HomeFormationID: &form}
	payload := `{"out":2,"in":3,"batch_id":8,"batch_started":true}`
	expectSubQueue(mock, payload)
	expectSubPair(mock, false)
	mock.ExpectExec("UPDATE formation_slot").WillReturnError(errors.New("slot unavailable"))
	mock.ExpectRollback()
	if ok, err := e.runSubstitutionTick(&state); ok || err == nil {
		t.Fatal("failure must propagate")
	}
	if state.CurrentMinute != 44 || state.StoppageSeconds != 0 {
		t.Fatal("failed transaction consumed clock")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestInvalidSubstitutionIsRejectedWithoutATick(t *testing.T) {
	t.Setenv("GM_COMMENTARY_STREAM_ENABLED", "false")
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	form := 5
	state := models.MatchState{FixtureID: 42, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 44, HomeFormationID: &form}
	expectSubQueue(mock, `{"out":2,"in":3,"batch_id":8,"batch_started":true}`)
	expectSubPair(mock, true)
	mock.ExpectExec("INSERT INTO match_event .*'substitution_cancelled'").WithArgs(42, 44, 0, 45, "home", sqlmock.AnyArg()).WillReturnResult(sqlmock.NewResult(10, 1))
	mock.ExpectExec("UPDATE match_command SET processed").WithArgs(44, 8).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	expectSubQueue(mock, "")
	mock.ExpectRollback()
	if ok, err := e.runSubstitutionTick(&state); ok || err != nil {
		t.Fatal(fmt.Sprint(ok, err))
	}
	if state.CurrentMinute != 44 || state.StoppageSeconds != 0 {
		t.Fatal("rejection consumed clock")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestSubstitutionCheckpointFailurePreservesCallerState(t *testing.T) {
	for _, failure := range []string{"event-id", "checkpoint", "stale", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			form := 5
			state := models.MatchState{FixtureID: 42, TickSequence: 9, ClockVersion: 1, Phase: "FIRST_HALF", CurrentMinute: 44, HomeFormationID: &form}
			expectSubQueue(mock, `{"out":2,"in":3,"batch_id":8,"batch_started":true}`)
			expectSubPair(mock, false)
			mock.ExpectExec("UPDATE formation_slot").WithArgs(3, 5, 2).WillReturnResult(sqlmock.NewResult(0, 1))
			mock.ExpectQuery("SELECT COALESCE").WithArgs(42).WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
			event := mock.ExpectExec("INSERT INTO match_event .*'substitution'").WithArgs(42, 44, 0, 45, "home", 3, sqlmock.AnyArg())
			if failure == "event-id" {
				event.WillReturnResult(sqlmock.NewErrorResult(errors.New("ID unavailable")))
			} else {
				event.WillReturnResult(sqlmock.NewResult(9, 1))
				mock.ExpectExec("UPDATE match_state SET current_minute").WithArgs(44, 0, 60, 0, 1, 42).WillReturnResult(sqlmock.NewResult(0, 1))
				mock.ExpectExec("UPDATE match_command SET processed").WithArgs(44, 8).WillReturnResult(sqlmock.NewResult(0, 1))
				checkpoint := mock.ExpectExec("UPDATE match_state SET tick_sequence").WithArgs(42, int64(9))
				switch failure {
				case "checkpoint":
					checkpoint.WillReturnError(errors.New("checkpoint unavailable"))
				case "stale":
					checkpoint.WillReturnResult(sqlmock.NewResult(0, 0))
				default:
					checkpoint.WillReturnResult(sqlmock.NewResult(0, 1))
				}
			}
			if failure == "commit" {
				mock.ExpectCommit().WillReturnError(errors.New("commit unavailable"))
			} else {
				mock.ExpectRollback()
			}
			if handled, err := e.runSubstitutionTick(&state); handled || err == nil {
				t.Fatalf("failed substitution must not be acknowledged: handled=%v err=%v", handled, err)
			} else if failure == "stale" && !errors.Is(err, errMatchTickStale) {
				t.Fatalf("lost stale checkpoint: %v", err)
			}
			if state.CurrentMinute != 44 || state.TickSequence != 9 || state.HomeSubsUsed != 0 || state.StoppageSeconds != 0 {
				t.Fatalf("failed substitution changed caller state: %+v", state)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}
