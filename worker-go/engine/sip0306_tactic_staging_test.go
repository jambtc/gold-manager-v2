package engine

import (
	"math"
	"reflect"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"

	"gold-manager-worker/models"
)

// SIP-0306 staging extension: the trained tactic changes how a tick is drawn, never its outcome.

func stagedFrame(t *testing.T, attackSide, branch, lane, attackTactic, defendTactic string) (base, staged MatchFrame, route []ballWaypoint) {
	t.Helper()
	home, away := stagingLineup(1), stagingLineup(21)
	depth := ballDepthForBranch(branch)
	if attackSide == "away" {
		depth = 1 - depth
	}
	base = SynthesizeFrame(30, attackSide, depth, lane, home, away, "")
	staged = SynthesizeFrame(30, attackSide, depth, lane, home, away, "")
	route = applyTacticStaging(&staged, attackSide, branch, lane, 30, attackTactic, defendTactic, home, away)
	return base, staged, route
}

func waypointAt(t *testing.T, f MatchFrame, side string, id int) ballWaypoint {
	t.Helper()
	return ballPointAt(playerByID(t, f, side, id))
}

func sameWaypoint(a, b ballWaypoint) bool {
	return approxEqual(a.X, b.X, 1e-9) && approxEqual(a.Y, b.Y, 1e-9)
}

func TestApplyTacticStaging_NoTacticChangesNothing(t *testing.T) {
	for _, tactic := range []string{"", "fuorigioco", "unknown"} {
		base, staged, route := stagedFrame(t, "home", "attack_attempt", "l", tactic, tactic)
		if route != nil {
			t.Errorf("tactic %q: no route expected, got %v", tactic, route)
		}
		if !reflect.DeepEqual(base.Players, staged.Players) || base.BallX != staged.BallX || base.BallY != staged.BallY {
			t.Errorf("tactic %q: frame must be left exactly as synthesized", tactic)
		}
	}
}

func TestApplyTacticStaging_IneligibleTicksChangeNothing(t *testing.T) {
	for _, c := range []struct{ side, branch string }{{"home", "goal_restart"}, {"", "attack_attempt"}, {"home", ""}} {
		base, staged, route := stagedFrame(t, c.side, c.branch, "c", "possesso", "pressing")
		if route != nil || !reflect.DeepEqual(base.Players, staged.Players) {
			t.Errorf("side=%q branch=%q: ineligible tick must not be staged", c.side, c.branch)
		}
	}
}

func TestApplyTacticStaging_DeterministicForSameInputs(t *testing.T) {
	for _, tactic := range []string{"possesso", "ampiezza_fasce", "contropiede", "palla_bassa", "lancio_lungo", "attacco_centrale"} {
		_, a, ra := stagedFrame(t, "away", "attack_attempt", "c", tactic, "pressing")
		_, b, rb := stagedFrame(t, "away", "attack_attempt", "c", tactic, "pressing")
		if !reflect.DeepEqual(a.Players, b.Players) || !reflect.DeepEqual(ra, rb) {
			t.Errorf("tactic %s: staging must be reproducible (no RNG)", tactic)
		}
	}
}

func avgDepth(t *testing.T, f MatchFrame, side string, ids ...int) float64 {
	sum := 0.0
	for _, id := range ids {
		sum += teamDepth(side, playerByID(t, f, side, id).X)
	}
	return sum / float64(len(ids))
}

func widthSpread(t *testing.T, f MatchFrame, side string, ids ...int) float64 {
	lo, hi := 1.0, 0.0
	for _, id := range ids {
		y := playerByID(t, f, side, id).Y
		lo, hi = math.Min(lo, y), math.Max(hi, y)
	}
	return hi - lo
}

