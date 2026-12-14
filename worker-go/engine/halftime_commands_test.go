package engine

import (
	"database/sql"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestHalfTimeCommandsAreProcessedAtMinute45(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	t.Setenv("GM_HALF_TIME_TICKS", "15")

	const fixtureID = 7788
	expectTickLock(mock, fixtureID)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"fixture_id", "current_minute", "phase", "half_time_ticks",
		}).AddRow(fixtureID, 45, "HALF_TIME", 0))
	// RunTick resolves locale before entering the half-time branch.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).
		WithArgs(fixtureID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).
			AddRow(501, 7, "substitution", `{}`))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).
		WithArgs(fixtureID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectBegin()
	mock.ExpectQuery("SELECT fixture_id FROM match_state").WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"fixture_id"}).AddRow(fixtureID))
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").WithArgs(fixtureID, 501).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}).AddRow(501, 7, "substitution", `{}`))
	mock.ExpectExec("SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectQuery("SELECT home_team_id, away_team_id FROM fixture").WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id"}).AddRow(7, 8))
	mock.ExpectQuery("SELECT home_formation_id, away_formation_id, home_subs_used, away_subs_used, clock_version").WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"home_formation_id", "away_formation_id", "home_subs_used", "away_subs_used", "clock_version"}).AddRow(nil, nil, 0, 0, 0))
	mock.ExpectExec("ROLLBACK TO SAVEPOINT match_command_gameplay").WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_command SET processed = 1, executed_at_minute = ?")).
		WithArgs(45, fixtureID, 501).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()
	mock.ExpectBegin()
	mock.ExpectExec(regexp.QuoteMeta("UPDATE match_state SET half_time_ticks = ? WHERE fixture_id = ?")).
		WithArgs(1, fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	expectTimelineCheckpoint(mock, fixtureID, 0)
	mock.ExpectCommit()

	expectTickUnlock(mock, fixtureID)
	if err := e.RunTick(fixtureID); err != nil {
		t.Fatalf("RunTick returned error: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("half-time command was not processed at minute 45: %v", err)
	}
}
