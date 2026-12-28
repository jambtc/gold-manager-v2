package engine

import (
	"database/sql"
	"errors"
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0221: the sponsor win_bonus was defined and shown to the user but never paid.
// These tests pin down the post-match payout: who gets paid, when nothing is paid,
// and that it never pays twice.

func ni(v int64) sql.NullInt64 { return sql.NullInt64{Int64: v, Valid: true} }

// helper: expect the winner lookup to return a bonus, then the two write statements.
func expectPayout(mock sqlmock.Sqlmock, winner, bonus int, matchDate int64) {
	mock.ExpectQuery(regexp.QuoteMeta("SELECT s.win_bonus")).
		WithArgs(winner, matchDate, matchDate).
		WillReturnRows(sqlmock.NewRows([]string{"win_bonus"}).AddRow(bonus))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE team SET budget = budget + ?")).
		WithArgs(bonus, sqlmock.AnyArg(), winner).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO team_transaction")).
		WithArgs(winner, bonus, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
}

func TestCreditSponsorWinBonusHomeWinCreditsHomeTeam(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	expectPayout(mock, 10, 5000, 1000)
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(2), ni(1), 1000); err != nil {
		t.Fatalf("creditSponsorWinBonusTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestCreditSponsorWinBonusAwayWinCreditsAwayTeam(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	expectPayout(mock, 20, 3200, 1000) // away team is the winner, not the home team
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(1), ni(3), 1000); err != nil {
		t.Fatalf("creditSponsorWinBonusTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestCreditSponsorWinBonusDrawPaysNothing(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectRollback() // no query, no write: a draw has no bonus (no draw_bonus column)

	tx, _ := e.DB.Beginx()
	if err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(2), ni(2), 1000); err != nil {
		t.Fatalf("creditSponsorWinBonusTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestCreditSponsorWinBonusExhibitionAndYouthPayNothing(t *testing.T) {
	for _, ctype := range []string{"friendly", "youth", "admin_test"} {
		e, mock, closeDB := newMockEngine(t)
		mock.ExpectBegin()
		mock.ExpectRollback() // decisive score, but non-competitive => no payout query at all

		tx, _ := e.DB.Beginx()
		if err := e.creditSponsorWinBonusTx(tx, ctype, 10, 20, ni(4), ni(0), 1000); err != nil {
			t.Fatalf("[%s] creditSponsorWinBonusTx: %v", ctype, err)
		}
		_ = tx.Rollback()
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Errorf("[%s] unmet expectations: %v", ctype, err)
		}
		closeDB()
	}
}

func TestCreditSponsorWinBonusNoActiveSponsorIsSilentNoop(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT s.win_bonus")).
		WithArgs(10, int64(1000), int64(1000)).
		WillReturnError(sql.ErrNoRows) // winner had no sponsor active at match time
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	if err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(2), ni(0), 1000); err != nil {
		t.Fatalf("creditSponsorWinBonusTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestCreditSponsorWinBonusZeroBonusPaysNothing(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT s.win_bonus")).
		WithArgs(10, int64(1000), int64(1000)).
		WillReturnRows(sqlmock.NewRows([]string{"win_bonus"}).AddRow(0))
	mock.ExpectRollback() // bonus 0 => no budget update, no transaction

	tx, _ := e.DB.Beginx()
	if err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(2), ni(0), 1000); err != nil {
		t.Fatalf("creditSponsorWinBonusTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestCreditSponsorWinBonusPropagatesDBError(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	wantErr := errors.New("db down")
	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT s.win_bonus")).
		WithArgs(10, int64(1000), int64(1000)).
		WillReturnError(wantErr)
	mock.ExpectRollback()

	tx, _ := e.DB.Beginx()
	err := e.creditSponsorWinBonusTx(tx, "league", 10, 20, ni(2), ni(0), 1000)
	if !errors.Is(err, wantErr) {
		t.Fatalf("expected %v, got %v", wantErr, err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

// End-to-end: a full official-fixture finalization must, in the same transaction,
// credit BOTH the home match_revenue AND the winner's sponsor bonus, then mark the
// fixture as credited exactly once.
func TestCreditMatchRevenueTxAlsoPaysSponsorWinBonus(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	mock.ExpectBegin()

	// 1. fixture row: league, home 3-1 (home wins), not yet credited.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT f.id, f.status, COALESCE(f.revenue_credited, 0)")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"id", "status", "revenue_credited", "home_team_id", "away_team_id",
			"competition_id", "match_date", "home_score", "away_score",
			"friendly_spectators", "competition_type", "away_name",
		}).AddRow(fixtureID, 2, 0, 10, 20, 7, int64(1000), 3, 1, nil, "league", "Bari"))

	// 2. home stadium.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, capacity, ticket_price")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"id", "capacity", "ticket_price", "friendly_ticket_price", "failure_active"}).
			AddRow(5, 1000, 20, 10, 0))

	// 2b. SIP-0289 DEP-10: no active seat-damage incident, so capacity is untouched.
	mock.ExpectQuery(regexp.QuoteMeta("FROM stadium_damage_incident")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(0))

	// 3. competitive attendance (empty standings, mid-season => base 0.60).
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM fixture WHERE competition_id = ?")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(10))
	mock.ExpectQuery(regexp.QuoteMeta("AND status = 2 AND match_date <= ?")).
		WithArgs(7, int64(1000)).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(5))

	// 4. match revenue to the HOME team (12000 = 1000 * 20 * 0.60).
	mock.ExpectExec(regexp.QuoteMeta("UPDATE team SET budget = budget + ?")).
		WithArgs(12000, sqlmock.AnyArg(), 10).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE stadium SET season_revenue")).
		WithArgs(12000, sqlmock.AnyArg(), 5).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(u.language, 'it-IT') FROM team t")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("en-US"))
	mock.ExpectExec(regexp.QuoteMeta("category, amount, description, created_at)")).
		WithArgs(10, 12000, "Match revenue vs Bari", sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))

	// 5. sponsor win bonus to the WINNER (home team 10).
	expectPayout(mock, 10, 7000, 1000)

	// 6. SIP-0222: a human is involved, so a match.rewards event is enqueued for PHP.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM team WHERE id IN (?, ?)")).
		WithArgs(10, 20).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO orchestrator_event")).
		WithArgs(fixtureID, sqlmock.AnyArg(), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))

	// 7. mark credited once.
	mock.ExpectExec(regexp.QuoteMeta("UPDATE fixture SET revenue_credited = 1")).
		WithArgs(sqlmock.AnyArg(), fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	tx, _ := e.DB.Beginx()
	if err := e.creditMatchRevenueTx(tx, fixtureID); err != nil {
		t.Fatalf("creditMatchRevenueTx: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatalf("commit: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

// SIP-0289 DEP-10: before operativeStadiumCapacityCore existed, this credited revenue
// on the raw stadium.capacity (10000 x 0.60 x 20 = 120000), ignoring that 500 seats
// were unusable to an active damage incident. This pins the exact reported numbers:
// 10000 capacity, 500 damaged, €20 ticket, 60% attendance must credit €114000, not
// €120000 — the home team's own seat damage reduces its own gate revenue.
func TestCreditMatchRevenueTxSubtractsActiveSeatDamageFromCapacity(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 77
	mock.ExpectBegin()

	mock.ExpectQuery(regexp.QuoteMeta("SELECT f.id, f.status, COALESCE(f.revenue_credited, 0)")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"id", "status", "revenue_credited", "home_team_id", "away_team_id",
			"competition_id", "match_date", "home_score", "away_score",
			"friendly_spectators", "competition_type", "away_name",
		}).AddRow(fixtureID, 2, 0, 10, 20, 7, int64(1000), 1, 0, nil, "league", "Bari"))

	mock.ExpectQuery(regexp.QuoteMeta("SELECT id, capacity, ticket_price")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"id", "capacity", "ticket_price", "friendly_ticket_price", "failure_active"}).
			AddRow(5, 10000, 20, 10, 0))

	// 500 seats unusable: active incident, counted; a repairing one also counts; a
	// SUM already folds both into one row, so one mocked row covers both statuses.
	mock.ExpectQuery(regexp.QuoteMeta("FROM stadium_damage_incident")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(500))

	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_id")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"team_id"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM fixture WHERE competition_id = ?")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(10))
	mock.ExpectQuery(regexp.QuoteMeta("AND status = 2 AND match_date <= ?")).
		WithArgs(7, int64(1000)).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(5)) // mid-season => base 0.60

	// (10000 - 500) * 0.60 * 20 = 114000, not 10000 * 0.60 * 20 = 120000.
	mock.ExpectExec(regexp.QuoteMeta("UPDATE team SET budget = budget + ?")).
		WithArgs(114000, sqlmock.AnyArg(), 10).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE stadium SET season_revenue")).
		WithArgs(114000, sqlmock.AnyArg(), 5).
		WillReturnResult(sqlmock.NewResult(0, 1))
	// Issue #83: an Italian home manager gets the description in Italian.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT COALESCE(u.language, 'it-IT') FROM team t")).
		WithArgs(10).
		WillReturnRows(sqlmock.NewRows([]string{"language"}).AddRow("it-IT"))
	mock.ExpectExec(regexp.QuoteMeta("category, amount, description, created_at)")).
		WithArgs(10, 114000, "Incasso partita contro Bari", sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))

	// Home win 1-0: sponsor win bonus lookup still runs, no active sponsor here.
	mock.ExpectQuery(regexp.QuoteMeta("SELECT s.win_bonus")).
		WithArgs(10, int64(1000), int64(1000)).
		WillReturnError(sql.ErrNoRows)

	mock.ExpectQuery(regexp.QuoteMeta("SELECT COUNT(*) FROM team WHERE id IN (?, ?)")).
		WithArgs(10, 20).
		WillReturnRows(sqlmock.NewRows([]string{"c"}).AddRow(0))

	mock.ExpectExec(regexp.QuoteMeta("UPDATE fixture SET revenue_credited = 1")).
		WithArgs(sqlmock.AnyArg(), fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	tx, _ := e.DB.Beginx()
	if err := e.creditMatchRevenueTx(tx, fixtureID); err != nil {
		t.Fatalf("creditMatchRevenueTx: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatalf("commit: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}
