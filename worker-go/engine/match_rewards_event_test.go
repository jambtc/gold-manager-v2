package engine

import (
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0222: the Go worker hands post-match rewards back to PHP by dropping a match.rewards
// orchestrator event for official fixtures and friendlies managed by a human.

func TestEnqueueMatchRewardsEventOfficialHumanInsertsEvent(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM team WHERE id IN (?, ?)")).
		WithArgs(10, 20).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO orchestrator_event")).
		WithArgs(42, sqlmock.AnyArg(), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.enqueueMatchRewardsEventTx(tx, 42, 10, 20, "league"); err != nil {
		t.Fatalf("enqueueMatchRewardsEventTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestEnqueueMatchRewardsEventCpuOnlyInsertsNothing(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM team WHERE id IN (?, ?)")).
		WithArgs(10, 20).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(0)) // no human => no event
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.enqueueMatchRewardsEventTx(tx, 42, 10, 20, "league"); err != nil {
		t.Fatalf("enqueueMatchRewardsEventTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestEnqueueMatchRewardsEventFriendlyHumanInsertsEvent(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM team WHERE id IN (?, ?)")).
		WithArgs(10, 20).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO orchestrator_event")).
		WithArgs(42, sqlmock.AnyArg(), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.enqueueMatchRewardsEventTx(tx, 42, 10, 20, "friendly"); err != nil {
		t.Fatalf("enqueueMatchRewardsEventTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestEnqueueMatchRewardsEventNonOfficialSkipsEntirely(t *testing.T) {
	for _, ctype := range []string{"youth", "admin_test"} {
		e, mock, closeDB := newMockEngine(t)
		mock.ExpectBegin()
		mock.ExpectRollback() // no human lookup, no insert: non-official short-circuits

		tx, _ := e.DB.Beginx()
		if err := e.enqueueMatchRewardsEventTx(tx, 42, 10, 20, ctype); err != nil {
			t.Fatalf("[%s] enqueueMatchRewardsEventTx: %v", ctype, err)
		}
		_ = tx.Rollback()
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Errorf("[%s] unmet expectations: %v", ctype, err)
		}
		closeDB()
	}
}
