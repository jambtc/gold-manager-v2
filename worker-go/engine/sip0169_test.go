package engine

import (
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0169 (I.11): admin_test fixtures must be exempt from card resolution,
// same as friendly fixtures, so yellow_cards/red_cards/suspended_matches stay
// unchanged for "Quick Friendly" admin tests.
func TestResolveGoCardsSkipsAdminTestAndFriendly(t *testing.T) {
	for _, compType := range []string{"friendly", "admin_test"} {
		t.Run(compType, func(t *testing.T) {
			e, mock, closeDB := newMockEngine(t)
			defer closeDB()

			const fixtureID = 99

			mock.ExpectQuery(regexp.QuoteMeta("SELECT c.type")).
				WithArgs(fixtureID).
				WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow(compType))

			cards, err := e.planGoCards(fixtureID, 45, teamTraitProfile{DisciplineScalar: 1}, teamTraitProfile{DisciplineScalar: 1})
			if err != nil || len(cards) != 0 {
				t.Fatalf("exempt fixture planned cards: cards=%v error=%v", cards, err)
			}

			if err := mock.ExpectationsWereMet(); err != nil {
				t.Errorf("%s: unmet/unexpected DB calls, resolveGoCards did not skip early: %v", compType, err)
			}
		})
	}
}

func TestInsertMatchNotificationSkipsAdminTest(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 99
	mock.ExpectQuery(regexp.QuoteMeta("SELECT c.type")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow("admin_test"))

	e.insertMatchNotification(fixtureID, 7, "match", "", "Sandbox result", "", "", "match_results")

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("admin_test notification was not stopped before persistence: %v", err)
	}
}
