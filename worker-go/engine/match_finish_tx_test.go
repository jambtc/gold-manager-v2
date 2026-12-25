package engine

import (
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/models"
)

// These tests cover the finishMatch transaction helpers (SIP fix: Beginx + tx.Select
// instead of e.DB.Select for player_stat rows that were just inserted in the same
// transaction by savePlayerStatsTx). Without this fix, e.DB.Select runs on a
// different pooled connection and never sees the uncommitted rows, so these
// functions silently no-op for every match.

func newMockEngine(t *testing.T) (*MatchEngine, sqlmock.Sqlmock, func()) {
	t.Helper()
	db, mock, err := sqlmock.New()
	if err != nil {
		t.Fatalf("sqlmock.New: %v", err)
	}
	sqlxDB := sqlx.NewDb(db, "mysql")
	return &MatchEngine{DB: sqlxDB}, mock, func() { db.Close() }
}

func TestApplyFixtureExperienceTxReadsPlayerStatFromTx(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	homeFormationID := 5
	state := &models.MatchState{HomeFormationID: &homeFormationID}

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id, minutes_played FROM player_stat WHERE fixture_id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "minutes_played"}).AddRow(1, 90))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id, zone FROM formation_slot")).
		WithArgs(homeFormationID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "zone"}).AddRow(1, 82))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO player_quadrant_exp")).
		WithArgs(1, "att_c", 2, 0).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO player_cell_exp")).
		WithArgs(1, 18, 2, 0).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}

	if err := e.applyFixtureExperienceTx(tx, fixtureID, state, false); err != nil {
		t.Fatalf("applyFixtureExperienceTx: %v", err)
	}

	if err := tx.Rollback(); err != nil {
		t.Fatalf("Rollback: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestApplyMatchFreshnessCostTxReadsPlayerStatFromTx(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	const homeTeamID = 10

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT ps.player_id, ps.minutes_played, ps.team_id, p.age FROM player_stat ps JOIN player p ON p.id=ps.player_id WHERE ps.fixture_id=? AND ps.minutes_played>0")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "minutes_played", "team_id", "age"}).AddRow(1, 90, homeTeamID, 32))
	mock.ExpectExec(regexp.QuoteMeta("UPDATE player SET freshness=GREATEST(1, freshness-?) WHERE id=?")).
		WithArgs(10, 1).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}

	if err := e.applyMatchFreshnessCostTx(tx, fixtureID, 900, 500, homeTeamID); err != nil {
		t.Fatalf("applyMatchFreshnessCostTx: %v", err)
	}

	if err := tx.Rollback(); err != nil {
		t.Fatalf("Rollback: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

// A player released during the match has player.team_id NULL: the side must come from
// player_stat, so the full-time transaction still completes and he is charged as away.
func TestApplyMatchFreshnessCostTxUsesPlayerStatTeamForReleasedPlayer(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	const homeTeamID = 10
	const awayTeamID = 20

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("ps.team_id, p.age FROM player_stat ps")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "minutes_played", "team_id", "age"}).AddRow(7, 45, awayTeamID, 24))
	// away cost 500 hundredths for 90 min -> 45 min = 2.5 -> rounds to 3 (age 24 multiplier 1)
	mock.ExpectExec(regexp.QuoteMeta("UPDATE player SET freshness=GREATEST(1, freshness-?) WHERE id=?")).
		WithArgs(sqlmock.AnyArg(), 7).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}
	if err := e.applyMatchFreshnessCostTx(tx, fixtureID, 900, 500, homeTeamID); err != nil {
		t.Fatalf("applyMatchFreshnessCostTx: %v", err)
	}
	_ = tx.Rollback()
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestApplyPostMatchVitalsTxReadsPlayerStatFromTx(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	const homeTeamID = 10
	const awayTeamID = 20
	const homeScore, awayScore = 2, 0

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT ps.player_id, ps.team_id, ps.minutes_played, ps.red_cards")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "team_id", "minutes_played", "red_cards", "form", "condition"}).
			AddRow(1, homeTeamID, 90, 0, 50, 100))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT home_team_id, away_team_id, competition_id FROM fixture WHERE id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id", "competition_id"}).AddRow(homeTeamID, awayTeamID, 7))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT season FROM competition WHERE id = ? LIMIT 1")).
		WithArgs(7).
		WillReturnRows(sqlmock.NewRows([]string{"season"}).AddRow(3))

	wantForm, wantCond := postMatchVitals(50, 100, homeScore, awayScore, 0, 90)
	mock.ExpectExec(regexp.QuoteMeta("UPDATE player SET form=?, `condition`=? WHERE id=?")).
		WithArgs(wantForm, wantCond, 1).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO training_log")).
		WithArgs(homeTeamID, 1, 3, "form_match", float64(wantForm-50), wantForm, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO training_log")).
		WithArgs(homeTeamID, 1, 3, "condition_match", float64(wantCond-100), wantCond, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}

	if err := e.applyPostMatchVitalsTx(tx, fixtureID, homeScore, awayScore); err != nil {
		t.Fatalf("applyPostMatchVitalsTx: %v", err)
	}

	if err := tx.Rollback(); err != nil {
		t.Fatalf("Rollback: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestApplyMatchRatingsTxComputesAndPersistsRating(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	const fixtureID = 42
	const homeTeamID = 10
	const awayTeamID = 20
	const homeScore, awayScore = 2, 0

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT ps.player_id, ps.team_id, ps.goals")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{
			"player_id", "team_id", "goals", "assists", "saves", "clean_sheet",
			"yellow_cards", "red_cards", "minutes_played", "position",
		}).AddRow(1, homeTeamID, 2, 0, 0, 0, 0, 0, 90, "FW"))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT home_team_id, away_team_id FROM fixture WHERE id = ?")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"home_team_id", "away_team_id"}).AddRow(homeTeamID, awayTeamID))

	wantRating := computeMatchRating(2, 0, 0, 0, 0, 0, 90, false, true, false)
	mock.ExpectExec(regexp.QuoteMeta("UPDATE player_stat SET rating = ? WHERE fixture_id = ? AND player_id = ?")).
		WithArgs(wantRating, fixtureID, 1).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}

	var postCommit []func()
	if err := e.applyMatchRatingsTx(tx, fixtureID, homeScore, awayScore, &postCommit); err != nil {
		t.Fatalf("applyMatchRatingsTx: %v", err)
	}

	if err := tx.Rollback(); err != nil {
		t.Fatalf("Rollback: %v", err)
	}

	if len(postCommit) != 1 {
		t.Fatal("MOTM notification must be queued, not dispatched before commit")
	}

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}

