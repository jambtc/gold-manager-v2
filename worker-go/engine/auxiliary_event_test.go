package engine

import (
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

func TestAuxiliaryEventCommitsMutationEventAndClockTogether(t *testing.T) {
	for _, failAt := range []string{"", "mutation", "event", "ID", "clock", "commit"} {
		t.Run(failAt, func(t *testing.T) {
			e, mock, closeDB := newMockEngine(t)
			defer closeDB()
			e.cacheClock(models.MatchState{FixtureID: 42, Phase: "SECOND_HALF", CurrentMinute: 72, ClockVersion: 1})
			fault := errors.New("auxiliary fault")
			mock.ExpectBegin()
			mock.ExpectQuery("SELECT fixture_id FROM match_state").WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(42))
			mutation := mock.ExpectExec("UPDATE match_state SET home_effort_level").WithArgs(75, 42)
			if failAt == "mutation" {
				mutation.WillReturnError(fault)
			} else {
				mutation.WillReturnResult(sqlmock.NewResult(0, 1))
				insert := mock.ExpectExec("INSERT INTO match_event").WithArgs(42, 72, "home", "{}")
				switch failAt {
				case "event":
					insert.WillReturnError(fault)
				case "ID":
					insert.WillReturnResult(sqlmock.NewErrorResult(fault))
				default:
					insert.WillReturnResult(sqlmock.NewResult(91, 1))
				}
				if failAt != "event" && failAt != "ID" {
					clock := mock.ExpectExec("UPDATE match_state SET added_minute").WillReturnResult(sqlmock.NewResult(0, 0))
					if failAt == "clock" {
						clock.WillReturnError(fault)
					}
				}
			}
			if failAt == "commit" {
				mock.ExpectCommit().WillReturnError(fault)
			} else if failAt == "" {
				mock.ExpectCommit()
			} else {
				mock.ExpectRollback()
			}
			id, err := e.commitAuxiliaryEventWithMutation(func(tx *sqlx.Tx) error {
				_, err := tx.Exec("UPDATE match_state SET home_effort_level = ? WHERE fixture_id = ?", 75, 42)
				return err
			}, "INSERT INTO match_event (fixture_id, minute, type, team_side, detail) VALUES (?, ?, 'effort_change', ?, ?)", 42, 72, "home", "{}")
			if failAt == "" && (err != nil || id != 91) {
				t.Fatalf("commit: id=%d error=%v", id, err)
			}
			if failAt != "" && (err == nil || id != 0) {
				t.Fatalf("failed event published: id=%d error=%v", id, err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}
