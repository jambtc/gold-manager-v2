package engine

import (
	"errors"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

func TestClearUnavailablePlayerAssignmentsRemovesMarkingsAndActiveSlot(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectExec(regexp.QuoteMeta("DELETE FROM man_marking WHERE marker_id = ? OR marked_id = ?")).
		WithArgs(77, 77).
		WillReturnResult(sqlmock.NewResult(0, 2))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT home_team_id FROM fixture WHERE id = ?")).
		WithArgs(501).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(33))
	mock.ExpectExec(`(?s)DELETE fs.*formation_slot.*is_active.*is_snapshot`).
		WithArgs(77, 33).
		WillReturnResult(sqlmock.NewResult(0, 1))

	e.clearUnavailablePlayerAssignments(501, "home", 77)

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestPersistPlayerInjuryQuotesConditionAndRequiresOneUpdatedRow(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectExec(regexp.QuoteMeta(
		"UPDATE player SET injury_weeks = ?, injury_type = ?, `condition` = 0 WHERE id = ? AND COALESCE(injury_weeks, 0) = 0",
	)).
		WithArgs(4, "grave", 77).
		WillReturnResult(sqlmock.NewResult(0, 1))

	persisted, err := e.persistPlayerInjury(77, 4, "grave")
	if err != nil {
		t.Fatalf("persistPlayerInjury error: %v", err)
	}
	if !persisted {
		t.Fatal("expected injury to be persisted")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestPersistPlayerInjuryReturnsFalseWhenPlayerAlreadyUnavailable(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectExec("UPDATE player SET injury_weeks").
		WithArgs(2, "medio", 77).
		WillReturnResult(sqlmock.NewResult(0, 0))

	persisted, err := e.persistPlayerInjury(77, 2, "medio")
	if err != nil {
		t.Fatalf("persistPlayerInjury error: %v", err)
	}
	if persisted {
		t.Fatal("expected no persisted injury when no row was updated")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

func TestPersistPlayerInjuryReturnsDatabaseError(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	wantErr := errors.New("write failed")
	mock.ExpectExec("UPDATE player SET injury_weeks").
		WithArgs(1, "lieve", 77).
		WillReturnError(wantErr)

	persisted, err := e.persistPlayerInjury(77, 1, "lieve")
	if !errors.Is(err, wantErr) {
		t.Fatalf("expected %v, got %v", wantErr, err)
	}
	if persisted {
		t.Fatal("expected failed injury not to be persisted")
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}