func TestSavePlayerStatsTxCountsAssistFromGoalDetail(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.MatchExpectationsInOrder(false)

	const fixtureID = 42
	const homeTeamID = 10
	const awayTeamID = 20
	scorerID := 1

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id, team_side, detail FROM match_event WHERE fixture_id = ? AND type = 'goal'")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "team_side", "detail"}).
			AddRow(scorerID, "home", `{"home_score":1,"away_score":0,"assister_id":2,"assister_name":"Assist Man"}`))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT c.type")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"type"}).AddRow("league"))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id, team_side, type FROM match_event WHERE fixture_id = ? AND type IN ('yellow_card','red_card')")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "team_side", "type"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id FROM match_event WHERE fixture_id = ? AND type = 'gk_save' AND player_id IS NOT NULL")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id"}))
	// SIP-0319: missed penalties are counted too (the away player 3 misses one).
	mock.ExpectQuery(regexp.QuoteMeta("SELECT player_id, team_side FROM match_event WHERE fixture_id = ? AND type = 'penalty_miss' AND player_id IS NOT NULL")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"player_id", "team_side"}).AddRow(3, "away"))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id FROM player WHERE team_id = ? ORDER BY general_skill DESC, id ASC LIMIT 11")).
		WithArgs(homeTeamID).
		WillReturnRows(sqlmock.NewRows([]string{"id"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT id FROM player WHERE team_id = ? ORDER BY general_skill DESC, id ASC LIMIT 11")).
		WithArgs(awayTeamID).
		WillReturnRows(sqlmock.NewRows([]string{"id"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT minute, detail FROM match_event WHERE fixture_id = ? AND type = 'substitution' AND team_side = ? ORDER BY minute ASC, id ASC")).
		WithArgs(fixtureID, "home").
		WillReturnRows(sqlmock.NewRows([]string{"minute", "detail"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT minute, detail FROM match_event WHERE fixture_id = ? AND type = 'substitution' AND team_side = ? ORDER BY minute ASC, id ASC")).
		WithArgs(fixtureID, "away").
		WillReturnRows(sqlmock.NewRows([]string{"minute", "detail"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT minute, player_id FROM match_event WHERE fixture_id = ? AND type = 'red_card' AND team_side = ? ORDER BY minute ASC, id ASC")).
		WithArgs(fixtureID, "home").
		WillReturnRows(sqlmock.NewRows([]string{"minute", "player_id"}))
	mock.ExpectQuery(regexp.QuoteMeta("SELECT minute, player_id FROM match_event WHERE fixture_id = ? AND type = 'red_card' AND team_side = ? ORDER BY minute ASC, id ASC")).
		WithArgs(fixtureID, "away").
		WillReturnRows(sqlmock.NewRows([]string{"minute", "player_id"}))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO player_stat")).
		WithArgs(fixtureID, 1, homeTeamID, 1, 0, 0, 0, 0, 0, 0, 0, 0, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO player_stat")).
		WithArgs(fixtureID, 2, homeTeamID, 0, 1, 0, 0, 0, 0, 0, 0, 0, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(2, 1))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO player_stat")).
		WithArgs(fixtureID, 3, awayTeamID, 0, 0, 0, 0, 0, 0, 1, 0, 0, sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(3, 1))
	mock.ExpectRollback()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatalf("Beginx: %v", err)
	}

	if err := e.savePlayerStatsTx(tx, fixtureID, &models.MatchState{}, homeTeamID, awayTeamID); err != nil {
		t.Fatalf("savePlayerStatsTx: %v", err)
	}

	if err := tx.Rollback(); err != nil {
		t.Fatalf("Rollback: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Errorf("unmet expectations: %v", err)
	}
}
