package engine

import (
	"regexp"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
)

// SIP-0319: youth fixtures played by the Go engine in instant mode.

func TestYouthStandingForMirrorsPhpUpdate(t *testing.T) {
	win := youthStandingFor(3, 0, 1, 0, true)
	if win.Won != 1 || win.Points != 3 || win.CleanSheet != 1 || win.WinMarginHome != 3 || win.WinMarginAway != 0 || win.PenaltiesFor != 1 {
		t.Fatalf("home win 3-0: %+v", win)
	}
	awayWin := youthStandingFor(2, 1, 0, 0, false)
	if awayWin.WinMarginAway != 1 || awayWin.WinMarginHome != 0 || awayWin.CleanSheet != 0 {
		t.Fatalf("away win 2-1: %+v", awayWin)
	}
	draw := youthStandingFor(0, 0, 0, 0, true)
	if draw.Drawn != 1 || draw.Points != 1 || draw.CleanSheet != 1 || draw.WinMarginHome != 0 {
		t.Fatalf("draw 0-0: %+v", draw)
	}
	loss := youthStandingFor(1, 4, 0, 2, false)
	if loss.Lost != 1 || loss.Points != 0 || loss.GoalsAgainst != 4 || loss.PenaltiesAgainst != 2 {
		t.Fatalf("loss 1-4: %+v", loss)
	}
}

func TestIsPenaltyGoalDetailMatchesPhpRule(t *testing.T) {
	cases := map[string]bool{
		`{"origin":"penalty"}`:        true,
		`{"reason":"PENALTY"}`:        true,
		`{"is_penalty":true}`:         true,
		`{"origin":"open_play"}`:      false,
		`{"is_penalty":"yes"}`:        false,
		`not json`:                    false,
		`{"assister_id":7,"x":"pen"}`: false,
	}
	for raw, want := range cases {
		if got := isPenaltyGoalDetail(raw); got != want {
			t.Errorf("isPenaltyGoalDetail(%s) = %v, want %v", raw, got, want)
		}
	}
}

func TestInstantFixtureKeepsOnlyResultNotifications(t *testing.T) {
	const fixtureID = 31901
	if !instantNotificationAllowed(fixtureID, "match_youth_goals") {
		t.Fatal("a live fixture must keep every notification")
	}
	instantFixtures.Store(fixtureID, struct{}{})
	defer instantFixtures.Delete(fixtureID)
	if !instantNotificationAllowed(fixtureID, "match_youth_results") {
		t.Fatal("instant fixture must keep the result notification")
	}
	for _, category := range []string{"match_youth_start", "match_youth_goals", "match_youth_injuries", "match_youth_suspensions", ""} {
		if instantNotificationAllowed(fixtureID, category) {
			t.Errorf("instant fixture must drop %q", category)
		}
	}
}

func TestNotifyMatchAsyncSkipsInstantGoalNotification(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID = 31902
	instantFixtures.Store(fixtureID, struct{}{})
	defer instantFixtures.Delete(fixtureID)

	e.notifyMatchAsync(fixtureID, 7, "match", "", "Goal", "", "", "match_youth_goals")
	e.DrainAccessoryTasks()

	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatalf("instant goal notification reached the DB: %v", err)
	}
}