// assertOnside: no attacking outfield player beyond the defending side's last defender.
func assertOnside(t *testing.T, f MatchFrame, attackSide string, defenderIDs ...int) {
	t.Helper()
	defendSide := oppositeSide(attackSide)
	last := 0.0
	for _, id := range defenderIDs {
		last = math.Max(last, teamDepth(attackSide, playerByID(t, f, defendSide, id).X))
	}
	for _, p := range f.Players {
		if p.Side == attackSide && !p.GK && teamDepth(attackSide, p.X) > last-lineGap+1e-9 {
			t.Fatalf("%s/%d offside: depth %.3f beyond last defender %.3f", p.Side, p.ID, teamDepth(attackSide, p.X), last)
		}
	}
}

func TestApplyTacticStaging_PressingStepsTheDefendingLinesUp(t *testing.T) {
	for _, attackSide := range []string{"home", "away"} {
		def := 21 // first id of the defending side's lineup
		if attackSide == "away" {
			def = 1
		}
		defendSide := oppositeSide(attackSide)
		base, staged, _ := stagedFrame(t, attackSide, "attack_attempt", "c", "", "pressing")
		defenders := []int{def + 1, def + 2, def + 3, def + 4}
		mids := []int{def + 5, def + 6, def + 7}
		if !(avgDepth(t, staged, defendSide, defenders...) > avgDepth(t, base, defendSide, defenders...)) {
			t.Errorf("attack=%s: pressing back line must step up", attackSide)
		}
		if !(avgDepth(t, staged, defendSide, mids...) > avgDepth(t, base, defendSide, mids...)) {
			t.Errorf("attack=%s: pressing midfield must step up", attackSide)
		}
		assertOnside(t, staged, attackSide, defenders...)
	}
}

func TestApplyTacticStaging_CatenaccioSitsDeepAndNarrow(t *testing.T) {
	base, staged, route := stagedFrame(t, "home", "attack_attempt", "c", "", "catenaccio")
	block := []int{22, 23, 24, 25, 26, 27, 28}
	if !(avgDepth(t, staged, "away", block...) < avgDepth(t, base, "away", block...)) {
		t.Error("catenaccio block must sit deeper")
	}
	if !(widthSpread(t, staged, "away", block...) < widthSpread(t, base, "away", block...)) {
		t.Error("catenaccio block must be narrower")
	}
	for _, id := range []int{22, 23, 24, 25} {
		if teamDepth("away", playerByID(t, staged, "away", id).X) < 0.14-1e-9 {
			t.Errorf("defender %d dropped behind its own goalkeeper", id)
		}
	}
	if route != nil {
		t.Error("a defensive tactic gives the attacking side no route")
	}
	assertOnside(t, staged, "home", 22, 23, 24, 25)
}

func TestApplyTacticStaging_AmpiezzaFasceWingerOnTheTouchlineThenCross(t *testing.T) {
	for _, c := range []struct {
		side, lane string
		wantY      float64 // team-relative
	}{{"home", "l", stagingWingerTouchline}, {"away", "r", 1 - stagingWingerTouchline}} {
		_, staged, route := stagedFrame(t, c.side, "attack_attempt", c.lane, "ampiezza_fasce", "")
		var winger *PlayerPos
		for i := range staged.Players {
			p := staged.Players[i]
			if p.Side == c.side && !p.GK && approxEqual(p.Y, c.wantY, 1e-9) {
				winger = &staged.Players[i]
			}
		}
		if winger == nil {
			t.Fatalf("%s lane %s: a winger must be on the touchline (y=%.2f)", c.side, c.lane, c.wantY)
		}
		if len(route) != 2 || !sameWaypoint(route[len(route)-1], ballPointAt(*winger)) {
			t.Fatalf("%s: route must go from midfield out to the winger, got %v", c.side, route)
		}
		if c.side == "away" && !approxEqual(route[1].Y, stagingWingerTouchline, 1e-9) {
			t.Fatalf("away route must be in absolute width (mirrored), got y=%.3f", route[1].Y)
		}
	}
}

