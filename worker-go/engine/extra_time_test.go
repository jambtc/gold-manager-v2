package engine

import (
	"database/sql"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"gold-manager-worker/stream"
)

func TestRunTickPausesAtMinute105BeforeSecondExtraTimePeriod(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	e.Hub = stream.NewHub()

	const fixtureID = 7790
	expectTickLock(mock, fixtureID)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"fixture_id", "current_minute", "phase", "home_score", "away_score", "half_time_ticks",
		}).AddRow(fixtureID, 105, phaseExtraTimeFirst, 1, 1, 0))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).
		WithArgs(fixtureID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, minute, type, team_side, player_id, detail FROM match_event WHERE fixture_id = ? ORDER BY id DESC LIMIT 1")).
		WithArgs(fixtureID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE match_state SET phase = \\?, current_minute = 105, half_time_ticks = 0").
		WithArgs(phaseExtraTimeBreak, fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event .*extra_time_half_time").
		WithArgs(fixtureID, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(9001, 1))
	expectTimelineCheckpoint(mock, fixtureID, 0)
	mock.ExpectCommit()

	expectTickUnlock(mock, fixtureID)
	if err := e.RunTick(fixtureID); err != nil {
		t.Fatalf("RunTick returned error: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("105-minute extra-time break was not persisted: %v", err)
	}
}

func TestRunTickStartsSecondExtraTimePeriodFromMinute106(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	e.Hub = stream.NewHub()
	t.Setenv("GM_EXTRA_TIME_PAUSE_TICKS", "1")

	const fixtureID = 7791
	expectTickLock(mock, fixtureID)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"fixture_id", "current_minute", "phase", "home_score", "away_score", "half_time_ticks",
		}).AddRow(fixtureID, 105, phaseExtraTimeBreak, 2, 2, 0))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(language,'it-IT') FROM fixture")).
		WithArgs(fixtureID).
		WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("SELECT id, team_id, command_type, COALESCE").
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"id", "team_id", "command_type", "payload"}))
	mock.ExpectBegin()
	mock.ExpectExec("UPDATE match_state SET phase = \\?, current_minute = 105, half_time_ticks = \\?").
		WithArgs(phaseExtraTimeSecond, 1, fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec("INSERT INTO match_event .*extra_time_second_half_start").
		WithArgs(fixtureID, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(9002, 1))
	expectTimelineCheckpoint(mock, fixtureID, 0)
	mock.ExpectCommit()

	expectTickUnlock(mock, fixtureID)
	if err := e.RunTick(fixtureID); err != nil {
		t.Fatalf("RunTick returned error: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("second extra-time period was not started correctly: %v", err)
	}
}
