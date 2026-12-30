package engine

import (
	"regexp"
	"strings"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0215: match_state must point at an immutable per-fixture copy of the
// formation, so a later autoAssign() on the live formation cannot rewrite the XI
// of a match already in progress (observed on fixture 5283).

func TestSnapshotFormationNilSourceIsNoop(t *testing.T) {
	e, _, closeDB := newMockEngine(t)
	defer closeDB()

	got, err := e.snapshotFormationForFixture(5283, nil)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if got != nil {
		t.Fatalf("nil source must return nil, got %v", *got)
	}
}

func TestSnapshotFormationReusesExistingSnapshot(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	source := 43
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id FROM formation WHERE id = ?")).
		WithArgs(source).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(63))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id FROM formation WHERE snapshot_fixture_id = ?")).
		WithArgs(5283, 63).
		WillReturnRows(sqlmock.NewRows([]string{"id"}).AddRow(777))

	got, err := e.snapshotFormationForFixture(5283, &source)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if got == nil || *got != 777 {
		t.Fatalf("must reuse the existing snapshot 777, got %v", got)
	}
	// No INSERT must be issued when a snapshot already exists.
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("unexpected statements: %v", err)
	}
}

func TestSnapshotFormationCopiesRowAndSlots(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	source := 43
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id FROM formation WHERE id = ?")).
		WithArgs(source).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}).AddRow(63))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id FROM formation WHERE snapshot_fixture_id = ?")).
		WithArgs(5283, 63).
		WillReturnRows(sqlmock.NewRows([]string{"id"}))

	mock.ExpectBegin()
	// Copy of the formation row, flagged as a snapshot for this fixture.
	mock.ExpectExec("INSERT INTO formation").
		WillReturnResult(sqlmock.NewResult(901, 1))
	// Copy only eligible slots into the new formation. Injured/suspended
	// players must never enter the immutable kickoff XI.
	mock.ExpectExec(`(?s)INSERT INTO formation_slot.*injury_weeks.*suspended_matches`).
		WithArgs(901, source).
		WillReturnResult(sqlmock.NewResult(0, 11))
	// #151: the copy is checked for a keeper in the same transaction; one is in goal here.
	mock.ExpectQuery(`(?s)SELECT fs\.zone.*FROM formation_slot fs`).WithArgs(901).
		WillReturnRows(sqlmock.NewRows([]string{"zone", "player_id", "position", "general_skill", "skill_po"}).
			AddRow(64, 1, "GK", 60, 70).AddRow(1002, 2, "DF", 60, 10))
	mock.ExpectCommit()

	got, err := e.snapshotFormationForFixture(5283, &source)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if got == nil || *got != 901 {
		t.Fatalf("must return the new snapshot id 901, got %v", got)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("expectations: %v", err)
	}
}

// The snapshot must never be picked as a SOURCE formation, in either branch.
func TestFormationSelectionExcludesSnapshots(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	// senior branch
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(c.type, '') FROM fixture f")).
		WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow("league"))
	senior := e.formationSelectionCondition(1)
	if !strings.Contains(senior, "is_snapshot") {
		t.Fatalf("senior condition must exclude snapshots: %s", senior)
	}

	// youth branch has no is_active filter, so the guard matters most there
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(c.type, '') FROM fixture f")).
		WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow("youth"))
	youth := e.formationSelectionCondition(2)
	if !strings.Contains(youth, "is_snapshot") {
		t.Fatalf("youth condition must exclude snapshots: %s", youth)
	}
}