func TestApplyTacticStaging_PossessoLateralExchangesAlsoOnCalmTicks(t *testing.T) {
	for _, branch := range []string{"attack_attempt", "possession_control"} {
		base, staged, route := stagedFrame(t, "home", branch, "c", "possesso", "")
		if !reflect.DeepEqual(base.Players, staged.Players) {
			t.Errorf("%s: possesso changes the ball route, not the shape", branch)
		}
		want := []ballWaypoint{waypointAt(t, staged, "home", 6), waypointAt(t, staged, "home", 7), waypointAt(t, staged, "home", 8)}
		if len(route) != 3 {
			t.Fatalf("%s: want 3 lateral passes through the midfield, got %v", branch, route)
		}
		for i := range want {
			if !sameWaypoint(route[i], want[i]) {
				t.Fatalf("%s: stop %d want %v got %v", branch, i, want[i], route[i])
			}
		}
	}
	// Other tactics keep calm ticks route-free.
	if _, _, route := stagedFrame(t, "home", "possession_control", "c", "lancio_lungo", ""); route != nil {
		t.Fatalf("calm tick with a non-possession tactic must have no route, got %v", route)
	}
}

func TestApplyTacticStaging_ContropiedeOneVerticalBallToTheFurthestForward(t *testing.T) {
	base, staged, route := stagedFrame(t, "home", "counter_attack_home", "c", "contropiede", "")
	if len(route) != 2 {
		t.Fatalf("contropiede must be few touches (2 stops), got %v", route)
	}
	if !sameWaypoint(route[0], waypointAt(t, staged, "home", 3)) {
		t.Fatalf("first stop must be the most central defender, got %v", route[0])
	}
	for _, p := range staged.Players {
		if p.Side == "home" && !p.GK && p.X > route[1].X+1e-9 {
			t.Fatalf("last stop must be the furthest forward, %d is further (%.3f > %.3f)", p.ID, p.X, route[1].X)
		}
	}
	for _, id := range []int{9, 10, 11} {
		if playerByID(t, staged, "home", id).X < playerByID(t, base, "home", id).X-1e-9 {
			t.Errorf("forward %d must not drop back on a counter", id)
		}
	}
	assertOnside(t, staged, "home", 22, 23, 24, 25)
}

func TestApplyTacticStaging_LancioLungoDiagonalSkipsMidfield(t *testing.T) {
	_, staged, route := stagedFrame(t, "home", "attack_attempt", "l", "lancio_lungo", "")
	if len(route) != 2 {
		t.Fatalf("want one long ball (2 stops), got %v", route)
	}
	if !sameWaypoint(route[0], waypointAt(t, staged, "home", 5)) || !sameWaypoint(route[1], waypointAt(t, staged, "home", 9)) {
		t.Fatalf("want right-side defender to left-side forward, got %v", route)
	}
	if (route[0].Y-0.5)*(route[1].Y-0.5) >= 0 {
		t.Fatalf("the long ball must switch flank (diagonal), got %v", route)
	}
}

func TestApplyTacticStaging_PallaBassaGroundPassesLineByLine(t *testing.T) {
	_, staged, route := stagedFrame(t, "home", "attack_attempt", "c", "palla_bassa", "")
	want := []ballWaypoint{waypointAt(t, staged, "home", 3), waypointAt(t, staged, "home", 7), waypointAt(t, staged, "home", 10)}
	if len(route) != 3 {
		t.Fatalf("want defender -> midfielder -> forward, got %v", route)
	}
	for i := range want {
		if !sameWaypoint(route[i], want[i]) {
			t.Fatalf("stop %d want %v got %v", i, want[i], route[i])
		}
	}
	if !(route[0].X < route[1].X && route[1].X < route[2].X) {
		t.Fatalf("each pass must progress up the pitch, got %v", route)
	}
}

