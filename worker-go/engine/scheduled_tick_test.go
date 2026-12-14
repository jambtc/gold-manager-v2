package engine

import (
	"database/sql"
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestScheduledTickRejectsFutureOrFinishedFixtureWithoutStateWrites(t *testing.T) {
	for _, missing := range []bool{false, true} {
		e, mock, cleanup := newMockEngine(t)
		expectTickLock(mock, 42)
		query := mock.ExpectQuery("SELECT ms.next_tick_at, UNIX_TIMESTAMP").WithArgs(42)
		if missing {
			query.WillReturnError(sql.ErrNoRows)
		} else {
			query.WillReturnRows(sqlmock.NewRows([]string{"next_tick_at", "server_now"}).AddRow(200, 100))
		}
		expectTickUnlock(mock, 42)
		if err := e.RunScheduledTick(42); !errors.Is(err, ErrMatchTickNotDue) {
			t.Fatalf("expected not due, got %v", err)
		}
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Fatal(err)
		}
		cleanup()
	}
}

func TestScheduledTickReadsCurrentStateAfterDeadlineClaim(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT ms.next_tick_at, UNIX_TIMESTAMP").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"next_tick_at", "server_now"}).AddRow(100, 100))
	want := errors.New("state read failed")
	mock.ExpectQuery("SELECT \\* FROM match_state WHERE fixture_id").WithArgs(42).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.RunScheduledTick(42); !errors.Is(err, want) {
		t.Fatalf("expected protected state read, got %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
