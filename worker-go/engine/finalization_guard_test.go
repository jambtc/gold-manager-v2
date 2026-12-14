package engine

import (
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestFinalizationAlreadyCommittedDoesNotRepeatEffects(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT status FROM fixture WHERE id").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"status"}).AddRow(2))
	expectTickUnlock(mock, 42)
	if err := e.EndMatch(42); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestFinalizationCannotUseMissingOrFailedState(t *testing.T) {
	e, mock, cleanup := newMockEngine(t)
	defer cleanup()
	expectTickLock(mock, 42)
	mock.ExpectQuery("SELECT status FROM fixture WHERE id").WithArgs(42).
		WillReturnRows(sqlmock.NewRows([]string{"status"}).AddRow(1))
	want := errors.New("state unavailable")
	mock.ExpectQuery("SELECT \\* FROM match_state WHERE fixture_id").WithArgs(42).WillReturnError(want)
	expectTickUnlock(mock, 42)
	if err := e.EndMatch(42); !errors.Is(err, want) {
		t.Fatalf("expected original state error, got %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