func TestApplyTacticStaging_AttaccoCentraleNarrowFrontAndCentralInsertion(t *testing.T) {
	base, staged, route := stagedFrame(t, "away", "attack_attempt", "c", "attacco_centrale", "")
	if !(widthSpread(t, staged, "away", 29, 30, 31) < widthSpread(t, base, "away", 29, 30, 31)) {
		t.Error("forwards must be pulled toward the centre")
	}
	if !(teamDepth("away", playerByID(t, staged, "away", 27).X) > teamDepth("away", playerByID(t, base, "away", 27).X)) {
		t.Error("the central midfielder must insert forward")
	}
	if len(route) != 2 || !sameWaypoint(route[1], waypointAt(t, staged, "away", 27)) {
		t.Fatalf("route must end at the inserting midfielder, got %v", route)
	}
	assertOnside(t, staged, "away", 2, 3, 4, 5)
}

func TestApplyTacticStaging_ContestedAndLongRangeTicksHaveNoRoute(t *testing.T) {
	for _, branch := range []string{"midfield_duel", "long_shot_home"} {
		if _, _, route := stagedFrame(t, "home", branch, "c", "contropiede", ""); route != nil {
			t.Errorf("%s: no route expected, got %v", branch, route)
		}
	}
}

// ── SpatialState ball route ───────────────────────────────────────────────────

func TestSetBallPathVisitsWaypointsBeforeTheFinalBall(t *testing.T) {
	start := sampleFrame(10, 0.2, 0.5, 0.8, 0.5, 0.5, 0.5)
	s := NewSpatialState(start)
	target := sampleFrame(11, 0.2, 0.5, 0.8, 0.5, 0.65, 0.5)
	s.SetTarget(target)
	wp := ballWaypoint{X: 0.55, Y: 0.62}
	s.SetBallPath([]ballWaypoint{wp})
	if s.Settled() {
		t.Fatal("a pending route is not settled")
	}
	visited := false
	for i := 0; i < 200; i++ {
		s.Step(0.25)
		f := s.Frame()
		if math.Hypot(f.BallX-wp.X, f.BallY-wp.Y) <= ballWaypointReach {
			visited = true
		}
	}
	f := s.Frame()
	if !visited {
		t.Fatal("the ball must pass through the waypoint")
	}
	if !approxEqual(f.BallX, 0.65, 1e-6) || !approxEqual(f.BallY, 0.5, 1e-6) {
		t.Fatalf("the ball must end on the frame's own ball, got (%.4f,%.4f)", f.BallX, f.BallY)
	}
}

func TestSetBallPathTrimsEarliestStopsToTheBudget(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.2, 0.5, 0.8, 0.5, 0.5, 0.5))
	s.SetTarget(sampleFrame(11, 0.2, 0.5, 0.8, 0.5, 0.6, 0.5))
	s.SetBallPath([]ballWaypoint{{X: 0.1, Y: 0.1}, {X: 0.55, Y: 0.5}})
	if !approxEqual(s.ball.TargetX, 0.55, 1e-9) || len(s.ballPath) != 1 {
		t.Fatalf("far first stop must be dropped, keeping the pass into the outcome: target (%.2f,%.2f) path %v", s.ball.TargetX, s.ball.TargetY, s.ballPath)
	}

	s.SetTarget(sampleFrame(12, 0.2, 0.5, 0.8, 0.5, 0.95, 0.5))
	s.SetBallPath([]ballWaypoint{{X: 0.1, Y: 0.1}})
	if !approxEqual(s.ball.TargetX, 0.95, 1e-9) || len(s.ballPath) != 0 {
		t.Fatal("a route that cannot fit must leave the plain straight chase")
	}
}

func TestSetTargetDropsAnUnfinishedBallRoute(t *testing.T) {
	s := NewSpatialState(sampleFrame(10, 0.2, 0.5, 0.8, 0.5, 0.5, 0.5))
	s.SetTarget(sampleFrame(11, 0.2, 0.5, 0.8, 0.5, 0.6, 0.5))
	s.SetBallPath([]ballWaypoint{{X: 0.55, Y: 0.6}})
	s.SetTarget(sampleFrame(12, 0.2, 0.5, 0.8, 0.5, 0.4, 0.5))
	if len(s.ballPath) != 0 || !approxEqual(s.ball.TargetX, 0.4, 1e-9) {
		t.Fatal("the next tick's target must supersede the old route")
	}
}

