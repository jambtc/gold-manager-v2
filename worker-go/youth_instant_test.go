package main

import (
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0319 phase 3: the youth job contract. These tests replace the package-global
// db (see newMatchSchedulerMock) and must not run in parallel.

func TestRecoverStuckYouthFixturesUsesClaimTimeAndCurrentSeason(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectExec(`UPDATE fixture f\s+JOIN competition c ON c.id = f.competition_id\s+SET f.status = 0\s+WHERE f.status = 1 AND c.type = 'youth' AND f.season = c.season\s+AND COALESCE\(f.started_at, f.match_date\) <= \?`).
		WithArgs(int64(10_000 - youthStuckAfterSeconds)).
		WillReturnResult(sqlmock.NewResult(0, 2))

	n, err := recoverStuckYouthFixtures(10_000)
	if err != nil || n != 2 {
		t.Fatalf("recoverStuckYouthFixtures = %d, %v; want 2, nil", n, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestReconcileOldSeasonYouthFixturesOnlyTerminalOldSeason(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectExec(`UPDATE fixture f\s+JOIN competition c ON c.id = f.competition_id\s+JOIN match_state ms ON ms.fixture_id = f.id\s+SET f.status = 2, f.home_score = ms.home_score, f.away_score = ms.away_score, f.updated_at = \?\s+WHERE f.status = 1 AND c.type = 'youth' AND f.season < c.season AND ms.phase = 'finished'`).
		WithArgs(int64(10_000)).
		WillReturnResult(sqlmock.NewResult(0, 1))

	n, err := reconcileOldSeasonYouthFixtures(10_000)
	if err != nil || n != 1 {
		t.Fatalf("reconcileOldSeasonYouthFixtures = %d, %v; want 1, nil", n, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestPendingYouthFixtureIDsDueCurrentSeasonCapped(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectQuery(`SELECT f.id FROM fixture f\s+JOIN competition c ON c.id = f.competition_id\s+WHERE f.status = 0 AND f.match_date <= \? AND c.type = 'youth' AND f.season = c.season\s+ORDER BY f.match_date, f.id\s+LIMIT \?`).
		WithArgs(int64(10_000), youthFixturesPerRun).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(7).AddRow(9))

	ids, err := pendingYouthFixtureIDs(10_000)
	if err != nil || len(ids) != 2 || ids[0] != 7 || ids[1] != 9 {
		t.Fatalf("pendingYouthFixtureIDs = %v, %v; want [7 9], nil", ids, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestResetYouthFixtureNeverTouchesFinished(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectExec(regexp.QuoteMeta("UPDATE fixture SET status = 0 WHERE id = ? AND status = 1")).
		WithArgs(42).
		WillReturnResult(sqlmock.NewResult(0, 1))

	if err := resetYouthFixture(42); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestClaimYouthFixtureWipesPartialStateAndStampsStart(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectBegin()
	mock.ExpectQuery(`SELECT f.status, c.type FROM fixture f JOIN competition c ON c.id = f.competition_id\s+WHERE f.id = \? FOR UPDATE`).
		WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"status", "type"}).AddRow(0, "youth"))
	mock.ExpectExec(regexp.QuoteMeta("DELETE FROM match_event WHERE fixture_id = ?")).WithArgs(42).WillReturnResult(sqlmock.NewResult(0, 5))
	mock.ExpectExec(regexp.QuoteMeta("DELETE FROM match_state WHERE fixture_id = ?")).WithArgs(42).WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("DELETE FROM player_stat WHERE fixture_id = ?")).WithArgs(42).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec(`UPDATE fixture SET weather = \? WHERE id = \? AND weather IS NULL`).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec(`UPDATE fixture SET status = 1, home_score = 0, away_score = 0, started_at = UNIX_TIMESTAMP\(\) WHERE id = \? AND status = 0`).
		WithArgs(42).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	claimed, err := claimYouthFixture(42)
	if err != nil || !claimed {
		t.Fatalf("claimYouthFixture = %v, %v; want true, nil", claimed, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestClaimYouthFixtureSkipsNonScheduledAndRefusesSenior(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	mock.ExpectBegin()
	mock.ExpectQuery(`FOR UPDATE`).WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"status", "type"}).AddRow(2, "youth"))
	mock.ExpectRollback()
	mock.ExpectBegin()
	mock.ExpectQuery(`FOR UPDATE`).WithArgs(43).
		WillReturnRows(sqlmock.NewRows([]string{"status", "type"}).AddRow(0, "league"))
	mock.ExpectRollback()

	if claimed, err := claimYouthFixture(42); err != nil || claimed {
		t.Fatalf("finished fixture: claimYouthFixture = %v, %v; want false, nil", claimed, err)
	}
	if claimed, err := claimYouthFixture(43); err == nil || claimed {
		t.Fatalf("league fixture: claimYouthFixture = %v, %v; want false, error", claimed, err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestStartYouthFixturesJobSkipsWhileRunning(t *testing.T) {
	mock := newMatchSchedulerMock(t, sqlmock.QueryMatcherRegexp)
	youthJobRunning.Store(true)
	t.Cleanup(func() { youthJobRunning.Store(false) })

	out, err := startYouthFixturesJob()
	if err != nil {
		t.Fatal(err)
	}
	if _, ok := out["skipped"]; !ok {
		t.Fatalf("startYouthFixturesJob = %v; want skipped", out)
	}
	// No query may run while another youth run holds the flag.
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
