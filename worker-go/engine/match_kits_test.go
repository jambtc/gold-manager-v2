package engine

import (
	"github.com/DATA-DOG/go-sqlmock"
	"testing"
)

func TestKitSnapshotRawColorsVersionAndIdempotentWrite(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	for _, affected := range []int64{1, 0} {
		mock.ExpectQuery("SELECT COALESCE\\(h.color_left").WithArgs(42).WillReturnRows(
			sqlmock.NewRows([]string{"hl", "hr", "al", "ar"}).AddRow("#DC2626", "#FFFFFF", "#FFFFFF", "#DC2626"))
		mock.ExpectExec("UPDATE match_state SET kit_snapshot = \\? WHERE fixture_id = \\? AND kit_snapshot IS NULL").
			WithArgs(`{"away":["#FFFFFF","#DC2626"],"home":["#DC2626","#FFFFFF"],"resolver_version":2}`, 42).
			WillReturnResult(sqlmock.NewResult(0, affected))
		if err := e.freezeKitSnapshot(42); err != nil {
			t.Fatal(err)
		}
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}