func TestUpdateSpatialTargetPlaysTheFrameBallRoute(t *testing.T) {
	e := &MatchEngine{}
	e.updateSpatialTarget(42, sampleFrame(10, 0.2, 0.5, 0.8, 0.5, 0.5, 0.5))
	next := sampleFrame(11, 0.2, 0.5, 0.8, 0.5, 0.6, 0.5)
	next.ballPath = []ballWaypoint{{X: 0.55, Y: 0.6}}
	e.updateSpatialTarget(42, next)
	v, _ := e.spatial.Load(42)
	state := v.(*SpatialState)
	if !approxEqual(state.ball.TargetX, 0.55, 1e-9) || len(state.ballPath) != 1 {
		t.Fatalf("the route must be played first: target (%.2f,%.2f) path %v", state.ball.TargetX, state.ball.TargetY, state.ballPath)
	}

	// Staged hand-off (goal with assist): the route leads into the first frame only.
	assist := next
	final := sampleFrame(11, 0.2, 0.5, 0.8, 0.5, 0.9, 0.5)
	e.updateSpatialTargetSequence(42, []MatchFrame{assist, final}, 0.2)
	if !approxEqual(state.ball.TargetX, 0.55, 1e-9) || len(state.queue) != 1 {
		t.Fatal("sequence: route first, then the queued hand-off")
	}
}

// Wiring: positionFrame reads the trained tactics through loadFormationTactics and the phase from
// the in-memory clock cache, and nothing else -- no new table, column or persisted state.
func TestPositionFrame_WiresTrainedTacticsAndEndsFromEngineState(t *testing.T) {
	const fixtureID = 9042         // even: default orientation in the first half
	db, mock := atomicCommandDB(t) // also asserts every expected query ran
	e := &MatchEngine{DB: db}
	clearLineupCache(fixtureID)
	t.Cleanup(func() { clearLineupCache(fixtureID) })

	lineupRows := func(base int) *sqlmock.Rows {
		rows := sqlmock.NewRows([]string{"zone", "player_id"})
		for _, s := range stagingLineup(base) {
			rows.AddRow(s.Zone, s.PlayerID)
		}
		return rows
	}
	mock.ExpectQuery("FROM formation_slot").WillReturnRows(lineupRows(1))
	mock.ExpectQuery("FROM formation_slot").WillReturnRows(lineupRows(21))
	mock.ExpectQuery("FROM match_state ms").WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).AddRow(1, "zone", "contropiede"))
	mock.ExpectQuery("FROM match_state ms").WillReturnRows(sqlmock.NewRows([]string{"offside_trap", "marking", "trained_tactic"}).AddRow(1, "zone", "pressing"))

	e.cacheClock(models.MatchState{FixtureID: fixtureID, Phase: "SECOND_HALF", CurrentMinute: 60})
	homeForm, awayForm := 1, 2
	frame := e.positionFrame(fixtureID, 60, "home", "counter_attack_home", "c", &homeForm, &awayForm, "", false, false)

	if !frame.EndsSwapped {
		t.Fatal("even fixture in the second half must be flagged ends_swapped")
	}
	if len(frame.ballPath) != 2 {
		t.Fatalf("home contropiede on a counter must carry its vertical route, got %v", frame.ballPath)
	}
	base := SynthesizeFrame(60, "home", ballDepthForBranch("counter_attack_home"), "c", stagingLineup(1), stagingLineup(21), "")
	if !(avgDepth(t, frame, "away", 22, 23, 24, 25) > avgDepth(t, base, "away", 22, 23, 24, 25)) {
		t.Fatal("away pressing must step its back line up")
	}
}
