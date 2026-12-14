package engine

import (
	"database/sql"
	"database/sql/driver"
	"errors"
	"fmt"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func expectTickLock(mock sqlmock.Sqlmock, fixtureID int) {
	mock.ExpectQuery(regexp.QuoteMeta("SELECT GET_LOCK(?, 0)")).
		WithArgs(fmt.Sprintf("gm.match.tick.%d", fixtureID)).
		WillReturnRows(sqlmock.NewRows([]string{"acquired"}).AddRow(1))
}

func expectTickUnlock(mock sqlmock.Sqlmock, fixtureID int) {
	mock.ExpectQuery(regexp.QuoteMeta("SELECT RELEASE_LOCK(?)")).
		WithArgs(fmt.Sprintf("gm.match.tick.%d", fixtureID)).
		WillReturnRows(sqlmock.NewRows([]string{"released"}).AddRow(1))
}

func TestRunTickLocksBeforeReadingLegacyOrVersionedState(t *testing.T) {
	for _, version := range []int{0, 1} {
		t.Run(fmt.Sprintf("clock_%d", version), func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			expectTickLock(mock, 42)
			mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).
				WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"fixture_id", "phase", "clock_version"}).AddRow(42, "FINISHED", version))
			mock.ExpectQuery(regexp.QuoteMeta("SELECT status FROM fixture WHERE id = ?")).WithArgs(42).
				WillReturnRows(sqlmock.NewRows([]string{"status"}).AddRow(2))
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

func TestRunTickBusyLockDoesNotReadOrInitializeState(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT GET_LOCK(?, 0)")).WithArgs("gm.match.tick.42").
		WillReturnRows(sqlmock.NewRows([]string{"acquired"}).AddRow(0))
	if err := e.RunTick(42); !errors.Is(err, ErrMatchTickBusy) {
		t.Fatalf("expected explicit busy outcome, got %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestRunTickReleasesLockWhenStateInitializationFails(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	want := errors.New("initialization failed")
	expectTickLock(mock, 42)
	mock.ExpectQuery(regexp.QuoteMeta("SELECT * FROM match_state WHERE fixture_id = ?")).WithArgs(42).
		WillReturnError(sql.ErrNoRows)
	// Formation selection is read-only; state creation must still hold the lock.
	mock.ExpectQuery("SELECT f.id FROM formation").WithArgs(42).WillReturnError(sql.ErrNoRows)
	mock.ExpectQuery("SELECT f.id FROM formation").WithArgs(42).WillReturnError(sql.ErrNoRows)
	mock.ExpectExec("INSERT INTO match_state").
		WithArgs(42, nil, nil).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.RunTick(42); !errors.Is(err, want) {
		t.Fatalf("want initialization error, got %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestTickLockAcquisitionFailsClosed(t *testing.T) {
	for _, result := range []struct {
		name  string
		value driver.Value
		err   error
	}{
		{name: "query error", err: errors.New("connection lost")},
		{name: "null"},
		{name: "invalid result", value: int64(2)},
	} {
		t.Run(result.name, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			query := mock.ExpectQuery(regexp.QuoteMeta("SELECT GET_LOCK(?, 0)")).WithArgs("gm.match.tick.42")
			if result.err != nil {
				query.WillReturnError(result.err)
			} else {
				query.WillReturnRows(sqlmock.NewRows([]string{"acquired"}).AddRow(result.value))
			}
			mock.ExpectClose()
			if err := e.withMatchTickLock(42, func() error {
				t.Fatal("tick executed without a confirmed lock")
				return nil
			}); err == nil {
				t.Fatal("expected lock acquisition error")
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestTickLockReleaseFailureDiscardsConnectionAndPreservesTickError(t *testing.T) {
	for _, result := range []struct {
		name  string
		value driver.Value
		err   error
	}{
		{name: "query error", err: errors.New("release failed")},
		{name: "null"},
		{name: "not owner", value: int64(0)},
	} {
		t.Run(result.name, func(t *testing.T) {
			e, mock, cleanup := newMockEngine(t)
			defer cleanup()
			expectTickLock(mock, 42)
			query := mock.ExpectQuery(regexp.QuoteMeta("SELECT RELEASE_LOCK(?)")).WithArgs("gm.match.tick.42")
			if result.err != nil {
				query.WillReturnError(result.err)
			} else {
				query.WillReturnRows(sqlmock.NewRows([]string{"released"}).AddRow(result.value))
			}
			mock.ExpectClose()
			want := errors.New("tick failed")
			err := e.withMatchTickLock(42, func() error { return want })
			if !errors.Is(err, want) || err.Error() == want.Error() {
				t.Fatalf("tick and release errors must both survive: %v", err)
			}
			if result.err != nil && !errors.Is(err, result.err) {
				t.Fatalf("release error lost: %v", err)
			}
			if err := mock.ExpectationsWereMet(); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestTickLockIsReleasedDuringPanic(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 42)
	expectTickUnlock(mock, 42)
	func() {
		defer func() {
			if recover() != "tick panic" {
				t.Error("tick panic must propagate")
			}
		}()
		_ = e.withMatchTickLock(42, func() error { panic("tick panic") })
	}()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