func TestPruneInstantEventsKeepsStatEvents(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID = 31903

	mock.ExpectExec(regexp.QuoteMeta("DELETE FROM match_event WHERE fixture_id = ? AND type NOT IN (?, ?, ?, ?, ?, ?)")).
		WithArgs(fixtureID, "goal", "yellow_card", "red_card", "gk_save", "penalty_miss", "substitution").
		WillReturnResult(sqlmock.NewResult(0, 140))

	if err := e.pruneInstantEvents(fixtureID); err != nil {
		t.Fatalf("prune: %v", err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestApplyYouthStandingsTxCountsPenaltyGoals(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID, competitionID, homeID, awayID = 31904, 9, 11, 12

	mock.ExpectBegin()
	mock.ExpectQuery(regexp.QuoteMeta("SELECT team_side, COALESCE(detail, '') AS detail FROM match_event WHERE fixture_id = ? AND type = 'goal'")).
		WithArgs(fixtureID).
		WillReturnRows(sqlmock.NewRows([]string{"team_side", "detail"}).
			AddRow("home", `{"origin":"penalty"}`).
			AddRow("home", `{"assister_id":5}`).
			AddRow("away", `{}`))
	// home 2-1: win, 1 penalty for, 0 against, no clean sheet, home margin 1
	mock.ExpectExec(regexp.QuoteMeta("UPDATE standing")).
		WithArgs(1, 0, 0, 3, 2, 1, 1, 0, 0, 1, 0, sqlmock.AnyArg(), competitionID, homeID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	// away 1-2: loss, 0 penalties for, 1 against
	mock.ExpectExec(regexp.QuoteMeta("UPDATE standing")).
		WithArgs(0, 0, 1, 0, 1, 2, 0, 1, 0, 0, 0, sqlmock.AnyArg(), competitionID, awayID).
		WillReturnResult(sqlmock.NewResult(0, 1))
	mock.ExpectCommit()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatal(err)
	}
	if err := applyYouthStandingsTx(tx, fixtureID, competitionID, homeID, awayID, 2, 1); err != nil {
		t.Fatalf("standings: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestUpdateYouthStandingTxInsertsMissingRow(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()

	mock.ExpectBegin()
	mock.ExpectExec(regexp.QuoteMeta("UPDATE standing")).WillReturnResult(sqlmock.NewResult(0, 0))
	mock.ExpectExec(regexp.QuoteMeta("INSERT INTO standing")).
		WithArgs(9, 11, 3, 1, 0, 0, 1, 0, 0, 0, 1, 1, 0, sqlmock.AnyArg(), sqlmock.AnyArg()).
		WillReturnResult(sqlmock.NewResult(1, 1))
	mock.ExpectCommit()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatal(err)
	}
	if err := updateYouthStandingTx(tx, 9, 11, youthStandingFor(1, 0, 0, 0, true)); err != nil {
		t.Fatalf("insert: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestApplyYouthMatchGrowthTxOnlyYouthWithThirtyMinutes(t *testing.T) {
	e, mock, closeDB := newMockEngine(t)
	defer closeDB()
	const fixtureID = 31905

	mock.ExpectBegin()
	mock.ExpectExec(`(?s)UPDATE player p.*JOIN player_stat ps ON ps.player_id = p.id AND ps.fixture_id = \?.*LEAST\(p.potential, p.general_skill \+ 1\).*ps.minutes_played >= 30 AND p.is_youth = 1`).
		WithArgs(fixtureID).
		WillReturnResult(sqlmock.NewResult(0, 11))
	mock.ExpectCommit()

	tx, err := e.DB.Beginx()
	if err != nil {
		t.Fatal(err)
	}
	if err := applyYouthMatchGrowthTx(tx, fixtureID); err != nil {
		t.Fatalf("growth: %v", err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	if err := mock.ExpectationsWereMet(); err != nil {
		t.Fatal(err)
	}
}

func TestBroadcastIsSilentForInstantFixtures(t *testing.T) {
	const fixtureID = 31906
	e := &MatchEngine{}
	e.clocks.Store(fixtureID, matchClock{Version: 1, Phase: "FIRST_HALF"})

	// Control: a live fixture with a clock gets the phase stamped on a state payload.
	live := streamPayload{"type": "state"}
	e.broadcast(fixtureID, live)
	if live["phase"] != "FIRST_HALF" {
		t.Fatalf("live broadcast did not stamp the phase: %v", live)
	}

	instantFixtures.Store(fixtureID, struct{}{})
	defer instantFixtures.Delete(fixtureID)
	payload := streamPayload{"type": "state"}
	e.broadcast(fixtureID, payload)
	if _, touched := payload["phase"]; touched {
		t.Fatal("instant broadcast went past the guard")
	}
}
