package engine

import (
	"testing"

	"github.com/DATA-DOG/go-sqlmock"

	"gold-manager-worker/models"
)

// SIP-0312: the ball route tactic staging builds is frozen before man marking runs (deliberately
// -- see positionFrame). Man marking is a standing assignment independent of who has the ball, so
// the attacking side can have its own markers active; if one of them is also a route stop, the
// ball must still end up passing through that player's FINAL position, not the spot they were at
// when the route was built.

func TestReconcileBallPathAfterManMarking_UpdatesStopsForMovedPlayers(t *testing.T) {
	frame := MatchFrame{
		Players: []PlayerPos{
			{ID: 7, Side: "home", X: 0.5, Y: 0.5},
			{ID: 29, Side: "away", X: 0.9, Y: 0.9},
		},
	}
	frame.ballPath = []ballWaypoint{
		{X: 0.5, Y: 0.5, PlayerIdx: 0},  // frozen at player 7's pre-marking spot
		{X: 0.3, Y: 0.3, PlayerIdx: -1}, // not tied to a player -- must stay put
	}

	applyManMarking(&frame, "home", []SlotPos{{PlayerID: 7, Zone: 1032}}, map[int]int{7: 29})
	if frame.Players[0].X == 0.5 && frame.Players[0].Y == 0.5 {
		t.Fatal("test setup: marking must actually move player 7, or this test proves nothing")
	}

	reconcileBallPathAfterManMarking(&frame)

	if !approxEqual(frame.ballPath[0].X, frame.Players[0].X, 1e-9) || !approxEqual(frame.ballPath[0].Y, frame.Players[0].Y, 1e-9) {
		t.Fatalf("stop tied to player 7 must track its post-marking position: waypoint (%.4f,%.4f) vs player (%.4f,%.4f)",
			frame.ballPath[0].X, frame.ballPath[0].Y, frame.Players[0].X, frame.Players[0].Y)
	}
	if frame.ballPath[1].X != 0.3 || frame.ballPath[1].Y != 0.3 {
		t.Fatalf("a stop with no PlayerIdx must be left untouched, got (%.4f,%.4f)", frame.ballPath[1].X, frame.ballPath[1].Y)
	}
}

func TestPositionFrame_BallPathTracksAttackingSideMarkerAfterManMarking(t *testing.T) {
	const fixtureID = 9312
	db, mock := atomicCommandDB(t)
	e := &MatchEngine{DB: db}
	clearLineupCache(fixtureID)
	clearMarkingCache(fixtureID)
	t.Cleanup(func() {
		clearLineupCache(fixtureID)
		clearMarkingCache(fixtureID)
	})

	const branch, lane, attackTactic, defendTactic = "possession_control", "c", "possesso", "pressing"

	// Precompute the route with the exact same inputs positionFrame will use below (the staging
	// is deterministic -- TestApplyTacticStaging_DeterministicForSameInputs), so the marker picked
	// here is guaranteed to actually be a stop on the route positionFrame builds.
	_, staged, route := stagedFrame(t, "home", branch, lane, attackTactic, defendTactic)
	if len(route) == 0 {
		t.Fatal("test setup: possesso on a calm tick must produce a route")
	}
	markerID := staged.Players[route[0].PlayerIdx].ID
	const markedAwayID = 29 // a forward, far from where a midfielder naturally sits

	lineupRows := func(base int) *sqlmock.Rows {
		rows := sqlmock.NewRows([]string{"zone", "player_id"})
		for _, s := range stagingLineup(base) {
			rows.AddRow(s.Zone, s.PlayerID)
		}
		return rows
	}
	mock.ExpectQuery("FROM formation_slot").WillReturnRows(lineupRows(1))
	mock.ExpectQuery("FROM formation_slot").WillReturnRows(lineupRows(21))
	mock.ExpectQuery("FROM match_state ms").WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).AddRow(1, "man", attackTactic))
	mock.ExpectQuery("FROM match_state ms").WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).AddRow(1, "zona", defendTactic))
	mock.ExpectQuery("FROM fixture WHERE id").WillReturnRows(sqlmock.NewRows([]string{"home_team_id"}).AddRow(500))
	mock.ExpectQuery("FROM man_marking").WillReturnRows(sqlmock.NewRows([]string{"marker_id", "marked_id"}).AddRow(markerID, markedAwayID))
	mock.ExpectQuery("FROM fixture WHERE id").WillReturnRows(sqlmock.NewRows([]string{"away_team_id"}).AddRow(600))
	mock.ExpectQuery("FROM man_marking").WillReturnRows(sqlmock.NewRows([]string{"marker_id", "marked_id"}))

	e.cacheClock(models.MatchState{FixtureID: fixtureID, Phase: "FIRST_HALF", CurrentMinute: 30})
	homeForm, awayForm := 1, 2
	// homeManMarking=true: the ATTACKING side's own standing marker assignment, independent of
	// who has the ball right now -- the bug this SIP fixes.
	frame := e.positionFrame(fixtureID, 30, "home", branch, lane, &homeForm, &awayForm, "", true, false)

	if len(frame.ballPath) == 0 {
		t.Fatal("possesso on a calm tick must carry a ball route")
	}
	marker := playerByID(t, frame, "home", markerID)

	found := false
	for _, wp := range frame.ballPath {
		if wp.PlayerIdx < 0 || frame.Players[wp.PlayerIdx].ID != markerID || frame.Players[wp.PlayerIdx].Side != "home" {
			continue
		}
		found = true
		if !approxEqual(wp.X, marker.X, 1e-9) || !approxEqual(wp.Y, marker.Y, 1e-9) {
			t.Fatalf("waypoint for marker %d must match its post-marking position, got (%.4f,%.4f), player at (%.4f,%.4f)",
				markerID, wp.X, wp.Y, marker.X, marker.Y)
		}
	}
	if !found {
		t.Fatal("test setup must route the ball through the marked player for this to be meaningful")
	}
}
