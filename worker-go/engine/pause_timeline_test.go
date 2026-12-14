package engine

import (
	"database/sql"
	"errors"
	"fmt"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestPausePhasesCommitOneTimelineCheckpoint(t *testing.T) {
	for _, phase := range []struct {
		name   string
		minute int
	}{
		{"HALF_TIME", 45}, {phaseExtraTimeWait, 90}, {phaseExtraTimeBreak, 105},
	} {
		for _, version := range []int{0, 1} {
			t.Run(fmt.Sprintf("%s_clock_%d", phase.name, version), func(t *testing.T) {
				e, mock, cleanup := newMockEngine(t)
				defer cleanup()
				t.Setenv("GM_HALF_TIME_TICKS", "3")
				t.Setenv("GM_EXTRA_TIME_PAUSE_TICKS", "3")
				expectTickLock(mock, 42)
				mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).WithArgs(42).
					WillReturnRows(sqlmock.NewRows([]string{"fixture_id", "phase", "current_minute", "half_time_ticks", "clock_version", "tick_sequence"}).
						AddRow(42, phase.name, phase.minute, 0, version, 9))
				mock.ExpectQuery("SELECT COALESCE\\(language,'it-IT'\\) FROM fixture").WithArgs(42).WillReturnError(sql.ErrNoRows)
				if version > 0 {
					mock.ExpectBegin()
					mock.ExpectQuery("SELECT fixture_id FROM match_state WHERE fixture_id = \\? FOR UPDATE").WithArgs(42).
						WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
					mock.ExpectQuery("SELECT id, team_id, payload FROM match_command").WithArgs(42).
						WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "payload"}))
					mock.ExpectRollback()
				}
				if phase.name != phaseExtraTimeWait {
					mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").WithArgs(42).
						WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}))
				}
				mock.ExpectBegin()
				mock.ExpectExec("UPDATE match_state SET half_time_ticks = \\? WHERE fixture_id = \\?").WithArgs(1, 42).
					WillReturnResult(sqlmock.NewResult(0, 1))
				expectTimelineCheckpoint(mock, 42, 9)
				mock.ExpectCommit()
				expectTickUnlock(mock, 42)
				if err := e.RunTick(42); err != nil {
					t.Fatal(err)
				}
				if err := mock.ExpectationsWereMet(); err != nil {
					t.Fatal(err)
				}
			})
		}
	}
}

func TestExtraTimeResumeFailureRollsBackWholePhaseTick(t *testing.T) {
	for _, failure := range []string{"phase", "event", "checkpoint", "stale", "commit"} {
		t.Run(failure, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			t.Setenv("GM_EXTRA_TIME_PAUSE_TICKS", "1")
			expectTickLock(mock, 42)
			mock.ExpectQuery("SELECT \\* FROM match_state WHERE fixture_id").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"fixture_id", "phase", "current_minute", "tick_sequence"}).AddRow(42, phaseExtraTimeBreak, 105, 9))
			mock.ExpectQuery("SELECT COALESCE\\(language,'it-IT'\\) FROM fixture").WithArgs(42).WillReturnError(sql.ErrNoRows)
			mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}))
			mock.ExpectBegin()
			phase := mock.ExpectExec("UPDATE match_state SET phase = \\?, current_minute = 105, half_time_ticks = \\?").
				WithArgs(phaseExtraTimeSecond, 1, 42)
			if failure == "phase" {
				phase.WillReturnError(errors.New("phase failure"))
			} else {
				phase.WillReturnResult(sqlmock.NewResult(0, 1))
				event := mock.ExpectExec("INSERT INTO match_event .*extra_time_second_half_start").WithArgs(42, sqlmock.AnyArg())
				if failure == "event" {
					event.WillReturnError(errors.New("event failure"))
				} else {
					event.WillReturnResult(sqlmock.NewResult(9002, 1))
					checkpoint := mock.ExpectExec("UPDATE match_state SET tick_sequence = tick_sequence \\+ 1").WithArgs(42, int64(9))
					switch failure {
					case "checkpoint":
						checkpoint.WillReturnError(errors.New("checkpoint failure"))
					case "stale":
						checkpoint.WillReturnResult(sqlmock.NewResult(0, 0))
					default:
						checkpoint.WillReturnResult(sqlmock.NewResult(0, 1))
					}
				}
			}
			if failure == "commit" {
				mock.ExpectCommit().WillReturnError(errors.New("commit failure"))
			} else {
				mock.ExpectRollback()
			}
			expectTickUnlock(mock, 42)
			if err := e.RunTick(42); err == nil {
				t.Fatal("failed transition must not report success")
			} else if failure == "stale" && !errors.Is(err, errMatchTickStale) {
				t.Fatalf("lost stale outcome: %v", err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}
